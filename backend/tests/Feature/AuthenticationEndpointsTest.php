<?php

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

beforeEach(function () {
    Cache::flush();
    DB::beginTransaction();

    Role::query()->firstOrCreate(['role_name' => 'Customer']);
    Role::query()->firstOrCreate(['role_name' => 'Manager']);
});

afterEach(function () {
    DB::rollBack();
});

function createAuthenticationTestUser(array $roleNames = ['Customer'], ?string $password = null): User
{
    $user = new User;
    $user->name = 'Authentication Test User';
    $user->email = 'auth-'.Str::uuid().'@example.test';
    $user->password = Hash::make($password ?? 'authentication-test-password');
    $user->save();
    $user->roles()->attach(
        Role::query()->whereIn('role_name', $roleNames)->pluck('id')
    );

    return $user;
}

function startAuthenticationSpaSession(TestCase $test): string
{
    $response = $test->withHeader('Origin', 'http://localhost:5173')
        ->get('/sanctum/csrf-cookie');
    $response->assertNoContent();

    return $response->getCookie(config('session.cookie'))->getValue();
}

function postAuthenticationRequest(
    TestCase $test,
    string $path,
    array $payload,
    string $sessionId
) {
    return $test->withCredentials()
        ->withCookie(config('session.cookie'), $sessionId)
        ->withHeader('Origin', 'http://localhost:5173')
        ->postJson($path, $payload);
}

function withAuthenticationSession(TestCase $test, string $sessionId): TestCase
{
    return $test->withCredentials()
        ->withCookie(config('session.cookie'), $sessionId)
        ->withHeader('Origin', 'http://localhost:5173');
}

test('valid credentials authenticate the user, regenerate the session, and return a safe profile', function () {
    $password = 'valid-authentication-password';
    $user = createAuthenticationTestUser(password: $password);
    /** @var TestCase $this */
    $initialSessionId = startAuthenticationSpaSession($this);

    $response = postAuthenticationRequest($this, '/api/login', [
        'email' => $user->email,
        'password' => $password,
    ], $initialSessionId);

    $response->assertOk()
        ->assertJsonPath('message', 'Login successful.')
        ->assertJsonPath('data.id', $user->getKey())
        ->assertJsonPath('data.email', $user->email)
        ->assertJsonPath('data.roles', ['Customer'])
        ->assertJsonMissingPath('data.password')
        ->assertJsonMissingPath('data.remember_token')
        ->assertJsonMissingPath('data.session_id');

    $this->assertAuthenticatedAs($user, 'web');

    $regeneratedSession = $response->getCookie(config('session.cookie'));
    expect($regeneratedSession)->not->toBeNull();
    expect($regeneratedSession->getValue())->not->toBe($initialSessionId);
    expect($user->fresh()->roles->pluck('role_name')->all())->toBe(['Customer']);
});

test('incorrect password and unknown email return the same generic authentication failure', function () {
    $user = createAuthenticationTestUser();
    /** @var TestCase $this */
    $sessionId = startAuthenticationSpaSession($this);

    $wrongPassword = postAuthenticationRequest($this, '/api/login', [
        'email' => $user->email,
        'password' => 'incorrect-password',
    ], $sessionId);

    $unknownEmail = postAuthenticationRequest($this, '/api/login', [
        'email' => 'unknown-'.Str::uuid().'@example.test',
        'password' => 'incorrect-password',
    ], $sessionId);

    $wrongPassword->assertUnauthorized()
        ->assertExactJson([
            'error' => [
                'code' => 'UNAUTHENTICATED',
                'message' => 'Invalid email or password.',
            ],
        ]);
    $unknownEmail->assertUnauthorized()
        ->assertExactJson([
            'error' => [
                'code' => 'UNAUTHENTICATED',
                'message' => 'Invalid email or password.',
            ],
        ]);
});

test('login validates required fields and input types', function () {

    /** @var TestCase $this */
    startAuthenticationSpaSession($this);

    $this->withHeader('Origin', 'http://localhost:5173')
        ->postJson('/api/login', [])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['errors' => ['email', 'password']]]);

    $this->withHeader('Origin', 'http://localhost:5173')
        ->postJson('/api/login', ['email' => [], 'password' => 123])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['errors' => ['email', 'password']]]);
});

