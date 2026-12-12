<?php

use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\ReversalNotAllowedException;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\OrderAddressSnapshot;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\StockAdjustmentService;
use App\Support\InventoryTransactionReferenceGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Run independent PHP/MySQL child worker processes synchronized behind a parent InnoDB row lock
 * verified through INFORMATION_SCHEMA.PROCESSLIST before releasing all workers simultaneously.
 *
 * @param  list<array<string, mixed>>  $jobs
 * @param  list<int>  $lockRecordIds
 * @return list<array<string, mixed>>
 */
function runCrossModuleConcurrencyWorkers(
    array $jobs,
    string $lockTable,
    array $lockRecordIds,
): array {
    $lockIds = array_values(array_unique($lockRecordIds));
    sort($lockIds);

    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'stockflow-cross-mod-conc-'.Str::uuid();

    if (! mkdir($directory, 0700)) {
        throw new RuntimeException('Could not create the cross-module concurrency test directory.');
    }

    $startPath = $directory.DIRECTORY_SEPARATOR.'start';
    $paths = [$startPath];
    $workerPaths = [];
    $processes = [];
    $transactionOpen = false;

    try {
        DB::beginTransaction();
        $transactionOpen = true;

        if ($lockTable === 'products') {
            Product::query()->whereIn('id', $lockIds)->orderBy('id')->lockForUpdate()->get();
        } elseif ($lockTable === 'inventory_transactions') {
            InventoryTransaction::query()->whereIn('id', $lockIds)->orderBy('id')->lockForUpdate()->get();
        } else {
            throw new InvalidArgumentException('Unsupported lock table: '.$lockTable);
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
                    'tests/Feature/CrossModuleConcurrencyProcessWorkerTest.php',
                ],
                base_path(),
                [
                    'APP_ENV' => 'testing',
                    'CROSS_MODULE_CONCURRENCY_WORKER_PAYLOAD' => base64_encode(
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
                        'A cross-module worker failed before readiness: '.$process->getErrorOutput().$process->getOutput(),
                    );
                }
            }

            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Timed out waiting for cross-module concurrency workers.');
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
            throw new RuntimeException('Could not release cross-module concurrency workers.');
        }

        // Wait until MySQL PROCESSLIST confirms every worker connection is actively
        // waiting on SELECT ... FROM `<lockTable>` ... FOR UPDATE behind the parent lock.
        $placeholders = implode(', ', array_fill(0, count($workerConnectionIds), '?'));
        $lockWaitDeadline = microtime(true) + 15;

        while (true) {
            foreach ($processes as $process) {
                if (! $process->isRunning() && ! $process->isSuccessful()) {
                    throw new RuntimeException(
                        'A cross-module worker failed while waiting for the MySQL lock: '.$process->getErrorOutput().$process->getOutput(),
                    );
                }
            }

            foreach ($workerPaths as $workerPath) {
                if (is_file($workerPath['result'])) {
                    throw new RuntimeException('A worker completed while the parent MySQL lock was held.');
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
                    && str_contains($info, "from `{$lockTable}`")
                    && str_contains($info, 'for update')) {
                    $blockedCount++;
                }
            }

            if ($blockedCount === count($workerConnectionIds)) {
                break;
            }

            if (microtime(true) >= $lockWaitDeadline) {
                throw new RuntimeException(
                    "Timed out waiting for all workers to block on MySQL `{$lockTable}` FOR UPDATE.",
                );
            }

            usleep(10000);
        }

        foreach ($workerPaths as $workerPath) {
            if (is_file($workerPath['result'])) {
                throw new RuntimeException('A worker completed while the parent MySQL lock was held.');
            }
        }

        // Release parent row lock simultaneously to all blocked worker connections.
        DB::commit();
        $transactionOpen = false;

        foreach ($processes as $process) {
            $process->wait();

            if (! $process->isSuccessful()) {
                throw new RuntimeException(
                    'A cross-module worker process failed: '.$process->getErrorOutput().$process->getOutput(),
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
 * Create committed MySQL fixtures for independent-process cross-module concurrency tests.
 *
 * @return array{
 *     user_ids: list<int>,
 *     category_ids: list<int>,
 *     product_ids: list<int>,
 *     inventory_ids: list<int>,
 *     order_ids: list<int>,
 *     customer: User,
 *     admin: User,
 *     manager: User
 * }
 */
function createCrossModuleConcurrencyActors(): array
{
    foreach (['Admin', 'Manager', 'Staff', 'Viewer', 'Customer'] as $roleName) {
        Role::query()->firstOrCreate(['role_name' => $roleName]);
    }

    DB::table('currencies')->insertOrIgnore([
        ['currency_code' => 'MYR', 'currency_name' => 'Malaysian Ringgit'],
    ]);

    $makeUser = static function (string $roleName): User {
        $user = new User;
        $user->name = "XMod Conc {$roleName} ".Str::random(4);
        $user->email = 'xmod-conc-'.strtolower($roleName).'-'.Str::uuid().'@example.test';
        $user->password = 'xmod-conc-password';
        $user->account_country = $roleName === 'Customer' ? 'MY' : 'SG';
        $user->save();
        $user->roles()->sync([Role::query()->where('role_name', $roleName)->value('id')]);

        return $user;
    };

    $customer = $makeUser('Customer');
    $admin = $makeUser('Admin');
    $manager = $makeUser('Manager');

    return [
        'user_ids' => [(int) $customer->getKey(), (int) $admin->getKey(), (int) $manager->getKey()],
        'category_ids' => [],
        'product_ids' => [],
        'inventory_ids' => [],
        'order_ids' => [],
        'customer' => $customer,
        'admin' => $admin,
        'manager' => $manager,
    ];
}

/**
 * @param  array<string, mixed>  $bag
 * @return array{product: Product, inventory: Inventory}
 */
function addCrossModuleConcurrencyProduct(array &$bag, int $initialStock): array
{
    $category = new Category;
    $category->name = 'XMod Conc Category '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->name = 'XMod Conc Product '.Str::random(6);
    $product->sku = 'XCON-'.Str::upper(Str::random(10));
    $product->category_id = $category->getKey();
    $product->is_active = true;
    $product->save();

    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = $initialStock;
    $inventory->save();

    $bag['category_ids'][] = (int) $category->getKey();
    $bag['product_ids'][] = (int) $product->getKey();
    $bag['inventory_ids'][] = (int) $inventory->getKey();

    return ['product' => $product, 'inventory' => $inventory];
}

/**
 * @param  array<string, mixed>  $bag
 * @param  list<array{product: Product, inventory: Inventory, quantity: int}>  $lineSpecs
 * @return array{order: Order, deductions: list<InventoryTransaction>}
 */
function addCrossModuleConcurrencyOrder(
    array &$bag,
    User $customer,
    array $lineSpecs,
    string $orderStatus = 'Pending',
    string $paymentStatus = 'Paid',
): array {
    $timestamp = CarbonImmutable::parse('2026-12-11 10:00:00.000000', 'UTC');
    $referenceGenerator = app(InventoryTransactionReferenceGenerator::class);

    $order = new Order;
    $order->customer_id = $customer->getKey();
    $order->order_status = $orderStatus;
    $order->payment_status = $paymentStatus;
    $order->order_currency = 'MYR';
    $order->subtotal = '120.00';
    $order->shipping_fee_snapshot = '0.00';
    $order->total = '120.00';
    $order->created_at = Carbon::instance($timestamp);
    $order->updated_at = Carbon::instance($timestamp);
    $order->save();

    $snapshot = new OrderAddressSnapshot;
    $snapshot->order_id = $order->getKey();
    $snapshot->recipient_full_name = 'Concurrency Recipient';
    $snapshot->contact_phone_number = '+60123456789';
    $snapshot->address_line_1 = '10 Jalan Concurrency';
    $snapshot->city_or_town = 'Kuala Lumpur';
    $snapshot->state_or_province = 'WP Kuala Lumpur';
    $snapshot->postal_code = '50450';
    $snapshot->country = 'MY';
    $snapshot->save();

    $deductions = [];
    foreach ($lineSpecs as $spec) {
        $item = new OrderItem;
        $item->order_id = $order->getKey();
        $item->product_id = $spec['product']->getKey();
        $item->quantity = $spec['quantity'];
        $item->product_name_snapshot = $spec['product']->name;
        $item->sku_snapshot = $spec['product']->sku;
        $item->unit_price_snapshot = '60.00';
        $item->currency_code = 'MYR';
        $item->save();

        $deduction = new InventoryTransaction;
        $deduction->inventory_id = $spec['inventory']->getKey();
        $deduction->user_id = null;
        $deduction->order_id = $order->getKey();
        $deduction->reference_number = $referenceGenerator->generate($timestamp);
        $deduction->transaction_type = 'Sales Deduction';
        $deduction->movement_direction = 'OUT';
        $deduction->quantity = $spec['quantity'];
        $deduction->reason = null;
        $deduction->idempotency_key = null;
        $deduction->created_at = Carbon::instance($timestamp);
        $deduction->save();
        $deductions[] = $deduction;
    }

    $bag['order_ids'][] = (int) $order->getKey();

    return ['order' => $order, 'deductions' => $deductions];
}

/**
 * Clean up committed concurrency fixture rows in strict reverse foreign-key order.
 *
 * @param  array<string, mixed>  $bag
 */
function cleanCrossModuleConcurrencyBag(array $bag): void
{
    $inventoryIds = $bag['inventory_ids'] ?? [];
    $orderIds = $bag['order_ids'] ?? [];
    $productIds = $bag['product_ids'] ?? [];
    $categoryIds = $bag['category_ids'] ?? [];
    $userIds = $bag['user_ids'] ?? [];

    if ($inventoryIds !== []) {
        DB::table('inventory_transactions')
            ->whereIn('inventory_id', $inventoryIds)
            ->where(function ($query): void {
                $query->whereNotNull('reversal_of_transaction_id')
                    ->orWhereNotNull('restores_transaction_id');
            })
            ->delete();

        DB::table('inventory_transactions')
            ->whereIn('inventory_id', $inventoryIds)
            ->delete();
    }

    if ($orderIds !== []) {
        DB::table('inventory_transactions')->whereIn('order_id', $orderIds)->delete();
        DB::table('order_items')->whereIn('order_id', $orderIds)->delete();
        DB::table('order_address_snapshots')->whereIn('order_id', $orderIds)->delete();
        DB::table('orders')->whereIn('id', $orderIds)->delete();
    }

    if ($inventoryIds !== []) {
        DB::table('inventories')->whereIn('id', $inventoryIds)->delete();
    }

    if ($productIds !== []) {
        DB::table('product_prices')->whereIn('product_id', $productIds)->delete();
        DB::table('products')->whereIn('id', $productIds)->delete();
    }

    if ($categoryIds !== []) {
        DB::table('categories')->whereIn('id', $categoryIds)->delete();
    }

    if ($userIds !== []) {
        DB::table('user_role')->whereIn('user_id', $userIds)->delete();
        DB::table('users')->whereIn('id', $userIds)->delete();
    }
}

test('CON-01: concurrent Order Cancellation and Stock Adjustment on the same product serialize cleanly with valid stock and idempotency', function () {
    $bag = createCrossModuleConcurrencyActors();

    try {
        ['product' => $product, 'inventory' => $inventory] = addCrossModuleConcurrencyProduct($bag, initialStock: 10);
        ['order' => $order, 'deductions' => $deductions] = addCrossModuleConcurrencyOrder($bag, $bag['customer'], [
            ['product' => $product, 'inventory' => $inventory, 'quantity' => 6],
        ]);
        $salesDeduction = $deductions[0];
        $adjustmentKey = 'con01-adj-'.Str::uuid();

        $results = runCrossModuleConcurrencyWorkers([
            [
                'action' => 'cancel_order',
                'label' => 'cancel',
                'actor_id' => $bag['admin']->getKey(),
                'order_id' => (string) $order->getKey(),
                'reason' => 'CON-01 concurrent cancellation',
            ],
            [
                'action' => 'stock_adjustment',
                'label' => 'adjust',
                'actor_id' => $bag['manager']->getKey(),
                'product_id' => (string) $product->getKey(),
                'quantity' => -4,
                'reason' => 'CON-01 concurrent stock write-off',
                'idempotency_key' => $adjustmentKey,
            ],
        ], 'products', [(int) $product->getKey()]);

        $cancelResult = collect($results)->firstWhere('label', 'cancel');
        $adjustResult = collect($results)->firstWhere('label', 'adjust');

        expect($cancelResult['ok'])->toBeTrue()
            ->and($cancelResult['order_status'])->toBe('Cancelled')
            ->and($adjustResult['ok'])->toBeTrue()
            ->and($adjustResult['replayed'])->toBeFalse();

        // In either serial order: 10 + 6 - 4 = 12 or 10 - 4 + 6 = 12
        $this->assertDatabaseHas('orders', ['id' => $order->getKey(), 'order_status' => 'Cancelled']);
        $this->assertDatabaseHas('inventories', ['id' => $inventory->getKey(), 'current_stock' => 12]);

        expect(InventoryTransaction::query()
            ->where('inventory_id', $inventory->getKey())
            ->where('transaction_type', 'Cancellation Restoration')
            ->where('restores_transaction_id', $salesDeduction->getKey())
            ->count())->toBe(1)
            ->and(InventoryTransaction::query()
                ->where('inventory_id', $inventory->getKey())
                ->where('transaction_type', 'Stock Adjustment')
                ->where('idempotency_key', $adjustmentKey)
                ->count())->toBe(1)
            ->and(InventoryTransaction::query()->where('inventory_id', $inventory->getKey())->count())->toBe(3);

        // Idempotency replay after concurrent execution returns original adjustment without mutating stock
        $replay = app(StockAdjustmentService::class)->adjust(
            $bag['manager'],
            (string) $product->getKey(),
            -4,
            'CON-01 concurrent stock write-off',
            $adjustmentKey,
        );

        expect($replay->replayed)->toBeTrue()
            ->and((string) $replay->transaction->getKey())->toBe($adjustResult['transaction_id'])
            ->and((int) $inventory->fresh()->current_stock)->toBe(12);
    } finally {
        cleanCrossModuleConcurrencyBag($bag);
    }
});

test('CON-01: order-sensitive concurrent Order Cancellation (+6) vs Stock Adjustment (-10) at stock 5 produces a valid serializable outcome', function () {
    $bag = createCrossModuleConcurrencyActors();

    try {
        ['product' => $product, 'inventory' => $inventory] = addCrossModuleConcurrencyProduct($bag, initialStock: 5);
        ['order' => $order, 'deductions' => $deductions] = addCrossModuleConcurrencyOrder($bag, $bag['customer'], [
            ['product' => $product, 'inventory' => $inventory, 'quantity' => 6],
        ]);
        $salesDeduction = $deductions[0];
        $adjustmentKey = 'con01-boundary-'.Str::uuid();

        $results = runCrossModuleConcurrencyWorkers([
            [
                'action' => 'cancel_order',
                'label' => 'cancel',
                'actor_id' => $bag['admin']->getKey(),
                'order_id' => (string) $order->getKey(),
                'reason' => 'CON-01 boundary cancel',
            ],
            [
                'action' => 'stock_adjustment',
                'label' => 'adjust',
                'actor_id' => $bag['manager']->getKey(),
                'product_id' => (string) $product->getKey(),
                'quantity' => -10,
                'reason' => 'CON-01 boundary write-off',
                'idempotency_key' => $adjustmentKey,
            ],
        ], 'products', [(int) $product->getKey()]);

        $cancelResult = collect($results)->firstWhere('label', 'cancel');
        $adjustResult = collect($results)->firstWhere('label', 'adjust');

        // Cancellation always succeeds (it adds stock)
        expect($cancelResult['ok'])->toBeTrue()
            ->and($cancelResult['order_status'])->toBe('Cancelled');

        if ($adjustResult['ok']) {
            // Serial order: Cancel first (5 + 6 = 11), then Adjustment (-10 = 1)
            $this->assertDatabaseHas('inventories', ['id' => $inventory->getKey(), 'current_stock' => 1]);
            expect(InventoryTransaction::query()->where('inventory_id', $inventory->getKey())->count())->toBe(3)
                ->and(InventoryTransaction::query()->where('idempotency_key', $adjustmentKey)->count())->toBe(1);
        } else {
            // Serial order: Adjustment first (5 - 10 < 0 -> InsufficientStockException), then Cancel (5 + 6 = 11)
            expect($adjustResult['exception_class'])->toBe(InsufficientStockException::class);
            $this->assertDatabaseHas('inventories', ['id' => $inventory->getKey(), 'current_stock' => 11]);
            expect(InventoryTransaction::query()->where('inventory_id', $inventory->getKey())->count())->toBe(2)
                ->and(InventoryTransaction::query()->where('idempotency_key', $adjustmentKey)->count())->toBe(0);
        }

        expect(InventoryTransaction::query()
            ->where('restores_transaction_id', $salesDeduction->getKey())
            ->count())->toBe(1);
    } finally {
        cleanCrossModuleConcurrencyBag($bag);
    }
});

test('CON-02: concurrent Order Cancellation and Manual Reversal uphold reversal restrictions for both Sales Deduction and Cancellation Restoration', function () {
    $bag = createCrossModuleConcurrencyActors();

    try {
        ['product' => $product, 'inventory' => $inventory] = addCrossModuleConcurrencyProduct($bag, initialStock: 10);
        ['order' => $order, 'deductions' => $deductions] = addCrossModuleConcurrencyOrder($bag, $bag['customer'], [
            ['product' => $product, 'inventory' => $inventory, 'quantity' => 5],
        ]);
        $salesDeduction = $deductions[0];
        $deductionSnapshot = $salesDeduction->fresh()->getAttributes();
        $reverseSalesKey = 'con02-rev-sales-'.Str::uuid();

        // Phase 1: Order Cancellation races directly against Manual Reversal on the Sales Deduction row
        $phase1Results = runCrossModuleConcurrencyWorkers([
            [
                'action' => 'cancel_order',
                'label' => 'cancel',
                'actor_id' => $bag['admin']->getKey(),
                'order_id' => (string) $order->getKey(),
                'reason' => 'CON-02 concurrent cancellation',
            ],
            [
                'action' => 'manual_reversal',
                'label' => 'reverse_sales',
                'actor_id' => $bag['manager']->getKey(),
                'transaction_id' => (string) $salesDeduction->getKey(),
                'reason' => 'CON-02 illegal reversal of sales deduction',
                'idempotency_key' => $reverseSalesKey,
            ],
        ], 'inventory_transactions', [(int) $salesDeduction->getKey()]);

        $cancelResult = collect($phase1Results)->firstWhere('label', 'cancel');
        $reverseSalesResult = collect($phase1Results)->firstWhere('label', 'reverse_sales');

        expect($cancelResult['ok'])->toBeTrue()
            ->and($cancelResult['order_status'])->toBe('Cancelled')
            ->and($reverseSalesResult['ok'])->toBeFalse()
            ->and($reverseSalesResult['exception_class'])->toBe(ReversalNotAllowedException::class);

        $this->assertDatabaseHas('orders', ['id' => $order->getKey(), 'order_status' => 'Cancelled']);
        $this->assertDatabaseHas('inventories', ['id' => $inventory->getKey(), 'current_stock' => 15]);
        $this->assertDatabaseMissing('inventory_transactions', ['idempotency_key' => $reverseSalesKey]);
        expect($salesDeduction->fresh()->getAttributes())->toBe($deductionSnapshot);

        $restoration = InventoryTransaction::query()
            ->where('restores_transaction_id', $salesDeduction->getKey())
            ->firstOrFail();

        expect(InventoryTransaction::query()
            ->where('inventory_id', $inventory->getKey())
            ->where('transaction_type', 'Cancellation Restoration')
            ->count())->toBe(1)
            ->and(InventoryTransaction::query()
                ->where('inventory_id', $inventory->getKey())
                ->whereNotNull('reversal_of_transaction_id')
                ->count())->toBe(0);

        // Phase 2: Two concurrent Manual Reversal attempts targeting the newly created Cancellation Restoration
        $restorationSnapshot = $restoration->fresh()->getAttributes();
        $revRestKeyA = 'con02-rev-rest-a-'.Str::uuid();
        $revRestKeyB = 'con02-rev-rest-b-'.Str::uuid();

        $phase2Results = runCrossModuleConcurrencyWorkers([
            [
                'action' => 'manual_reversal',
                'label' => 'reverse_restoration_admin',
                'actor_id' => $bag['admin']->getKey(),
                'transaction_id' => (string) $restoration->getKey(),
                'reason' => 'CON-02 illegal reversal of restoration by admin',
                'idempotency_key' => $revRestKeyA,
            ],
            [
                'action' => 'manual_reversal',
                'label' => 'reverse_restoration_manager',
                'actor_id' => $bag['manager']->getKey(),
                'transaction_id' => (string) $restoration->getKey(),
                'reason' => 'CON-02 illegal reversal of restoration by manager',
                'idempotency_key' => $revRestKeyB,
            ],
        ], 'inventory_transactions', [(int) $restoration->getKey()]);

        foreach ($phase2Results as $result) {
            expect($result['ok'])->toBeFalse()
                ->and($result['exception_class'])->toBe(ReversalNotAllowedException::class);
        }

        $this->assertDatabaseHas('inventories', ['id' => $inventory->getKey(), 'current_stock' => 15]);
        $this->assertDatabaseMissing('inventory_transactions', ['idempotency_key' => $revRestKeyA]);
        $this->assertDatabaseMissing('inventory_transactions', ['idempotency_key' => $revRestKeyB]);
        expect($restoration->fresh()->getAttributes())->toBe($restorationSnapshot)
            ->and(InventoryTransaction::query()->where('inventory_id', $inventory->getKey())->count())->toBe(2);
    } finally {
        cleanCrossModuleConcurrencyBag($bag);
    }
});

test('CON-03: concurrent Stock Adjustment and Manual Reversal of an eligible adjustment serialize cleanly and preserve immutability and idempotency', function () {
    $bag = createCrossModuleConcurrencyActors();

    try {
        ['product' => $product, 'inventory' => $inventory] = addCrossModuleConcurrencyProduct($bag, initialStock: 20);

        $origKey = 'con03-orig-'.Str::uuid();
        $originalResult = app(StockAdjustmentService::class)->adjust(
            $bag['admin'],
            (string) $product->getKey(),
            10,
            'CON-03 initial adjustment',
            $origKey,
        );
        $originalTx = $originalResult->transaction;
        $originalTxSnapshot = $originalTx->fresh()->getAttributes();

        $newAdjKey = 'con03-new-adj-'.Str::uuid();
        $revKey = 'con03-rev-'.Str::uuid();

        // Stock is 30. Concurrent +7 adjustment and -10 reversal of original +10 both succeed -> 27.
        $results = runCrossModuleConcurrencyWorkers([
            [
                'action' => 'stock_adjustment',
                'label' => 'new_adjustment',
                'actor_id' => $bag['admin']->getKey(),
                'product_id' => (string) $product->getKey(),
                'quantity' => 7,
                'reason' => 'CON-03 concurrent positive adjustment',
                'idempotency_key' => $newAdjKey,
            ],
            [
                'action' => 'manual_reversal',
                'label' => 'reversal',
                'actor_id' => $bag['manager']->getKey(),
                'transaction_id' => (string) $originalTx->getKey(),
                'reason' => 'CON-03 concurrent reversal of initial adjustment',
                'idempotency_key' => $revKey,
            ],
        ], 'products', [(int) $product->getKey()]);

        $adjResult = collect($results)->firstWhere('label', 'new_adjustment');
        $revResult = collect($results)->firstWhere('label', 'reversal');

        expect($adjResult['ok'])->toBeTrue()
            ->and($revResult['ok'])->toBeTrue()
            ->and($adjResult['replayed'])->toBeFalse()
            ->and($revResult['replayed'])->toBeFalse();

        $this->assertDatabaseHas('inventories', ['id' => $inventory->getKey(), 'current_stock' => 27]);
        expect($originalTx->fresh()->getAttributes())->toBe($originalTxSnapshot)
            ->and(InventoryTransaction::query()
                ->where('reversal_of_transaction_id', $originalTx->getKey())
                ->count())->toBe(1)
            ->and(InventoryTransaction::query()
                ->where('inventory_id', $inventory->getKey())
                ->count())->toBe(3);

        // Replaying the reversal's idempotency key through StockAdjustmentService must conflict (D-1)
        expect(fn () => app(StockAdjustmentService::class)->adjust(
            $bag['manager'],
            (string) $product->getKey(),
            -10,
            'CON-03 concurrent reversal of initial adjustment',
            $revKey,
        ))->toThrow(IdempotencyConflictException::class);

        // Replaying the new adjustment's idempotency key returns the exact committed adjustment
        $replayAdj = app(StockAdjustmentService::class)->adjust(
            $bag['admin'],
            (string) $product->getKey(),
            7,
            'CON-03 concurrent positive adjustment',
            $newAdjKey,
        );
        expect($replayAdj->replayed)->toBeTrue()
            ->and((string) $replayAdj->transaction->getKey())->toBe($adjResult['transaction_id'])
            ->and((int) $inventory->fresh()->current_stock)->toBe(27);
    } finally {
        cleanCrossModuleConcurrencyBag($bag);
    }
});

test('CON-03: tight-stock concurrent Stock Adjustment (-8) vs Manual Reversal (-10) at stock 12 commits exactly one valid serial winner', function () {
    $bag = createCrossModuleConcurrencyActors();

    try {
        ['product' => $product, 'inventory' => $inventory] = addCrossModuleConcurrencyProduct($bag, initialStock: 2);

        $originalResult = app(StockAdjustmentService::class)->adjust(
            $bag['admin'],
            (string) $product->getKey(),
            10,
            'CON-03 tight-stock initial adjustment',
            'con03-tight-orig-'.Str::uuid(),
        );
        $originalTx = $originalResult->transaction;
        $originalTxSnapshot = $originalTx->fresh()->getAttributes();

        $newAdjKey = 'con03-tight-adj-'.Str::uuid();
        $revKey = 'con03-tight-rev-'.Str::uuid();

        // Stock is 12; -8 and -10 cannot both commit without going negative.
        $results = runCrossModuleConcurrencyWorkers([
            [
                'action' => 'stock_adjustment',
                'label' => 'new_adjustment',
                'actor_id' => $bag['admin']->getKey(),
                'product_id' => (string) $product->getKey(),
                'quantity' => -8,
                'reason' => 'CON-03 tight-stock write-off',
                'idempotency_key' => $newAdjKey,
            ],
            [
                'action' => 'manual_reversal',
                'label' => 'reversal',
                'actor_id' => $bag['manager']->getKey(),
                'transaction_id' => (string) $originalTx->getKey(),
                'reason' => 'CON-03 tight-stock reversal',
                'idempotency_key' => $revKey,
            ],
        ], 'products', [(int) $product->getKey()]);

        $adjResult = collect($results)->firstWhere('label', 'new_adjustment');
        $revResult = collect($results)->firstWhere('label', 'reversal');

        // Exactly one succeeds and the other fails with InsufficientStockException
        expect($adjResult['ok'] xor $revResult['ok'])->toBeTrue();
        expect($originalTx->fresh()->getAttributes())->toBe($originalTxSnapshot);

        if ($adjResult['ok']) {
            expect($revResult['exception_class'])->toBe(InsufficientStockException::class);
            $this->assertDatabaseHas('inventories', ['id' => $inventory->getKey(), 'current_stock' => 4]);
            $this->assertDatabaseHas('inventory_transactions', ['idempotency_key' => $newAdjKey]);
            $this->assertDatabaseMissing('inventory_transactions', ['idempotency_key' => $revKey]);
            expect(InventoryTransaction::query()->where('reversal_of_transaction_id', $originalTx->getKey())->count())->toBe(0)
                ->and(InventoryTransaction::query()->where('inventory_id', $inventory->getKey())->count())->toBe(2);
        } else {
            expect($adjResult['exception_class'])->toBe(InsufficientStockException::class);
            $this->assertDatabaseHas('inventories', ['id' => $inventory->getKey(), 'current_stock' => 2]);
            $this->assertDatabaseHas('inventory_transactions', ['idempotency_key' => $revKey]);
            $this->assertDatabaseMissing('inventory_transactions', ['idempotency_key' => $newAdjKey]);
            expect(InventoryTransaction::query()->where('reversal_of_transaction_id', $originalTx->getKey())->count())->toBe(1)
                ->and(InventoryTransaction::query()->where('inventory_id', $inventory->getKey())->count())->toBe(2);
        }
    } finally {
        cleanCrossModuleConcurrencyBag($bag);
    }
});

test('CON-04: concurrent cancellations of two multi-item orders with opposite product ordering complete without deadlock and restore exact balances', function () {
    $bag = createCrossModuleConcurrencyActors();

    try {
        ['product' => $productA, 'inventory' => $inventoryA] = addCrossModuleConcurrencyProduct($bag, initialStock: 10);
        ['product' => $productB, 'inventory' => $inventoryB] = addCrossModuleConcurrencyProduct($bag, initialStock: 20);

        expect((int) $productA->getKey())->toBeLessThan((int) $productB->getKey());

        // Order 1 items & deductions inserted in (A, B) order
        ['order' => $order1, 'deductions' => $deductions1] = addCrossModuleConcurrencyOrder($bag, $bag['customer'], [
            ['product' => $productA, 'inventory' => $inventoryA, 'quantity' => 4],
            ['product' => $productB, 'inventory' => $inventoryB, 'quantity' => 6],
        ]);

        // Order 2 items & deductions inserted in OPPOSITE (B, A) order
        ['order' => $order2, 'deductions' => $deductions2] = addCrossModuleConcurrencyOrder($bag, $bag['customer'], [
            ['product' => $productB, 'inventory' => $inventoryB, 'quantity' => 5],
            ['product' => $productA, 'inventory' => $inventoryA, 'quantity' => 3],
        ]);

        $originalDeductions = array_merge($deductions1, $deductions2);
        $originalSnapshots = [];
        foreach ($originalDeductions as $deduction) {
            $originalSnapshots[(string) $deduction->getKey()] = $deduction->fresh()->getAttributes();
        }

        // Hold both Product locks so both workers lock their own Order & Sales Deductions first,
        // then contend simultaneously on ascending Product locks [A, B].
        $results = runCrossModuleConcurrencyWorkers([
            [
                'action' => 'cancel_order',
                'label' => 'cancel_order_1',
                'actor_id' => $bag['admin']->getKey(),
                'order_id' => (string) $order1->getKey(),
                'reason' => 'CON-04 cancel order 1 (A then B)',
            ],
            [
                'action' => 'cancel_order',
                'label' => 'cancel_order_2',
                'actor_id' => $bag['manager']->getKey(),
                'order_id' => (string) $order2->getKey(),
                'reason' => 'CON-04 cancel order 2 (B then A)',
            ],
        ], 'products', [(int) $productA->getKey(), (int) $productB->getKey()]);

        foreach ($results as $result) {
            expect($result['ok'])->toBeTrue()
                ->and($result['order_status'])->toBe('Cancelled')
                ->and($result['driver_code'])->toBeNull();
        }

        $this->assertDatabaseHas('orders', ['id' => $order1->getKey(), 'order_status' => 'Cancelled']);
        $this->assertDatabaseHas('orders', ['id' => $order2->getKey(), 'order_status' => 'Cancelled']);

        // Product A: 10 + 4 + 3 = 17; Product B: 20 + 6 + 5 = 31
        $this->assertDatabaseHas('inventories', ['id' => $inventoryA->getKey(), 'current_stock' => 17]);
        $this->assertDatabaseHas('inventories', ['id' => $inventoryB->getKey(), 'current_stock' => 31]);

        // Every one of the 4 Sales Deductions has exactly one corresponding Cancellation Restoration
        foreach ($originalDeductions as $deduction) {
            expect($deduction->fresh()->getAttributes())->toBe($originalSnapshots[(string) $deduction->getKey()]);

            $restorations = InventoryTransaction::query()
                ->where('restores_transaction_id', $deduction->getKey())
                ->get();

            expect($restorations)->toHaveCount(1)
                ->and((string) $restorations[0]->order_id)->toBe((string) $deduction->order_id)
                ->and((string) $restorations[0]->inventory_id)->toBe((string) $deduction->inventory_id)
                ->and($restorations[0]->transaction_type)->toBe('Cancellation Restoration')
                ->and($restorations[0]->movement_direction)->toBe('IN')
                ->and((int) $restorations[0]->quantity)->toBe((int) $deduction->quantity)
                ->and($restorations[0]->user_id)->toBeNull();
        }

        expect(InventoryTransaction::query()
            ->whereIn('order_id', [$order1->getKey(), $order2->getKey()])
            ->where('transaction_type', 'Cancellation Restoration')
            ->count())->toBe(4);
    } finally {
        cleanCrossModuleConcurrencyBag($bag);
    }
});
