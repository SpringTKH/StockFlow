<?php

use App\Exceptions\FirstAdminAlreadyExistsException;
use App\Exceptions\OrderNotPayableException;
use App\Exceptions\OrderPaymentExpiredException;
use App\Exceptions\PaymentAttemptFinalizedException;
use App\Exceptions\PaymentConfirmationInProgressException;
use App\Exceptions\PendingPaymentExistsException;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\OrderAddressSnapshot;
use App\Models\OrderItem;
use App\Models\PaymentAttempt;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Support\InventoryTransactionReferenceGenerator;
use App\Support\PaymentAggregateStatusResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Spawn independent PHP worker processes connected to stockflow_test behind a strict parent
 * MySQL row-lock barrier (`orders` or `roles`). Fails explicitly on barrier timeout and
 * guarantees parent rollback, worker termination, and temp cleanup.
 *
 * @param  list<array<string, mixed>>  $jobs
 * @param  array{table: 'orders'|'roles', id: int}  $barrierLock
 * @param  array<string, mixed>|null  $diagnostics
 * @return list<array<string, mixed>>
 */
function runPaymentConcurrencyWorkers(
    array $jobs,
    array $barrierLock,
    float $lockWaitTimeoutSeconds = 15.0,
    ?array &$diagnostics = null,
): array {
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'stockflow-pay-conc-'.Str::uuid();
    if (! mkdir($directory, 0700)) {
        throw new RuntimeException('Could not create Payment concurrency test directory.');
    }

    $startPath = $directory.DIRECTORY_SEPARATOR.'start';
    $paths = [$startPath];
    $workerPaths = [];
    $processes = [];
    $transactionOpen = false;
    $diagnostics = [
        'directory' => $directory,
        'barrier_reached_count' => 0,
        'expected_worker_count' => count($jobs),
        'directory_removed' => false,
    ];

    try {
        DB::beginTransaction();
        $transactionOpen = true;

        if ($barrierLock['table'] === 'orders') {
            Order::query()->whereKey($barrierLock['id'])->lockForUpdate()->firstOrFail();
        } else {
            Role::query()->whereKey($barrierLock['id'])->lockForUpdate()->firstOrFail();
        }

        foreach ($jobs as $index => $job) {
            $workerPaths[$index] = [
                'ready' => $directory.DIRECTORY_SEPARATOR.'ready-'.$index,
                'result' => $directory.DIRECTORY_SEPARATOR.'result-'.$index,
            ];
            $paths = array_merge($paths, array_values($workerPaths[$index]));

            $payload = array_merge($job, [
                'ready_path' => $workerPaths[$index]['ready'],
                'result_path' => $workerPaths[$index]['result'],
                'start_path' => $startPath,
            ]);

            $process = new Process(
                [
                    PHP_BINARY,
                    'artisan',
                    'test',
                    'tests/Feature/PaymentAndFirstAdminProcessWorkerTest.php',
                ],
                base_path(),
                [
                    'APP_ENV' => 'testing',
                    'PAYMENT_CONCURRENCY_WORKER_PAYLOAD' => base64_encode(
                        json_encode($payload, JSON_THROW_ON_ERROR),
                    ),
                ],
            );
            $process->setTimeout(60);
            $process->start();
            $processes[] = $process;
        }

        $readyPaths = array_column($workerPaths, 'ready');
        $readyDeadline = microtime(true) + 45;
        while (count(array_filter($readyPaths, 'is_file')) !== count($readyPaths)) {
            foreach ($processes as $process) {
                if (! $process->isRunning() && ! $process->isSuccessful()) {
                    throw new RuntimeException(
                        'A Payment concurrency worker failed before ready: '.$process->getErrorOutput().$process->getOutput(),
                    );
                }
            }

            if (microtime(true) >= $readyDeadline) {
                throw new RuntimeException('Timed out waiting for Payment concurrency workers.');
            }

            usleep(10000);
        }

        $parentConnectionId = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
        $workerConnectionIds = array_map(
            static function (array $workerPath) use ($parentConnectionId): int {
                $readyData = json_decode((string) file_get_contents($workerPath['ready']), true, flags: JSON_THROW_ON_ERROR);
                $connId = (int) $readyData['connection_id'];
                if ($connId <= 0 || $connId === $parentConnectionId) {
                    throw new RuntimeException('Worker did not open an independent MySQL connection.');
                }

                return $connId;
            },
            $workerPaths,
        );

        if (count(array_unique($workerConnectionIds)) !== count($workerConnectionIds)) {
            throw new RuntimeException('Workers did not open distinct MySQL connections.');
        }

        if (file_put_contents($startPath, 'start', LOCK_EX) === false) {
            throw new RuntimeException('Could not release Payment concurrency workers.');
        }

        $placeholders = implode(', ', array_fill(0, count($workerConnectionIds), '?'));
        $lockWaitDeadline = microtime(true) + $lockWaitTimeoutSeconds;
        $expectedFragment = 'from `'.$barrierLock['table'].'`';
        $lastRows = [];

        while (true) {
            foreach ($processes as $index => $process) {
                if (! $process->isRunning()) {
                    throw new RuntimeException(
                        "Payment concurrency worker {$index} exited prematurely while waiting on {$barrierLock['table']}#{$barrierLock['id']}: "
                        .$process->getErrorOutput().$process->getOutput(),
                    );
                }
            }

            foreach ($workerPaths as $index => $workerPath) {
                if (is_file($workerPath['result'])) {
                    throw new RuntimeException(
                        "Payment concurrency worker {$index} completed while parent {$barrierLock['table']}#{$barrierLock['id']} lock was still held.",
                    );
                }
            }

            $activeQueries = DB::select(
                "SELECT ID, COMMAND, STATE, INFO FROM INFORMATION_SCHEMA.PROCESSLIST WHERE ID IN ({$placeholders})",
                $workerConnectionIds,
            );
            $lastRows = $activeQueries;

            $blockedIds = [];
            foreach ($activeQueries as $row) {
                $info = strtolower((string) ($row->INFO ?? ''));
                if (in_array($row->COMMAND, ['Query', 'Execute'], true)
                    && str_contains($info, $expectedFragment)
                    && str_contains($info, 'for update')) {
                    $blockedIds[(int) $row->ID] = true;
                }
            }

            if (count($blockedIds) === count($workerConnectionIds)) {
                $diagnostics['barrier_reached_count'] = count($blockedIds);
                break;
            }

            if (microtime(true) >= $lockWaitDeadline) {
                throw new RuntimeException(sprintf(
                    'Timed out after %.2fs waiting for all Payment concurrency workers on %s#%d (%d/%d blocked). Processlist: %s',
                    $lockWaitTimeoutSeconds,
                    $barrierLock['table'],
                    $barrierLock['id'],
                    count($blockedIds),
                    count($workerConnectionIds),
                    json_encode($lastRows, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
                ));
            }

            usleep(10000);
        }

        DB::commit();
        $transactionOpen = false;

        foreach ($processes as $process) {
            $process->wait();
            if (! $process->isSuccessful()) {
                throw new RuntimeException(
                    'A Payment concurrency worker failed: '.$process->getErrorOutput().$process->getOutput(),
                );
            }
        }

        return array_map(
            static fn (array $workerPath): array => json_decode(
                (string) file_get_contents($workerPath['result']),
                true,
                flags: JSON_THROW_ON_ERROR,
            ),
            $workerPaths,
        );
    } finally {
        if ($transactionOpen) {
            try {
                DB::rollBack();
            } finally {
                $transactionOpen = false;
            }
        }

        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop(2);
            } else {
                $process->wait();
            }
        }

        foreach (array_unique($paths) as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        if (is_dir($directory)) {
            for ($i = 0; $i < 5 && is_dir($directory); $i++) {
                $entries = scandir($directory);
                if (is_array($entries)) {
                    foreach ($entries as $entry) {
                        if ($entry !== '.' && $entry !== '..') {
                            @unlink($directory.DIRECTORY_SEPARATOR.$entry);
                        }
                    }
                }
                if (@rmdir($directory)) {
                    break;
                }
                usleep(20000);
            }
        }

        $diagnostics['directory_removed'] = ! is_dir($directory);
    }
}

