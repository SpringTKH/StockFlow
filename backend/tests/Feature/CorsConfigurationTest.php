<?php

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
            ->assertHeader('Access-Control-Allow-Methods');

        expect($response->headers->get('Access-Control-Allow-Methods'))
            ->toContain($method);
    }
});
