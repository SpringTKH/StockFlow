<?php

use App\Exceptions\InvalidOrderStatusTransitionException;
use App\Exceptions\OrderAlreadyCancelledException;
use App\Exceptions\OrderCancellationNotAllowedException;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * @param  list<array<string, mixed>>  $jobs
 * @return list<array{ok: bool, action: string, connection_id: int, order_status: string|null, exception_class: string|null}>
 */
function runOrderCancellationWorkers(array $jobs, int $lockedOrderId): array
{
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'stockflow-order-cancel-'.Str::uuid();

    if (! mkdir($directory, 0700)) {
        throw new RuntimeException('Could not create the Order Cancellation concurrency test directory.');
    }

    $startPath = $directory.DIRECTORY_SEPARATOR.'start';
    $paths = [$startPath];
    $workerPaths = [];
    $processes = [];
    $transactionOpen = false;

    try {
        DB::beginTransaction();
        $transactionOpen = true;

        Order::query()->whereKey($lockedOrderId)->lockForUpdate()->firstOrFail();

        foreach ($jobs as $index => $job) {
            $workerPaths[$index] = [
                'ready' => $directory.DIRECTORY_SEPARATOR.'ready-'.$index,
                'result' => $directory.DIRECTORY_SEPARATOR.'result-'.$index,
            ];
            $paths = array_merge($paths, array_values($workerPaths[$index]));

            $payload = array_merge($job, [
                'order_id' => (string) $lockedOrderId,
                'ready_path' => $workerPaths[$index]['ready'],
                'result_path' => $workerPaths[$index]['result'],
                'start_path' => $startPath,
            ]);

            $process = new Process(
                [
                    PHP_BINARY,
                    'artisan',
                    'test',
                    'tests/Feature/OrderCancellationProcessWorkerTest.php',
                ],
                base_path(),
                [
                    'APP_ENV' => 'testing',
                    'ORDER_CANCELLATION_WORKER_PAYLOAD' => base64_encode(
                        json_encode($payload, JSON_THROW_ON_ERROR),
                    ),
                ],
            );
            $process->setTimeout(60);
            $process->start();
            $processes[] = $process;
        }

        $readyPaths = array_column($workerPaths, 'ready');
        $deadline = microtime(true) + 45;
        while (count(array_filter($readyPaths, 'is_file')) !== count($readyPaths)) {
            foreach ($processes as $process) {
                if (! $process->isRunning() && ! $process->isSuccessful()) {
                    throw new RuntimeException(
                        'An Order Cancellation worker failed: '.$process->getErrorOutput().$process->getOutput(),
                    );
                }
            }

            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Timed out waiting for Order Cancellation workers.');
            }

            usleep(10000);
        }

        $parentConnectionId = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
        $workerConnectionIds = array_map(
            static function (array $workerPath) use ($parentConnectionId): int {
                $readyData = json_decode(
                    file_get_contents($workerPath['ready']),
                    true,
                    flags: JSON_THROW_ON_ERROR,
                );
                $connectionId = (int) $readyData['connection_id'];

                if ($connectionId <= 0 || $connectionId === $parentConnectionId) {
                    throw new RuntimeException('Worker did not open an independent MySQL connection.');
                }

                return $connectionId;
            },
            $workerPaths,
        );

        if (count(array_unique($workerConnectionIds)) !== count($workerConnectionIds)) {
            throw new RuntimeException('Workers did not open distinct MySQL connections.');
        }

        if (file_put_contents($startPath, 'start', LOCK_EX) === false) {
            throw new RuntimeException('Could not release Order Cancellation workers.');
        }

        // Wait until MySQL PROCESSLIST confirms every worker connection is actively
        // waiting on SELECT ... FROM `orders` ... FOR UPDATE behind the parent lock.
        $placeholders = implode(', ', array_fill(0, count($workerConnectionIds), '?'));
        $lockWaitDeadline = microtime(true) + 15;

        while (true) {
            foreach ($processes as $process) {
                if (! $process->isRunning() && ! $process->isSuccessful()) {
                    throw new RuntimeException(
                        'A worker failed while waiting for the Order lock: '.$process->getErrorOutput().$process->getOutput(),
                    );
                }
            }

            foreach ($workerPaths as $workerPath) {
                if (is_file($workerPath['result'])) {
                    throw new RuntimeException('A worker completed while the parent Order lock was held.');
                }
            }

            $activeQueries = DB::select(
                "SELECT ID, COMMAND, STATE, INFO FROM INFORMATION_SCHEMA.PROCESSLIST WHERE ID IN ({$placeholders})",
                $workerConnectionIds,
            );

            $blockedCount = 0;
            foreach ($activeQueries as $row) {
                $info = strtolower((string) ($row->INFO ?? ''));
                if (in_array($row->COMMAND, ['Query', 'Execute'], true)
                    && str_contains($info, 'from `orders`')
                    && str_contains($info, 'for update')
                    && str_contains($info, (string) $lockedOrderId)) {
                    $blockedCount++;
                }
            }

            if ($blockedCount === count($workerConnectionIds)) {
                break;
            }

            if (microtime(true) >= $lockWaitDeadline) {
                throw new RuntimeException('Timed out waiting for workers to reach the MySQL orders FOR UPDATE query.');
            }

            usleep(10000);
        }

        foreach ($workerPaths as $workerPath) {
            if (is_file($workerPath['result'])) {
                throw new RuntimeException('A worker completed while the parent Order lock was held.');
            }
        }

        DB::commit();
        $transactionOpen = false;

        foreach ($processes as $process) {
            $process->wait();

            if (! $process->isSuccessful()) {
                throw new RuntimeException(
                    'An Order Cancellation worker failed: '.$process->getErrorOutput().$process->getOutput(),
                );
            }
        }

        return array_map(
            static fn (array $workerPath): array => json_decode(
                file_get_contents($workerPath['result']),
                true,
                flags: JSON_THROW_ON_ERROR,
            ),
            $workerPaths,
        );
    } finally {
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }

        if ($transactionOpen) {
            DB::rollBack();
        }

        foreach ($paths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
}

