<?php

$raw = (string) env('TRUSTED_PROXIES', '');

$proxies = array_values(array_filter(
    array_map('trim', explode(',', $raw)),
    static fn (string $entry): bool => $entry !== '' && $entry !== '*'
));

return [
    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | Only trust explicit proxy IPs / CIDRs (e.g., Nginx reverse proxy or
    | Cloudflare IPv4/IPv6 ranges). Wildcard "*" is rejected by design so
    | untrusted clients cannot spoof X-Forwarded-For rate-limit keys.
    |
    */
    'proxies' => $proxies === [] ? null : $proxies,
];
