<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Route;

test('unhandled RuntimeException under APP_DEBUG=false returns sanitized 500 envelope without leaking paths, secrets, or stack traces', function () {
    config()->set('app.debug', false);

    Route::middleware('api')->get('/api/_test/unhandled-runtime-error', function (): never {
        throw new RuntimeException('Internal failure at C:\\secret\\path\\config.php with token=secret-api-token-999');
    });

    $response = $this->getJson('/api/_test/unhandled-runtime-error');

    $response->assertStatus(500)
        ->assertExactJson([
            'error' => [
                'code' => 'INTERNAL_ERROR',
                'message' => 'The request could not be completed.',
            ],
        ]);

    $rawBody = $response->getContent();
    expect($rawBody)->not->toContain('RuntimeException')
        ->and($rawBody)->not->toContain('C:\\secret\\path')
        ->and($rawBody)->not->toContain('secret-api-token-999')
        ->and($rawBody)->not->toContain('trace')
        ->and($rawBody)->not->toContain('vendor');
});

test('unhandled QueryException under APP_DEBUG=false returns sanitized 500 envelope without leaking SQL or database credentials', function () {
    config()->set('app.debug', false);

    Route::middleware('api')->get('/api/_test/unhandled-query-error', function (): never {
        throw new QueryException(
            'mysql',
            "SELECT * FROM users WHERE password = 'super-secret-db-password'",
            [],
            new RuntimeException("SQLSTATE[HY000] [1045] Access denied for user 'db_root'@'127.0.0.1'"),
        );
    });

    $response = $this->getJson('/api/_test/unhandled-query-error');

    $response->assertStatus(500)
        ->assertExactJson([
            'error' => [
                'code' => 'INTERNAL_ERROR',
                'message' => 'The request could not be completed.',
            ],
        ]);

    $rawBody = $response->getContent();
    expect($rawBody)->not->toContain('SELECT')
        ->and($rawBody)->not->toContain('super-secret-db-password')
        ->and($rawBody)->not->toContain('db_root')
        ->and($rawBody)->not->toContain('SQLSTATE')
        ->and($rawBody)->not->toContain('QueryException');
});
