<?php

use App\Support\TrustedProxyConfig;

test('empty or null TRUSTED_PROXIES returns an empty proxy list', function (?string $raw) {
    expect(TrustedProxyConfig::parse($raw))->toBe([]);
})->with([
    'null' => [null],
    'empty string' => [''],
    'whitespace only' => ['   '],
    'commas and whitespace only' => [' , , '],
]);

test('valid exact IPs and CIDR ranges are trimmed, deduplicated, and accepted', function () {
    $parsed = TrustedProxyConfig::parse(' 127.0.0.1 , 172.18.0.0/16, ::1, fd00::/8 , 127.0.0.1 ');

    expect($parsed)->toBe([
        '127.0.0.1',
        '172.18.0.0/16',
        '::1',
        'fd00::/8',
    ]);
});

test('wildcards, catch-all CIDRs, and malformed entries are rejected', function (string $invalid) {
    expect(fn () => TrustedProxyConfig::parse($invalid))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'single wildcard' => ['*'],
    'double wildcard' => ['**'],
    'wildcard mixed with valid IP' => ['127.0.0.1,*'],
    'REMOTE_ADDR token' => ['REMOTE_ADDR'],
    'lowercase remote_addr token' => ['remote_addr'],
    'IPv4 catch-all CIDR' => ['0.0.0.0/0'],
    'IPv6 catch-all CIDR' => ['::/0'],
    'IPv4 prefix > 32' => ['172.18.0.0/33'],
    'IPv6 prefix > 128' => ['fd00::/129'],
    'negative prefix' => ['172.18.0.0/-1'],
    'non-numeric prefix' => ['172.18.0.0/abc'],
    'multiple slashes' => ['172.18.0.0/16/8'],
    'hostname instead of IP' => ['nginx'],
    'malformed IP' => ['999.999.999.999'],
]);