/**
 * @return array{customer_id: int, admin_id: int, category_id: int, product_id: int, inventory_id: int, order_id: int, attempt_id: ?int}
 */
function createPaymentConcurrencyOrderFixture(
    CarbonImmutable $createdAtUtc,
    int $stockAfterDeduction = 10,
    int $quantity = 4,
    bool $withPendingAttempt = true,
): array {
    foreach (['Admin', 'Manager', 'Staff', 'Viewer', 'Customer'] as $roleName) {
        Role::query()->firstOrCreate(['role_name' => $roleName]);
    }
    DB::table('currencies')->insertOrIgnore([
        ['currency_code' => 'MYR', 'currency_name' => 'Malaysian Ringgit'],
    ]);

    $customer = new User;
    $customer->name = 'Pay Conc Customer';
    $customer->email = 'pay-conc-cust-'.Str::uuid().'@example.test';
    $customer->password = 'pay-conc-password';
    $customer->account_country = 'MY';
    $customer->save();
    $customer->roles()->sync([Role::query()->where('role_name', 'Customer')->value('id')]);

    $admin = new User;
    $admin->name = 'Pay Conc Admin';
    $admin->email = 'pay-conc-admin-'.Str::uuid().'@example.test';
    $admin->password = 'pay-conc-password';
    $admin->save();
    $admin->roles()->sync([Role::query()->where('role_name', 'Admin')->value('id')]);

    $category = new Category;
    $category->name = 'Pay Conc Cat '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->category_id = $category->getKey();
    $product->name = 'Pay Conc Product '.Str::random(6);
    $product->sku = 'PC-'.strtoupper(Str::random(10));
    $product->is_active = true;
    $product->save();

    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = $stockAfterDeduction;
    $inventory->save();

    $order = new Order;
    $order->customer_id = $customer->getKey();
    $order->order_status = 'Pending';
    $order->payment_status = $withPendingAttempt ? 'Pending' : 'Unpaid';
    $order->order_currency = 'MYR';
    $order->subtotal = '80.00';
    $order->shipping_fee_snapshot = '0.00';
    $order->total = '80.00';
    $order->created_at = Carbon::instance($createdAtUtc);
    $order->updated_at = Carbon::instance($createdAtUtc);
    $order->save();

    $item = new OrderItem;
    $item->order_id = $order->getKey();
    $item->product_id = $product->getKey();
    $item->quantity = $quantity;
    $item->product_name_snapshot = $product->name;
    $item->sku_snapshot = $product->sku;
    $item->unit_price_snapshot = '20.00';
    $item->currency_code = 'MYR';
    $item->save();

    $snapshot = new OrderAddressSnapshot;
    $snapshot->order_id = $order->getKey();
    $snapshot->recipient_full_name = 'Pay Conc Recipient';
    $snapshot->contact_phone_number = '+60 12-345 6789';
    $snapshot->address_line_1 = '1 Concurrency Road';
    $snapshot->city_or_town = 'Kuala Lumpur';
    $snapshot->state_or_province = 'WP';
    $snapshot->postal_code = '50450';
    $snapshot->country = 'MY';
    $snapshot->save();

    $deduction = new InventoryTransaction;
    $deduction->inventory_id = $inventory->getKey();
    $deduction->user_id = null;
    $deduction->order_id = $order->getKey();
    $deduction->reference_number = app(InventoryTransactionReferenceGenerator::class)->generate($createdAtUtc);
    $deduction->transaction_type = 'Sales Deduction';
    $deduction->movement_direction = 'OUT';
    $deduction->quantity = $quantity;
    $deduction->reason = null;
    $deduction->idempotency_key = null;
    $deduction->created_at = Carbon::instance($createdAtUtc);
    $deduction->save();

    $attemptId = null;
    if ($withPendingAttempt) {
        $attempt = new PaymentAttempt;
        $attempt->order_id = $order->getKey();
        $attempt->idempotency_key = 'conc-attempt-'.Str::uuid();
        $attempt->method = 'card';
        $attempt->attempt_status = 'Pending';
        $attempt->attempted_at = Carbon::instance($createdAtUtc);
        $attempt->save();
        $attemptId = (int) $attempt->getKey();
    }

    return [
        'customer_id' => (int) $customer->getKey(),
        'admin_id' => (int) $admin->getKey(),
        'category_id' => (int) $category->getKey(),
        'product_id' => (int) $product->getKey(),
        'inventory_id' => (int) $inventory->getKey(),
        'order_id' => (int) $order->getKey(),
        'attempt_id' => $attemptId,
    ];
}