test('login rejects internal role fields and any other unknown request body field', function () {

    /** @var TestCase $this */
    $user = createAuthenticationTestUser();
    $sessionId = startAuthenticationSpaSession($this);

    $response = postAuthenticationRequest($this, '/api/login', [
        'email' => $user->email,
        'password' => 'authentication-test-password',
        'role' => 'Admin',
        'roles' => ['Admin'],
        'role_id' => 1,
        'unexpected' => true,
    ], $sessionId);

    $response->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonPath('error.message', 'The request is invalid.')
        ->assertJsonStructure([
            'error' => ['errors' => ['role', 'roles', 'role_id', 'unexpected']],
        ]);

    $this->assertGuest('web');
});

test('authenticated user can retrieve a safe profile with current roles', function () {
    /** @var TestCase $this */
    $password = 'valid-authentication-password';
    $user = createAuthenticationTestUser(password: $password);
    $sessionId = startAuthenticationSpaSession($this);
    $login = postAuthenticationRequest($this, '/api/login', [
        'email' => $user->email,
        'password' => $password,
    ], $sessionId);
    $login->assertOk();
    $authenticatedSessionId = $login->getCookie(config('session.cookie'))->getValue();

    withAuthenticationSession($this, $authenticatedSessionId)
        ->getJson('/api/me')
        ->assertOk()
        ->assertJsonPath('data.id', $user->getKey())
        ->assertJsonPath('data.name', $user->name)
        ->assertJsonPath('data.email', $user->email)
        ->assertJsonPath('data.roles', ['Customer'])
        ->assertJsonMissingPath('data.password')
        ->assertJsonMissingPath('data.remember_token')
        ->assertJsonMissingPath('data.session_id');
});

test('unauthenticated requests cannot retrieve the current user', function (string $accept) {
    $this->get('/api/me', ['Accept' => $accept])
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/json')
        ->assertHeaderMissing('Location')
        ->assertExactJson([
            'error' => [
                'code' => 'UNAUTHENTICATED',
                'message' => 'Authentication required.',
            ],
        ]);
})->with(['application/json', 'text/html']);

test('current user roles are reloaded from the database for the existing session', function () {

    /** @var TestCase $this */
    $password = 'valid-authentication-password';
    $user = createAuthenticationTestUser(password: $password);
    $sessionId = startAuthenticationSpaSession($this);
    $login = postAuthenticationRequest($this, '/api/login', [
        'email' => $user->email,
        'password' => $password,
    ], $sessionId);
    $login->assertOk();
    $authenticatedSessionId = $login->getCookie(config('session.cookie'))->getValue();

    $user->roles()->sync([
        Role::query()->where('role_name', 'Manager')->value('id'),
    ]);

    withAuthenticationSession($this, $authenticatedSessionId)
        ->getJson('/api/me')
        ->assertOk()
        ->assertJsonPath('data.roles', ['Manager']);
});

