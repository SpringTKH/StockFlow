<?php

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

beforeEach(function () {
    Cache::flush();
    DB::beginTransaction();

    Role::query()->firstOrCreate(['role_name' => 'Customer']);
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

test('registration throttles excessive attempts per IP at 5 requests per minute with 429 TOO_MANY_REQUESTS and recovers after window expiry', function () {
    /** @var TestCase $this */
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        postCustomerRegistration($this, customerRegistrationPayload())->assertCreated();
    }

    $throttled = postCustomerRegistration($this, customerRegistrationPayload());

    $throttled->assertStatus(429)
        ->assertExactJson([
            'error' => [
                'code' => 'TOO_MANY_REQUESTS',
                'message' => 'Too many requests. Please try again later.',
            ],
        ])
        ->assertHeader('Retry-After');
    expect((int) $throttled->headers->get('Retry-After'))->toBeGreaterThanOrEqual(1);

    $this->travel(61)->seconds();

    postCustomerRegistration($this, customerRegistrationPayload())->assertCreated();
});

test('registration accepts valid passwords at 12-character minimum and 72-byte UTF-8 maximum without forced character classes', function (string $password) {
    /** @var TestCase $this */
    $payload = customerRegistrationPayload(['password' => $password]);

    postCustomerRegistration($this, $payload)->assertCreated();

    $user = User::query()->where('email', $payload['email'])->firstOrFail();
    expect(Hash::check($password, $user->password))->toBeTrue();
})->with([
    'exactly 12 lowercase ASCII chars' => ['abcdefghijkl'],
    'exactly 72 ASCII bytes' => [str_repeat('a', 72)],
    'exactly 72 UTF-8 bytes using 3-byte chars (24 chars)' => [str_repeat('中', 24)],
    'exactly 72 UTF-8 bytes using 4-byte emoji (18 chars)' => [str_repeat('😀', 18)],
]);

test('registration rejects passwords shorter than 12 characters or longer than 72 UTF-8 bytes', function (string $password) {
    /** @var TestCase $this */
    $payload = customerRegistrationPayload(['password' => $password]);

    postCustomerRegistration($this, $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['errors' => ['password']]]);

    $this->assertDatabaseMissing('users', ['email' => $payload['email']]);
})->with([
    '11 ASCII chars (below minimum)' => ['abcdefghijk'],
    '11 multi-byte chars (33 bytes, below 12-char minimum)' => [str_repeat('中', 11)],
    '73 ASCII bytes (above 72-byte max)' => [str_repeat('a', 73)],
    '25 3-byte UTF-8 chars (75 bytes, above 72-byte max)' => [str_repeat('中', 25)],
    '19 4-byte UTF-8 emoji (76 bytes, above 72-byte max)' => [str_repeat('😀', 19)],
]);
