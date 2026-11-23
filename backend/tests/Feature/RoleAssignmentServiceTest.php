<?php

use App\Models\Role;
use App\Models\User;
use App\Services\RoleAssignmentService;
use App\Support\RoleSetRules;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    DB::beginTransaction();

    Role::query()->upsert(
        [
            ['role_name' => 'Admin'],
            ['role_name' => 'Manager'],
            ['role_name' => 'Staff'],
            ['role_name' => 'Viewer'],
            ['role_name' => 'Customer'],
        ],
        ['role_name'],
        ['role_name'],
    );
});

afterEach(function () {
    DB::rollBack();
});

function createRoleAssignmentServiceTestUser(array $roleNames): User
{
    $user = User::query()->create([
        'name' => 'Role Assignment Test User',
        'email' => 'role-assignment-'.Str::uuid().'@example.test',
        'password' => 'role-assignment-test-password',
    ]);

    $roleIds = Role::query()
        ->whereIn('role_name', $roleNames)
        ->orderBy('id')
        ->pluck('id')
        ->all();

    $user->roles()->sync($roleIds);

    return $user;
}

test('a valid Admin can replace another user role set completely', function () {
    $actor = createRoleAssignmentServiceTestUser(['Admin']);
    $target = createRoleAssignmentServiceTestUser(['Staff']);

    $result = app(RoleAssignmentService::class)->replaceRoles($actor, $target, ['Manager']);

    expect($result)->toBe([
        'id' => $target->getKey(),
        'roles' => ['Manager'],
    ])->and($target->roles()->pluck('role_name')->all())->toBe(['Manager']);
});

test('an empty role set is allowed when another effective Admin remains', function () {
    $actor = createRoleAssignmentServiceTestUser(['Admin']);
    $target = createRoleAssignmentServiceTestUser(['Admin', 'Manager']);

    $result = app(RoleAssignmentService::class)->replaceRoles($actor, $target, []);

    expect($result['roles'])->toBe([])
        ->and($target->roles()->exists())->toBeFalse()
        ->and(app(RoleSetRules::class)->effectiveRoleNames(
            $actor->roles()->pluck('role_name')->all(),
        ))->toContain('Admin');
});

test('an Admin may edit their own roles while retaining Admin', function () {
    $actor = createRoleAssignmentServiceTestUser(['Admin']);

    $result = app(RoleAssignmentService::class)->replaceRoles($actor, $actor, ['Manager', 'Admin']);

    expect($result['roles'])->toBe(['Admin', 'Manager'])
        ->and($actor->roles()->orderBy('role_name')->pluck('role_name')->all())
        ->toContain('Admin', 'Manager');
});

test('a sole Admin cannot remove their own Admin role', function () {
    $actor = createRoleAssignmentServiceTestUser(['Admin']);

    expect(fn () => app(RoleAssignmentService::class)->replaceRoles($actor, $actor, []))
        ->toThrow(AuthorizationException::class);

    expect($actor->roles()->pluck('role_name')->all())->toBe(['Admin']);
});

test('an Admin cannot remove their own Admin role even when another Admin exists', function () {
    $actor = createRoleAssignmentServiceTestUser(['Admin']);
    createRoleAssignmentServiceTestUser(['Admin']);

    expect(fn () => app(RoleAssignmentService::class)->replaceRoles($actor, $actor, ['Manager']))
        ->toThrow(AuthorizationException::class);

    expect($actor->roles()->pluck('role_name')->all())->toBe(['Admin']);
});

test('a valid Admin can explicitly correct another user invalid legacy role set', function () {
    $actor = createRoleAssignmentServiceTestUser(['Admin']);
    $target = createRoleAssignmentServiceTestUser(['Manager', 'Staff']);

    $result = app(RoleAssignmentService::class)->replaceRoles($actor, $target, ['Viewer']);

    expect($result['roles'])->toBe(['Viewer'])
        ->and($target->roles()->pluck('role_name')->all())->toBe(['Viewer']);
});

test('an invalid legacy role set cannot be corrected by targeting oneself', function () {
    $actor = createRoleAssignmentServiceTestUser(['Admin', 'Staff']);

    expect(fn () => app(RoleAssignmentService::class)->replaceRoles($actor, $actor, ['Admin']))
        ->toThrow(AuthorizationException::class);

    expect($actor->roles()->orderBy('role_name')->pluck('role_name')->all())
        ->toBe(['Admin', 'Staff']);
});

test('an invalid stored Admin combination does not authorize role replacement', function () {
    $actor = createRoleAssignmentServiceTestUser(['Admin', 'Staff']);
    $target = createRoleAssignmentServiceTestUser(['Viewer']);

    expect(fn () => app(RoleAssignmentService::class)->replaceRoles($actor, $target, ['Manager']))
        ->toThrow(AuthorizationException::class);

    expect($target->roles()->pluck('role_name')->all())->toBe(['Viewer']);
});

test('actor authorization is rechecked instead of using a cached roles relation', function () {
    $actor = createRoleAssignmentServiceTestUser(['Admin']);
    $target = createRoleAssignmentServiceTestUser(['Staff']);
    $actor->load('roles');
    $actor->roles()->sync([Role::query()->where('role_name', 'Manager')->value('id')]);

    expect(fn () => app(RoleAssignmentService::class)->replaceRoles($actor, $target, ['Viewer']))
        ->toThrow(AuthorizationException::class);

    expect($target->roles()->pluck('role_name')->all())->toBe(['Staff']);
});

test('a missing canonical Admin Role row fails closed', function () {
    $adminRole = Role::query()->where('role_name', 'Admin')->firstOrFail();
    DB::table('user_role')->where('role_id', $adminRole->getKey())->delete();
    $adminRole->delete();

    $actor = createRoleAssignmentServiceTestUser(['Manager']);
    $target = createRoleAssignmentServiceTestUser(['Staff']);

    expect(fn () => app(RoleAssignmentService::class)->replaceRoles($actor, $target, ['Viewer']))
        ->toThrow(LogicException::class, 'The canonical Admin role is missing.');

    expect($target->roles()->pluck('role_name')->all())->toBe(['Staff']);
});

test('a failed transaction after pivot insertion restores the original assignments', function () {
    $actor = createRoleAssignmentServiceTestUser(['Admin']);
    $target = createRoleAssignmentServiceTestUser(['Staff']);
    $injected = false;
    $targetId = $target->getKey();

    DB::listen(function (QueryExecuted $query) use (&$injected, $targetId): void {
        if ($injected || ! str_starts_with(strtolower(ltrim($query->sql)), 'insert into `user_role`')) {
            return;
        }

        foreach ($query->bindings as $binding) {
            if ((string) $binding === (string) $targetId) {
                $injected = true;
                throw new RuntimeException('Injected pivot failure.');
            }
        }
    });

    expect(fn () => app(RoleAssignmentService::class)->replaceRoles($actor, $target, ['Manager']))
        ->toThrow(RuntimeException::class, 'Injected pivot failure.');

    expect($target->roles()->pluck('role_name')->all())->toBe(['Staff']);
});

test('a missing target user fails without changing the existing actor assignment', function () {
    $actor = createRoleAssignmentServiceTestUser(['Admin']);
    $missingTarget = new User;
    $missingTarget->id = PHP_INT_MAX;

    expect(fn () => app(RoleAssignmentService::class)->replaceRoles($actor, $missingTarget, ['Manager']))
        ->toThrow(ModelNotFoundException::class);

    expect($actor->roles()->pluck('role_name')->all())->toBe(['Admin']);
});
