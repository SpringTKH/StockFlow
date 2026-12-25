<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('readiness endpoint returns 200 ready when MySQL and private product image storage root are healthy', function () {
    $tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'stockflow-ready-'.Str::uuid();
    mkdir($tempDir, 0755, true);

    try {
        config()->set('filesystems.disks.product_images.root', $tempDir);

        $response = $this->getJson('/api/ready');

        $response->assertStatus(200)
            ->assertExactJson(['status' => 'ready']);

        expect($response->headers->get('Cache-Control'))->toContain('no-store');
    } finally {
        if (is_dir($tempDir)) {
            rmdir($tempDir);
        }
    }
});

test('readiness endpoint returns 503 unavailable without leaking paths when storage root does not exist', function () {
    $missingDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'stockflow-missing-'.Str::uuid();
    config()->set('filesystems.disks.product_images.root', $missingDir);

    $response = $this->getJson('/api/ready');

    $response->assertStatus(503)
        ->assertExactJson(['status' => 'unavailable']);

    expect($response->getContent())->not->toContain($missingDir);
});

test('readiness endpoint returns 503 unavailable when storage root is a regular file instead of a writable directory', function () {
    $tempFile = tempnam(sys_get_temp_dir(), 'stockflow-notdir-');
    expect($tempFile)->toBeString();

    try {
        config()->set('filesystems.disks.product_images.root', $tempFile);

        $response = $this->getJson('/api/ready');

        $response->assertStatus(503)
            ->assertExactJson(['status' => 'unavailable']);

        expect($response->getContent())->not->toContain($tempFile);
    } finally {
        if (is_string($tempFile) && file_exists($tempFile)) {
            unlink($tempFile);
        }
    }
});

test('readiness endpoint returns 503 unavailable when storage root configuration is empty', function () {
    config()->set('filesystems.disks.product_images.root', '');

    $response = $this->getJson('/api/ready');

    $response->assertStatus(503)
        ->assertExactJson(['status' => 'unavailable']);
});

test('readiness endpoint returns 503 unavailable without leaking database details when SELECT 1 fails', function () {
    $tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'stockflow-ready-db-'.Str::uuid();
    mkdir($tempDir, 0755, true);

    try {
        config()->set('filesystems.disks.product_images.root', $tempDir);

        DB::shouldReceive('select')
            ->once()
            ->with('SELECT 1')
            ->andThrow(new RuntimeException('SQLSTATE[HY000] [2002] secret_db_user@10.0.0.5 refused'));

        $response = $this->getJson('/api/ready');

        $response->assertStatus(503)
            ->assertExactJson(['status' => 'unavailable']);

        expect($response->getContent())
            ->not->toContain('SQLSTATE')
            ->not->toContain('secret_db_user')
            ->not->toContain('10.0.0.5')
            ->not->toContain($tempDir);
    } finally {
        if (is_dir($tempDir)) {
            rmdir($tempDir);
        }
    }
});

test('liveness endpoint /up remains independent of private storage readiness', function () {
    $missingDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'stockflow-liveness-'.Str::uuid();
    config()->set('filesystems.disks.product_images.root', $missingDir);

    $this->get('/up')->assertStatus(200);
    $this->getJson('/api/ready')
        ->assertStatus(503)
        ->assertExactJson(['status' => 'unavailable']);
});
