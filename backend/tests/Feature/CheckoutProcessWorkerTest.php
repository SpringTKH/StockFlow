<?php

use App\Models\User;
use App\Services\CartService;
use App\Services\CheckoutService;
use App\Services\OrderCancellationService;
use Illuminate\Support\Facades\DB;

test('checkout and cart concurrency worker process', function () {
    $encodedPayload = getenv('CHECKOUT_CONCURRENCY_WORKER_PAYLOAD');

    if (! is_string($encodedPayload) || $encodedPayload === '') {
        $this->markTestSkipped('This test is only run by the Checkout concurrency tests.');
    }

    $jsonPayload = base64_decode($encodedPayload, true);
    if ($jsonPayload === false) {
        throw new RuntimeException('The Checkout concurrency worker payload is invalid.');
    }

    $payload = json_decode($jsonPayload, true, flags: JSON_THROW_ON_ERROR);
    $connectionId = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;

    if (file_put_contents(
        $payload['ready_path'],
        json_encode(['connection_id' => $connectionId], JSON_THROW_ON_ERROR),
        LOCK_EX,
    ) === false) {
        throw new RuntimeException('The Checkout concurrency worker could not signal readiness.');
    }

    $deadline = microtime(true) + 45;
    while (! is_file($payload['start_path'])) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('The Checkout concurrency worker timed out before release.');
        }

        usleep(10000);
    }

    try {
        /** @var User $user */
        $user = User::query()->findOrFail($payload['user_id']);
        $action = (string) $payload['action'];

        if ($action === 'checkout') {
            $priceVersions = [];
            foreach ($payload['price_versions'] as $pid => $ver) {
                $priceVersions[(string) $pid] = (int) $ver;
            }

            $result = app(CheckoutService::class)->checkout(
                customer: $user,
                idempotencyKey: (string) $payload['idempotency_key'],
                shippingAddressId: isset($payload['shipping_address_id']) && $payload['shipping_address_id'] !== null
                    ? (string) $payload['shipping_address_id']
                    : null,
                priceVersions: $priceVersions,
            );

            $output = [
                'ok' => true,
                'action' => 'checkout',
                'connection_id' => $connectionId,
                'order_id' => (string) $result->order->getKey(),
                'replayed' => $result->replayed,
                'exception_class' => null,
                'exception_message' => null,
            ];
        } elseif ($action === 'cancel_order') {
            $order = app(OrderCancellationService::class)->cancel(
                actor: $user,
                orderId: (string) $payload['order_id'],
                cancellationReason: (string) $payload['cancellation_reason'],
            );

            $output = [
                'ok' => true,
                'action' => 'cancel_order',
                'connection_id' => $connectionId,
                'order_id' => (string) $order->getKey(),
                'order_status' => (string) $order->order_status,
                'exception_class' => null,
                'exception_message' => null,
            ];
        } elseif ($action === 'cart_add') {
            $view = app(CartService::class)->addItem(
                customer: $user,
                productId: (string) $payload['product_id'],
                quantity: (int) $payload['quantity'],
            );

            $output = [
                'ok' => true,
                'action' => 'cart_add',
                'connection_id' => $connectionId,
                'cart_id' => $view['id'],
                'item_count' => count($view['items']),
                'exception_class' => null,
                'exception_message' => null,
            ];
        } elseif ($action === 'sleep_without_lock') {
            $sleepMs = max(100, min(15000, (int) ($payload['sleep_ms'] ?? 5000)));
            usleep($sleepMs * 1000);

            $output = [
                'ok' => true,
                'action' => 'sleep_without_lock',
                'connection_id' => $connectionId,
                'exception_class' => null,
                'exception_message' => null,
            ];
        } else {
            throw new InvalidArgumentException("Unsupported worker action '{$action}'.");
        }
    } catch (Throwable $exception) {
        $output = [
            'ok' => false,
            'action' => $payload['action'] ?? null,
            'connection_id' => $connectionId,
            'order_id' => null,
            'replayed' => null,
            'exception_class' => $exception::class,
            'exception_message' => $exception->getMessage(),
        ];
    }

    if (file_put_contents(
        $payload['result_path'],
        json_encode($output, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
        LOCK_EX,
    ) === false) {
        throw new RuntimeException('The Checkout concurrency worker could not write its result.');
    }

    expect(true)->toBeTrue();
});
