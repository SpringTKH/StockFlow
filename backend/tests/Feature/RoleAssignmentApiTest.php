<?php

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

beforeEach(function () {
    DB::beginTransaction();

    foreach (['Admin', 'Manager', 'Staff', 'Viewer', 'Customer'] as $roleName) {
        Role::query()->firstOrCreate(['role_name' => $roleName]);
    }
});

afterEach(function () {
    DB::rollBack();
});

function createRoleAssignmentApiTestUser(array $roleNames): User
{
    $user = User::query()->create([
        'name' => 'Role Assignment API User',
        'email' => 'role-assignment-api-'.Str::uuid().'@example.test',
        'password' => 'role-assignment-api-password',
    ]);

    $roleIds = Role::query()
        ->whereIn('role_name', $roleNames)
        ->orderBy('id')
        ->pluck('id')
        ->all();

    $user->roles()->sync($roleIds);

    return $user;
}

function replaceRoleAssignmentApiRoles(
    TestCase $test,
    User $actor,
    int|string $targetId,
    array $payload,
) {
    return $test->actingAs($actor, 'web')
        ->putJson("/api/users/{$targetId}/roles", $payload);
}

test('an authorized Admin replaces the complete role set and receives only the direct result object', function () {
    $actor = createRoleAssignmentApiTestUser(['Admin']);
    $target = createRoleAssignmentApiTestUser(['Staff']);

    /** @var TestCase $this */
    replaceRoleAssignmentApiRoles($this, $actor, $target->getKey(), [
        'roles' => ['Manager', 'Admin'],
    ])->assertOk()
        ->assertExactJson([
            'id' => $target->getKey(),
            'roles' => ['Admin', 'Manager'],
        ]);

    expect($target->fresh()->roles()->pluck('role_name')->all())->toBe(['Admin', 'Manager']);
});

test('an unauthenticated request is rejected with the common error envelope', function () {
    $target = createRoleAssignmentApiTestUser(['Staff']);

    $this->putJson("/api/users/{$target->getKey()}/roles", ['roles' => ['Manager']])
        ->assertUnauthorized()
        ->assertExactJson([
            'error' => [
                'code' => 'UNAUTHENTICATED',
                'message' => 'Authentication required.',
            ],
        ]);
});

test('non-Admin roles receive 403 when replacing roles and leave assignments unchanged', function (
    string $roleName,
) {
    $actor = createRoleAssignmentApiTestUser([$roleName]);
    $target = createRoleAssignmentApiTestUser(['Staff']);

    /** @var TestCase $this */
    replaceRoleAssignmentApiRoles($this, $actor, $target->getKey(), ['roles' => ['Viewer']])
        ->assertForbidden()->assertExactJson([
            'error' => [
                'code' => 'FORBIDDEN',
                'message' => 'Forbidden.',
            ],
        ]);

    expect($target->fresh()->roles()->pluck('role_name')->all())->toBe(['Staff']);
})->with([
    'Manager' => ['Manager'],
    'Staff' => ['Staff'],
    'Viewer' => ['Viewer'],
    'Customer' => ['Customer'],
]);

test('an invalid role set cannot replace another user roles', function () {
    $actor = createRoleAssignmentApiTestUser(['Admin', 'Staff']);
    $target = createRoleAssignmentApiTestUser(['Manager']);

    /** @var TestCase $this */
    replaceRoleAssignmentApiRoles($this, $actor, $target->getKey(), ['roles' => ['Viewer']])
        ->assertForbidden();

    expect($target->fresh()->roles()->pluck('role_name')->all())->toBe(['Manager']);
});

test('an Admin may change their own non-Admin roles while retaining Admin and keep the session', function () {
    $actor = createRoleAssignmentApiTestUser(['Admin']);

    /** @var TestCase $this */
    replaceRoleAssignmentApiRoles($this, $actor, $actor->getKey(), [
        'roles' => ['Manager', 'Admin'],
    ])->assertOk()
        ->assertExactJson([
            'id' => $actor->getKey(),
            'roles' => ['Admin', 'Manager'],
        ]);

    $this->assertAuthenticatedAs($actor, 'web');
    $this->getJson('/api/me')
        ->assertOk()
        ->assertJsonPath('data.roles', ['Admin', 'Manager']);
});

test('an Admin cannot remove their own Admin role and the assignments remain unchanged', function () {
    $actor = createRoleAssignmentApiTestUser(['Admin']);

    /** @var TestCase $this */
    replaceRoleAssignmentApiRoles($this, $actor, $actor->getKey(), [
        'roles' => ['Manager'],
    ])->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    expect($actor->fresh()->roles()->pluck('role_name')->all())->toBe(['Admin']);
});

test('legacy role correction succeeds only for another user through complete replacement', function () {
    $actor = createRoleAssignmentApiTestUser(['Admin']);
    $target = createRoleAssignmentApiTestUser(['Manager', 'Staff']);

    /** @var TestCase $this */
    replaceRoleAssignmentApiRoles($this, $actor, $target->getKey(), ['roles' => ['Viewer']])
        ->assertOk()
        ->assertExactJson([
            'id' => $target->getKey(),
            'roles' => ['Viewer'],
        ]);

    expect($target->fresh()->roles()->pluck('role_name')->all())->toBe(['Viewer']);
});

