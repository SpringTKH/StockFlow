<?php

use Fruitcake\Cors\CorsService;

test('configured frontend origin can preflight API mutation methods', function () {
    $origins = config('cors.allowed_origins');

    expect(config('cors.allowed_methods'))->toBe(['GET', 'POST', 'PUT', 'PATCH'])
        ->and($origins)->not->toBeEmpty()
        ->and($origins)->not->toContain('*')
        ->and(config('cors.allowed_origins_patterns'))->toBe([]);

    $origin = $origins[0];

    foreach (['PUT', 'PATCH'] as $method) {
        $response = $this->call('OPTIONS', '/api/categories/1', [], [], [], [
            'HTTP_ORIGIN' => $origin,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => $method,
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type',
        ]);

        $response->assertStatus(204)
            ->assertHeader('Access-Control-Allow-Origin', $origin)
            ->assertHeader('Access-Control-Allow-Credentials', 'true')
            ->assertHeader('Access-Control-Allow-Methods');

        expect($response->headers->get('Access-Control-Allow-Methods'))
            ->toContain($method);
    }

    $actualResponse = $this->withHeader('Origin', $origin)
        ->getJson('/api/health');

    $actualResponse->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', $origin)
        ->assertHeader('Access-Control-Allow-Credentials', 'true')
        ->assertHeader('Access-Control-Expose-Headers', 'Retry-After');
});

test('disallowed CORS origins are never reflected or wildcarded under default configuration', function (string $untrustedOrigin) {
    $configuredOrigins = config('cors.allowed_origins');

    $preflight = $this->call('OPTIONS', '/api/categories/1', [], [], [], [
        'HTTP_ORIGIN' => $untrustedOrigin,
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type',
    ]);

    $preflightAcao = $preflight->headers->get('Access-Control-Allow-Origin');

    expect($preflightAcao)->not->toBe($untrustedOrigin)
        ->and($preflightAcao)->not->toBe('*');

    if (count($configuredOrigins) === 1) {
        expect($preflightAcao)->toBe($configuredOrigins[0]);
    } else {
        expect($preflightAcao)->toBeNull()
            ->and($preflight->headers->get('Access-Control-Allow-Credentials'))->toBeNull();
    }

    $getResponse = $this->withHeader('Origin', $untrustedOrigin)
        ->getJson('/api/health');

    $getResponse->assertOk();

    $actualAcao = $getResponse->headers->get('Access-Control-Allow-Origin');

    expect($actualAcao)->not->toBe($untrustedOrigin)
        ->and($actualAcao)->not->toBe('*');

    if (count($configuredOrigins) === 1) {
        expect($actualAcao)->toBe($configuredOrigins[0]);
    } else {
        expect($actualAcao)->toBeNull()
            ->and($getResponse->headers->get('Access-Control-Allow-Credentials'))->toBeNull();
    }
})->with([
    'untrusted HTTPS origin' => ['https://evil.example'],
    'spoofed subdomain prefix' => ['http://localhost:5173.evil.example'],
    'null origin' => ['null'],
]);

test('disallowed CORS origins receive neither allow-origin nor allow-credentials headers when multiple origins are configured', function (string $untrustedOrigin) {
    config()->set('cors.allowed_origins', [
        'http://localhost:5173',
        'http://127.0.0.1:5173',
    ]);
    app()->forgetInstance(CorsService::class);

    $preflight = $this->call('OPTIONS', '/api/categories/1', [], [], [], [
        'HTTP_ORIGIN' => $untrustedOrigin,
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type',
    ]);

    expect($preflight->headers->get('Access-Control-Allow-Origin'))->toBeNull()
        ->and($preflight->headers->get('Access-Control-Allow-Credentials'))->toBeNull()
        ->and($preflight->headers->get('Vary'))->toContain('Origin');

    $getResponse = $this->withHeader('Origin', $untrustedOrigin)
        ->getJson('/api/health');

    $getResponse->assertOk();
    expect($getResponse->headers->get('Access-Control-Allow-Origin'))->toBeNull()
        ->and($getResponse->headers->get('Access-Control-Allow-Credentials'))->toBeNull()
        ->and($getResponse->headers->get('Vary'))->toContain('Origin');
})->with([
    'untrusted HTTPS origin' => ['https://evil.example'],
    'spoofed subdomain prefix' => ['http://localhost:5173.evil.example'],
    'null origin' => ['null'],
]);