/**
 * @param  list<array{stock: int, deductions: list<int>}>  $inventorySpecs
 */
function createOrderCancellationConcurrencyFixture(
    string $orderStatus,
    string $paymentStatus,
    array $inventorySpecs = [['stock' => 20, 'deductions' => [5]]],
): array {
    foreach (['Admin', 'Manager', 'Staff', 'Viewer', 'Customer'] as $roleName) {
        Role::query()->firstOrCreate(['role_name' => $roleName]);
    }

    DB::table('currencies')->insertOrIgnore([
        ['currency_code' => 'MYR', 'currency_name' => 'Malaysian Ringgit'],
    ]);

    $customer = new User;
    $customer->name = 'Cancel Conc Customer';
    $customer->email = 'cancel-conc-cust-'.Str::uuid().'@example.test';
    $customer->password = 'cancel-conc-password';
    $customer->account_country = 'MY';
    $customer->save();
    $customer->roles()->sync([Role::query()->where('role_name', 'Customer')->value('id')]);

    $admin = new User;
    $admin->name = 'Cancel Conc Admin';
    $admin->email = 'cancel-conc-admin-'.Str::uuid().'@example.test';
    $admin->password = 'cancel-conc-password';
    $admin->save();
    $admin->roles()->sync([Role::query()->where('role_name', 'Admin')->value('id')]);

    $order = new Order;
    $order->customer_id = $customer->getKey();
    $order->order_status = $orderStatus;
    $order->payment_status = $paymentStatus;
    $order->order_currency = 'MYR';
    $order->subtotal = '100.00';
    $order->shipping_fee_snapshot = '0.00';
    $order->total = '100.00';
    $order->save();

    $categoryIds = [];
    $productIds = [];
    $inventoryIds = [];
    $deductionIds = [];
    $now = CarbonImmutable::now('UTC');

    foreach ($inventorySpecs as $spec) {
        $category = new Category;
        $category->name = 'Cancel Conc Category '.Str::uuid();
        $category->is_active = true;
        $category->save();
        $categoryIds[] = (int) $category->getKey();

        $product = new Product;
        $product->name = 'Cancel Conc Product '.Str::random(5);
        $product->sku = 'CNL-CONC-'.Str::upper(Str::random(10));
        $product->category_id = $category->getKey();
        $product->is_active = true;
        $product->save();
        $productIds[] = (int) $product->getKey();

        $inventory = new Inventory;
        $inventory->product_id = $product->getKey();
        $inventory->current_stock = $spec['stock'];
        $inventory->save();
        $inventoryIds[] = (int) $inventory->getKey();

        foreach ($spec['deductions'] as $qty) {
            $tx = new InventoryTransaction;
            $tx->inventory_id = $inventory->getKey();
            $tx->user_id = null;
            $tx->order_id = $order->getKey();
            $tx->reference_number = sprintf('INV-%s-%06d', $now->format('Ymd'), random_int(100000, 999999));
            $tx->transaction_type = 'Sales Deduction';
            $tx->movement_direction = 'OUT';
            $tx->quantity = $qty;
            $tx->reason = null;
            $tx->idempotency_key = null;
            $tx->created_at = Carbon::instance($now);
            $tx->save();
            $deductionIds[] = (int) $tx->getKey();
        }
    }

    return [
        'customer_id' => (int) $customer->getKey(),
        'admin_id' => (int) $admin->getKey(),
        'order_id' => (int) $order->getKey(),
        'category_ids' => $categoryIds,
        'product_ids' => $productIds,
        'inventory_ids' => $inventoryIds,
        'deduction_ids' => $deductionIds,
    ];
}

