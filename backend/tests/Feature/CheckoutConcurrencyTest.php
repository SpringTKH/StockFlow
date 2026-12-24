<?php

use App\Exceptions\InsufficientStockException;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\CheckoutIdempotency;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\OrderAddressSnapshot;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Role;
use App\Models\SavedAddress;
use App\Models\User;
use App\Support\InventoryTransactionReferenceGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Determine whether a MySQL INFORMATION_SCHEMA.PROCESSLIST row shows a worker actively
 * blocked on the parent transaction's barrier row lock.
 */
function isCheckoutWorkerBlockedOnBarrier(object $row, string $barrierTable): bool
{
    if (! in_array($row->COMMAND, ['Query', 'Execute'], true)) {
        return false;
    }

    $info = strtolower((string) ($row->INFO ?? ''));
    if ($info === '') {
        return false;
    }

    if ($barrierTable === 'products') {
        return str_contains($info, 'from `products`') && str_contains($info, 'for update');
    }

    // For `users` barriers, CheckoutService blocks on the T0 checkout_idempotency INSERT
    // (implicit FK shared lock on `users`) or T4 `users FOR SHARE`, while CartService blocks
    // on `users FOR UPDATE` or `carts` INSERT (implicit FK shared lock on `users`).
    return (str_contains($info, 'from `users`')
            && (str_contains($info, 'for update')
                || str_contains($info, 'for share')
                || str_contains($info, 'lock in share mode')))
        || str_contains($info, 'into `checkout_idempotency`')
        || str_contains($info, 'into `carts`');
}

/**
 * Poll INFORMATION_SCHEMA.PROCESSLIST until EVERY expected worker connection is confirmed
 * waiting on the parent barrier lock. Fails explicitly on timeout or premature completion;
 * never silently continues with an incomplete barrier.
 *
 * @param  list<int>  $targetConnectionIds
 * @param  list<int>  $releasedIndices
 * @param  list<Process>  $processes
 * @param  array<int, array{ready: string, result: string, start: string}>  $workerPaths
 * @param  array{table: 'products'|'users', id: int}  $barrierLock
 */
function waitForCheckoutWorkersAtBarrier(
    array $targetConnectionIds,
    array $releasedIndices,
    array $processes,
    array $workerPaths,
    array $barrierLock,
    float $timeoutSeconds,
): int {
    $expectedCount = count($targetConnectionIds);
    $placeholders = implode(', ', array_fill(0, $expectedCount, '?'));
    $lockWaitDeadline = microtime(true) + $timeoutSeconds;
    $lastActiveQueries = [];
    $lastBlockedCount = 0;

    while (true) {
        foreach ($processes as $index => $process) {
            if (! $process->isRunning()) {
                throw new RuntimeException(
                    sprintf(
                        'Checkout concurrency worker %d exited prematurely (exit code %s) while waiting on the %s#%d barrier lock: %s%s',
                        $index,
                        var_export($process->getExitCode(), true),
                        $barrierLock['table'],
                        $barrierLock['id'],
                        $process->getErrorOutput(),
                        $process->getOutput(),
                    ),
                );
            }
        }

        foreach ($releasedIndices as $releasedIndex) {
            $resultPath = $workerPaths[$releasedIndex]['result'];
            if (is_file($resultPath)) {
                $resultPreview = @file_get_contents($resultPath);

                throw new RuntimeException(
                    sprintf(
                        'Checkout concurrency worker %d completed while the parent %s#%d barrier lock was still held. Result: %s',
                        $releasedIndex,
                        $barrierLock['table'],
                        $barrierLock['id'],
                        is_string($resultPreview) ? $resultPreview : '<unreadable>',
                    ),
                );
            }
        }

        $activeQueries = DB::select(
            "SELECT ID, COMMAND, STATE, INFO FROM INFORMATION_SCHEMA.PROCESSLIST WHERE ID IN ({$placeholders})",
            $targetConnectionIds,
        );

        $blockedIds = [];
        foreach ($activeQueries as $row) {
            if (isCheckoutWorkerBlockedOnBarrier($row, $barrierLock['table'])) {
                $blockedIds[(int) $row->ID] = true;
            }
        }

        $lastActiveQueries = $activeQueries;
        $lastBlockedCount = count($blockedIds);

        if ($lastBlockedCount === $expectedCount) {
            return $lastBlockedCount;
        }

        if (microtime(true) >= $lockWaitDeadline) {
            $processlistSnapshot = json_encode(
                array_map(
                    static fn (object $row): array => [
                        'id' => (int) $row->ID,
                        'command' => $row->COMMAND,
                        'state' => $row->STATE,
                        'info' => $row->INFO,
                    ],
                    $lastActiveQueries,
                ),
                JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
            );

            throw new RuntimeException(
                sprintf(
                    'Timed out after %.2fs waiting for all Checkout concurrency workers to reach the %s#%d barrier lock (%d/%d blocked; target connections: [%s]). Processlist: %s',
                    $timeoutSeconds,
                    $barrierLock['table'],
                    $barrierLock['id'],
                    $lastBlockedCount,
                    $expectedCount,
                    implode(', ', $targetConnectionIds),
                    is_string($processlistSnapshot) ? $processlistSnapshot : '[]',
                ),
            );
        }

        usleep(10000);
    }
}

