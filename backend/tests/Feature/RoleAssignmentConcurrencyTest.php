<?php

use App\Models\Role;
use App\Models\User;
use App\Support\RoleSetRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

function createRoleAssignmentConcurrencyTestUser(array $roleNames): User
{
    $user = User::query()->create([
        'name' => 'Role Assignment Concurrency User',
        'email' => 'role-assignment-concurrency-'.Str::uuid().'@example.test',
        'password' => 'role-assignment-concurrency-password',
    ]);

    $roleIds = Role::query()
        ->whereIn('role_name', $roleNames)
        ->orderBy('id')
        ->pluck('id')
        ->all();

    $user->roles()->sync($roleIds);

    return $user;
}

/**
 * @param  list<array{actor: User, target: User, roles: list<string>, worker: string}>  $jobs
 * @return array{results: list<array<string, mixed>>, mutexOrder: list<array<string, mixed>>}
 */
function runRoleAssignmentWorkersBehindMutex(array $jobs, ?Closure $beforeRelease = null): array
{
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'stockflow-role-assignment-'.Str::uuid();

    if (! mkdir($directory, 0700)) {
        throw new RuntimeException('Could not create the concurrency test directory.');
    }

    $startPath = $directory.DIRECTORY_SEPARATOR.'start';
    $mutexOrderPath = $directory.DIRECTORY_SEPARATOR.'mutex-order';
    $paths = [$startPath, $mutexOrderPath];
    $workerPaths = [];
    $processes = [];
    $transactionOpen = false;

    try {
        DB::beginTransaction();
        $transactionOpen = true;

        Role::query()
            ->where('role_name', 'Admin')
            ->lockForUpdate()
            ->firstOrFail();

        foreach ($jobs as $index => $job) {
            $workerPaths[$index] = [
                'ready' => $directory.DIRECTORY_SEPARATOR.'ready-'.$index,
                'attempting' => $directory.DIRECTORY_SEPARATOR.'attempting-'.$index,
                'result' => $directory.DIRECTORY_SEPARATOR.'result-'.$index,
            ];
            $paths = array_merge($paths, array_values($workerPaths[$index]));

            $payload = [
                'actor_id' => $job['actor']->getKey(),
                'target_id' => $job['target']->getKey(),
                'roles' => $job['roles'],
                'worker' => $job['worker'],
                'ready_path' => $workerPaths[$index]['ready'],
                'attempting_path' => $workerPaths[$index]['attempting'],
                'result_path' => $workerPaths[$index]['result'],
                'start_path' => $startPath,
                'mutex_order_path' => $mutexOrderPath,
            ];

            $process = new Process(
                [
                    PHP_BINARY,
                    'artisan',
                    'test',
                    'tests/Feature/RoleAssignmentProcessWorkerTest.php',
                ],
                base_path(),
                [
                    'APP_ENV' => 'testing',
                    'ROLE_ASSIGNMENT_WORKER_PAYLOAD' => base64_encode(
                        json_encode($payload, JSON_THROW_ON_ERROR),
                    ),
                ],
            );
            $process->setTimeout(45);
            $process->start();
            $processes[] = $process;
        }

        $waitForPaths = function (array $pathsToWaitFor) use ($processes): void {
            $deadline = microtime(true) + 30;

            while (count(array_filter($pathsToWaitFor, 'is_file')) !== count($pathsToWaitFor)) {
                foreach ($processes as $process) {
                    if (! $process->isRunning() && ! $process->isSuccessful()) {
                        throw new RuntimeException(
                            'A concurrency worker failed: '.$process->getErrorOutput().$process->getOutput(),
                        );
                    }
                }

                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('Timed out waiting for concurrency workers.');
                }

                usleep(10000);
            }
        };

        $waitForPaths(array_column($workerPaths, 'ready'));

        if (file_put_contents($startPath, 'start', LOCK_EX) === false) {
            throw new RuntimeException('Could not release concurrency workers.');
        }

        $waitForPaths(array_column($workerPaths, 'attempting'));
        usleep(200000);

        foreach ($workerPaths as $workerPath) {
            if (is_file($workerPath['result'])) {
                throw new RuntimeException('A worker completed while the Admin mutex was held.');
            }
        }

        if ($beforeRelease !== null) {
            $beforeRelease();
        }

        DB::commit();
        $transactionOpen = false;

        foreach ($processes as $process) {
            $process->wait();

            if (! $process->isSuccessful()) {
                throw new RuntimeException(
                    'A concurrency worker failed: '.$process->getErrorOutput().$process->getOutput(),
                );
            }
        }

        $results = array_map(
            fn (array $workerPath): array => json_decode(
                file_get_contents($workerPath['result']),
                true,
                flags: JSON_THROW_ON_ERROR,
            ),
            $workerPaths,
        );

        $mutexLines = is_file($mutexOrderPath)
            ? file($mutexOrderPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
            : [];
        $mutexOrder = array_map(
            fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            $mutexLines,
        );

        return [
            'results' => $results,
            'mutexOrder' => $mutexOrder,
        ];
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

        rmdir($directory);
    }
}

