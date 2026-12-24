<?php

use App\Models\User;
use App\Services\FirstAdminProvisioningService;
use App\Services\OrderCancellationService;
use App\Services\OrderPaymentExpiryService;
use App\Services\PaymentSimulationService;
use Illuminate\Support\Facades\DB;

test('payment and first admin concurrency worker process', function () {
    $encodedPayload = getenv('PAYMENT_CONCURRENCY_WORKER_PAYLOAD');

    if (! is_string($encodedPayload) || $encodedPayload === '') {
        $this->markTestSkipped('This test is only run by PaymentAndFirstAdminConcurrencyTest.');
    }

    $jsonPayload = base64_decode($encodedPayload, true);
    if ($jsonPayload === false) {
        throw new RuntimeException('The Payment concurrency worker payload is invalid.');
    }

    $payload = json_decode($jsonPayload, true, flags: JSON_THROW_ON_ERROR);
    $connectionId = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;

    if (file_put_contents(
        $payload['ready_path'],
        json_encode(['connection_id' => $connectionId], JSON_THROW_ON_ERROR),
        LOCK_EX,
    ) === false) {
        throw new RuntimeException('The Payment concurrency worker could not signal readiness.');
    }

    $deadline = microtime(true) + 45;
    while (! is_file($payload['start_path'])) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('The Payment concurrency worker timed out before release.');
        }

        usleep(10000);
    }

    try {
        $action = (string) $payload['action'];

        if ($action === 'create_attempt') {
            /** @var User $customer */
            $customer = User::query()->findOrFail($payload['user_id']);
            $result = app(PaymentSimulationService::class)->createAttempt(
                customer: $customer,
                orderId: (string) $payload['order_id'],
                method: (string) $payload['method'],
                idempotencyKey: (string) $payload['idempotency_key'],
            );

            $output = [
                'ok' => true,
                'action' => $action,
                'connection_id' => $connectionId,
                'attempt_id' => (string) $result->attempt->getKey(),
                'replayed' => $result->replayed,
                'exception_class' => null,
                'exception_message' => null,
            ];
        } elseif ($action === 'simulate_success') {
            /** @var User $customer */
            $customer = User::query()->findOrFail($payload['user_id']);
            $result = app(PaymentSimulationService::class)->simulateSuccess(
                customer: $customer,
                orderId: (string) $payload['order_id'],
                attemptId: (string) $payload['attempt_id'],
            );

            $output = [
                'ok' => true,
                'action' => $action,
                'connection_id' => $connectionId,
                'attempt_id' => (string) $result->attempt->getKey(),
                'attempt_status' => (string) $result->attempt->attempt_status,
                'finalized' => $result->finalized,
                'exception_class' => null,
                'exception_message' => null,
            ];
        } elseif ($action === 'expire_order') {
            $outcome = app(OrderPaymentExpiryService::class)->expireOrder((string) $payload['order_id']);

            $output = [
                'ok' => true,
                'action' => $action,
                'connection_id' => $connectionId,
                'outcome' => $outcome,
                'exception_class' => null,
                'exception_message' => null,
            ];
        } elseif ($action === 'manual_cancel') {
            /** @var User $actor */
            $actor = User::query()->findOrFail($payload['user_id']);
            $cancelled = app(OrderCancellationService::class)->cancel(
                actor: $actor,
                orderId: (string) $payload['order_id'],
                cancellationReason: (string) $payload['cancellation_reason'],
            );

            $output = [
                'ok' => true,
                'action' => $action,
                'connection_id' => $connectionId,
                'order_status' => (string) $cancelled->order_status,
                'payment_status' => (string) $cancelled->payment_status,
                'exception_class' => null,
                'exception_message' => null,
            ];
        } elseif ($action === 'create_first_admin') {
            $admin = app(FirstAdminProvisioningService::class)->provision(
                name: (string) $payload['name'],
                email: (string) $payload['email'],
                password: (string) $payload['password'],
            );

            $output = [
                'ok' => true,
                'action' => $action,
                'connection_id' => $connectionId,
                'user_id' => (string) $admin->getKey(),
                'email' => (string) $admin->email,
                'exception_class' => null,
                'exception_message' => null,
            ];
        } else {
            throw new InvalidArgumentException("Unsupported payment concurrency worker action '{$action}'.");
        }
    } catch (Throwable $exception) {
        $output = [
            'ok' => false,
            'action' => $payload['action'] ?? null,
            'connection_id' => $connectionId,
            'exception_class' => $exception::class,
            'exception_message' => $exception->getMessage(),
        ];
    }

    if (file_put_contents(
        $payload['result_path'],
        json_encode($output, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
        LOCK_EX,
    ) === false) {
        throw new RuntimeException('The Payment concurrency worker could not write its result.');
    }

    expect(true)->toBeTrue();
});
