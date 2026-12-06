<?php

return [
    'vpn_domain' => env('ASHLAB_VPN_DOMAIN', 'vpn.ashlabtech.ng'),

    'access_codes' => [
        // Secret pepper for HMAC-hashing codes. Kept out of the database.
        'pepper' => env('ASHLAB_ACCESS_CODE_PEPPER'),
        'default_device_limit' => (int) env('ASHLAB_DEFAULT_DEVICE_LIMIT', 5),
        'length' => 20,
    ],

    'tokens' => [
        'access_ttl_minutes' => (int) env('ASHLAB_ACCESS_TTL_MINUTES', 60),
        'refresh_ttl_days' => (int) env('ASHLAB_REFRESH_TTL_DAYS', 30),
        'admin_ttl_minutes' => (int) env('ASHLAB_ADMIN_TTL_MINUTES', 480),
    ],

    'wireguard' => [
        'subnet' => '10.8.0.0/16',
        'gateway' => '10.8.0.1',
        'dns' => '10.8.0.1',
        'mtu' => 1420,
    ],

    'proxy' => [
        // Hex Ed25519 secret key (PASETO v4.public). Generate with `php artisan ashlab:proxy-key`.
        'signing_key' => env('ASHLAB_PROXY_SIGNING_KEY'),
        // Comma-separated hex public keys still accepted during rotation.
        'previous_verify_keys' => array_filter(explode(',', (string) env('ASHLAB_PROXY_PREVIOUS_VERIFY_KEYS', ''))),
        'token_ttl_minutes' => 60,
        'max_conns_per_token' => 256,
    ],

    'agent' => [
        'ca_cert' => env('ASHLAB_AGENT_CA_CERT', storage_path('app/private/agent-ca/ca.pem')),
        'ca_key' => env('ASHLAB_AGENT_CA_KEY', storage_path('app/private/agent-ca/ca.key')),
        'client_cert_days' => 30,
        'enroll_token_ttl_minutes' => 60,
        'long_poll_max_seconds' => 20,
        // Only requests arriving from these addresses may carry client-certificate headers (nginx on this host).
        // Empty = no source-address check (required behind Hestia's nginx → Apache with mod_remoteip).
        'trusted_proxies' => array_values(array_filter(explode(',', (string) env('ASHLAB_AGENT_TRUSTED_PROXIES', '')))),
        // Shared secret nginx adds to agent requests; protects against other local users forging headers.
        'proxy_secret' => env('ASHLAB_AGENT_PROXY_SECRET'),
        'heartbeat_stale_seconds' => 120,
        'idle_connection_minutes' => 10,
    ],
];
