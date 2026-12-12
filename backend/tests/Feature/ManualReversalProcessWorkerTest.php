<?php

use App\Models\User;
use App\Services\ManualReversalService;
use Illuminate\Support\Facades\DB;

test('manual reversal worker process', function () {
    $encodedPayload = getenv('MANUAL_REVERSAL_WORKER_PAYLOAD');

    if (! is_string($encodedPayload) || $encodedPayload === '') {
        $this->markTestSkipped('This test is only run by the Manual Reversal concurrency tests.');
    }

    $jsonPayload = base64_decode($encodedPayload, true);

    if ($jsonPayload === false) {
        throw new RuntimeException('The Manual Reversal worker payload is invalid.');
    }

    $payload = json_decode($jsonPayload, true, flags: JSON_THROW_ON_ERROR);
    $actor = User::query()->findOrFail($payload['user_id']);
    $connectionId = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;

    if (file_put_contents(
        $payload['ready_path'],
        json_encode(['connection_id' => $connectionId], JSON_THROW_ON_ERROR),
        LOCK_EX,
    ) === false) {
        throw new RuntimeException('The Manual Reversal worker could not signal readiness.');
    }

    $deadline = microtime(true) + 45;
    while (! is_file($payload['start_path'])) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('The Manual Reversal worker timed out before release.');
        }

        usleep(10000);
    }

    try {
        $result = app(ManualReversalService::class)->reverse(
            $actor,
            (string) $payload['transaction_id'],
            (string) $payload['reason'],
            (string) $payload['idempotency_key'],
        );

        $output = [
            'ok' => true,
            'connection_id' => $connectionId,
            'replayed' => $result->replayed,
            'reversal_transaction_id' => (string) $result->reversalTransaction->getKey(),
            'reference_number' => $result->reversalTransaction->reference_number,
            'previous_stock' => $result->calculation?->previousStock,
            'resulting_stock' => $result->calculation?->resultingStock ?? $result->inventory->current_stock,
            'exception_class' => null,
        ];
    } catch (Throwable $exception) {
        $output = [
            'ok' => false,
            'connection_id' => $connectionId,
            'replayed' => false,
            'reversal_transaction_id' => null,
            'reference_number' => null,
            'previous_stock' => null,
            'resulting_stock' => null,
            'exception_class' => $exception::class,
        ];
    }

    if (file_put_contents(
        $payload['result_path'],
        json_encode($output, JSON_THROW_ON_ERROR),
        LOCK_EX,
    ) === false) {
        throw new RuntimeException('The Manual Reversal worker could not write its result.');
    }

    expect(true)->toBeTrue();
});