function cleanOrderCancellationConcurrencyFixture(array $fixture): void
{
    DB::table('inventory_transactions')
        ->where('order_id', $fixture['order_id'])
        ->whereNotNull('restores_transaction_id')
        ->delete();
    DB::table('inventory_transactions')
        ->where('order_id', $fixture['order_id'])
        ->delete();
    DB::table('orders')->where('id', $fixture['order_id'])->delete();
    DB::table('inventories')->whereIn('id', $fixture['inventory_ids'])->delete();
    DB::table('products')->whereIn('id', $fixture['product_ids'])->delete();
    DB::table('categories')->whereIn('id', $fixture['category_ids'])->delete();
    DB::table('user_role')->whereIn('user_id', [$fixture['customer_id'], $fixture['admin_id']])->delete();
    DB::table('users')->whereIn('id', [$fixture['customer_id'], $fixture['admin_id']])->delete();
}

test('scenario A: two concurrent cancellations for the same Pending Order commit once and restore stock exactly once', function () {
    $fixture = createOrderCancellationConcurrencyFixture('Pending', 'Unpaid', [
        ['stock' => 20, 'deductions' => [5]],
    ]);

    try {
        $results = runOrderCancellationWorkers([
            ['action' => 'cancel', 'actor_id' => $fixture['admin_id'], 'reason' => 'Concurrent pending cancel A'],
            ['action' => 'cancel', 'actor_id' => $fixture['customer_id'], 'reason' => 'Concurrent pending cancel B'],
        ], $fixture['order_id']);

        $succeeded = array_values(array_filter($results, fn (array $r): bool => $r['ok']));
        $failed = array_values(array_filter($results, fn (array $r): bool => ! $r['ok']));

        expect($succeeded)->toHaveCount(1)
            ->and($succeeded[0]['order_status'])->toBe('Cancelled')
            ->and($failed)->toHaveCount(1)
            ->and($failed[0]['exception_class'])->toBe(OrderAlreadyCancelledException::class);

        $this->assertDatabaseHas('orders', ['id' => $fixture['order_id'], 'order_status' => 'Cancelled', 'payment_status' => 'Unpaid']);
        $this->assertDatabaseHas('inventories', ['id' => $fixture['inventory_ids'][0], 'current_stock' => 25]);
        expect(DB::table('inventory_transactions')->where('order_id', $fixture['order_id'])->where('transaction_type', 'Cancellation Restoration')->count())->toBe(1);
    } finally {
        cleanOrderCancellationConcurrencyFixture($fixture);
    }
});