function cleanupPaymentConcurrencyFixture(array $fixture): void
{
    $orderId = $fixture['order_id'];
    $inventoryId = $fixture['inventory_id'];
    $userIds = [$fixture['customer_id'], $fixture['admin_id']];

    DB::table('payment_attempts')->where('order_id', $orderId)->delete();
    DB::table('inventory_transactions')
        ->where('inventory_id', $inventoryId)
        ->where(function ($q): void {
            $q->whereNotNull('restores_transaction_id')->orWhereNotNull('reversal_of_transaction_id');
        })
        ->delete();
    DB::table('inventory_transactions')->where('inventory_id', $inventoryId)->delete();
    DB::table('order_address_snapshots')->where('order_id', $orderId)->delete();
    DB::table('order_items')->where('order_id', $orderId)->delete();
    DB::table('orders')->where('id', $orderId)->delete();
    DB::table('inventories')->where('id', $inventoryId)->delete();
    DB::table('products')->where('id', $fixture['product_id'])->delete();
    DB::table('categories')->where('id', $fixture['category_id'])->delete();
    DB::table('user_role')->whereIn('user_id', $userIds)->delete();
    DB::table('users')->whereIn('id', $userIds)->delete();
}

test('Concurrency 1: Payment Success vs 24-Hour Expiry race produces strictly one consistent terminal outcome without duplicate restoration', function () {
    $mysqlNow = app(PaymentAggregateStatusResolver::class)->mysqlUtcNow();
    // Created 24h + 10s ago -> past deadline so Expiry is eligible while simulate_success races on orders[O] FOR UPDATE
    $fixture = createPaymentConcurrencyOrderFixture($mysqlNow->subHours(24)->subSeconds(10), stockAfterDeduction: 10, quantity: 4);

    try {
        $diagnostics = [];
        $results = runPaymentConcurrencyWorkers(
            [
                [
                    'action' => 'simulate_success',
                    'user_id' => $fixture['customer_id'],
                    'order_id' => $fixture['order_id'],
                    'attempt_id' => $fixture['attempt_id'],
                ],
                [
                    'action' => 'expire_order',
                    'order_id' => $fixture['order_id'],
                ],
            ],
            ['table' => 'orders', 'id' => $fixture['order_id']],
            diagnostics: $diagnostics,
        );

        expect($diagnostics['barrier_reached_count'])->toBe(2)
            ->and($diagnostics['directory_removed'])->toBeTrue();

        $successResult = $results[0];
        $expiryResult = $results[1];

        // Since deadline already passed, Expiry MUST win and simulate_success MUST be rejected (either ORDER_PAYMENT_EXPIRED or PAYMENT_ATTEMPT_FINALIZED)
        expect($successResult['ok'])->toBeFalse()
            ->and(in_array($successResult['exception_class'], [
                OrderPaymentExpiredException::class,
                PaymentAttemptFinalizedException::class,
            ], true))->toBeTrue()
            ->and($expiryResult['ok'])->toBeTrue()
            ->and($expiryResult['outcome'])->toBe('expired');

        $order = Order::query()->findOrFail($fixture['order_id']);
        $attempt = PaymentAttempt::query()->findOrFail($fixture['attempt_id']);

        expect($order->order_status)->toBe('Cancelled')
            ->and($order->cancelled_by)->toBeNull()
            ->and($order->payment_status)->toBe('Failed')
            ->and($attempt->attempt_status)->toBe('Failed')
            ->and($attempt->failure_reason)->toBe('order_expired')
            ->and((int) Inventory::query()->whereKey($fixture['inventory_id'])->value('current_stock'))->toBe(14)
            ->and(InventoryTransaction::query()->where('order_id', $fixture['order_id'])->where('transaction_type', 'Cancellation Restoration')->count())->toBe(1);
    } finally {
        cleanupPaymentConcurrencyFixture($fixture);
    }

    // Sub-case B: Qualifying Phase 1 success_confirmed_at < payment_deadline already persisted when 24h elapses ->
    // concurrent Phase 2 simulate_success vs Expiry MUST let Success win with zero cancellation or restoration!
    $createdAtB = $mysqlNow->subHours(25);
    $deadlineB = $createdAtB->addHours(24);
    $fixtureB = createPaymentConcurrencyOrderFixture($createdAtB, stockAfterDeduction: 10, quantity: 4);
    DB::table('payment_attempts')
        ->where('id', $fixtureB['attempt_id'])
        ->update(['success_confirmed_at' => $deadlineB->subMicrosecond()->format('Y-m-d H:i:s.u')]);

    try {
        $diagnosticsB = [];
        $resultsB = runPaymentConcurrencyWorkers(
            [
                [
                    'action' => 'simulate_success',
                    'user_id' => $fixtureB['customer_id'],
                    'order_id' => $fixtureB['order_id'],
                    'attempt_id' => $fixtureB['attempt_id'],
                ],
                [
                    'action' => 'expire_order',
                    'order_id' => $fixtureB['order_id'],
                ],
            ],
            ['table' => 'orders', 'id' => $fixtureB['order_id']],
            diagnostics: $diagnosticsB,
        );

        expect($diagnosticsB['barrier_reached_count'])->toBe(2)
            ->and($diagnosticsB['directory_removed'])->toBeTrue()
            ->and($resultsB[0]['ok'])->toBeTrue()
            ->and($resultsB[0]['attempt_status'])->toBe('Paid')
            ->and($resultsB[1]['ok'])->toBeTrue()
            ->and(in_array($resultsB[1]['outcome'], ['deferred_to_recovery', 'skipped'], true))->toBeTrue();

        $orderB = Order::query()->findOrFail($fixtureB['order_id']);
        $attemptB = PaymentAttempt::query()->findOrFail($fixtureB['attempt_id']);

        expect($orderB->order_status)->toBe('Pending')
            ->and($orderB->payment_status)->toBe('Paid')
            ->and($attemptB->attempt_status)->toBe('Paid')
            ->and((int) Inventory::query()->whereKey($fixtureB['inventory_id'])->value('current_stock'))->toBe(10)
            ->and(InventoryTransaction::query()->where('order_id', $fixtureB['order_id'])->where('transaction_type', 'Cancellation Restoration')->count())->toBe(0);
    } finally {
        cleanupPaymentConcurrencyFixture($fixtureB);
    }
});

