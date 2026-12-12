<?php

use App\Models\User;
use App\Services\OrderCancellationService;
use App\Services\OrderStatusTransitionService;
use Illuminate\Support\Facades\DB;

test('order cancellation concurrency worker process', function () {
    $encodedPayload = getenv('ORDER_CANCELLATION_WORKER_PAYLOAD');

    if (! is_string($encodedPayload) || $encodedPayload === '') {
        $this->markTestSkipped('This test is only run by the Order Cancellation concurrency tests.');
    }

    $jsonPayload = base64_decode($encodedPayload, true);

    if ($jsonPayload === false) {
        throw new RuntimeException('The Order Cancellation worker payload is invalid.');
    }

    $payload = json_decode($jsonPayload, true, flags: JSON_THROW_ON_ERROR);
    $connectionId = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;

    if (file_put_contents(
        $payload['ready_path'],
        json_encode(['connection_id' => $connectionId], JSON_THROW_ON_ERROR),
        LOCK_EX,
    ) === false) {
        throw new RuntimeException('The Order Cancellation worker could not signal readiness.');
    }

    $deadline = microtime(true) + 45;
    while (! is_file($payload['start_path'])) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('The Order Cancellation worker timed out before release.');
        }

        usleep(10000);
    }

    try {
        if ($payload['action'] === 'cancel') {
            $actor = User::query()->findOrFail($payload['actor_id']);
            $order = app(OrderCancellationService::class)->cancel(
                $actor,
                (string) $payload['order_id'],
                (string) $payload['reason'],
            );
        } elseif ($payload['action'] === 'transition') {
            $order = app(OrderStatusTransitionService::class)->transition(
                (string) $payload['order_id'],
                (string) $payload['target_status'],
            );
        } else {
            throw new RuntimeException('Unsupported worker action: '.(string) $payload['action']);
        }

        $output = [
            'ok' => true,
            'action' => $payload['action'],
            'connection_id' => $connectionId,
            'order_status' => $order->order_status,
            'exception_class' => null,
        ];
    } catch (Throwable $exception) {
        $output = [
            'ok' => false,
            'action' => $payload['action'],
            'connection_id' => $connectionId,
            'order_status' => null,
            'exception_class' => $exception::class,
        ];
    }

    if (file_put_contents(
        $payload['result_path'],
        json_encode($output, JSON_THROW_ON_ERROR),
        LOCK_EX,
    ) === false) {
        throw new RuntimeException('The Order Cancellation worker could not write its result.');
    }

    expect(true)->toBeTrue();
});