function cleanRoleAssignmentConcurrencyUsers(array $users): void
{
    $userIds = array_map(fn (User $user): int|string => $user->getKey(), $users);

    DB::table('user_role')->whereIn('user_id', $userIds)->delete();
    User::query()->whereKey($userIds)->delete();
}

$createdConcurrencyRoleIds = [];

beforeEach(function () use (&$createdConcurrencyRoleIds) {
    $createdConcurrencyRoleIds = [];

    foreach (['Admin', 'Manager', 'Staff', 'Viewer', 'Customer'] as $roleName) {
        $role = Role::query()->firstOrCreate(['role_name' => $roleName]);

        if ($role->wasRecentlyCreated) {
            $createdConcurrencyRoleIds[] = $role->getKey();
        }
    }
});

afterEach(function () use (&$createdConcurrencyRoleIds) {
    if ($createdConcurrencyRoleIds !== []) {
        DB::table('user_role')->whereIn('role_id', $createdConcurrencyRoleIds)->delete();
        Role::query()->whereKey($createdConcurrencyRoleIds)->delete();
    }
});

test('independent same-target replacements serialize and the last serialized replacement determines the final set', function () {
    $actor = createRoleAssignmentConcurrencyTestUser(['Admin']);
    $target = createRoleAssignmentConcurrencyTestUser(['Staff']);
    $users = [$actor, $target];

    try {
        $outcome = runRoleAssignmentWorkersBehindMutex([
            ['actor' => $actor, 'target' => $target, 'roles' => ['Manager'], 'worker' => 'manager'],
            ['actor' => $actor, 'target' => $target, 'roles' => ['Viewer'], 'worker' => 'viewer'],
        ]);

        expect(array_column($outcome['results'], 'status'))->toBe(['success', 'success'])
            ->and(count($outcome['mutexOrder']))->toBe(2);

        $finalRoles = $target->roles()->pluck('role_name')->all();
        $lastSerializedRoles = $outcome['mutexOrder'][1]['roles'];

        expect($finalRoles)->toBe($lastSerializedRoles)
            ->and($finalRoles)->toBeIn([['Manager'], ['Viewer']]);
    } finally {
        cleanRoleAssignmentConcurrencyUsers($users);
    }
});

test('concurrent attempts to remove different Admins cannot leave zero effective Admins', function () {
    $firstAdmin = createRoleAssignmentConcurrencyTestUser(['Admin']);
    $secondAdmin = createRoleAssignmentConcurrencyTestUser(['Admin']);
    $users = [$firstAdmin, $secondAdmin];

    try {
        $outcome = runRoleAssignmentWorkersBehindMutex([
            ['actor' => $firstAdmin, 'target' => $secondAdmin, 'roles' => ['Manager'], 'worker' => 'first'],
            ['actor' => $secondAdmin, 'target' => $firstAdmin, 'roles' => ['Manager'], 'worker' => 'second'],
        ]);

        expect(array_column($outcome['results'], 'status'))->toContain('success')
            ->and(array_column($outcome['results'], 'status'))->toContain('unauthorized')
            ->and(count($outcome['mutexOrder']))->toBe(2);

        $rules = app(RoleSetRules::class);
        $effectiveAdmins = 0;

        foreach ($users as $user) {
            if (in_array('Admin', $rules->effectiveRoleNames($user->roles()->pluck('role_name')->all()), true)) {
                $effectiveAdmins++;
            }
        }

        expect($effectiveAdmins)->toBe(1);
    } finally {
        cleanRoleAssignmentConcurrencyUsers($users);
    }
});

test('an actor demoted while waiting for the mutex is reauthorized from fresh database roles', function () {
    $actor = createRoleAssignmentConcurrencyTestUser(['Admin']);
    $target = createRoleAssignmentConcurrencyTestUser(['Staff']);
    $users = [$actor, $target];

    try {
        $outcome = runRoleAssignmentWorkersBehindMutex(
            [
                ['actor' => $actor, 'target' => $target, 'roles' => ['Manager'], 'worker' => 'stale-actor'],
            ],
            function () use ($actor): void {
                User::query()
                    ->whereKey($actor->getKey())
                    ->lockForUpdate()
                    ->firstOrFail()
                    ->roles()
                    ->sync([Role::query()->where('role_name', 'Manager')->value('id')]);
            },
        );

        expect($outcome['results'][0]['status'])->toBe('unauthorized')
            ->and(count($outcome['mutexOrder']))->toBe(1)
            ->and($target->roles()->pluck('role_name')->all())->toBe(['Staff']);
    } finally {
        cleanRoleAssignmentConcurrencyUsers($users);
    }
});
