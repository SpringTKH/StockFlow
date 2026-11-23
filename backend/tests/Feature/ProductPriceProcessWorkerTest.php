<?php

use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

test('product price worker process', function () {
    $encodedPayload = getenv('PRODUCT_PRICE_WORKER_PAYLOAD');

    if (! is_string($encodedPayload) || $encodedPayload === '') {
        $this->markTestSkipped('This test is only run by the Product Price concurrency tests.');
    }

    $jsonPayload = base64_decode($encodedPayload, true);

    if ($jsonPayload === false) {
        throw new RuntimeException('The Product Price worker payload is invalid.');
    }

    $payload = json_decode($jsonPayload, true, flags: JSON_THROW_ON_ERROR);
    $user = User::query()->with('roles')->findOrFail($payload['user_id']);

    if (file_put_contents($payload['ready_path'], 'ready', LOCK_EX) === false) {
        throw new RuntimeException('The Product Price worker could not signal readiness.');
    }

    $deadline = microtime(true) + 45;
    while (! is_file($payload['start_path'])) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('The Product Price worker timed out before release.');
        }

        usleep(10000);
    }

    if (file_put_contents($payload['attempting_path'], 'attempting', LOCK_EX) === false) {
        throw new RuntimeException('The Product Price worker could not signal its attempt.');
    }

    if ($payload['synchronize_creation']) {
        $queryPaused = false;
        DB::listen(function (QueryExecuted $query) use ($payload, &$queryPaused): void {
            $sql = strtolower($query->sql);

            if ($queryPaused || ! str_contains($sql, 'product_prices') || ! str_contains($sql, 'exists')) {
                return;
            }

            $queryPaused = true;
            if (file_put_contents($payload['checked_path'], 'checked', LOCK_EX) === false) {
                throw new RuntimeException('The Product Price worker could not signal its existence check.');
            }

            $deadline = microtime(true) + 45;
            while (! is_file($payload['create_path'])) {
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('The Product Price worker timed out before concurrent creation.');
                }

                usleep(10000);
            }
        });
    }

    $response = $this->actingAs($user, 'web')->putJson(
        "/api/products/{$payload['product_id']}/prices/{$payload['currency']}",
        [
            'selling_price' => $payload['selling_price'],
            'cost_price' => $payload['cost_price'],
        ],
    );
    $body = $response->json();

    if (file_put_contents(
        $payload['result_path'],
        json_encode([
            'status' => $response->status(),
            'data' => $body['data'] ?? null,
            'error' => $body['error'] ?? null,
        ], JSON_THROW_ON_ERROR),
        LOCK_EX,
    ) === false) {
        throw new RuntimeException('The Product Price worker could not record its result.');
    }
});
