<?php

use App\Console\Commands\CreateFirstAdminCommand;
use App\Models\Role;
use App\Models\User;
use App\Services\FirstAdminProvisioningService;
use App\Services\RoleAssignmentService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Process\Process;

beforeEach(function () {
    DB::beginTransaction();

    foreach (['Admin', 'Manager', 'Staff', 'Viewer', 'Customer'] as $roleName) {
        Role::query()->firstOrCreate(['role_name' => $roleName]);
    }
});

afterEach(function () {
    putenv(CreateFirstAdminCommand::PASSWORD_ENV_VAR);
    DB::rollBack();
});

test('stockflow:create-first-admin creates initial Admin via environment variable, never prints password, and refuses subsequent invocation with non-zero exit', function () {
    $secret = 'FirstAdminSecret!2026';
    $email = 'first-admin-'.Str::uuid().'@example.test';
    putenv(CreateFirstAdminCommand::PASSWORD_ENV_VAR.'='.$secret);

    $this->artisan('stockflow:create-first-admin', [
        '--name' => 'Initial System Admin',
        '--email' => $email,
    ])
        ->expectsOutputToContain($email)
        ->doesntExpectOutputToContain($secret)
        ->assertSuccessful();

    $admin = User::query()->where('email', $email)->first();
    expect($admin)->not->toBeNull()
        ->and($admin->account_country)->toBeNull()
        ->and(Hash::check($secret, (string) $admin->password))->toBeTrue()
        ->and($admin->roles()->pluck('role_name')->all())->toBe(['Admin']);

    // Second invocation MUST refuse with non-zero exit code
    $this->artisan('stockflow:create-first-admin', [
        '--name' => 'Second Admin',
        '--email' => 'second-admin-'.Str::uuid().'@example.test',
    ])
        ->expectsOutputToContain('already exists')
        ->doesntExpectOutputToContain($secret)
        ->assertFailed();

    // Existing RoleAssignmentService continues to work cleanly with the provisioned Admin
    $target = new User;
    $target->name = 'New Staff';
    $target->email = 'staff-target-'.Str::uuid().'@example.test';
    $target->password = 'staff-target-password';
    $target->save();

    $assigned = app(RoleAssignmentService::class)->replaceRoles($admin, $target, ['Staff']);
    expect($assigned['roles'])->toBe(['Staff']);
});

test('stockflow:create-first-admin supports hidden interactive prompt and enforces 12-72 byte password bounds', function () {
    $shortPassword = '11bytespass'; // 11 bytes -> rejected
    $longPassword = str_repeat('a', 73); // 73 bytes -> rejected
    $minPassword = '12bytespass!'; // 12 bytes -> accepted

    putenv(CreateFirstAdminCommand::PASSWORD_ENV_VAR.'='.$shortPassword);
    $this->artisan('stockflow:create-first-admin', [
        '--name' => 'Short Pass Admin',
        '--email' => 'short-'.Str::uuid().'@example.test',
    ])->assertFailed();

    putenv(CreateFirstAdminCommand::PASSWORD_ENV_VAR.'='.$longPassword);
    $this->artisan('stockflow:create-first-admin', [
        '--name' => 'Long Pass Admin',
        '--email' => 'long-'.Str::uuid().'@example.test',
    ])->assertFailed();

    // Clear env var and verify interactive hidden prompt path
    putenv(CreateFirstAdminCommand::PASSWORD_ENV_VAR);
    $interactiveEmail = 'interactive-admin-'.Str::uuid().'@example.test';

    $this->artisan('stockflow:create-first-admin')
        ->expectsQuestion('Admin full name', 'Interactive Admin')
        ->expectsQuestion('Admin email address', $interactiveEmail)
        ->expectsQuestion('Admin password (12-72 bytes)', $minPassword)
        ->expectsQuestion('Confirm admin password', $minPassword)
        ->doesntExpectOutputToContain($minPassword)
        ->assertSuccessful();

    $admin = User::query()->where('email', $interactiveEmail)->firstOrFail();
    expect(Hash::check($minPassword, (string) $admin->password))->toBeTrue();
});

