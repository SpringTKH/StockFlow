<?php

use App\Exceptions\InvalidOrderStatusTransitionException;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * @param  list<array{order_id: int, target_status: string}>  $jobs
 * @return list<array{ok: bool, connection_id: int, order_status: string|null, exception_class: string|null}>
 */
function runOrderStatusTransitionWorkers(array $jobs, int $lockedOrderId): array
{
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'stockflow-order-transition-'.Str::uuid();

    if (! mkdir($directory, 0700)) {
        throw new RuntimeException('Could not create the Order Status Transition concurrency test directory.');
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

            $payload = [
                'order_id' => (string) $job['order_id'],
                'target_status' => $job['target_status'],
                'ready_path' => $workerPaths[$index]['ready'],
                'result_path' => $workerPaths[$index]['result'],
                'start_path' => $startPath,
            ];

            $process = new Process(
                [
                    PHP_BINARY,
                    'artisan',
                    'test',
                    'tests/Feature/OrderStatusTransitionProcessWorkerTest.php',
                ],
                base_path(),
                [
                    'APP_ENV' => 'testing',
                    'ORDER_STATUS_TRANSITION_WORKER_PAYLOAD' => base64_encode(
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
                        'An Order Status Transition worker failed: '.$process->getErrorOutput().$process->getOutput(),
                    );
                }
            }

            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Timed out waiting for Order Status Transition workers.');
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
            throw new RuntimeException('Could not release Order Status Transition workers.');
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
                    'An Order Status Transition worker failed: '.$process->getErrorOutput().$process->getOutput(),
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

function createOrderTransitionConcurrencyFixture(string $orderStatus, string $paymentStatus): array
{
    DB::table('currencies')->insertOrIgnore([
        ['currency_code' => 'MYR', 'currency_name' => 'Malaysian Ringgit'],
    ]);

    $customer = new User;
    $customer->name = 'Order Transition Concurrency Customer';
    $customer->email = 'order-trans-conc-'.Str::uuid().'@example.test';
    $customer->password = 'order-trans-conc-password';
    $customer->account_country = 'MY';
    $customer->save();

    $order = new Order;
    $order->customer_id = $customer->getKey();
    $order->order_status = $orderStatus;
    $order->payment_status = $paymentStatus;
    $order->order_currency = 'MYR';
    $order->subtotal = '100.00';
    $order->shipping_fee_snapshot = '0.00';
    $order->total = '100.00';
    $order->save();

    return [
        'user_id' => (int) $customer->getKey(),
        'order_id' => (int) $order->getKey(),
    ];
}

function cleanOrderTransitionConcurrencyFixture(array $fixture): void
{
    DB::table('orders')->where('id', $fixture['order_id'])->delete();
    DB::table('users')->where('id', $fixture['user_id'])->delete();
}

test('case A: two concurrent requests advancing Pending Paid to Processing succeed once and reject the second with InvalidOrderStatusTransitionException', function () {
    $fixture = createOrderTransitionConcurrencyFixture('Pending', 'Paid');

    try {
        $results = runOrderStatusTransitionWorkers(
            [
                ['order_id' => $fixture['order_id'], 'target_status' => 'Processing'],
                ['order_id' => $fixture['order_id'], 'target_status' => 'Processing'],
            ],
            $fixture['order_id'],
        );

        $succeeded = array_values(array_filter($results, fn (array $r): bool => $r['ok']));
        $failed = array_values(array_filter($results, fn (array $r): bool => ! $r['ok']));

        expect($succeeded)->toHaveCount(1)
            ->and($succeeded[0]['order_status'])->toBe('Processing')
            ->and($failed)->toHaveCount(1)
            ->and($failed[0]['exception_class'])->toBe(InvalidOrderStatusTransitionException::class);

        $this->assertDatabaseHas('orders', [
            'id' => $fixture['order_id'],
            'order_status' => 'Processing',
            'payment_status' => 'Paid',
        ]);
    } finally {
        cleanOrderTransitionConcurrencyFixture($fixture);
    }
});

test('case B: two concurrent requests advancing Processing to Completed succeed once and reject the second with InvalidOrderStatusTransitionException', function () {
    $fixture = createOrderTransitionConcurrencyFixture('Processing', 'Paid');

    try {
        $results = runOrderStatusTransitionWorkers(
            [
                ['order_id' => $fixture['order_id'], 'target_status' => 'Completed'],
                ['order_id' => $fixture['order_id'], 'target_status' => 'Completed'],
            ],
            $fixture['order_id'],
        );

        $succeeded = array_values(array_filter($results, fn (array $r): bool => $r['ok']));
        $failed = array_values(array_filter($results, fn (array $r): bool => ! $r['ok']));

        expect($succeeded)->toHaveCount(1)
            ->and($succeeded[0]['order_status'])->toBe('Completed')
            ->and($failed)->toHaveCount(1)
            ->and($failed[0]['exception_class'])->toBe(InvalidOrderStatusTransitionException::class);

        $this->assertDatabaseHas('orders', [
            'id' => $fixture['order_id'],
            'order_status' => 'Completed',
            'payment_status' => 'Paid',
        ]);
    } finally {
        cleanOrderTransitionConcurrencyFixture($fixture);
    }
});
