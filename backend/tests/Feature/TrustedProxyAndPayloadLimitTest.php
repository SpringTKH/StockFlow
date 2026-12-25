<?php

use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Cache::flush();
    config()->set('trustedproxy.proxies', []);
});

test('default trusted proxy configuration does not trust forwarded client IP or HTTPS scheme', function () {
    Route::get('/api/_test/proxy-inspect', static function (Request $request) {
        return response()->json([
            'ip' => $request->ip(),
            'scheme' => $request->getScheme(),
            'secure' => $request->isSecure(),
        ]);
    });

    $response = $this->withServerVariables([
        'REMOTE_ADDR' => '172.18.0.2',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.42',
        'HTTP_X_FORWARDED_PROTO' => 'https',
    ])->getJson('/api/_test/proxy-inspect');

    $response->assertOk()->assertExactJson([
        'ip' => '172.18.0.2',
        'scheme' => 'http',
        'secure' => false,
    ]);
});

test('trusted proxy exact IP and CIDR range preserve client IP and HTTPS scheme', function (array $trustedProxies, string $remoteAddr) {
    config()->set('trustedproxy.proxies', $trustedProxies);

    Route::get('/api/_test/proxy-inspect', static function (Request $request) {
        return response()->json([
            'ip' => $request->ip(),
            'scheme' => $request->getScheme(),
            'secure' => $request->isSecure(),
        ]);
    });

    $response = $this->withServerVariables([
        'REMOTE_ADDR' => $remoteAddr,
        'HTTP_X_FORWARDED_FOR' => '203.0.113.77',
        'HTTP_X_FORWARDED_PROTO' => 'https',
    ])->getJson('/api/_test/proxy-inspect');

    $response->assertOk()->assertExactJson([
        'ip' => '203.0.113.77',
        'scheme' => 'https',
        'secure' => true,
    ]);
})->with([
    'exact proxy IP' => [['172.18.0.2'], '172.18.0.2'],
    'CIDR proxy subnet' => [['172.18.0.0/16'], '172.18.0.99'],
]);

test('untrusted proxy outside configured CIDR cannot spoof client IP or HTTPS scheme', function () {
    config()->set('trustedproxy.proxies', ['172.18.0.0/16']);

    Route::get('/api/_test/proxy-inspect', static function (Request $request) {
        return response()->json([
            'ip' => $request->ip(),
            'scheme' => $request->getScheme(),
            'secure' => $request->isSecure(),
        ]);
    });

    $response = $this->withServerVariables([
        'REMOTE_ADDR' => '198.51.100.9',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.77',
        'HTTP_X_FORWARDED_PROTO' => 'https',
    ])->getJson('/api/_test/proxy-inspect');

    $response->assertOk()->assertExactJson([
        'ip' => '198.51.100.9',
        'scheme' => 'http',
        'secure' => false,
    ]);
});

test('registration rate limiter keys by real client IP behind trusted proxy and resists untrusted X-Forwarded-For spoofing', function () {
    config()->set('trustedproxy.proxies', ['172.18.0.0/16']);

    // Client A behind trusted proxy hits 5/min limit (invalid payload returns 422 before hitting DB writes).
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->withServerVariables([
            'REMOTE_ADDR' => '172.18.0.10',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.10',
        ])->postJson('/api/register', [])->assertStatus(422);
    }

    // 6th attempt from Client A is rate-limited.
    $this->withServerVariables([
        'REMOTE_ADDR' => '172.18.0.10',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.10',
    ])->postJson('/api/register', [])
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'TOO_MANY_REQUESTS');

    // Client B behind the same trusted proxy has its own independent rate-limit bucket.
    $this->withServerVariables([
        'REMOTE_ADDR' => '172.18.0.10',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.11',
    ])->postJson('/api/register', [])->assertStatus(422);

    // Untrusted attacker rotating spoofed X-Forwarded-For headers cannot bypass the 5/min limit.
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->withServerVariables([
            'REMOTE_ADDR' => '198.51.100.50',
            'HTTP_X_FORWARDED_FOR' => "203.0.113.{$attempt}",
        ])->postJson('/api/register', [])->assertStatus(422);
    }

    $this->withServerVariables([
        'REMOTE_ADDR' => '198.51.100.50',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.99',
    ])->postJson('/api/register', [])
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'TOO_MANY_REQUESTS');
});

test('PostTooLargeException on API routes returns HTTP 413 PAYLOAD_TOO_LARGE without internal details', function () {
    Route::post('/api/_test/too-large', static function () {
        throw new PostTooLargeException('Internal php.ini post_max_size=4M exceeded at /var/www/html');
    });

    $response = $this->postJson('/api/_test/too-large', []);

    $response->assertStatus(413)
        ->assertExactJson([
            'error' => [
                'code' => 'PAYLOAD_TOO_LARGE',
                'message' => 'The request payload is too large.',
            ],
        ]);

    expect($response->getContent())
        ->not->toContain('php.ini')
        ->not->toContain('/var/www/html');
});

test('ValidatePostSize middleware maps oversized CONTENT_LENGTH on API routes to HTTP 413 PAYLOAD_TOO_LARGE', function () {
    $rawPostMaxSize = ini_get('post_max_size');
    $numericLimit = is_numeric($rawPostMaxSize) ? (int) $rawPostMaxSize : (int) $rawPostMaxSize;

    if ($numericLimit === 0) {
        $this->markTestSkipped('PHP CLI post_max_size is unlimited (0).');
    }

    $response = $this->withServerVariables([
        'CONTENT_LENGTH' => (string) (1024 * 1024 * 1024 * 10),
    ])->post('/api/login', [], ['Accept' => 'application/json']);

    $response->assertStatus(413)
        ->assertExactJson([
            'error' => [
                'code' => 'PAYLOAD_TOO_LARGE',
                'message' => 'The request payload is too large.',
            ],
        ]);
});
