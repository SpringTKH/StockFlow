<?php

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

beforeEach(function () {
    DB::beginTransaction();

    Role::query()->create(['role_name' => 'Customer']);
});

afterEach(function () {
    DB::rollBack();
});

function customerRegistrationPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Test Customer',
        'email' => 'customer-'.Str::uuid().'@example.test',
        'password' => 'customer-registration-test-password',
        'country' => 'MY',
    ], $overrides);
}

function postCustomerRegistration(TestCase $test, array $payload)
{
    return $test
        ->withHeader('Origin', 'http://localhost:5173')
        ->postJson('/api/register', $payload);
}

test('a customer can register and receives a hashed password, the Customer role, and an authenticated session', function () {
    $csrfResponse = $this->withHeader('Origin', 'http://localhost:5173')
        ->get('/sanctum/csrf-cookie');
    $csrfResponse->assertNoContent();

    $sessionCookieName = config('session.cookie');
    $initialSessionCookie = $csrfResponse->getCookie($sessionCookieName);
    expect($initialSessionCookie)->not->toBeNull();

    $payload = customerRegistrationPayload();
    $response = $this->withCredentials()
        ->withCookie($sessionCookieName, $initialSessionCookie->getValue())
        ->withHeader('Origin', 'http://localhost:5173')
        ->postJson('/api/register', $payload);

    $response->assertCreated()
        ->assertJsonPath('message', 'Registration successful.')
        ->assertJsonPath('data.name', $payload['name'])
        ->assertJsonPath('data.email', $payload['email'])
        ->assertJsonPath('data.account_country', 'MY')
        ->assertJsonPath('data.default_currency', 'MYR')
        ->assertJsonPath('data.roles', ['Customer'])
        ->assertJsonMissingPath('data.password')
        ->assertJsonMissingPath('data.remember_token')
        ->assertJsonMissingPath('data.session_id');

    $user = User::query()->where('email', $payload['email'])->firstOrFail();
    expect($user->password)->not->toBe($payload['password']);
    expect(Hash::check($payload['password'], $user->password))->toBeTrue();
    expect($user->roles->pluck('role_name')->all())->toBe(['Customer']);
    expect(DB::table('user_role')->where('user_id', $user->getKey())->count())->toBe(1);

    $this->assertAuthenticatedAs($user, 'web');

    $newSessionCookie = $response->getCookie($sessionCookieName);
    expect($newSessionCookie)->not->toBeNull();
    expect($newSessionCookie->getValue())->not->toBe($initialSessionCookie->getValue());
});

test('duplicate email is rejected without creating another user or role assignment', function () {
    $payload = customerRegistrationPayload();
    $existingUser = new User;
    $existingUser->name = 'Existing Customer';
    $existingUser->email = $payload['email'];
    $existingUser->password = 'existing-password';
    $existingUser->save();

    /** @var TestCase $this */
    $response = postCustomerRegistration($this, $payload);

    $response->assertStatus(409)
        ->assertJsonPath('error.code', 'CONFLICT')
        ->assertJsonPath('error.message', 'An account with this email already exists.');

    expect(User::query()->where('email', $payload['email'])->count())->toBe(1);
    expect(DB::table('user_role')->where('user_id', $existingUser->getKey())->exists())->toBeFalse();
});

test('required registration fields are validated', function () {
    /** @var TestCase $this */
    postCustomerRegistration($this, [])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure([
            'error' => ['errors' => ['name', 'email', 'password', 'country']],
        ]);
});

test('unsupported account country is rejected', function () {
    /** @var TestCase $this */
    postCustomerRegistration($this, customerRegistrationPayload(['country' => 'GB']))
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['errors' => ['country']]]);
});

test('registration rejects internal role fields and creates no user or role assignment', function () {
    $payload = customerRegistrationPayload([
        'role' => 'Admin',
        'roles' => ['Admin', 'Manager'],
        'role_id' => 1,
        'account_country' => 'US',
    ]);
    $usersBefore = User::query()->count();
    $assignmentsBefore = DB::table('user_role')->count();

    /** @var TestCase $this */
    $response = postCustomerRegistration($this, $payload);

    $response->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonPath('error.message', 'The request is invalid.')
        ->assertJsonStructure([
            'error' => ['errors' => ['role', 'roles', 'role_id', 'account_country']],
        ]);

    expect(User::query()->count())->toBe($usersBefore)
        ->and(DB::table('user_role')->count())->toBe($assignmentsBefore)
        ->and(User::query()->where('email', $payload['email'])->exists())->toBeFalse();
});

test('a newly registered customer cannot assign roles or manage categories', function () {
    $payload = customerRegistrationPayload();
    /** @var TestCase $this */
    postCustomerRegistration($this, $payload)->assertCreated();
    $user = User::query()->where('email', $payload['email'])->firstOrFail();

    $this->putJson("/api/users/{$user->getKey()}/roles", ['roles' => ['Admin']])
        ->assertForbidden();
    $this->postJson('/api/categories', ['name' => 'Forbidden registration category'])
        ->assertForbidden();

    expect($user->fresh()->roles()->pluck('role_name')->all())->toBe(['Customer']);
    $this->assertDatabaseMissing('categories', ['name' => 'Forbidden registration category']);
});

test('registration fails safely without creating a user when the Customer role is missing', function () {
    Role::query()->where('role_name', 'Customer')->delete();
    $payload = customerRegistrationPayload();
    $usersBefore = User::query()->count();
    $assignmentsBefore = DB::table('user_role')->count();

    /** @var TestCase $this */
    postCustomerRegistration($this, $payload)
        ->assertServiceUnavailable()
        ->assertJsonPath('error.code', 'INTERNAL_ERROR')
        ->assertJsonPath('error.message', 'Registration is temporarily unavailable.')
        ->assertDontSee('Customer role');

    expect(User::query()->count())->toBe($usersBefore);
    expect(DB::table('user_role')->count())->toBe($assignmentsBefore);
});

test('supported countries derive the matching default currency', function (string $country, string $currency) {
    $payload = customerRegistrationPayload(['country' => $country]);

    /** @var TestCase $this */
    postCustomerRegistration($this, $payload)
        ->assertCreated()
        ->assertJsonPath('data.account_country', $country)
        ->assertJsonPath('data.default_currency', $currency);
})->with([
    ['MY', 'MYR'],
    ['SG', 'SGD'],
    ['US', 'USD'],
]);