test('Concurrency 2: Payment Success vs Manual Order Cancellation race yields strictly one consistent winner with zero contradictory state', function () {
    $mysqlNow = app(PaymentAggregateStatusResolver::class)->mysqlUtcNow();
    $fixture = createPaymentConcurrencyOrderFixture($mysqlNow->subMinutes(5), stockAfterDeduction: 12, quantity: 3);

    try {
        $diagnostics = [];
        $results = runPaymentConcurrencyWorkers(
            [
                [
                    'action' => 'simulate_success',
                    'user_id' => $fixture['customer_id'],
                    'order_id' => $fixture['order_id'],
                    'attempt_id' => $fixture['attempt_id'],
                ],
                [
                    'action' => 'manual_cancel',
                    'user_id' => $fixture['customer_id'],
                    'order_id' => $fixture['order_id'],
                    'cancellation_reason' => 'Concurrent manual cancel vs payment success',
                ],
            ],
            ['table' => 'orders', 'id' => $fixture['order_id']],
            diagnostics: $diagnostics,
        );

        expect($diagnostics['barrier_reached_count'])->toBe(2)
            ->and($diagnostics['directory_removed'])->toBeTrue();

        $successResult = $results[0];
        $cancelResult = $results[1];

        $order = Order::query()->findOrFail($fixture['order_id']);
        $attempt = PaymentAttempt::query()->findOrFail($fixture['attempt_id']);
        $stock = (int) Inventory::query()->whereKey($fixture['inventory_id'])->value('current_stock');
        $restorationCount = InventoryTransaction::query()
            ->where('order_id', $fixture['order_id'])
            ->where('transaction_type', 'Cancellation Restoration')
            ->count();

        if ($order->order_status === 'Pending') {
            // Payment Success won: Order Paid & Pending, Cancel rejected with PAYMENT_CONFIRMATION_IN_PROGRESS (or succeeded after Paid -> wait: Customer CAN cancel own Paid Pending order!)
            // Wait: if Success committed Phase 2 BEFORE Cancel ran, Customer CAN cancel own Pending Paid Order!
            // If Cancel ran between Phase 1 & Phase 2, Cancel fails with PAYMENT_CONFIRMATION_IN_PROGRESS and Order stays Pending + Paid.
            expect($successResult['ok'])->toBeTrue()
                ->and($attempt->attempt_status)->toBe('Paid')
                ->and($order->payment_status)->toBe('Paid')
                ->and($cancelResult['ok'])->toBeFalse()
                ->and($cancelResult['exception_class'])->toBe(PaymentConfirmationInProgressException::class)
                ->and($stock)->toBe(12)
                ->and($restorationCount)->toBe(0);
        } else {
            // Order ended Cancelled: EITHER Cancel ran first (attempt Failed order_cancelled, success rejected),
            // OR Success fully finalized Paid FIRST and then Customer's manual Cancel cancelled the Paid Pending order (preserving Paid!).
            expect($order->order_status)->toBe('Cancelled')
                ->and($stock)->toBe(15)
                ->and($restorationCount)->toBe(1);

            if ($attempt->attempt_status === 'Paid') {
                expect($successResult['ok'])->toBeTrue()
                    ->and($cancelResult['ok'])->toBeTrue()
                    ->and($order->payment_status)->toBe('Paid');
            } else {
                expect($attempt->attempt_status)->toBe('Failed')
                    ->and($attempt->failure_reason)->toBe('order_cancelled')
                    ->and($order->payment_status)->toBe('Failed')
                    ->and($cancelResult['ok'])->toBeTrue()
                    ->and($successResult['ok'])->toBeFalse()
                    ->and(in_array($successResult['exception_class'], [
                        PaymentAttemptFinalizedException::class,
                        OrderNotPayableException::class,
                    ], true))->toBeTrue();
            }
        }
    } finally {
        cleanupPaymentConcurrencyFixture($fixture);
    }
});

