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

    // Phase 7 privacy features.
    'features' => [
        // Features a code gets when neither the code nor its plan says otherwise.
        'default' => array_values(array_filter(array_map('trim', explode(',', (string) env('ASHLAB_DEFAULT_FEATURES', 'threat_protection,double_vpn'))))),
    ],

    'threat_protection' => [
        // Categories switched on for a user who has not chosen yet.
        'default_categories' => array_values(array_filter(array_map('trim', explode(',', (string) env('ASHLAB_TP_DEFAULT_CATEGORIES', 'malware'))))),
        'storage_dir' => storage_path('app/private/blocklists'),
        'max_download_bytes' => 40 * 1024 * 1024,
    ],

    'billing' => [
        // Currencies Paystack can settle; prices may be set in any of them.
        'currencies' => ['NGN', 'USD', 'GHS', 'ZAR', 'KES'],
        'recovery_link_minutes' => 60,
        'trial_link_hours' => 24,
    ],

    'dedicated_ip' => [
        // After a dedicated server is released, wait this long before giving its IP to someone else.
        'cooldown_hours' => (int) env('ASHLAB_DEDICATED_COOLDOWN_HOURS', 72),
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

    'admin' => [
        // Comma-separated IPs/CIDRs allowed to reach the dashboard and admin API. Empty = no restriction.
        'ip_allowlist' => array_values(array_filter(array_map('trim', explode(',', (string) env('ASHLAB_ADMIN_IP_ALLOWLIST', ''))))),
        // Dashboard sessions end this many minutes after login, however active the admin is.
        'session_max_minutes' => (int) env('ASHLAB_ADMIN_SESSION_MAX_MINUTES', 480),
    ],

    'verify' => [
        // Probe DNS and the proxy port from the control plane during "verify".
        'network_probes' => (bool) env('ASHLAB_VERIFY_NETWORK_PROBES', true),
    ],

    'provisioner' => [
        // manual: the dashboard shows the command to run on the ops host.
        // automatic: a queue worker runs Terraform + Ansible (needs AWS credentials on that worker).
        'mode' => env('ASHLAB_PROVISIONER', 'manual'),
        'queue' => env('ASHLAB_PROVISIONER_QUEUE', 'provisioning'),
        'repo_path' => env('ASHLAB_REPO_PATH', base_path('..')),
        // Passed to the scripts. AWS credentials come from the worker's own environment/profile.
        'env' => [
            'ASHLAB_KEY_PAIR' => env('ASHLAB_KEY_PAIR'),
            'ASHLAB_SSH_KEY' => env('ASHLAB_SSH_KEY'),
            'ASHLAB_SSH_ALLOWED' => env('ASHLAB_SSH_ALLOWED'),
            'ASHLAB_ACME_EMAIL' => env('ASHLAB_ACME_EMAIL'),
            'ASHLAB_TF_STATE_DIR' => env('ASHLAB_TF_STATE_DIR'),
            'ASHLAB_TLS_MODE' => env('ASHLAB_TLS_MODE'),
            'AWS_PROFILE' => env('ASHLAB_AWS_PROFILE'),
        ],
    ],

    'extension' => [
        // Built by deploy.sh from extension/; served to signed-in customers.
        'zip' => env('ASHLAB_EXTENSION_ZIP', storage_path('app/private/extension/ashlab-vpn-chrome.zip')),
        // Set once the extension is published; the account page then links to the store instead.
        'store_url' => env('ASHLAB_EXTENSION_STORE_URL'),
    ],
];