test('an invalid legacy correction preserves the existing pivot assignments', function () {
    $actor = createRoleAssignmentApiTestUser(['Admin']);
    $target = createRoleAssignmentApiTestUser(['Manager', 'Staff']);
    $originalAssignments = DB::table('user_role')
        ->where('user_id', $target->getKey())
        ->orderBy('role_id')
        ->pluck('role_id')
        ->all();

    /** @var TestCase $this */
    replaceRoleAssignmentApiRoles($this, $actor, $target->getKey(), [
        'roles' => ['Staff', 'Viewer'],
    ])->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');

    expect(DB::table('user_role')
        ->where('user_id', $target->getKey())
        ->orderBy('role_id')
        ->pluck('role_id')
        ->all())->toBe($originalAssignments);
});

test('legacy role correction cannot target the actor', function () {
    $actor = createRoleAssignmentApiTestUser(['Admin', 'Staff']);

    /** @var TestCase $this */
    replaceRoleAssignmentApiRoles($this, $actor, $actor->getKey(), ['roles' => ['Admin']])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    expect($actor->fresh()->roles()->orderBy('role_name')->pluck('role_name')->all())
        ->toBe(['Admin', 'Staff']);
});

test('an empty complete role set is accepted when an Admin remains', function () {
    $actor = createRoleAssignmentApiTestUser(['Admin']);
    $target = createRoleAssignmentApiTestUser(['Staff']);

    /** @var TestCase $this */
    replaceRoleAssignmentApiRoles($this, $actor, $target->getKey(), ['roles' => []])
        ->assertOk()
        ->assertExactJson([
            'id' => $target->getKey(),
            'roles' => [],
        ]);

    expect($target->fresh()->roles()->exists())->toBeFalse();
});

test('missing and non-array roles are rejected with field errors', function () {
    $actor = createRoleAssignmentApiTestUser(['Admin']);
    $target = createRoleAssignmentApiTestUser(['Staff']);

    /** @var TestCase $this */
    foreach ([[], ['roles' => 'Manager']] as $payload) {
        $response = replaceRoleAssignmentApiRoles($this, $actor, $target->getKey(), $payload);

        $response->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
        expect($response->json('error.errors'))->toHaveKey('roles');
    }
});

test('duplicate and unknown role names are rejected', function () {

    /** @var TestCase $this */
    $actor = createRoleAssignmentApiTestUser(['Admin']);
    $target = createRoleAssignmentApiTestUser(['Staff']);

    foreach ([['Manager', 'Manager'], ['NotARole']] as $roles) {
        $response = replaceRoleAssignmentApiRoles($this, $actor, $target->getKey(), [
            'roles' => $roles,
        ]);

        $response->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
        expect($response->json('error.errors'))->not->toBeEmpty();
    }

    expect($target->fresh()->roles()->pluck('role_name')->all())->toBe(['Staff']);
});

test('prohibited and unapproved combinations are rejected', function (array $roles) {
    $actor = createRoleAssignmentApiTestUser(['Admin']);
    $target = createRoleAssignmentApiTestUser(['Viewer']);

    /** @var TestCase $this */
    $response = replaceRoleAssignmentApiRoles($this, $actor, $target->getKey(), [
        'roles' => $roles,
    ]);

    $response->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');
    expect($response->json('error.errors'))->toHaveKey('roles');
    expect($target->fresh()->roles()->pluck('role_name')->all())->toBe(['Viewer']);
})->with([
    'Staff and Viewer' => [['Staff', 'Viewer']],
    'Customer and internal role' => [['Customer', 'Admin']],
    'unapproved Manager and Staff' => [['Manager', 'Staff']],
]);

test('unknown top-level request fields are rejected', function () {
    $actor = createRoleAssignmentApiTestUser(['Admin']);
    $target = createRoleAssignmentApiTestUser(['Staff']);

    /** @var TestCase $this */
    $response = replaceRoleAssignmentApiRoles($this, $actor, $target->getKey(), [
        'roles' => ['Viewer'],
        'admin' => true,
    ]);

    $response->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');
    expect($response->json('error.errors'))->toHaveKey('admin');
    expect($target->fresh()->roles()->pluck('role_name')->all())->toBe(['Staff']);
});

test('malformed and nonexistent target IDs return the same generic 404 envelope', function () {
    $actor = createRoleAssignmentApiTestUser(['Admin']);

    /** @var TestCase $this */
    $malformed = replaceRoleAssignmentApiRoles($this, $actor, 'not-a-user', [
        'roles' => ['Manager'],
    ]);
    $nonexistent = replaceRoleAssignmentApiRoles($this, $actor, '99999999', [
        'roles' => ['Manager'],
    ]);

    $expected = [
        'error' => [
            'code' => 'NOT_FOUND',
            'message' => 'The requested user was not found.',
        ],
    ];

    $malformed->assertNotFound()->assertExactJson($expected);
    $nonexistent->assertNotFound()->assertExactJson($expected);
});

test('non-Admin roles receive identical 403 FORBIDDEN for both existing and nonexistent target user IDs', function (array $roles) {
    $actor = createRoleAssignmentApiTestUser($roles);
    $existingTarget = createRoleAssignmentApiTestUser(['Staff']);

    $expectedForbidden = [
        'error' => [
            'code' => 'FORBIDDEN',
            'message' => 'Forbidden.',
        ],
    ];

    /** @var TestCase $this */
    replaceRoleAssignmentApiRoles($this, $actor, $existingTarget->getKey(), ['roles' => ['Viewer']])
        ->assertForbidden()
        ->assertExactJson($expectedForbidden);

    replaceRoleAssignmentApiRoles($this, $actor, 99999999, ['roles' => ['Viewer']])
        ->assertForbidden()
        ->assertExactJson($expectedForbidden);
})->with([
    'Manager' => [['Manager']],
    'Staff' => [['Staff']],
    'Viewer' => [['Viewer']],
    'Customer' => [['Customer']],
    'Empty role set' => [[]],
]);