test('stockflow:create-first-admin never accepts --password CLI option and works with --password-stdin in an external process', function () {
    // 1. Passing --password must fail with unknown option exception
    expect(fn () => $this->artisan('stockflow:create-first-admin', [
        '--name' => 'CLI Pass Admin',
        '--email' => 'clipass-'.Str::uuid().'@example.test',
        '--password' => 'ShouldNeverBeAccepted123',
    ]))->toThrow(InvalidOptionException::class, 'The "--password" option does not exist.');

    // 2. Verify Admin Role Row Mutex SQL lock order (roles -> users -> user_role) when an existing non-Admin-only/invalid user is present
    $otherUser = new User;
    $otherUser->name = 'Invalid Combo User';
    $otherUser->email = 'combo-'.Str::uuid().'@example.test';
    $otherUser->password = 'combo-password-123';
    $otherUser->save();
    $adminRoleId = Role::query()->where('role_name', 'Admin')->value('id');
    $staffRoleId = Role::query()->where('role_name', 'Staff')->value('id');
    // Invalid role combo (Admin + Staff) yields effective roles [] -> NOT a valid Admin, allows first admin creation while still executing full mutex lock order!
    $otherUser->roles()->sync([$adminRoleId, $staffRoleId]);

    $sqlLog = [];
    DB::listen(function (QueryExecuted $query) use (&$sqlLog): void {
        $sqlLog[] = strtolower($query->sql);
    });

    $created = app(FirstAdminProvisioningService::class)->provision(
        'Mutex Verified Admin',
        'mutex-admin-'.Str::uuid().'@example.test',
        str_repeat('B', 72), // exact 72-byte max boundary
    );

    expect($created->roles()->pluck('role_name')->all())->toBe(['Admin']);

    $roleLockIdx = null;
    $userLockIdx = null;
    $pivotLockIdx = null;
    foreach ($sqlLog as $idx => $sql) {
        if ($roleLockIdx === null && str_contains($sql, 'from `roles`') && str_contains($sql, 'for update')) {
            $roleLockIdx = $idx;
        }
        if ($userLockIdx === null && str_contains($sql, 'from `users`') && str_contains($sql, 'for update')) {
            $userLockIdx = $idx;
        }
        if ($pivotLockIdx === null && str_contains($sql, 'from `user_role`') && str_contains($sql, 'for update')) {
            $pivotLockIdx = $idx;
        }
    }

    expect($roleLockIdx)->not->toBeNull()
        ->and($userLockIdx)->not->toBeNull()
        ->and($pivotLockIdx)->not->toBeNull()
        ->and($roleLockIdx)->toBeLessThan($userLockIdx)
        ->and($userLockIdx)->toBeLessThan($pivotLockIdx);
});

test('stockflow:create-first-admin accepts password via --password-stdin without leaking password in output', function () {
    // Roll back outer transaction temporarily so the child CLI process sees committed stockflow_test state
    DB::rollBack();

    $email = 'stdin-admin-'.Str::uuid().'@example.test';
    $secret = 'StdinSecretPassword!2026';

    try {
        $process = new Process(
            [
                PHP_BINARY,
                'artisan',
                'stockflow:create-first-admin',
                '--name=Stdin Admin',
                '--email='.$email,
                '--password-stdin',
                '--no-interaction',
            ],
            base_path(),
            ['APP_ENV' => 'testing'],
            $secret."\n",
        );
        $process->setTimeout(30);
        $process->run();

        $combinedOutput = $process->getOutput().$process->getErrorOutput();
        expect($process->getExitCode())->toBe(0, $combinedOutput)
            ->and($combinedOutput)->not->toContain($secret)
            ->and($combinedOutput)->toContain($email);

        $created = User::query()->where('email', $email)->first();
        expect($created)->not->toBeNull()
            ->and(Hash::check($secret, (string) $created->password))->toBeTrue()
            ->and($created->roles()->pluck('role_name')->all())->toBe(['Admin']);
    } finally {
        $userIds = DB::table('users')->where('email', $email)->pluck('id')->all();
        if ($userIds !== []) {
            DB::table('user_role')->whereIn('user_id', $userIds)->delete();
            DB::table('users')->whereIn('id', $userIds)->delete();
        }
        DB::beginTransaction();
    }
});