test('scenario B: two concurrent cancellations for the same Processing Order commit once and restore stock exactly once', function () {
    $fixture = createOrderCancellationConcurrencyFixture('Processing', 'Paid', [
        ['stock' => 30, 'deductions' => [8]],
    ]);

    try {
        $results = runOrderCancellationWorkers([
            ['action' => 'cancel', 'actor_id' => $fixture['admin_id'], 'reason' => 'Concurrent processing cancel A'],
            ['action' => 'cancel', 'actor_id' => $fixture['admin_id'], 'reason' => 'Concurrent processing cancel B'],
        ], $fixture['order_id']);

        $succeeded = array_values(array_filter($results, fn (array $r): bool => $r['ok']));
        $failed = array_values(array_filter($results, fn (array $r): bool => ! $r['ok']));

        expect($succeeded)->toHaveCount(1)
            ->and($succeeded[0]['order_status'])->toBe('Cancelled')
            ->and($failed)->toHaveCount(1)
            ->and($failed[0]['exception_class'])->toBe(OrderAlreadyCancelledException::class);

        $this->assertDatabaseHas('orders', ['id' => $fixture['order_id'], 'order_status' => 'Cancelled', 'payment_status' => 'Paid']);
        $this->assertDatabaseHas('inventories', ['id' => $fixture['inventory_ids'][0], 'current_stock' => 38]);
        expect(DB::table('inventory_transactions')->where('order_id', $fixture['order_id'])->where('transaction_type', 'Cancellation Restoration')->count())->toBe(1);
    } finally {
        cleanOrderCancellationConcurrencyFixture($fixture);
    }
});

test('scenario C: concurrent Customer cancellation vs Pending to Processing serializes cleanly with consistent final state', function () {
    $fixture = createOrderCancellationConcurrencyFixture('Pending', 'Paid', [
        ['stock' => 20, 'deductions' => [6]],
    ]);

    try {
        $results = runOrderCancellationWorkers([
            ['action' => 'cancel', 'actor_id' => $fixture['customer_id'], 'reason' => 'Customer race cancel'],
            ['action' => 'transition', 'target_status' => 'Processing'],
        ], $fixture['order_id']);

        $cancelResult = array_values(array_filter($results, fn (array $r): bool => $r['action'] === 'cancel'))[0];
        $transitionResult = array_values(array_filter($results, fn (array $r): bool => $r['action'] === 'transition'))[0];

        if ($transitionResult['ok']) {
            expect($cancelResult['ok'])->toBeFalse()
                ->and($cancelResult['exception_class'])->toBe(OrderCancellationNotAllowedException::class);

            $this->assertDatabaseHas('orders', ['id' => $fixture['order_id'], 'order_status' => 'Processing', 'payment_status' => 'Paid']);
            $this->assertDatabaseHas('inventories', ['id' => $fixture['inventory_ids'][0], 'current_stock' => 20]);
            expect(DB::table('inventory_transactions')->where('order_id', $fixture['order_id'])->where('transaction_type', 'Cancellation Restoration')->count())->toBe(0);
        } else {
            expect($cancelResult['ok'])->toBeTrue()
                ->and($transitionResult['exception_class'])->toBe(InvalidOrderStatusTransitionException::class);

            $this->assertDatabaseHas('orders', ['id' => $fixture['order_id'], 'order_status' => 'Cancelled', 'payment_status' => 'Paid']);
            $this->assertDatabaseHas('inventories', ['id' => $fixture['inventory_ids'][0], 'current_stock' => 26]);
            expect(DB::table('inventory_transactions')->where('order_id', $fixture['order_id'])->where('transaction_type', 'Cancellation Restoration')->count())->toBe(1);
        }
    } finally {
        cleanOrderCancellationConcurrencyFixture($fixture);
    }
});

