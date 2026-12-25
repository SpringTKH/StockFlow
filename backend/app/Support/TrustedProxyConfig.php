<?php

namespace App\Support;

use InvalidArgumentException;

final class TrustedProxyConfig
{
    /**
     * Parse and validate a comma-separated TRUSTED_PROXIES environment string.
     *
     * Accepts only explicit IPv4/IPv6 addresses and non-catchall CIDR ranges.
     * Wildcards ('*', '**', 'REMOTE_ADDR') and catch-all CIDRs ('0.0.0.0/0', '::/0')
     * are rejected so the application never unconditionally trusts all proxies.
     *
     * @return list<string>
     */
    public static function parse(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        $entries = array_values(array_filter(
            array_map('trim', explode(',', $raw)),
            static fn (string $entry): bool => $entry !== '',
        ));

        $validated = [];

        foreach ($entries as $entry) {
            if ($entry === '*' || $entry === '**' || strtoupper($entry) === 'REMOTE_ADDR') {
                throw new InvalidArgumentException(
                    'TRUSTED_PROXIES cannot use wildcards or REMOTE_ADDR; specify explicit proxy IP addresses or CIDR ranges.',
                );
            }

            if (! self::isValidIpOrCidr($entry)) {
                throw new InvalidArgumentException(
                    "Invalid TRUSTED_PROXIES entry [{$entry}]. Specify valid IPv4/IPv6 addresses or non-catchall CIDR ranges.",
                );
            }

            $validated[] = $entry;
        }

        return array_values(array_unique($validated));
    }

    private static function isValidIpOrCidr(string $value): bool
    {
        if (! str_contains($value, '/')) {
            return filter_var($value, FILTER_VALIDATE_IP) !== false;
        }

        $parts = explode('/', $value);
        if (count($parts) !== 2) {
            return false;
        }

        [$ip, $prefix] = $parts;

        if ($ip === '' || $prefix === '' || ! ctype_digit($prefix)) {
            return false;
        }

        $prefixLength = (int) $prefix;

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $prefixLength >= 1 && $prefixLength <= 32;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return $prefixLength >= 1 && $prefixLength <= 128;
        }

        return false;
    }
}