/**
 * Spawn independent PHP worker processes connected to stockflow_test, release them
 * behind an optional parent row lock barrier (on `products` or `users`), and collect JSON results.
 *
 * @param  list<array<string, mixed>>  $jobs
 * @param  array{table: 'products'|'users', id: int}|null  $barrierLock
 * @param  array<string, mixed>|null  $diagnostics
 * @return list<array<string, mixed>>
 */
function runCheckoutConcurrencyWorkers(
    array $jobs,
    ?array $barrierLock = null,
    bool $sequentialBarrierRelease = false,
    float $lockWaitTimeoutSeconds = 15.0,
    ?array &$diagnostics = null,
): array {
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'stockflow-checkout-conc-'.Str::uuid();

    if (! mkdir($directory, 0700)) {
        throw new RuntimeException('Could not create Checkout concurrency test directory.');
    }

    $sharedStartPath = $directory.DIRECTORY_SEPARATOR.'start';
    $paths = [$sharedStartPath];
    $workerPaths = [];
    $processes = [];
    $transactionOpen = false;
    $diagnostics = [
        'directory' => $directory,
        'expected_worker_count' => count($jobs),
        'barrier_reached_count' => 0,
        'transaction_rolled_back' => false,
        'directory_removed' => false,
        'workers' => [],
    ];

    try {
        if ($barrierLock !== null) {
            DB::beginTransaction();
            $transactionOpen = true;

            if ($barrierLock['table'] === 'products') {
                Product::query()->whereKey($barrierLock['id'])->lockForUpdate()->firstOrFail();
            } else {
                User::query()->whereKey($barrierLock['id'])->lockForUpdate()->firstOrFail();
            }
        }

        foreach ($jobs as $index => $job) {
            $workerStartPath = $sequentialBarrierRelease
                ? $directory.DIRECTORY_SEPARATOR.'start-'.$index
                : $sharedStartPath;

            $workerPaths[$index] = [
                'ready' => $directory.DIRECTORY_SEPARATOR.'ready-'.$index,
                'result' => $directory.DIRECTORY_SEPARATOR.'result-'.$index,
                'start' => $workerStartPath,
            ];
            $paths = array_merge($paths, array_values($workerPaths[$index]));

            $payload = array_merge($job, [
                'ready_path' => $workerPaths[$index]['ready'],
                'result_path' => $workerPaths[$index]['result'],
                'start_path' => $workerStartPath,
            ]);

            $process = new Process(
                [
                    PHP_BINARY,
                    'artisan',
                    'test',
                    'tests/Feature/CheckoutProcessWorkerTest.php',
                ],
                base_path(),
                [
                    'APP_ENV' => 'testing',
                    'CHECKOUT_CONCURRENCY_WORKER_PAYLOAD' => base64_encode(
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
                        'A Checkout concurrency worker failed before ready: '.$process->getErrorOutput().$process->getOutput(),
                    );
                }
            }

            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Timed out waiting for Checkout concurrency workers.');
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

        if ($barrierLock === null) {
            foreach (array_unique(array_column($workerPaths, 'start')) as $startFile) {
                if (file_put_contents($startFile, 'start', LOCK_EX) === false) {
                    throw new RuntimeException('Could not release Checkout concurrency workers.');
                }
            }
        } elseif ($sequentialBarrierRelease) {
            $releasedIndices = [];
            $releasedConnectionIds = [];

            foreach ($workerPaths as $index => $workerPath) {
                if (file_put_contents($workerPath['start'], 'start', LOCK_EX) === false) {
                    throw new RuntimeException("Could not release Checkout concurrency worker {$index}.");
                }

                $releasedIndices[] = $index;
                $releasedConnectionIds[] = $workerConnectionIds[$index];

                $diagnostics['barrier_reached_count'] = waitForCheckoutWorkersAtBarrier(
                    $releasedConnectionIds,
                    $releasedIndices,
                    $processes,
                    $workerPaths,
                    $barrierLock,
                    $lockWaitTimeoutSeconds,
                );
            }

            DB::commit();
            $transactionOpen = false;
        } else {
            if (file_put_contents($sharedStartPath, 'start', LOCK_EX) === false) {
                throw new RuntimeException('Could not release Checkout concurrency workers.');
            }

            $diagnostics['barrier_reached_count'] = waitForCheckoutWorkersAtBarrier(
                $workerConnectionIds,
                array_keys($jobs),
                $processes,
                $workerPaths,
                $barrierLock,
                $lockWaitTimeoutSeconds,
            );

            DB::commit();
            $transactionOpen = false;
        }

        foreach ($processes as $process) {
            $process->wait();
            if (! $process->isSuccessful()) {
                throw new RuntimeException(
                    'A Checkout concurrency worker failed: '.$process->getErrorOutput().$process->getOutput(),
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
        // Release any parent-held database lock first so waiting worker queries unblock cleanly.
        if ($transactionOpen) {
            try {
                DB::rollBack();
                $diagnostics['transaction_rolled_back'] = true;
            } finally {
                $transactionOpen = false;
            }
        }

        // Terminate any still-running child workers and collect exit codes/errors to prevent orphans.
        $workerCleanup = [];
        foreach ($processes as $index => $process) {
            $pid = $process->getPid();
            if ($process->isRunning()) {
                $process->stop(2);
            } else {
                $process->wait();
            }

            $workerCleanup[$index] = [
                'pid' => $pid,
                'running' => $process->isRunning(),
                'exit_code' => $process->getExitCode(),
                'error_output' => trim($process->getErrorOutput()),
            ];
        }
        $diagnostics['workers'] = $workerCleanup;

        foreach (array_unique($paths) as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        if (is_dir($directory)) {
            for ($attempt = 0; $attempt < 5 && is_dir($directory); $attempt++) {
                $entries = scandir($directory);
                if (is_array($entries)) {
                    foreach ($entries as $entry) {
                        if ($entry !== '.' && $entry !== '..') {
                            $entryPath = $directory.DIRECTORY_SEPARATOR.$entry;
                            if (is_file($entryPath)) {
                                @unlink($entryPath);
                            }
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

function createCheckoutConcurrencyCustomer(string $country = 'MY'): array
{
    DB::table('currencies')->insertOrIgnore([
        ['currency_code' => 'MYR', 'currency_name' => 'Malaysian Ringgit'],
    ]);

    $customerRole = Role::query()->firstOrCreate(['role_name' => 'Customer']);

    $user = new User;
    $user->name = 'Checkout Conc Customer';
    $user->email = 'chk-conc-'.Str::uuid().'@example.test';
    $user->password = 'checkout-conc-password';
    $user->account_country = $country;
    $user->save();
    $user->roles()->sync([$customerRole->getKey()]);

    $address = new SavedAddress;
    $address->user_id = $user->getKey();
    $address->recipient_full_name = 'Conc Recipient';
    $address->contact_phone_number = '+60 12-345 6789';
    $address->address_line_1 = '1 Concurrency Ave';
    $address->address_line_2 = null;
    $address->city_or_town = 'Kuala Lumpur';
    $address->state_or_province = 'WP';
    $address->postal_code = '50450';
    $address->country = $country;
    $address->is_default = true;
    $address->save();

    return [
        'user_id' => (int) $user->getKey(),
        'address_id' => (int) $address->getKey(),
    ];
}

function createCheckoutConcurrencyProduct(int $stock, string $price = '20.00'): array
{
    $category = new Category;
    $category->name = 'ChkConc Cat '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->category_id = $category->getKey();
    $product->name = 'ChkConc Product '.Str::random(6);
    $product->sku = 'CC-'.strtoupper(Str::random(10));
    $product->is_active = true;
    $product->save();

    $productPrice = new ProductPrice;
    $productPrice->product_id = $product->getKey();
    $productPrice->currency_code = 'MYR';
    $productPrice->selling_price = $price;
    $productPrice->cost_price = '5.00';
    $productPrice->price_version = 1;
    $productPrice->save();

    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = $stock;
    $inventory->save();

    return [
        'category_id' => (int) $category->getKey(),
        'product_id' => (int) $product->getKey(),
        'price_id' => (int) $productPrice->getKey(),
        'inventory_id' => (int) $inventory->getKey(),
    ];
}

function seedCheckoutConcurrencyCart(int $userId, int $productId, int $qty): int
{
    $cart = new Cart;
    $cart->user_id = $userId;
    $cart->is_active = true;
    $cart->save();

    $item = new CartItem;
    $item->cart_id = $cart->getKey();
    $item->product_id = $productId;
    $item->quantity = $qty;
    $item->save();

    return (int) $cart->getKey();
}

/**
 * @param  list<int>  $userIds
 * @param  list<int>  $productIds
 * @param  list<int>  $categoryIds
 */
function cleanupCheckoutConcurrencyData(array $userIds, array $productIds, array $categoryIds): void
{
    $orderIds = DB::table('orders')->whereIn('customer_id', $userIds)->pluck('id')->all();
    $inventoryIds = DB::table('inventories')->whereIn('product_id', $productIds)->pluck('id')->all();
    $cartIds = DB::table('carts')->whereIn('user_id', $userIds)->pluck('id')->all();

    if ($orderIds !== []) {
        DB::table('checkout_idempotency')->whereIn('order_id', $orderIds)->delete();
    }
    DB::table('checkout_idempotency')->whereIn('customer_id', $userIds)->delete();

    if ($inventoryIds !== []) {
        // Delete child restorations/reversals first to satisfy self-FK RESTRICT.
        DB::table('inventory_transactions')
            ->whereIn('inventory_id', $inventoryIds)
            ->where(function ($q): void {
                $q->whereNotNull('restores_transaction_id')->orWhereNotNull('reversal_of_transaction_id');
            })
            ->delete();
        DB::table('inventory_transactions')->whereIn('inventory_id', $inventoryIds)->delete();
    }

    if ($orderIds !== []) {
        DB::table('order_address_snapshots')->whereIn('order_id', $orderIds)->delete();
        DB::table('order_items')->whereIn('order_id', $orderIds)->delete();
        DB::table('orders')->whereIn('id', $orderIds)->delete();
    }

    if ($cartIds !== []) {
        DB::table('cart_items')->whereIn('cart_id', $cartIds)->delete();
        DB::table('carts')->whereIn('id', $cartIds)->delete();
    }

    DB::table('saved_addresses')->whereIn('user_id', $userIds)->delete();
    DB::table('inventories')->whereIn('product_id', $productIds)->delete();
    DB::table('product_prices')->whereIn('product_id', $productIds)->delete();
    DB::table('products')->whereIn('id', $productIds)->delete();
    DB::table('categories')->whereIn('id', $categoryIds)->delete();
    DB::table('user_role')->whereIn('user_id', $userIds)->delete();
    DB::table('users')->whereIn('id', $userIds)->delete();
}

test('Scenario A: competing checkouts for scarce stock allow strictly one order and never produce negative inventory', function () {
    $c1 = createCheckoutConcurrencyCustomer('MY');
    $c2 = createCheckoutConcurrencyCustomer('MY');
    $prod = createCheckoutConcurrencyProduct(stock: 5);

    seedCheckoutConcurrencyCart($c1['user_id'], $prod['product_id'], 3);
    seedCheckoutConcurrencyCart($c2['user_id'], $prod['product_id'], 3);

    try {
        $diagnostics = [];
        $results = runCheckoutConcurrencyWorkers(
            [
                [
                    'action' => 'checkout',
                    'user_id' => $c1['user_id'],
                    'idempotency_key' => 'scarce-1-'.Str::uuid(),
                    'shipping_address_id' => $c1['address_id'],
                    'price_versions' => [(string) $prod['product_id'] => 1],
                ],
                [
                    'action' => 'checkout',
                    'user_id' => $c2['user_id'],
                    'idempotency_key' => 'scarce-2-'.Str::uuid(),
                    'shipping_address_id' => $c2['address_id'],
                    'price_versions' => [(string) $prod['product_id'] => 1],
                ],
            ],
            ['table' => 'products', 'id' => $prod['product_id']],
            diagnostics: $diagnostics,
        );

        expect($diagnostics['barrier_reached_count'])->toBe(2)
            ->and($diagnostics['directory_removed'])->toBeTrue();

        $succeeded = array_values(array_filter($results, fn (array $r): bool => $r['ok']));
        $failed = array_values(array_filter($results, fn (array $r): bool => ! $r['ok']));

        expect($succeeded)->toHaveCount(1)
            ->and($failed)->toHaveCount(1)
            ->and($failed[0]['exception_class'])->toBe(InsufficientStockException::class);

        $finalStock = (int) Inventory::query()->whereKey($prod['inventory_id'])->value('current_stock');
        $ordersCount = Order::query()->whereIn('customer_id', [$c1['user_id'], $c2['user_id']])->count();
        $deductionsCount = InventoryTransaction::query()
            ->where('inventory_id', $prod['inventory_id'])
            ->where('transaction_type', 'Sales Deduction')
            ->count();

        expect($finalStock)->toBe(2)
            ->and($ordersCount)->toBe(1)
            ->and($deductionsCount)->toBe(1);
    } finally {
        cleanupCheckoutConcurrencyData([$c1['user_id'], $c2['user_id']], [$prod['product_id']], [$prod['category_id']]);
    }
});

test('Scenario B: concurrent identical same-key checkouts create strictly one Order and one Sales Deduction with original + replay responses', function () {
    $c = createCheckoutConcurrencyCustomer('MY');
    $prod = createCheckoutConcurrencyProduct(stock: 10);
    seedCheckoutConcurrencyCart($c['user_id'], $prod['product_id'], 4);
    $sharedKey = 'same-key-conc-'.Str::uuid();

    try {
        $diagnostics = [];
        $results = runCheckoutConcurrencyWorkers(
            [
                [
                    'action' => 'checkout',
                    'user_id' => $c['user_id'],
                    'idempotency_key' => $sharedKey,
                    'shipping_address_id' => $c['address_id'],
                    'price_versions' => [(string) $prod['product_id'] => 1],
                ],
                [
                    'action' => 'checkout',
                    'user_id' => $c['user_id'],
                    'idempotency_key' => $sharedKey,
                    'shipping_address_id' => $c['address_id'],
                    'price_versions' => [(string) $prod['product_id'] => 1],
                ],
            ],
            ['table' => 'users', 'id' => $c['user_id']],
            diagnostics: $diagnostics,
        );

        expect($diagnostics['barrier_reached_count'])->toBe(2)
            ->and($diagnostics['directory_removed'])->toBeTrue();

        expect($results)->toHaveCount(2)
            ->and($results[0]['ok'])->toBeTrue('Worker 0 failed: '.($results[0]['exception_class'] ?? '').' :: '.($results[0]['exception_message'] ?? ''))
            ->and($results[1]['ok'])->toBeTrue('Worker 1 failed: '.($results[1]['exception_class'] ?? '').' :: '.($results[1]['exception_message'] ?? ''))
            ->and($results[0]['order_id'])->toBe($results[1]['order_id']);

        $replayedFlags = [$results[0]['replayed'], $results[1]['replayed']];
        sort($replayedFlags);
        expect($replayedFlags)->toBe([false, true]);

        expect(Order::query()->where('customer_id', $c['user_id'])->count())->toBe(1)
            ->and(Inventory::query()->whereKey($prod['inventory_id'])->value('current_stock'))->toBe(6)
            ->and(InventoryTransaction::query()->where('inventory_id', $prod['inventory_id'])->where('transaction_type', 'Sales Deduction')->count())->toBe(1)
            ->and(CheckoutIdempotency::query()->where('customer_id', $c['user_id'])->where('idempotency_key', $sharedKey)->value('outcome_status'))->toBe('SUCCEEDED');
    } finally {
        cleanupCheckoutConcurrencyData([$c['user_id']], [$prod['product_id']], [$prod['category_id']]);
    }
});

test('Scenario C: concurrent Checkout and Manual Order Cancellation for the same Customer and Product complete cleanly without inventory corruption', function () {
    $c = createCheckoutConcurrencyCustomer('MY');
    // Stock is 0 because the existing Pending Order below has already consumed 4 units via Sales Deduction.
    $prod = createCheckoutConcurrencyProduct(stock: 0);

    // Seed an existing Pending Order for the SAME Customer and SAME Product (qty 4 Sales Deduction)
    $now = Carbon::instance(CarbonImmutable::now('UTC'));
    $existingOrder = new Order;
    $existingOrder->customer_id = $c['user_id'];
    $existingOrder->order_status = 'Pending';
    $existingOrder->payment_status = 'Unpaid';
    $existingOrder->order_currency = 'MYR';
    $existingOrder->subtotal = '80.00';
    $existingOrder->shipping_fee_snapshot = '0.00';
    $existingOrder->total = '80.00';
    $existingOrder->created_at = $now;
    $existingOrder->updated_at = $now;
    $existingOrder->save();

    $existingItem = new OrderItem;
    $existingItem->order_id = $existingOrder->getKey();
    $existingItem->product_id = $prod['product_id'];
    $existingItem->quantity = 4;
    $existingItem->product_name_snapshot = 'Existing Item';
    $existingItem->sku_snapshot = 'EXIST-SKU';
    $existingItem->unit_price_snapshot = '20.00';
    $existingItem->currency_code = 'MYR';
    $existingItem->save();

    $existingSnap = new OrderAddressSnapshot;
    $existingSnap->order_id = $existingOrder->getKey();
    $existingSnap->recipient_full_name = 'Conc Recipient';
    $existingSnap->contact_phone_number = '+60 12-345 6789';
    $existingSnap->address_line_1 = '1 Concurrency Ave';
    $existingSnap->address_line_2 = null;
    $existingSnap->city_or_town = 'Kuala Lumpur';
    $existingSnap->state_or_province = 'WP';
    $existingSnap->postal_code = '50450';
    $existingSnap->country = 'MY';
    $existingSnap->save();

    $salesDeduction = new InventoryTransaction;
    $salesDeduction->inventory_id = $prod['inventory_id'];
    $salesDeduction->user_id = null;
    $salesDeduction->order_id = $existingOrder->getKey();
    $salesDeduction->reference_number = app(InventoryTransactionReferenceGenerator::class)->generate(CarbonImmutable::now('UTC'));
    $salesDeduction->transaction_type = 'Sales Deduction';
    $salesDeduction->movement_direction = 'OUT';
    $salesDeduction->quantity = 4;
    $salesDeduction->reason = null;
    $salesDeduction->idempotency_key = null;
    $salesDeduction->created_at = $now;
    $salesDeduction->save();

    // Same Customer also checks out qty 3 of the SAME Product concurrently while cancelling existingOrder (restores +4).
    // Sequential barrier queuing places Cancellation ahead of Checkout in InnoDB's products FOR UPDATE wait queue
    // while confirming both workers are simultaneously blocked on products[P] before the parent lock commits.
    seedCheckoutConcurrencyCart($c['user_id'], $prod['product_id'], 3);

    try {
        $diagnostics = [];
        $results = runCheckoutConcurrencyWorkers(
            [
                [
                    'action' => 'cancel_order',
                    'user_id' => $c['user_id'],
                    'order_id' => (int) $existingOrder->getKey(),
                    'cancellation_reason' => 'Concurrent customer cancellation',
                ],
                [
                    'action' => 'checkout',
                    'user_id' => $c['user_id'],
                    'idempotency_key' => 'chk-vs-cancel-'.Str::uuid(),
                    'shipping_address_id' => $c['address_id'],
                    'price_versions' => [(string) $prod['product_id'] => 1],
                ],
            ],
            ['table' => 'products', 'id' => $prod['product_id']],
            sequentialBarrierRelease: true,
            diagnostics: $diagnostics,
        );

        expect($diagnostics['barrier_reached_count'])->toBe(2)
            ->and($diagnostics['directory_removed'])->toBeTrue();

        $cancelResult = $results[0];
        $checkoutResult = $results[1];

        expect($cancelResult['ok'])->toBeTrue('Cancel failed: '.($cancelResult['exception_message'] ?? ''))
            ->and($checkoutResult['ok'])->toBeTrue('Checkout failed: '.($checkoutResult['exception_message'] ?? ''));

        // Initial stock 0 + 4 restored - 3 deducted = 1.
        expect(Inventory::query()->whereKey($prod['inventory_id'])->value('current_stock'))->toBe(1)
            ->and(Order::query()->find($existingOrder->getKey())?->order_status)->toBe('Cancelled')
            ->and(Order::query()->find($checkoutResult['order_id'])?->order_status)->toBe('Pending')
            ->and(InventoryTransaction::query()->where('inventory_id', $prod['inventory_id'])->where('transaction_type', 'Cancellation Restoration')->count())->toBe(1)
            ->and((int) InventoryTransaction::query()->where('inventory_id', $prod['inventory_id'])->where('transaction_type', 'Cancellation Restoration')->sum('quantity'))->toBe(4)
            ->and(InventoryTransaction::query()->where('inventory_id', $prod['inventory_id'])->where('transaction_type', 'Sales Deduction')->count())->toBe(2)
            ->and((int) InventoryTransaction::query()->where('inventory_id', $prod['inventory_id'])->where('transaction_type', 'Sales Deduction')->sum('quantity'))->toBe(7);
    } finally {
        cleanupCheckoutConcurrencyData([$c['user_id']], [$prod['product_id']], [$prod['category_id']]);
    }
});

test('Scenario D: concurrent cart add requests create one Active Cart and one aggregated line without duplicates, and concurrent cart add vs checkout remains consistent', function () {
    // Part 1: Two concurrent addItem calls for a Customer with NO Active Cart yet
    $c1 = createCheckoutConcurrencyCustomer('MY');
    $prod1 = createCheckoutConcurrencyProduct(stock: 50);

    try {
        $addDiagnostics = [];
        $addResults = runCheckoutConcurrencyWorkers(
            [
                ['action' => 'cart_add', 'user_id' => $c1['user_id'], 'product_id' => $prod1['product_id'], 'quantity' => 4],
                ['action' => 'cart_add', 'user_id' => $c1['user_id'], 'product_id' => $prod1['product_id'], 'quantity' => 4],
            ],
            ['table' => 'users', 'id' => $c1['user_id']],
            diagnostics: $addDiagnostics,
        );

        expect($addDiagnostics['barrier_reached_count'])->toBe(2)
            ->and($addDiagnostics['directory_removed'])->toBeTrue()
            ->and($addResults[0]['ok'])->toBeTrue()
            ->and($addResults[1]['ok'])->toBeTrue();

        $activeCarts = Cart::query()->where('user_id', $c1['user_id'])->where('is_active', true)->get();
        expect($activeCarts)->toHaveCount(1);

        $items = CartItem::query()->where('cart_id', $activeCarts->first()->getKey())->get();
        expect($items)->toHaveCount(1)
            ->and((int) $items->first()->quantity)->toBe(8);
    } finally {
        cleanupCheckoutConcurrencyData([$c1['user_id']], [$prod1['product_id']], [$prod1['category_id']]);
    }

    // Part 2: Concurrent cart add (+2) vs Checkout (initial cart qty 3, stock 20)
    $c2 = createCheckoutConcurrencyCustomer('MY');
    $prod2 = createCheckoutConcurrencyProduct(stock: 20);
    seedCheckoutConcurrencyCart($c2['user_id'], $prod2['product_id'], 3);

    try {
        $raceDiagnostics = [];
        $raceResults = runCheckoutConcurrencyWorkers(
            [
                [
                    'action' => 'checkout',
                    'user_id' => $c2['user_id'],
                    'idempotency_key' => 'cart-vs-chk-'.Str::uuid(),
                    'shipping_address_id' => $c2['address_id'],
                    'price_versions' => [(string) $prod2['product_id'] => 1],
                ],
                [
                    'action' => 'cart_add',
                    'user_id' => $c2['user_id'],
                    'product_id' => $prod2['product_id'],
                    'quantity' => 2,
                ],
            ],
            ['table' => 'users', 'id' => $c2['user_id']],
            diagnostics: $raceDiagnostics,
        );

        expect($raceDiagnostics['barrier_reached_count'])->toBe(2)
            ->and($raceDiagnostics['directory_removed'])->toBeTrue()
            ->and($raceResults[0]['ok'])->toBeTrue('Checkout failed: '.($raceResults[0]['exception_message'] ?? ''))
            ->and($raceResults[1]['ok'])->toBeTrue('Cart add failed: '.($raceResults[1]['exception_message'] ?? ''));

        $orderId = $raceResults[0]['order_id'];
        $orderedQty = (int) OrderItem::query()->where('order_id', $orderId)->value('quantity');
        $deductedQty = (int) InventoryTransaction::query()->where('order_id', $orderId)->where('transaction_type', 'Sales Deduction')->value('quantity');
        $remainingCartQty = (int) CartItem::query()
            ->whereHas('cart', fn ($q) => $q->where('user_id', $c2['user_id']))
            ->sum('quantity');
        $remainingStock = (int) Inventory::query()->whereKey($prod2['inventory_id'])->value('current_stock');

        // Strictly consistent serialization:
        // Either checkout ran first (ordered=3, remainingCart=2, stock=17) OR cart_add ran first (ordered=5, remainingCart=0, stock=15).
        expect($orderedQty)->toBe($deductedQty)
            ->and($orderedQty + $remainingCartQty)->toBe(5)
            ->and($remainingStock)->toBe(20 - $orderedQty)
            ->and(in_array($orderedQty, [3, 5], true))->toBeTrue();
    } finally {
        cleanupCheckoutConcurrencyData([$c2['user_id']], [$prod2['product_id']], [$prod2['category_id']]);
    }
});

test('Concurrency barrier fails explicitly on timeout and cleans up parent lock, worker processes, and temporary files', function () {
    $c = createCheckoutConcurrencyCustomer('MY');
    $prod = createCheckoutConcurrencyProduct(stock: 5);
    seedCheckoutConcurrencyCart($c['user_id'], $prod['product_id'], 2);

    $diagnostics = [];
    $caughtException = null;

    try {
        try {
            runCheckoutConcurrencyWorkers(
                [
                    [
                        'action' => 'checkout',
                        'user_id' => $c['user_id'],
                        'idempotency_key' => 'barrier-timeout-'.Str::uuid(),
                        'shipping_address_id' => $c['address_id'],
                        'price_versions' => [(string) $prod['product_id'] => 1],
                    ],
                    [
                        'action' => 'sleep_without_lock',
                        'user_id' => $c['user_id'],
                        'sleep_ms' => 10000,
                    ],
                ],
                ['table' => 'products', 'id' => $prod['product_id']],
                lockWaitTimeoutSeconds: 1.5,
                diagnostics: $diagnostics,
            );
        } catch (RuntimeException $exception) {
            $caughtException = $exception;
        }

        expect($caughtException)->toBeInstanceOf(RuntimeException::class)
            ->and($caughtException->getMessage())->toContain('Timed out after 1.50s waiting for all Checkout concurrency workers to reach the products#'.$prod['product_id'].' barrier lock')
            ->and($caughtException->getMessage())->toContain('1/2 blocked')
            ->and($caughtException->getMessage())->toContain('Processlist:')
            ->and(DB::transactionLevel())->toBe(0)
            ->and($diagnostics['transaction_rolled_back'])->toBeTrue()
            ->and($diagnostics['barrier_reached_count'])->toBe(0)
            ->and($diagnostics['directory_removed'])->toBeTrue()
            ->and(is_dir($diagnostics['directory']))->toBeFalse()
            ->and($diagnostics['workers'])->toHaveCount(2);

        foreach ($diagnostics['workers'] as $workerState) {
            expect($workerState['running'])->toBeFalse()
                ->and($workerState['exit_code'])->toBeInt();
        }

        // Confirm the parent row lock was genuinely released by immediately acquiring and releasing it.
        DB::transaction(function () use ($prod): void {
            $locked = Product::query()->whereKey($prod['product_id'])->lockForUpdate()->first();
            expect($locked)->not->toBeNull();
        });
    } finally {
        cleanupCheckoutConcurrencyData([$c['user_id']], [$prod['product_id']], [$prod['category_id']]);
    }
});