test('authenticated user can log out and the session can no longer access protected routes', function () {

    /** @var TestCase $this */
    $password = 'valid-authentication-password';
    $user = createAuthenticationTestUser(password: $password);
    $sessionId = startAuthenticationSpaSession($this);
    $login = postAuthenticationRequest($this, '/api/login', [
        'email' => $user->email,
        'password' => $password,
    ], $sessionId);
    $login->assertOk();
    $authenticatedSessionId = $login->getCookie(config('session.cookie'))->getValue();

    $logout = postAuthenticationRequest($this, '/api/logout', [], $authenticatedSessionId);
    $logout->assertOk()
        ->assertExactJson(['message' => 'Logout successful.'])
        ->assertDontSee($user->email)
        ->assertDontSee('session_id');

    $invalidatedSessionId = $logout->getCookie(config('session.cookie'))->getValue();
    expect($invalidatedSessionId)->not->toBe($authenticatedSessionId);
    Auth::forgetGuards();

    withAuthenticationSession($this, $invalidatedSessionId)
        ->getJson('/api/me')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

test('unauthenticated user cannot log out', function () {
    $this->postJson('/api/logout')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

test('login throttles repeated failed attempts per normalized email and IP with 429 TOO_MANY_REQUESTS and recovers after window expiry', function () {
    $password = 'valid-rate-limit-password';
    $user = createAuthenticationTestUser(password: $password);
    $otherUser = createAuthenticationTestUser(password: $password);
    /** @var TestCase $this */
    $sessionId = startAuthenticationSpaSession($this);

    // 5 failed attempts (mixing case/whitespace) hit 401
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $submittedEmail = $attempt % 2 === 0 ? '  '.strtoupper($user->email).'  ' : $user->email;
        postAuthenticationRequest($this, '/api/login', [
            'email' => $submittedEmail,
            'password' => 'wrong-password',
        ], $sessionId)->assertUnauthorized();
    }

    // 6th attempt for the same account+IP returns 429 TOO_MANY_REQUESTS with Retry-After header
    $throttled = postAuthenticationRequest($this, '/api/login', [
        'email' => $user->email,
        'password' => $password,
    ], $sessionId);

    $throttled->assertStatus(429)
        ->assertExactJson([
            'error' => [
                'code' => 'TOO_MANY_REQUESTS',
                'message' => 'Too many requests. Please try again later.',
            ],
        ])
        ->assertHeader('Retry-After');
    expect((int) $throttled->headers->get('Retry-After'))->toBeGreaterThanOrEqual(1);

    // A different account sharing the same IP is NOT blocked by the first account's limit
    postAuthenticationRequest($this, '/api/login', [
        'email' => $otherUser->email,
        'password' => $password,
    ], $sessionId)->assertOk();
    Auth::forgetGuards();

    // After the 60-second rolling window expires, legitimate login succeeds again
    $this->travel(61)->seconds();

    postAuthenticationRequest($this, '/api/login', [
        'email' => $user->email,
        'password' => $password,
    ], $sessionId)->assertOk();
});

test('successful logins do not accumulate failed-attempt counts for the email+IP limiter', function () {
    $password = 'valid-repeat-login-password';
    $user = createAuthenticationTestUser(password: $password);
    /** @var TestCase $this */
    $sessionId = startAuthenticationSpaSession($this);

    for ($attempt = 1; $attempt <= 6; $attempt++) {
        $response = postAuthenticationRequest($this, '/api/login', [
            'email' => $user->email,
            'password' => $password,
        ], $sessionId);

        $response->assertOk();
        $sessionId = $response->getCookie(config('session.cookie'))->getValue();
        Auth::forgetGuards();
    }
});

test('login enforces independent IP-level limit of 20 requests per minute with 429 TOO_MANY_REQUESTS', function () {
    /** @var TestCase $this */
    $sessionId = startAuthenticationSpaSession($this);

    for ($attempt = 1; $attempt <= 20; $attempt++) {
        postAuthenticationRequest($this, '/api/login', [
            'email' => "ip-throttle-{$attempt}-".Str::uuid().'@example.test',
            'password' => 'wrong-password',
        ], $sessionId)->assertUnauthorized();
    }

    $throttled = postAuthenticationRequest($this, '/api/login', [
        'email' => 'ip-throttle-21-'.Str::uuid().'@example.test',
        'password' => 'wrong-password',
    ], $sessionId);

    $throttled->assertStatus(429)
        ->assertExactJson([
            'error' => [
                'code' => 'TOO_MANY_REQUESTS',
                'message' => 'Too many requests. Please try again later.',
            ],
        ])
        ->assertHeader('Retry-After');
    expect((int) $throttled->headers->get('Retry-After'))->toBeGreaterThanOrEqual(1);

    // After the 1-minute window expires, requests are accepted again
    $this->travel(61)->seconds();

    postAuthenticationRequest($this, '/api/login', [
        'email' => 'ip-throttle-after-window-'.Str::uuid().'@example.test',
        'password' => 'wrong-password',
    ], $sessionId)->assertUnauthorized();
});

test('existing accounts with passwords shorter than 12 chars or longer than 72 bytes can still authenticate', function (string $legacyPassword) {
    $user = createAuthenticationTestUser(password: $legacyPassword);
    /** @var TestCase $this */
    $sessionId = startAuthenticationSpaSession($this);

    postAuthenticationRequest($this, '/api/login', [
        'email' => $user->email,
        'password' => $legacyPassword,
    ], $sessionId)
        ->assertOk()
        ->assertJsonPath('data.email', $user->email);
})->with([
    'legacy short password (6 chars)' => ['short6'],
    'legacy long password (80 ASCII bytes)' => [str_repeat('x', 80)],
]);
