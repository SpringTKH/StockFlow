<?php

use App\Support\TrustedProxyConfig;

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | Explicit IPv4/IPv6 addresses or CIDR ranges of reverse proxies allowed
    | to supply forwarded client IP and HTTPS scheme headers. Wildcards are
    | intentionally rejected; leave TRUSTED_PROXIES unset/empty when running
    | directly without a reverse proxy.
    |
    */

    'proxies' => TrustedProxyConfig::parse(env('TRUSTED_PROXIES')),

];
