<?php

use App\Models\User;
use App\Services\RoleAssignmentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

test('role assignment worker process', function () {
    $encodedPayload = getenv('ROLE_ASSIGNMENT_WORKER_PAYLOAD');

    if (! is_string($encodedPayload) || $encodedPayload === '') {
        $this->markTestSkipped('This test is only run by the concurrency tests.');
    }

    $jsonPayload = base64_decode($encodedPayload, true);

    if ($jsonPayload === false) {
        throw new RuntimeException('The role assignment worker payload is invalid.');
    }

    $payload = json_decode($jsonPayload, true, flags: JSON_THROW_ON_ERROR);
    $actor = User::query()->with('roles')->findOrFail($payload['actor_id']);
    $target = User::query()->with('roles')->findOrFail($payload['target_id']);

    if (file_put_contents($payload['ready_path'], 'ready', LOCK_EX) === false) {
        throw new RuntimeException('The role assignment worker could not signal readiness.');
    }

    $deadline = microtime(true) + 30;

    while (! is_file($payload['start_path'])) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('The role assignment worker timed out before release.');
        }

        usleep(10000);
    }

    if (file_put_contents($payload['attempting_path'], 'attempting', LOCK_EX) === false) {
        throw new RuntimeException('The role assignment worker could not signal its attempt.');
    }

    $mutexRecorded = false;

    DB::listen(function (QueryExecuted $query) use ($payload, &$mutexRecorded): void {
        $sql = strtolower($query->sql);

        if ($mutexRecorded || ! str_contains($sql, '`roles`') || ! str_contains($sql, 'for update')) {
            return;
        }

        $mutexRecorded = true;
        $entry = [
            'worker' => $payload['worker'],
            'roles' => $payload['roles'],
        ];

        if (file_put_contents(
            $payload['mutex_order_path'],
            json_encode($entry, JSON_THROW_ON_ERROR).PHP_EOL,
            FILE_APPEND | LOCK_EX,
        ) === false) {
            throw new RuntimeException('The role assignment worker could not record its mutex acquisition.');
        }
    });

    try {
        $result = app(RoleAssignmentService::class)->replaceRoles(
            $actor,
            $target,
            $payload['roles'],
        );

        $outcome = [
            'status' => 'success',
            'result' => $result,
        ];
    } catch (AuthorizationException) {
        $outcome = ['status' => 'unauthorized'];
    }

    if (file_put_contents(
        $payload['result_path'],
        json_encode($outcome, JSON_THROW_ON_ERROR),
        LOCK_EX,
    ) === false) {
        throw new RuntimeException('The role assignment worker could not record its result.');
    }
});
