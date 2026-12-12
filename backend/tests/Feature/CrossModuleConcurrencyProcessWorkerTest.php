<?php

use App\Models\User;
use App\Services\ManualReversalService;
use App\Services\OrderCancellationService;
use App\Services\StockAdjustmentService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

test('cross-module concurrency worker process', function () {
    $encodedPayload = getenv('CROSS_MODULE_CONCURRENCY_WORKER_PAYLOAD');

    if (! is_string($encodedPayload) || $encodedPayload === '') {
        $this->markTestSkipped('This test is only run by the cross-module concurrency tests.');
    }

    $jsonPayload = base64_decode($encodedPayload, true);

    if ($jsonPayload === false) {
        throw new RuntimeException('The cross-module concurrency worker payload is invalid.');
    }

    $payload = json_decode($jsonPayload, true, flags: JSON_THROW_ON_ERROR);
    $connectionId = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;

    if (file_put_contents(
        $payload['ready_path'],
        json_encode(['connection_id' => $connectionId], JSON_THROW_ON_ERROR),
        LOCK_EX,
    ) === false) {
        throw new RuntimeException('The cross-module concurrency worker could not signal readiness.');
    }

    $deadline = microtime(true) + 45;
    while (! is_file($payload['start_path'])) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('The cross-module concurrency worker timed out before release.');
        }

        usleep(10000);
    }

    $action = (string) $payload['action'];

    try {
        $actor = User::query()->findOrFail($payload['actor_id']);

        if ($action === 'cancel_order') {
            $order = app(OrderCancellationService::class)->cancel(
                $actor,
                (string) $payload['order_id'],
                (string) $payload['reason'],
            );

            $output = [
                'ok' => true,
                'action' => $action,
                'label' => $payload['label'] ?? $action,
                'connection_id' => $connectionId,
                'order_status' => $order->order_status,
                'replayed' => false,
                'resulting_stock' => null,
                'transaction_id' => null,
                'reference_number' => null,
                'exception_class' => null,
                'error_message' => null,
                'sql_state' => null,
                'driver_code' => null,
            ];
        } elseif ($action === 'stock_adjustment') {
            $result = app(StockAdjustmentService::class)->adjust(
                $actor,
                (string) $payload['product_id'],
                (int) $payload['quantity'],
                (string) $payload['reason'],
                (string) $payload['idempotency_key'],
            );

            $output = [
                'ok' => true,
                'action' => $action,
                'label' => $payload['label'] ?? $action,
                'connection_id' => $connectionId,
                'order_status' => null,
                'replayed' => $result->replayed,
                'resulting_stock' => $result->inventory->current_stock,
                'transaction_id' => (string) $result->transaction->getKey(),
                'reference_number' => $result->transaction->reference_number,
                'exception_class' => null,
                'error_message' => null,
                'sql_state' => null,
                'driver_code' => null,
            ];
        } elseif ($action === 'manual_reversal') {
            $result = app(ManualReversalService::class)->reverse(
                $actor,
                (string) $payload['transaction_id'],
                (string) $payload['reason'],
                (string) $payload['idempotency_key'],
            );

            $output = [
                'ok' => true,
                'action' => $action,
                'label' => $payload['label'] ?? $action,
                'connection_id' => $connectionId,
                'order_status' => null,
                'replayed' => $result->replayed,
                'resulting_stock' => $result->inventory->current_stock,
                'transaction_id' => (string) $result->reversalTransaction->getKey(),
                'reference_number' => $result->reversalTransaction->reference_number,
                'exception_class' => null,
                'error_message' => null,
                'sql_state' => null,
                'driver_code' => null,
            ];
        } else {
            throw new RuntimeException('Unsupported cross-module worker action: '.$action);
        }
    } catch (Throwable $exception) {
        $sqlState = null;
        $driverCode = null;
        if ($exception instanceof QueryException) {
            $sqlState = isset($exception->errorInfo[0]) ? (string) $exception->errorInfo[0] : null;
            $driverCode = isset($exception->errorInfo[1]) ? (int) $exception->errorInfo[1] : null;
        }

        $output = [
            'ok' => false,
            'action' => $action,
            'label' => $payload['label'] ?? $action,
            'connection_id' => $connectionId,
            'order_status' => null,
            'replayed' => false,
            'resulting_stock' => null,
            'transaction_id' => null,
            'reference_number' => null,
            'exception_class' => $exception::class,
            'error_message' => $exception->getMessage(),
            'sql_state' => $sqlState,
            'driver_code' => $driverCode,
        ];
    }

    if (file_put_contents(
        $payload['result_path'],
        json_encode($output, JSON_THROW_ON_ERROR),
        LOCK_EX,
    ) === false) {
        throw new RuntimeException('The cross-module concurrency worker could not write its result.');
    }

    expect(true)->toBeTrue();
});