test('Concurrency 3: concurrent Pending Payment Attempt creation for the same Order creates strictly one Pending attempt', function () {
    $mysqlNow = app(PaymentAggregateStatusResolver::class)->mysqlUtcNow();
    $fixture = createPaymentConcurrencyOrderFixture($mysqlNow->subMinutes(5), withPendingAttempt: false);

    try {
        $diagnostics = [];
        $results = runPaymentConcurrencyWorkers(
            [
                [
                    'action' => 'create_attempt',
                    'user_id' => $fixture['customer_id'],
                    'order_id' => $fixture['order_id'],
                    'method' => 'card',
                    'idempotency_key' => 'conc-create-1-'.Str::uuid(),
                ],
                [
                    'action' => 'create_attempt',
                    'user_id' => $fixture['customer_id'],
                    'order_id' => $fixture['order_id'],
                    'method' => 'e_wallet',
                    'idempotency_key' => 'conc-create-2-'.Str::uuid(),
                ],
            ],
            ['table' => 'orders', 'id' => $fixture['order_id']],
            diagnostics: $diagnostics,
        );

        expect($diagnostics['barrier_reached_count'])->toBe(2)
            ->and($diagnostics['directory_removed'])->toBeTrue();

        $succeeded = array_values(array_filter($results, fn (array $r): bool => $r['ok']));
        $failed = array_values(array_filter($results, fn (array $r): bool => ! $r['ok']));

        expect($succeeded)->toHaveCount(1)
            ->and($failed)->toHaveCount(1)
            ->and($failed[0]['exception_class'])->toBe(PendingPaymentExistsException::class)
            ->and(PaymentAttempt::query()->where('order_id', $fixture['order_id'])->count())->toBe(1)
            ->and(Order::query()->whereKey($fixture['order_id'])->value('payment_status'))->toBe('Pending');
    } finally {
        cleanupPaymentConcurrencyFixture($fixture);
    }
});

