<?php

return [

    /*
    | Cloudflare credentials. Use a scoped API token (never the Global API key) with:
    | Zone:Edit, DNS:Edit, Zone Settings:Edit and account-level zone creation.
    | The R2 driver additionally needs Workers R2 Storage:Edit.
    */
    'cloudflare' => [
        'token' => env('CUSTOM_DOMAINS_CLOUDFLARE_TOKEN', env('CLOUDFLARE_API_TOKEN')),
        'account_id' => env('CUSTOM_DOMAINS_CLOUDFLARE_ACCOUNT_ID', env('CLOUDFLARE_ACCOUNT_ID')),
        'base_url' => env('CUSTOM_DOMAINS_CLOUDFLARE_BASE_URL', 'https://api.cloudflare.com/client/v4/'),
        'timeout' => 20,
    ],

    // Default driver that connects a domain to the app: "origin" or "r2" (or one you register).
    'driver' => env('CUSTOM_DOMAINS_DRIVER', 'origin'),

    'drivers' => [
        'origin' => [
            // Either IPs (proxied A/AAAA) or a CNAME target. CNAME wins when set.
            'ipv4' => env('CUSTOM_DOMAINS_ORIGIN_IPV4'),
            'ipv6' => env('CUSTOM_DOMAINS_ORIGIN_IPV6'),
            'cname' => env('CUSTOM_DOMAINS_ORIGIN_CNAME'),
            // Also point www.<apex> at the origin when an apex connects.
            'www' => env('CUSTOM_DOMAINS_ORIGIN_WWW', true),
        ],
        'r2' => [
            // Class implementing Vanishment\CustomDomains\Drivers\R2BucketResolver,
            // or register a closure with CustomDomains::resolveR2BucketUsing().
            'bucket_resolver' => null,
        ],
    ],

    // SSL/TLS mode set on every zone the package creates: off, flexible, full, strict.
    'ssl_mode' => env('CUSTOM_DOMAINS_SSL_MODE', 'full'),

    // Gate the host app defines. Users passing it may attach subdomains under any
    // ACTIVE zone in the Cloudflare account without the apex/nameserver flow.
    'operator_gate' => 'custom-domains.operate',

    // The app's own hosts. Neither these nor anything under them can be claimed.
    'reserved_hosts' => array_filter(explode(',', (string) env('CUSTOM_DOMAINS_RESERVED_HOSTS', ''))),

    // Pending zones whose nameservers never moved are released after this many hours.
    'delegation_window_hours' => 48,

    // A connected domain that loses its nameservers keeps serving this long before failing.
    'delegation_grace_hours' => 72,

    'schedule' => [
        'enabled' => true,
        'check_cron' => '*/5 * * * *',
        // Active domains are re-verified at most this often (saves API calls).
        'active_check_minutes' => 60,
        'refresh_public_suffix_list' => true,
    ],

    // Rate limit for the tenant-facing "check now" action, per domain.
    'check_now' => [
        'max_attempts' => 3,
        'decay_seconds' => 60,
    ],

    'resolver' => [
        'cache_store' => null,
        'cache_ttl' => 300,
    ],

    'queue' => [
        'connection' => null,
        'queue' => null,
    ],

    'table' => 'custom_domains',
];
