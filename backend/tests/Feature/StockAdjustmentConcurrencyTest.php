<?php

use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InsufficientStockException;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * @param  list<array{product_id?: int, user_id?: int, quantity: int, reason: string, idempotency_key: string}>  $jobs
 * @param  list<int>  $lockedProductIds
 * @return list<array{ok: bool, connection_id: int, inventory_created: bool, replayed: bool, transaction_id: string|null, reference_number: string|null, previous_stock: int|null, resulting_stock: int|null, exception_class: string|null}>
 */
function runStockAdjustmentWorkers(
    array $jobs,
    int $defaultProductId,
    int $defaultUserId,
    array $lockedProductIds = [],
): array {
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'stockflow-stock-adjustment-'.Str::uuid();

    if (! mkdir($directory, 0700)) {
        throw new RuntimeException('Could not create the Stock Adjustment concurrency test directory.');
    }

    $startPath = $directory.DIRECTORY_SEPARATOR.'start';
    $paths = [$startPath];
    $workerPaths = [];
    $processes = [];
    $transactionOpen = false;
    $lockIds = $lockedProductIds === [] ? [$defaultProductId] : $lockedProductIds;
    sort($lockIds);

    try {
        DB::beginTransaction();
        $transactionOpen = true;

        Product::query()
            ->whereKey($lockIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($jobs as $index => $job) {
            $workerPaths[$index] = [
                'ready' => $directory.DIRECTORY_SEPARATOR.'ready-'.$index,
                'result' => $directory.DIRECTORY_SEPARATOR.'result-'.$index,
            ];
            $paths = array_merge($paths, array_values($workerPaths[$index]));

            $payload = [
                'product_id' => (string) ($job['product_id'] ?? $defaultProductId),
                'user_id' => $job['user_id'] ?? $defaultUserId,
                'quantity' => $job['quantity'],
                'reason' => $job['reason'],
                'idempotency_key' => $job['idempotency_key'],
                'ready_path' => $workerPaths[$index]['ready'],
                'result_path' => $workerPaths[$index]['result'],
                'start_path' => $startPath,
            ];

            $process = new Process(
                [
                    PHP_BINARY,
                    'artisan',
                    'test',
                    'tests/Feature/StockAdjustmentProcessWorkerTest.php',
                ],
                base_path(),
                [
                    'APP_ENV' => 'testing',
                    'STOCK_ADJUSTMENT_WORKER_PAYLOAD' => base64_encode(
                        json_encode($payload, JSON_THROW_ON_ERROR),
                    ),
                ],
            );
            $process->setTimeout(60);
            $process->start();
            $processes[] = $process;
        }

        $waitForPaths = function (array $pathsToWaitFor) use ($processes): void {
            $deadline = microtime(true) + 45;

            while (count(array_filter($pathsToWaitFor, 'is_file')) !== count($pathsToWaitFor)) {
                foreach ($processes as $process) {
                    if (! $process->isRunning() && ! $process->isSuccessful()) {
                        throw new RuntimeException(
                            'A Stock Adjustment worker failed: '.$process->getErrorOutput().$process->getOutput(),
                        );
                    }
                }

                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('Timed out waiting for Stock Adjustment workers.');
                }

                usleep(10000);
            }
        };

        $waitForPaths(array_column($workerPaths, 'ready'));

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
            throw new RuntimeException('Could not release Stock Adjustment workers.');
        }

        // Wait until MySQL PROCESSLIST confirms every worker connection is actively
        // executing the Product row-locking SELECT ... FOR UPDATE query behind the parent lock.
        $placeholders = implode(', ', array_fill(0, count($workerConnectionIds), '?'));
        $lockWaitDeadline = microtime(true) + 15;
        $expectedProductIds = array_map(
            static fn (array $job): string => (string) ($job['product_id'] ?? $defaultProductId),
            $jobs,
        );

        while (true) {
            foreach ($processes as $process) {
                if (! $process->isRunning() && ! $process->isSuccessful()) {
                    throw new RuntimeException(
                        'A Stock Adjustment worker failed while waiting for lock: '.$process->getErrorOutput().$process->getOutput(),
                    );
                }
            }

            foreach ($workerPaths as $workerPath) {
                if (is_file($workerPath['result'])) {
                    throw new RuntimeException('A worker completed while the Product lock was held.');
                }
            }

            $activeQueries = DB::select(
                "SELECT ID, COMMAND, STATE, INFO FROM INFORMATION_SCHEMA.PROCESSLIST WHERE ID IN ({$placeholders})",
                $workerConnectionIds,
            );

            $blockedOnProductLock = 0;
            foreach ($activeQueries as $row) {
                $info = strtolower((string) ($row->INFO ?? ''));
                $matchesProduct = false;
                foreach ($expectedProductIds as $expectedProductId) {
                    if (str_contains($info, $expectedProductId)) {
                        $matchesProduct = true;
                        break;
                    }
                }

                if (in_array($row->COMMAND, ['Query', 'Execute'], true)
                    && str_contains($info, 'from `products`')
                    && str_contains($info, 'for update')
                    && $matchesProduct) {
                    $blockedOnProductLock++;
                }
            }

            if ($blockedOnProductLock === count($workerConnectionIds)) {
                break;
            }

            if (microtime(true) >= $lockWaitDeadline) {
                throw new RuntimeException('Timed out waiting for workers to reach the MySQL Product FOR UPDATE query.');
            }

            usleep(10000);
        }

        foreach ($workerPaths as $workerPath) {
            if (is_file($workerPath['result'])) {
                throw new RuntimeException('A worker completed while the Product lock was held.');
            }
        }

        DB::commit();
        $transactionOpen = false;

        foreach ($processes as $process) {
            $process->wait();

            if (! $process->isSuccessful()) {
                throw new RuntimeException(
                    'A Stock Adjustment worker failed: '.$process->getErrorOutput().$process->getOutput(),
                );
            }
        }

        return array_map(
            fn (array $workerPath): array => json_decode(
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
 * @return array{category_id: int, product_ids: list<int>, user_id: int}
 */
function createStockAdjustmentConcurrencyFixture(?int $initialStock = null, int $productCount = 1): array
{
    $user = new User;
    $user->name = 'Stock Adjustment Concurrency User';
    $user->email = 'stock-adj-conc-'.Str::uuid().'@example.test';
    $user->password = 'stock-adj-conc-password';
    $user->save();

    $category = new Category;
    $category->name = 'Stock Adjustment Concurrency Category '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $productIds = [];

    for ($i = 0; $i < $productCount; $i++) {
        $product = new Product;
        $product->name = 'Stock Adjustment Concurrency Product '.Str::uuid();
        $product->sku = 'ADJ-CONC-'.Str::upper(Str::random(10));
        $product->category_id = $category->getKey();
        $product->is_active = true;
        $product->save();

        if ($initialStock !== null) {
            $inventory = new Inventory;
            $inventory->product_id = $product->getKey();
            $inventory->current_stock = $initialStock;
            $inventory->save();
        }

        $productIds[] = (int) $product->getKey();
    }

    return [
        'category_id' => (int) $category->getKey(),
        'product_ids' => $productIds,
        'user_id' => (int) $user->getKey(),
    ];
}

function cleanStockAdjustmentConcurrencyFixture(array $fixture): void
{
    $inventoryIds = DB::table('inventories')
        ->whereIn('product_id', $fixture['product_ids'])
        ->pluck('id')
        ->all();

    if ($inventoryIds !== []) {
        DB::table('inventory_transactions')->whereIn('inventory_id', $inventoryIds)->delete();
    }

    DB::table('inventories')->whereIn('product_id', $fixture['product_ids'])->delete();
    DB::table('products')->whereIn('id', $fixture['product_ids'])->delete();
    DB::table('categories')->where('id', $fixture['category_id'])->delete();
    DB::table('users')->where('id', $fixture['user_id'])->delete();
}

test('two concurrent negative adjustments serialize under MySQL row locking, prevent negative stock, and persist one transaction', function () {
    $fixture = createStockAdjustmentConcurrencyFixture(initialStock: 50);
    $productId = $fixture['product_ids'][0];

    try {
        $results = runStockAdjustmentWorkers(
            [
                ['quantity' => -30, 'reason' => 'Concurrent deduction A', 'idempotency_key' => 'conc-neg-a-'.Str::uuid()],
                ['quantity' => -30, 'reason' => 'Concurrent deduction B', 'idempotency_key' => 'conc-neg-b-'.Str::uuid()],
            ],
            $productId,
            $fixture['user_id'],
        );

        $succeeded = array_values(array_filter($results, fn (array $r): bool => $r['ok']));
        $failed = array_values(array_filter($results, fn (array $r): bool => ! $r['ok']));

        expect($succeeded)->toHaveCount(1)
            ->and($succeeded[0]['previous_stock'])->toBe(50)
            ->and($succeeded[0]['resulting_stock'])->toBe(20)
            ->and($succeeded[0]['reference_number'])->toMatch('/\AINV-\d{8}-\d{6}\z/')
            ->and($failed)->toHaveCount(1)
            ->and($failed[0]['exception_class'])->toBe(InsufficientStockException::class);

        $this->assertDatabaseHas('inventories', [
            'product_id' => $productId,
            'current_stock' => 20,
        ]);

        $inventoryId = DB::table('inventories')->where('product_id', $productId)->value('id');
        expect(DB::table('inventory_transactions')->where('inventory_id', $inventoryId)->count())->toBe(1);
    } finally {
        cleanStockAdjustmentConcurrencyFixture($fixture);
    }
});

test('two concurrent positive adjustments against existing inventory accumulate without lost updates and persist two unique transactions', function () {
    $fixture = createStockAdjustmentConcurrencyFixture(initialStock: 10);
    $productId = $fixture['product_ids'][0];

    try {
        $results = runStockAdjustmentWorkers(
            [
                ['quantity' => 15, 'reason' => 'Concurrent increase A', 'idempotency_key' => 'conc-pos-a-'.Str::uuid()],
                ['quantity' => 25, 'reason' => 'Concurrent increase B', 'idempotency_key' => 'conc-pos-b-'.Str::uuid()],
            ],
            $productId,
            $fixture['user_id'],
        );

        expect(array_column($results, 'ok'))->toBe([true, true])
            ->and(array_column($results, 'replayed'))->toBe([false, false])
            ->and($results[0]['reference_number'])->not->toBe($results[1]['reference_number']);

        $this->assertDatabaseHas('inventories', [
            'product_id' => $productId,
            'current_stock' => 50,
        ]);

        $inventoryId = DB::table('inventories')->where('product_id', $productId)->value('id');
        expect(DB::table('inventory_transactions')->where('inventory_id', $inventoryId)->count())->toBe(2);
    } finally {
        cleanStockAdjustmentConcurrencyFixture($fixture);
    }
});

test('two concurrent first-time positive adjustments against missing inventory create one row and persist two unique transactions', function () {
    $fixture = createStockAdjustmentConcurrencyFixture(initialStock: null);
    $productId = $fixture['product_ids'][0];

    try {
        $results = runStockAdjustmentWorkers(
            [
                ['quantity' => 12, 'reason' => 'Concurrent first creation A', 'idempotency_key' => 'conc-first-a-'.Str::uuid()],
                ['quantity' => 8, 'reason' => 'Concurrent first creation B', 'idempotency_key' => 'conc-first-b-'.Str::uuid()],
            ],
            $productId,
            $fixture['user_id'],
        );

        $createdCount = count(array_filter($results, fn (array $r): bool => $r['inventory_created']));

        expect(array_column($results, 'ok'))->toBe([true, true])
            ->and($createdCount)->toBe(1)
            ->and($results[0]['reference_number'])->not->toBe($results[1]['reference_number'])
            ->and(DB::table('inventories')->where('product_id', $productId)->count())->toBe(1);

        $this->assertDatabaseHas('inventories', [
            'product_id' => $productId,
            'current_stock' => 20,
        ]);

        $inventoryId = DB::table('inventories')->where('product_id', $productId)->value('id');
        expect(DB::table('inventory_transactions')->where('inventory_id', $inventoryId)->count())->toBe(2);
    } finally {
        cleanStockAdjustmentConcurrencyFixture($fixture);
    }
});

test('two concurrent identical requests sharing one idempotency key apply only one stock mutation and one transaction', function () {
    $fixture = createStockAdjustmentConcurrencyFixture(initialStock: 50);
    $productId = $fixture['product_ids'][0];
    $sharedKey = 'conc-idem-same-'.Str::uuid();

    try {
        $results = runStockAdjustmentWorkers(
            [
                ['quantity' => 15, 'reason' => 'Duplicate retry request', 'idempotency_key' => $sharedKey],
                ['quantity' => 15, 'reason' => 'Duplicate retry request', 'idempotency_key' => $sharedKey],
            ],
            $productId,
            $fixture['user_id'],
        );

        $replayedCount = count(array_filter($results, fn (array $r): bool => $r['replayed']));

        expect(array_column($results, 'ok'))->toBe([true, true])
            ->and($replayedCount)->toBe(1)
            ->and($results[0]['transaction_id'])->toBe($results[1]['transaction_id'])
            ->and($results[0]['reference_number'])->toBe($results[1]['reference_number']);

        $this->assertDatabaseHas('inventories', [
            'product_id' => $productId,
            'current_stock' => 65,
        ]);
        expect(DB::table('inventory_transactions')->where('idempotency_key', $sharedKey)->count())->toBe(1);
    } finally {
        cleanStockAdjustmentConcurrencyFixture($fixture);
    }
});

test('two concurrent conflicting requests sharing one idempotency key across different products commit one and roll back the other with IdempotencyConflictException', function () {
    $fixture = createStockAdjustmentConcurrencyFixture(initialStock: 30, productCount: 2);
    [$productA, $productB] = $fixture['product_ids'];
    $sharedKey = 'conc-idem-diff-product-'.Str::uuid();

    try {
        $results = runStockAdjustmentWorkers(
            [
                ['product_id' => $productA, 'quantity' => 10, 'reason' => 'Conflict across products', 'idempotency_key' => $sharedKey],
                ['product_id' => $productB, 'quantity' => 10, 'reason' => 'Conflict across products', 'idempotency_key' => $sharedKey],
            ],
            $productA,
            $fixture['user_id'],
            [$productA, $productB],
        );

        $succeeded = array_values(array_filter($results, fn (array $r): bool => $r['ok']));
        $failed = array_values(array_filter($results, fn (array $r): bool => ! $r['ok']));

        expect($succeeded)->toHaveCount(1)
            ->and($failed)->toHaveCount(1)
            ->and($failed[0]['exception_class'])->toBe(IdempotencyConflictException::class)
            ->and(DB::table('inventory_transactions')->where('idempotency_key', $sharedKey)->count())->toBe(1);

        $stocks = DB::table('inventories')
            ->whereIn('product_id', [$productA, $productB])
            ->pluck('current_stock')
            ->sort()
            ->values()
            ->all();

        expect($stocks)->toBe([30, 40]);
    } finally {
        cleanStockAdjustmentConcurrencyFixture($fixture);
    }
});
