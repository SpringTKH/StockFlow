<?php

use App\Exceptions\AddressCountryMismatchException;
use App\Models\SavedAddress;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * @param  list<array<string, mixed>>  $jobs
 * @return list<array<string, mixed>>
 */
function runSavedAddressConcurrencyWorkers(array $jobs, int $lockedUserId): array
{
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'stockflow-saved-addr-'.Str::uuid();

    if (! mkdir($directory, 0700)) {
        throw new RuntimeException('Could not create the Saved Address concurrency test directory.');
    }

    $startPath = $directory.DIRECTORY_SEPARATOR.'start';
    $paths = [$startPath];
    $workerPaths = [];
    $processes = [];
    $transactionOpen = false;

    try {
        DB::beginTransaction();
        $transactionOpen = true;

        User::query()->whereKey($lockedUserId)->lockForUpdate()->firstOrFail();

        foreach ($jobs as $index => $job) {
            $workerPaths[$index] = [
                'ready' => $directory.DIRECTORY_SEPARATOR.'ready-'.$index,
                'result' => $directory.DIRECTORY_SEPARATOR.'result-'.$index,
            ];
            $paths = array_merge($paths, array_values($workerPaths[$index]));

            $payload = array_merge($job, [
                'user_id' => $lockedUserId,
                'ready_path' => $workerPaths[$index]['ready'],
                'result_path' => $workerPaths[$index]['result'],
                'start_path' => $startPath,
            ]);

            $process = new Process(
                [
                    PHP_BINARY,
                    'artisan',
                    'test',
                    'tests/Feature/SavedAddressProcessWorkerTest.php',
                ],
                base_path(),
                [
                    'APP_ENV' => 'testing',
                    'SAVED_ADDRESS_WORKER_PAYLOAD' => base64_encode(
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
                        'A Saved Address worker failed: '.$process->getErrorOutput().$process->getOutput(),
                    );
                }
            }

            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Timed out waiting for Saved Address workers.');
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
            throw new RuntimeException('Could not release Saved Address workers.');
        }

        $placeholders = implode(', ', array_fill(0, count($workerConnectionIds), '?'));
        $lockWaitDeadline = microtime(true) + 15;

        while (true) {
            foreach ($processes as $process) {
                if (! $process->isRunning() && ! $process->isSuccessful()) {
                    throw new RuntimeException(
                        'A worker failed while waiting for the User lock: '.$process->getErrorOutput().$process->getOutput(),
                    );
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
                    && str_contains($info, 'from `users`')
                    && str_contains($info, 'for update')) {
                    $blockedCount++;
                }
            }

            if ($blockedCount === count($workerConnectionIds)) {
                break;
            }

            if (microtime(true) >= $lockWaitDeadline) {
                throw new RuntimeException('Timed out waiting for workers to reach the MySQL users FOR UPDATE lock.');
            }

            usleep(10000);
        }

        DB::commit();
        $transactionOpen = false;

        foreach ($processes as $process) {
            $process->wait();

            if (! $process->isSuccessful()) {
                throw new RuntimeException(
                    'A Saved Address worker failed: '.$process->getErrorOutput().$process->getOutput(),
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

function createSavedAddressConcurrencyFixture(): array
{
    $customer = new User;
    $customer->name = 'Saved Address Concurrency Customer';
    $customer->email = 'saved-addr-conc-'.Str::uuid().'@example.test';
    $customer->password = 'saved-addr-conc-password';
    $customer->account_country = 'MY';
    $customer->save();

    $createAddr = static function (string $country, bool $isDefault, string $label) use ($customer): int {
        $addr = new SavedAddress;
        $addr->user_id = $customer->getKey();
        $addr->recipient_full_name = $label;
        $addr->contact_phone_number = '+60 12-111 1111';
        $addr->address_line_1 = '1 '.$label.' Street';
        $addr->address_line_2 = null;
        $addr->city_or_town = $country === 'SG' ? 'Singapore' : ($country === 'US' ? 'Austin' : 'Kuala Lumpur');
        $addr->state_or_province = $country === 'SG' ? 'Central' : ($country === 'US' ? 'Texas' : 'WP');
        $addr->postal_code = '50000';
        $addr->country = $country;
        $addr->is_default = $isDefault;
        $addr->save();

        return (int) $addr->getKey();
    };

    return [
        'user_id' => (int) $customer->getKey(),
        'my1_id' => $createAddr('MY', true, 'MY One'),
        'my2_id' => $createAddr('MY', false, 'MY Two'),
        'sg_id' => $createAddr('SG', false, 'SG Office'),
        'us_id' => $createAddr('US', false, 'US Warehouse'),
    ];
}

function cleanSavedAddressConcurrencyFixture(array $fixture): void
{
    DB::table('saved_addresses')->where('user_id', $fixture['user_id'])->delete();
    DB::table('users')->where('id', $fixture['user_id'])->delete();
}

test('two concurrent setDefault calls serialize on users lock and leave exactly one default address', function () {
    $fixture = createSavedAddressConcurrencyFixture();

    try {
        $results = runSavedAddressConcurrencyWorkers(
            [
                ['action' => 'set_default', 'address_id' => $fixture['my1_id']],
                ['action' => 'set_default', 'address_id' => $fixture['my2_id']],
            ],
            $fixture['user_id'],
        );

        expect($results)->toHaveCount(2)
            ->and($results[0]['ok'])->toBeTrue()
            ->and($results[1]['ok'])->toBeTrue();

        $defaults = SavedAddress::query()
            ->where('user_id', $fixture['user_id'])
            ->where('is_default', true)
            ->pluck('id')
            ->all();

        expect($defaults)->toHaveCount(1)
            ->and(in_array($defaults[0], [$fixture['my1_id'], $fixture['my2_id']], true))->toBeTrue();
    } finally {
        cleanSavedAddressConcurrencyFixture($fixture);
    }
});

test('concurrent setDefault (MY) and atomic country transition (MY to SG with SG default) preserve country/default invariant', function () {
    $fixture = createSavedAddressConcurrencyFixture();

    try {
        $results = runSavedAddressConcurrencyWorkers(
            [
                ['action' => 'set_default', 'address_id' => $fixture['my2_id']],
                ['action' => 'update_country', 'country' => 'SG', 'default_address_id' => $fixture['sg_id']],
            ],
            $fixture['user_id'],
        );

        $countryResult = $results[1];
        $setDefaultResult = $results[0];

        // Country transition MUST always succeed regardless of serialization order.
        expect($countryResult['ok'])->toBeTrue()
            ->and($countryResult['result_country'])->toBe('SG');

        // setDefault(MY) either ran before transition (succeeded, then atomically replaced by SG)
        // or ran after transition (rejected with AddressCountryMismatchException).
        if (! $setDefaultResult['ok']) {
            expect($setDefaultResult['exception_class'])->toBe(AddressCountryMismatchException::class);
        }

        $user = User::query()->findOrFail($fixture['user_id']);
        $defaults = SavedAddress::query()
            ->where('user_id', $fixture['user_id'])
            ->where('is_default', true)
            ->get();

        expect($user->account_country)->toBe('SG')
            ->and($defaults)->toHaveCount(1)
            ->and((int) $defaults->first()->getKey())->toBe($fixture['sg_id'])
            ->and($defaults->first()->country)->toBe('SG');
    } finally {
        cleanSavedAddressConcurrencyFixture($fixture);
    }
});

test('two concurrent atomic country transitions (MY to SG and MY to US) serialize cleanly with matching final country and single default', function () {
    $fixture = createSavedAddressConcurrencyFixture();

    try {
        $results = runSavedAddressConcurrencyWorkers(
            [
                ['action' => 'update_country', 'country' => 'SG', 'default_address_id' => $fixture['sg_id']],
                ['action' => 'update_country', 'country' => 'US', 'default_address_id' => $fixture['us_id']],
            ],
            $fixture['user_id'],
        );

        expect($results)->toHaveCount(2)
            ->and($results[0]['ok'])->toBeTrue()
            ->and($results[1]['ok'])->toBeTrue();

        $user = User::query()->findOrFail($fixture['user_id']);
        $defaults = SavedAddress::query()
            ->where('user_id', $fixture['user_id'])
            ->where('is_default', true)
            ->get();

        expect(in_array($user->account_country, ['SG', 'US'], true))->toBeTrue()
            ->and($defaults)->toHaveCount(1)
            ->and($defaults->first()->country)->toBe($user->account_country);
    } finally {
        cleanSavedAddressConcurrencyFixture($fixture);
    }
});