test('Concurrency 4: concurrent First Admin provisioning behind Admin Role Row Mutex creates strictly one initial Admin', function () {
    $adminRole = Role::query()->firstOrCreate(['role_name' => 'Admin']);
    $emailA = 'conc-first-admin-a-'.Str::uuid().'@example.test';
    $emailB = 'conc-first-admin-b-'.Str::uuid().'@example.test';

    try {
        $diagnostics = [];
        $results = runPaymentConcurrencyWorkers(
            [
                [
                    'action' => 'create_first_admin',
                    'name' => 'First Admin A',
                    'email' => $emailA,
                    'password' => 'ConcFirstAdminA!2026',
                ],
                [
                    'action' => 'create_first_admin',
                    'name' => 'First Admin B',
                    'email' => $emailB,
                    'password' => 'ConcFirstAdminB!2026',
                ],
            ],
            ['table' => 'roles', 'id' => (int) $adminRole->getKey()],
            diagnostics: $diagnostics,
        );

        expect($diagnostics['barrier_reached_count'])->toBe(2)
            ->and($diagnostics['directory_removed'])->toBeTrue();

        $succeeded = array_values(array_filter($results, fn (array $r): bool => $r['ok']));
        $failed = array_values(array_filter($results, fn (array $r): bool => ! $r['ok']));

        expect($succeeded)->toHaveCount(1)
            ->and($failed)->toHaveCount(1)
            ->and($failed[0]['exception_class'])->toBe(FirstAdminAlreadyExistsException::class);

        $createdAdmins = User::query()->whereIn('email', [$emailA, $emailB])->get();
        expect($createdAdmins)->toHaveCount(1)
            ->and($createdAdmins->first()->roles()->pluck('role_name')->all())->toBe(['Admin']);
    } finally {
        $userIds = DB::table('users')->whereIn('email', [$emailA, $emailB])->pluck('id')->all();
        if ($userIds !== []) {
            DB::table('user_role')->whereIn('user_id', $userIds)->delete();
            DB::table('users')->whereIn('id', $userIds)->delete();
        }
    }
});
