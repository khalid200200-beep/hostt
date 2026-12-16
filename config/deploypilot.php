<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Deployment Execution Provider (Single Selected Engine + Mock)
    |--------------------------------------------------------------------------
    |
    | Per Project Spec Section 4:
    | - 'mock': Deterministic in-process mock provider for unit/feature tests.
    | - 'isolated_worker': Restricted separate deployment-worker daemon rendering
    |   approved templates without exposing docker.sock to the web process.
    | Note: CoolifyProvider is intentionally NOT implemented simultaneously per
    | MVP rule ("لا تنفذ كلا المحركين في MVP").
    |
    */
    'deployment_provider' => env('DEPLOYPILOT_PROVIDER', 'mock'),

    'apps_base_domain' => env('DEPLOYPILOT_APPS_DOMAIN', 'apps.deploypilot.local'),
    'platform_loopback_port' => (int) env('DEPLOYPILOT_LOOPBACK_PORT', 18080),

    /*
    |--------------------------------------------------------------------------
    | Server Admission Control & Resource Guardrails (Section 5)
    |--------------------------------------------------------------------------
    |
    | Target shared dev server snapshot: Ubuntu 24.04, 6 vCPU, ~11 GiB RAM,
    | 30 existing containers, Nginx on 80/443, no Swap.
    | Stop accepting build jobs when MemAvailable < 3 GiB (3072 MiB),
    | DiskFree < 25 GB, or Load exceeds max_load_threshold.
    |
    */
    'admission' => [
        'min_mem_available_mb' => (int) env('DEPLOYPILOT_MIN_MEM_AVAILABLE_MB', 3072),
        'min_disk_free_gb' => (int) env('DEPLOYPILOT_MIN_DISK_FREE_GB', 25),
        'max_load_threshold' => (float) env('DEPLOYPILOT_MAX_LOAD_THRESHOLD', 4.50),
        'control_plane_budget_mb' => 1536,
        'single_build_budget_mb' => 2048,
        'test_apps_budget_mb' => 1536,
    ],

    /*
    |--------------------------------------------------------------------------
    | ZIP Quarantine & Validation Thresholds (Section 11)
    |--------------------------------------------------------------------------
    */
    'quarantine' => [
        'disk' => env('DEPLOYPILOT_QUARANTINE_DISK', 'local'),
        'artifacts_disk' => env('DEPLOYPILOT_ARTIFACTS_DISK', 'local'),
        'upload_url_ttl_minutes' => (int) env('DEPLOYPILOT_UPLOAD_TTL_MINUTES', 15),
        'retention_hours' => (int) env('DEPLOYPILOT_UPLOAD_RETENTION_HOURS', 24),
        'max_compressed_bytes' => (int) env('DEPLOYPILOT_MAX_COMPRESSED_BYTES', 52428800), // 50 MiB default
        'max_uncompressed_bytes' => (int) env('DEPLOYPILOT_MAX_UNCOMPRESSED_BYTES', 262144000), // 250 MiB
        'max_single_file_bytes' => (int) env('DEPLOYPILOT_MAX_SINGLE_FILE_BYTES', 26214400), // 25 MiB
        'max_file_count' => (int) env('DEPLOYPILOT_MAX_FILE_COUNT', 5000),
        'max_compression_ratio' => (float) env('DEPLOYPILOT_MAX_COMPRESSION_RATIO', 100.0),
        'max_validation_seconds' => (int) env('DEPLOYPILOT_MAX_VALIDATION_SECONDS', 10),
        'forbidden_nested_extensions' => ['zip', 'tar', 'gz', 'tgz', 'bz2', 'xz', 'rar', '7z', 'phar'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Agent Deploy Session & Scoped Token Policy (Section 8)
    |--------------------------------------------------------------------------
    */
    'agent' => [
        'pairing_ttl_minutes' => (int) env('DEPLOYPILOT_PAIRING_TTL_MINUTES', 15),
        'access_token_ttl_minutes' => (int) env('DEPLOYPILOT_AGENT_TOKEN_TTL_MINUTES', 120),
        'allowed_scopes' => [
            'project:read',
            'uploads:write',
            'analyses:write',
            'analyses:read',
            'deployments:write',
            'deployments:read',
            'logs:read',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Approved MVP Frameworks & Build Profiles (Sections 2 & 9)
    |--------------------------------------------------------------------------
    */
    'frameworks' => [
        'html-static' => [
            'label' => 'HTML / CSS / JS',
            'runtimes' => ['nginx-static-1.27'],
            'build_profiles' => ['static-copy'],
            'start_profiles' => ['nginx-unprivileged'],
            'default_port' => 8080,
            'requires_dynamic' => false,
        ],
        'react-vite' => [
            'label' => 'React / Vite',
            'runtimes' => ['node-22', 'node-20'],
            'build_profiles' => ['vite-static-build'],
            'start_profiles' => ['nginx-spa-unprivileged'],
            'default_port' => 8080,
            'requires_dynamic' => false,
        ],
        'node-express' => [
            'label' => 'Node.js / Express',
            'runtimes' => ['node-22', 'node-20'],
            'build_profiles' => ['node-lockfile'],
            'start_profiles' => ['npm-start', 'node-server'],
            'default_port' => 3000,
            'requires_dynamic' => true,
        ],
        'nextjs' => [
            'label' => 'Next.js',
            'runtimes' => ['node-22', 'node-20'],
            'build_profiles' => ['nextjs-standalone'],
            'start_profiles' => ['nextjs-server'],
            'default_port' => 3000,
            'requires_dynamic' => true,
        ],
        'laravel-mysql' => [
            'label' => 'Laravel + MySQL',
            'runtimes' => ['php-8.3-fpm', 'php-8.2-fpm'],
            'build_profiles' => ['composer-lockfile'],
            'start_profiles' => ['php-fpm-nginx-nonroot'],
            'default_port' => 8080,
            'requires_dynamic' => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Optional AI Provider (Section 4 & 11)
    |--------------------------------------------------------------------------
    */
    'ai' => [
        'provider' => env('DEPLOYPILOT_AI_PROVIDER', 'mock'), // 'mock' | 'deepseek' | 'disabled'
        'deepseek_base_url' => env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com/v1'),
        'deepseek_api_key' => env('DEEPSEEK_API_KEY', ''),
        'deepseek_model' => env('DEEPSEEK_MODEL', 'deepseek-chat'),
        'timeout_seconds' => (int) env('DEPLOYPILOT_AI_TIMEOUT_SECONDS', 12),
        'max_prompt_chars' => 6000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Billing Sandbox & Signed Webhooks (Section 11 & 12)
    |--------------------------------------------------------------------------
    */
    'billing' => [
        'mode' => env('DEPLOYPILOT_BILLING_MODE', 'sandbox'),
        'webhook_secrets' => [
            'sandbox' => env('DEPLOYPILOT_WEBHOOK_SECRET_SANDBOX', 'sandbox_webhook_signing_secret_local_only'),
        ],
        'webhook_tolerance_seconds' => 300,
    ],

    /*
    |--------------------------------------------------------------------------
    | DNS Verification & Worker RPC (Section 4 & 11)
    |--------------------------------------------------------------------------
    */
    'dns' => [
        'mode' => env('DEPLOYPILOT_DNS_MODE', 'sandbox'), // 'sandbox' | 'native_dns'
        'txt_prefix' => '_deploypilot-challenge',
    ],

    'worker' => [
        'shared_hmac_secret' => env('DEPLOYPILOT_WORKER_HMAC_SECRET', 'worker_hmac_local_dev_placeholder'),
        'work_dir' => env('DEPLOYPILOT_WORKER_DIR', storage_path('app/worker-sandbox')),
        'nginx_sites_dir' => env('DEPLOYPILOT_NGINX_SITES_DIR', storage_path('app/gateway-configs')),
    ],
];