test('scenario D: concurrent Admin cancellation vs Processing to Completed serializes cleanly with no partial stock changes', function () {
    $fixture = createOrderCancellationConcurrencyFixture('Processing', 'Paid', [
        ['stock' => 20, 'deductions' => [9]],
    ]);

    try {
        $results = runOrderCancellationWorkers([
            ['action' => 'cancel', 'actor_id' => $fixture['admin_id'], 'reason' => 'Admin race cancel'],
            ['action' => 'transition', 'target_status' => 'Completed'],
        ], $fixture['order_id']);

        $cancelResult = array_values(array_filter($results, fn (array $r): bool => $r['action'] === 'cancel'))[0];
        $transitionResult = array_values(array_filter($results, fn (array $r): bool => $r['action'] === 'transition'))[0];

        if ($transitionResult['ok']) {
            expect($cancelResult['ok'])->toBeFalse()
                ->and($cancelResult['exception_class'])->toBe(OrderCancellationNotAllowedException::class);

            $this->assertDatabaseHas('orders', ['id' => $fixture['order_id'], 'order_status' => 'Completed', 'payment_status' => 'Paid']);
            $this->assertDatabaseHas('inventories', ['id' => $fixture['inventory_ids'][0], 'current_stock' => 20]);
            expect(DB::table('inventory_transactions')->where('order_id', $fixture['order_id'])->where('transaction_type', 'Cancellation Restoration')->count())->toBe(0);
        } else {
            expect($cancelResult['ok'])->toBeTrue()
                ->and($transitionResult['exception_class'])->toBe(InvalidOrderStatusTransitionException::class);

            $this->assertDatabaseHas('orders', ['id' => $fixture['order_id'], 'order_status' => 'Cancelled', 'payment_status' => 'Paid']);
            $this->assertDatabaseHas('inventories', ['id' => $fixture['inventory_ids'][0], 'current_stock' => 29]);
            expect(DB::table('inventory_transactions')->where('order_id', $fixture['order_id'])->where('transaction_type', 'Cancellation Restoration')->count())->toBe(1);
        }
    } finally {
        cleanOrderCancellationConcurrencyFixture($fixture);
    }
});

test('scenario E: concurrent cancellation with multiple Sales Deductions across multiple inventories restores each deduction exactly once', function () {
    $fixture = createOrderCancellationConcurrencyFixture('Pending', 'Paid', [
        ['stock' => 10, 'deductions' => [4, 6]],
        ['stock' => 25, 'deductions' => [7]],
    ]);

    try {
        $results = runOrderCancellationWorkers([
            ['action' => 'cancel', 'actor_id' => $fixture['admin_id'], 'reason' => 'Multi-deduction concurrent cancel A'],
            ['action' => 'cancel', 'actor_id' => $fixture['customer_id'], 'reason' => 'Multi-deduction concurrent cancel B'],
        ], $fixture['order_id']);

        $succeeded = array_values(array_filter($results, fn (array $r): bool => $r['ok']));
        $failed = array_values(array_filter($results, fn (array $r): bool => ! $r['ok']));

        expect($succeeded)->toHaveCount(1)
            ->and($succeeded[0]['order_status'])->toBe('Cancelled')
            ->and($failed)->toHaveCount(1)
            ->and($failed[0]['exception_class'])->toBe(OrderAlreadyCancelledException::class);

        // Inventory 0: 10 + 4 + 6 = 20; Inventory 1: 25 + 7 = 32
        $this->assertDatabaseHas('inventories', ['id' => $fixture['inventory_ids'][0], 'current_stock' => 20]);
        $this->assertDatabaseHas('inventories', ['id' => $fixture['inventory_ids'][1], 'current_stock' => 32]);

        $restoredIds = DB::table('inventory_transactions')
            ->where('order_id', $fixture['order_id'])
            ->where('transaction_type', 'Cancellation Restoration')
            ->orderBy('restores_transaction_id')
            ->pluck('restores_transaction_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $expectedIds = $fixture['deduction_ids'];
        sort($expectedIds);

        expect($restoredIds)->toBe($expectedIds);
    } finally {
        cleanOrderCancellationConcurrencyFixture($fixture);
    }
});
