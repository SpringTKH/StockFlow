<?php

use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\TransactionAlreadyReversedException;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * @param  list<array{transaction_id: int, reason: string, idempotency_key: string}>  $jobs
 * @param  int|list<int>  $lockRecordIds
 * @return list<array{ok: bool, connection_id: int, replayed: bool, reversal_transaction_id: string|null, reference_number: string|null, previous_stock: int|null, resulting_stock: int|null, exception_class: string|null}>
 */
function runManualReversalWorkers(
    array $jobs,
    int $userId,
    string $lockTable,
    int|array $lockRecordIds,
): array {
    $lockIds = is_array($lockRecordIds) ? $lockRecordIds : [$lockRecordIds];
    sort($lockIds);
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'stockflow-manual-reversal-'.Str::uuid();

    if (! mkdir($directory, 0700)) {
        throw new RuntimeException('Could not create the Manual Reversal concurrency test directory.');
    }

    $startPath = $directory.DIRECTORY_SEPARATOR.'start';
    $paths = [$startPath];
    $workerPaths = [];
    $processes = [];
    $transactionOpen = false;

    try {
        DB::beginTransaction();
        $transactionOpen = true;

        if ($lockTable === 'inventory_transactions') {
            InventoryTransaction::query()->whereIn('id', $lockIds)->orderBy('id')->lockForUpdate()->get();
        } else {
            Product::query()->whereIn('id', $lockIds)->orderBy('id')->lockForUpdate()->get();
        }

        foreach ($jobs as $index => $job) {
            $workerPaths[$index] = [
                'ready' => $directory.DIRECTORY_SEPARATOR.'ready-'.$index,
                'result' => $directory.DIRECTORY_SEPARATOR.'result-'.$index,
            ];
            $paths = array_merge($paths, array_values($workerPaths[$index]));

            $payload = [
                'user_id' => $userId,
                'transaction_id' => (string) $job['transaction_id'],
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
                    'tests/Feature/ManualReversalProcessWorkerTest.php',
                ],
                base_path(),
                [
                    'APP_ENV' => 'testing',
                    'MANUAL_REVERSAL_WORKER_PAYLOAD' => base64_encode(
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
                            'A Manual Reversal worker failed: '.$process->getErrorOutput().$process->getOutput(),
                        );
                    }
                }

                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('Timed out waiting for Manual Reversal workers.');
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
            throw new RuntimeException('Could not release Manual Reversal workers.');
        }

        // Wait until MySQL PROCESSLIST confirms every worker connection is actively
        // executing the target row-locking SELECT ... FOR UPDATE query behind the parent lock.
        $placeholders = implode(', ', array_fill(0, count($workerConnectionIds), '?'));
        $lockWaitDeadline = microtime(true) + 15;
        $expectedTableSql = "from `{$lockTable}`";

        while (true) {
            foreach ($processes as $process) {
                if (! $process->isRunning() && ! $process->isSuccessful()) {
                    throw new RuntimeException(
                        'A Manual Reversal worker failed while waiting for lock: '.$process->getErrorOutput().$process->getOutput(),
                    );
                }
            }

            foreach ($workerPaths as $workerPath) {
                if (is_file($workerPath['result'])) {
                    throw new RuntimeException('A worker completed while the parent lock was held.');
                }
            }

            $activeQueries = DB::select(
                "SELECT ID, COMMAND, STATE, INFO FROM INFORMATION_SCHEMA.PROCESSLIST WHERE ID IN ({$placeholders})",
                $workerConnectionIds,
            );

            $blockedCount = 0;
            foreach ($activeQueries as $row) {
                $info = strtolower((string) ($row->INFO ?? ''));
                $matchesLockedRow = false;

                foreach ($lockIds as $lockedId) {
                    if (str_contains($info, (string) $lockedId)) {
                        $matchesLockedRow = true;
                        break;
                    }
                }

                if (in_array($row->COMMAND, ['Query', 'Execute'], true)
                    && str_contains($info, $expectedTableSql)
                    && str_contains($info, 'for update')
                    && $matchesLockedRow) {
                    $blockedCount++;
                }
            }

            if ($blockedCount === count($workerConnectionIds)) {
                break;
            }

            if (microtime(true) >= $lockWaitDeadline) {
                throw new RuntimeException("Timed out waiting for workers to reach the MySQL {$lockTable} FOR UPDATE query.");
            }

            usleep(10000);
        }

        foreach ($workerPaths as $workerPath) {
            if (is_file($workerPath['result'])) {
                throw new RuntimeException('A worker completed while the parent lock was held.');
            }
        }

        DB::commit();
        $transactionOpen = false;

        foreach ($processes as $process) {
            $process->wait();

            if (! $process->isSuccessful()) {
                throw new RuntimeException(
                    'A Manual Reversal worker failed: '.$process->getErrorOutput().$process->getOutput(),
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
 * @param  list<array{type: string, direction: string, quantity: int}>  $originalSpecs
 * @return array{category_id: int, product_id: int, inventory_id: int, user_id: int, transaction_ids: list<int>}
 */
function createManualReversalConcurrencyFixture(int $initialStock, array $originalSpecs): array
{
    $user = new User;
    $user->name = 'Manual Reversal Concurrency User';
    $user->email = 'manual-rev-conc-'.Str::uuid().'@example.test';
    $user->password = 'manual-rev-conc-password';
    $user->save();

    $category = new Category;
    $category->name = 'Manual Reversal Concurrency Category '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->name = 'Manual Reversal Concurrency Product '.Str::uuid();
    $product->sku = 'REV-CONC-'.Str::upper(Str::random(10));
    $product->category_id = $category->getKey();
    $product->is_active = true;
    $product->save();

    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = $initialStock;
    $inventory->save();

    $transactionIds = [];
    $now = CarbonImmutable::now('UTC');

    foreach ($originalSpecs as $index => $spec) {
        $tx = new InventoryTransaction;
        $tx->inventory_id = $inventory->getKey();
        $tx->user_id = $user->getKey();
        $tx->reference_number = sprintf('INV-%s-%06d', $now->format('Ymd'), random_int(100000, 999999));
        $tx->transaction_type = $spec['type'];
        $tx->movement_direction = $spec['direction'];
        $tx->quantity = $spec['quantity'];
        $tx->reason = 'Concurrency fixture original #'.$index;
        $tx->idempotency_key = 'rev-conc-orig-'.Str::uuid();
        $tx->created_at = Carbon::instance($now);
        $tx->save();

        $transactionIds[] = (int) $tx->getKey();
    }

    return [
        'category_id' => (int) $category->getKey(),
        'product_id' => (int) $product->getKey(),
        'inventory_id' => (int) $inventory->getKey(),
        'user_id' => (int) $user->getKey(),
        'transaction_ids' => $transactionIds,
    ];
}

function cleanManualReversalConcurrencyFixture(array $fixture): void
{
    cleanManualReversalConcurrencyFixtures([$fixture]);
}

/**
 * @param  list<array{category_id: int, product_id: int, inventory_id: int, user_id: int, transaction_ids: list<int>}>  $fixtures
 */
function cleanManualReversalConcurrencyFixtures(array $fixtures): void
{
    $inventoryIds = array_column($fixtures, 'inventory_id');
    $productIds = array_column($fixtures, 'product_id');
    $categoryIds = array_column($fixtures, 'category_id');
    $userIds = array_column($fixtures, 'user_id');

    // Delete child reversals across all fixtures before parent transactions and shared users.
    DB::table('inventory_transactions')
        ->whereIn('inventory_id', $inventoryIds)
        ->whereNotNull('reversal_of_transaction_id')
        ->delete();
    DB::table('inventory_transactions')
        ->whereIn('inventory_id', $inventoryIds)
        ->delete();
    DB::table('inventories')->whereIn('id', $inventoryIds)->delete();
    DB::table('products')->whereIn('id', $productIds)->delete();
    DB::table('categories')->whereIn('id', $categoryIds)->delete();
    DB::table('users')->whereIn('id', $userIds)->delete();
}

test('case A: two concurrent reversals of the same original transaction with different idempotency keys commit only one reversal', function () {
    $fixture = createManualReversalConcurrencyFixture(50, [
        ['type' => 'Stock In', 'direction' => 'IN', 'quantity' => 20],
    ]);
    $originalTxId = $fixture['transaction_ids'][0];

    try {
        $results = runManualReversalWorkers(
            [
                ['transaction_id' => $originalTxId, 'reason' => 'Concurrent reversal A', 'idempotency_key' => 'conc-rev-a-'.Str::uuid()],
                ['transaction_id' => $originalTxId, 'reason' => 'Concurrent reversal B', 'idempotency_key' => 'conc-rev-b-'.Str::uuid()],
            ],
            $fixture['user_id'],
            'inventory_transactions',
            $originalTxId,
        );

        $succeeded = array_values(array_filter($results, fn (array $r): bool => $r['ok']));
        $failed = array_values(array_filter($results, fn (array $r): bool => ! $r['ok']));

        expect($succeeded)->toHaveCount(1)
            ->and($succeeded[0]['replayed'])->toBeFalse()
            ->and($succeeded[0]['previous_stock'])->toBe(50)
            ->and($succeeded[0]['resulting_stock'])->toBe(30)
            ->and($succeeded[0]['reference_number'])->toMatch('/\AINV-\d{8}-\d{6}\z/')
            ->and($failed)->toHaveCount(1)
            ->and($failed[0]['exception_class'])->toBe(TransactionAlreadyReversedException::class);

        $this->assertDatabaseHas('inventories', [
            'id' => $fixture['inventory_id'],
            'current_stock' => 30,
        ]);
        expect(DB::table('inventory_transactions')->where('reversal_of_transaction_id', $originalTxId)->count())->toBe(1);
    } finally {
        cleanManualReversalConcurrencyFixture($fixture);
    }
});

test('case B: two concurrent reversals of the same original transaction with the same idempotency key create one reversal and replay the other', function () {
    $fixture = createManualReversalConcurrencyFixture(50, [
        ['type' => 'Stock In', 'direction' => 'IN', 'quantity' => 20],
    ]);
    $originalTxId = $fixture['transaction_ids'][0];
    $sharedKey = 'conc-rev-idem-'.Str::uuid();

    try {
        $results = runManualReversalWorkers(
            [
                ['transaction_id' => $originalTxId, 'reason' => 'Duplicate retry reversal', 'idempotency_key' => $sharedKey],
                ['transaction_id' => $originalTxId, 'reason' => 'Duplicate retry reversal', 'idempotency_key' => $sharedKey],
            ],
            $fixture['user_id'],
            'inventory_transactions',
            $originalTxId,
        );

        $replayedCount = count(array_filter($results, fn (array $r): bool => $r['replayed']));

        expect(array_column($results, 'ok'))->toBe([true, true])
            ->and($replayedCount)->toBe(1)
            ->and($results[0]['reversal_transaction_id'])->toBe($results[1]['reversal_transaction_id'])
            ->and($results[0]['reference_number'])->toBe($results[1]['reference_number']);

        $this->assertDatabaseHas('inventories', [
            'id' => $fixture['inventory_id'],
            'current_stock' => 30,
        ]);
        expect(DB::table('inventory_transactions')->where('reversal_of_transaction_id', $originalTxId)->count())->toBe(1)
            ->and(DB::table('inventory_transactions')->where('idempotency_key', $sharedKey)->count())->toBe(1);
    } finally {
        cleanManualReversalConcurrencyFixture($fixture);
    }
});

test('case C1: two concurrent reversals of different OUT transactions for the same inventory serialize and accumulate stock without lost updates', function () {
    $fixture = createManualReversalConcurrencyFixture(10, [
        ['type' => 'Stock Out', 'direction' => 'OUT', 'quantity' => 15],
        ['type' => 'Stock Adjustment', 'direction' => 'OUT', 'quantity' => 25],
    ]);
    [$tx1, $tx2] = $fixture['transaction_ids'];

    try {
        $results = runManualReversalWorkers(
            [
                ['transaction_id' => $tx1, 'reason' => 'Reverse OUT 15', 'idempotency_key' => 'conc-rev-c1a-'.Str::uuid()],
                ['transaction_id' => $tx2, 'reason' => 'Reverse OUT 25', 'idempotency_key' => 'conc-rev-c1b-'.Str::uuid()],
            ],
            $fixture['user_id'],
            'products',
            $fixture['product_id'],
        );

        expect(array_column($results, 'ok'))->toBe([true, true])
            ->and(array_column($results, 'replayed'))->toBe([false, false])
            ->and($results[0]['reference_number'])->not->toBe($results[1]['reference_number']);

        $this->assertDatabaseHas('inventories', [
            'id' => $fixture['inventory_id'],
            'current_stock' => 50,
        ]);
        expect(DB::table('inventory_transactions')->whereIn('reversal_of_transaction_id', [$tx1, $tx2])->count())->toBe(2);
    } finally {
        cleanManualReversalConcurrencyFixture($fixture);
    }
});

test('case C2: two concurrent reversals of different IN transactions for the same inventory serialize and prevent negative stock', function () {
    $fixture = createManualReversalConcurrencyFixture(50, [
        ['type' => 'Stock In', 'direction' => 'IN', 'quantity' => 30],
        ['type' => 'Stock Adjustment', 'direction' => 'IN', 'quantity' => 30],
    ]);
    [$tx1, $tx2] = $fixture['transaction_ids'];

    try {
        $results = runManualReversalWorkers(
            [
                ['transaction_id' => $tx1, 'reason' => 'Reverse IN 30 A', 'idempotency_key' => 'conc-rev-c2a-'.Str::uuid()],
                ['transaction_id' => $tx2, 'reason' => 'Reverse IN 30 B', 'idempotency_key' => 'conc-rev-c2b-'.Str::uuid()],
            ],
            $fixture['user_id'],
            'products',
            $fixture['product_id'],
        );

        $succeeded = array_values(array_filter($results, fn (array $r): bool => $r['ok']));
        $failed = array_values(array_filter($results, fn (array $r): bool => ! $r['ok']));

        expect($succeeded)->toHaveCount(1)
            ->and($succeeded[0]['previous_stock'])->toBe(50)
            ->and($succeeded[0]['resulting_stock'])->toBe(20)
            ->and($failed)->toHaveCount(1)
            ->and($failed[0]['exception_class'])->toBe(InsufficientStockException::class);

        $this->assertDatabaseHas('inventories', [
            'id' => $fixture['inventory_id'],
            'current_stock' => 20,
        ]);
        expect(DB::table('inventory_transactions')->whereIn('reversal_of_transaction_id', [$tx1, $tx2])->count())->toBe(1);
    } finally {
        cleanManualReversalConcurrencyFixture($fixture);
    }
});

test('case D: two concurrent reversals of different original transactions sharing the same idempotency key commit one and fail the other with IdempotencyConflictException', function () {
    $fixtureA = createManualReversalConcurrencyFixture(50, [
        ['type' => 'Stock In', 'direction' => 'IN', 'quantity' => 10],
    ]);
    $fixtureB = createManualReversalConcurrencyFixture(50, [
        ['type' => 'Stock In', 'direction' => 'IN', 'quantity' => 15],
    ]);
    $txA = $fixtureA['transaction_ids'][0];
    $txB = $fixtureB['transaction_ids'][0];
    $sharedKey = 'conc-rev-cross-tx-conflict-'.Str::uuid();

    try {
        $results = runManualReversalWorkers(
            [
                ['transaction_id' => $txA, 'reason' => 'Cross-transaction reversal A', 'idempotency_key' => $sharedKey],
                ['transaction_id' => $txB, 'reason' => 'Cross-transaction reversal B', 'idempotency_key' => $sharedKey],
            ],
            $fixtureA['user_id'],
            'inventory_transactions',
            [$txA, $txB],
        );

        $succeeded = array_values(array_filter($results, fn (array $r): bool => $r['ok']));
        $failed = array_values(array_filter($results, fn (array $r): bool => ! $r['ok']));

        expect($succeeded)->toHaveCount(1)
            ->and($succeeded[0]['replayed'])->toBeFalse()
            ->and($succeeded[0]['reference_number'])->toMatch('/\AINV-\d{8}-\d{6}\z/')
            ->and($failed)->toHaveCount(1)
            ->and($failed[0]['exception_class'])->toBe(IdempotencyConflictException::class);

        expect(DB::table('inventory_transactions')->where('idempotency_key', $sharedKey)->count())->toBe(1)
            ->and(DB::table('inventory_transactions')->whereIn('reversal_of_transaction_id', [$txA, $txB])->count())->toBe(1);

        $committedReversal = DB::table('inventory_transactions')
            ->where('idempotency_key', $sharedKey)
            ->first();

        expect($committedReversal)->not->toBeNull();

        if ((int) $committedReversal->reversal_of_transaction_id === $txA) {
            $this->assertDatabaseHas('inventories', ['id' => $fixtureA['inventory_id'], 'current_stock' => 40]);
            $this->assertDatabaseHas('inventories', ['id' => $fixtureB['inventory_id'], 'current_stock' => 50]);
        } else {
            expect((int) $committedReversal->reversal_of_transaction_id)->toBe($txB);
            $this->assertDatabaseHas('inventories', ['id' => $fixtureA['inventory_id'], 'current_stock' => 50]);
            $this->assertDatabaseHas('inventories', ['id' => $fixtureB['inventory_id'], 'current_stock' => 35]);
        }
    } finally {
        cleanManualReversalConcurrencyFixtures([$fixtureA, $fixtureB]);
    }
});
