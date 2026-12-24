<?php

use App\Models\User;
use App\Services\AccountCountryService;
use App\Services\SavedAddressService;
use Illuminate\Support\Facades\DB;

test('saved address concurrency worker process', function () {
    $encodedPayload = getenv('SAVED_ADDRESS_WORKER_PAYLOAD');

    if (! is_string($encodedPayload) || $encodedPayload === '') {
        $this->markTestSkipped('This test is only run by the Saved Address concurrency tests.');
    }

    $jsonPayload = base64_decode($encodedPayload, true);

    if ($jsonPayload === false) {
        throw new RuntimeException('The Saved Address worker payload is invalid.');
    }

    $payload = json_decode($jsonPayload, true, flags: JSON_THROW_ON_ERROR);
    $connectionId = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;

    if (file_put_contents(
        $payload['ready_path'],
        json_encode(['connection_id' => $connectionId], JSON_THROW_ON_ERROR),
        LOCK_EX,
    ) === false) {
        throw new RuntimeException('The Saved Address worker could not signal readiness.');
    }

    $deadline = microtime(true) + 45;
    while (! is_file($payload['start_path'])) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('The Saved Address worker timed out before release.');
        }

        usleep(10000);
    }

    try {
        /** @var User $user */
        $user = User::query()->findOrFail($payload['user_id']);

        if ($payload['action'] === 'set_default') {
            $address = app(SavedAddressService::class)->setDefault($user, (string) $payload['address_id']);
            $output = [
                'ok' => true,
                'action' => 'set_default',
                'connection_id' => $connectionId,
                'result_id' => (string) $address->getKey(),
                'exception_class' => null,
            ];
        } elseif ($payload['action'] === 'update_country') {
            $defaultAddressId = isset($payload['default_address_id']) && $payload['default_address_id'] !== null
                ? (string) $payload['default_address_id']
                : null;
            $result = app(AccountCountryService::class)->update(
                $user,
                (string) $payload['country'],
                $defaultAddressId,
            );
            $output = [
                'ok' => true,
                'action' => 'update_country',
                'connection_id' => $connectionId,
                'result_country' => $result['user']->account_country,
                'result_default_address_id' => $result['default_address'] !== null
                    ? (string) $result['default_address']->getKey()
                    : null,
                'exception_class' => null,
            ];
        } else {
            throw new InvalidArgumentException('Unsupported worker action.');
        }
    } catch (Throwable $exception) {
        $output = [
            'ok' => false,
            'action' => $payload['action'] ?? null,
            'connection_id' => $connectionId,
            'exception_class' => $exception::class,
        ];
    }

    if (file_put_contents(
        $payload['result_path'],
        json_encode($output, JSON_THROW_ON_ERROR),
        LOCK_EX,
    ) === false) {
        throw new RuntimeException('The Saved Address worker could not write its result.');
    }

    expect(true)->toBeTrue();
});
