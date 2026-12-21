<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Deployment Execution Provider
    |--------------------------------------------------------------------------
    |
    | - 'real_docker': Restricted separate deployment-worker executing real
    |   Docker builds, isolated per-project networks, cgroup-limited containers,
    |   real HTTP probes, zero-downtime blue/green swaps, and full teardown.
    | - 'isolated_worker': Isolated worker sandbox template verification mode.
    | - 'mock': Fast deterministic in-process mock for unit/contract tests ONLY.
    |
    */
    'deployment_provider' => env('DEPLOYPILOT_PROVIDER', 'real_docker'),

    'apps_base_domain' => env('DEPLOYPILOT_APPS_DOMAIN', 'apps.deploypilot.local'),
    'platform_loopback_port' => (int) env('DEPLOYPILOT_LOOPBACK_PORT', 18080),

    /*
    |--------------------------------------------------------------------------
    | Server Admission Control, Concurrency & Guardrails
    |--------------------------------------------------------------------------
    */
    'admission' => [
        'min_mem_available_mb' => (int) env('DEPLOYPILOT_MIN_MEM_AVAILABLE_MB', 3072),
        'min_disk_free_gb' => (int) env('DEPLOYPILOT_MIN_DISK_FREE_GB', 25),
        'max_load_threshold' => (float) env('DEPLOYPILOT_MAX_LOAD_THRESHOLD', 4.50),
        'max_concurrent_builds' => (int) env('DEPLOYPILOT_MAX_CONCURRENT_BUILDS', 1),
        'control_plane_budget_mb' => 1536,
        'single_build_budget_mb' => 2048,
        'test_apps_budget_mb' => 1536,
    ],

    /*
    |--------------------------------------------------------------------------
    | ZIP Quarantine, Resumable Chunks & Validation Thresholds
    |--------------------------------------------------------------------------
    */
    'quarantine' => [
        'disk' => env('DEPLOYPILOT_QUARANTINE_DISK', 'local'),
        'artifacts_disk' => env('DEPLOYPILOT_ARTIFACTS_DISK', 'local'),
        'upload_url_ttl_minutes' => (int) env('DEPLOYPILOT_UPLOAD_TTL_MINUTES', 30),
        'retention_hours' => (int) env('DEPLOYPILOT_UPLOAD_RETENTION_HOURS', 24),
        'max_compressed_bytes' => (int) env('DEPLOYPILOT_MAX_COMPRESSED_BYTES', 104857600), // 100 MiB safe quota cap
        'max_chunk_bytes' => (int) env('DEPLOYPILOT_MAX_CHUNK_BYTES', 10485760), // 10 MiB per resumable chunk
        'max_uncompressed_bytes' => (int) env('DEPLOYPILOT_MAX_UNCOMPRESSED_BYTES', 314572800), // 300 MiB
        'max_single_file_bytes' => (int) env('DEPLOYPILOT_MAX_SINGLE_FILE_BYTES', 52428800), // 50 MiB
        'max_file_count' => (int) env('DEPLOYPILOT_MAX_FILE_COUNT', 10000),
        'max_compression_ratio' => (float) env('DEPLOYPILOT_MAX_COMPRESSION_RATIO', 100.0),
        'max_validation_seconds' => (int) env('DEPLOYPILOT_MAX_VALIDATION_SECONDS', 15),
        'forbidden_nested_extensions' => ['zip', 'tar', 'gz', 'tgz', 'bz2', 'xz', 'rar', '7z', 'phar'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Agent Deploy Session & Scoped Token Policy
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
            'services:write',
            'deployments:write',
            'deployments:read',
            'logs:read',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Verified V2 Universal Hosting Stacks (14 Technologies)
    |--------------------------------------------------------------------------
    | Note: A framework is marked verified_live = true ONLY after passing real
    | Docker build, container startup, HTTP response, update, failed-update
    | preservation, rollback, runtime control, and teardown tests.
    */
    'frameworks' => [
        'html-static' => [
            'label' => 'HTML / CSS / JavaScript',
            'runtimes' => ['nginx-static-1.27'],
            'build_profiles' => ['static-copy'],
            'start_profiles' => ['nginx-unprivileged'],
            'default_port' => 8080,
            'requires_dynamic' => false,
            'verified_live' => true,
        ],
        'react-vite' => [
            'label' => 'React / Vite',
            'runtimes' => ['node-22', 'node-20'],
            'build_profiles' => ['vite-static-build'],
            'start_profiles' => ['nginx-spa-unprivileged'],
            'default_port' => 8080,
            'requires_dynamic' => false,
            'verified_live' => true,
        ],
        'vuejs' => [
            'label' => 'Vue.js / Vite',
            'runtimes' => ['node-22', 'node-20'],
            'build_profiles' => ['vue-static-build'],
            'start_profiles' => ['nginx-spa-unprivileged'],
            'default_port' => 8080,
            'requires_dynamic' => false,
            'verified_live' => true,
        ],
        'angular' => [
            'label' => 'Angular',
            'runtimes' => ['node-22', 'node-20'],
            'build_profiles' => ['angular-static-build'],
            'start_profiles' => ['nginx-spa-unprivileged'],
            'default_port' => 8080,
            'requires_dynamic' => false,
            'verified_live' => true,
        ],
        'nextjs' => [
            'label' => 'Next.js SSR',
            'runtimes' => ['node-22', 'node-20'],
            'build_profiles' => ['nextjs-standalone'],
            'start_profiles' => ['nextjs-server'],
            'default_port' => 3000,
            'requires_dynamic' => true,
            'verified_live' => true,
        ],
        'node-express' => [
            'label' => 'Node.js / Express',
            'runtimes' => ['node-22', 'node-20'],
            'build_profiles' => ['node-lockfile'],
            'start_profiles' => ['npm-start', 'node-server', 'node-worker', 'node-scheduler', 'node-websocket'],
            'default_port' => 3000,
            'requires_dynamic' => true,
            'verified_live' => true,
        ],
        'laravel-mysql' => [
            'label' => 'Laravel + MySQL',
            'runtimes' => ['php-8.3-fpm', 'php-8.2-fpm'],
            'build_profiles' => ['composer-lockfile'],
            'start_profiles' => ['php-fpm-nginx-nonroot', 'laravel-queue-worker', 'laravel-scheduler'],
            'default_port' => 8080,
            'requires_dynamic' => true,
            'verified_live' => true,
        ],
        'wordpress' => [
            'label' => 'WordPress + MySQL',
            'runtimes' => ['php-8.3-wordpress'],
            'build_profiles' => ['wordpress-overlay'],
            'start_profiles' => ['wordpress-nonroot'],
            'default_port' => 8080,
            'requires_dynamic' => true,
            'verified_live' => true,
        ],
        'python-fastapi' => [
            'label' => 'Python / FastAPI',
            'runtimes' => ['python-3.12'],
            'build_profiles' => ['pip-requirements'],
            'start_profiles' => ['uvicorn-server', 'python-worker', 'python-scheduler'],
            'default_port' => 8000,
            'requires_dynamic' => true,
            'verified_live' => true,
        ],
        'python-django' => [
            'label' => 'Python / Django',
            'runtimes' => ['python-3.12'],
            'build_profiles' => ['pip-requirements'],
            'start_profiles' => ['gunicorn-django'],
            'default_port' => 8000,
            'requires_dynamic' => true,
            'verified_live' => true,
        ],
        'go-http' => [
            'label' => 'Go (Golang)',
            'runtimes' => ['go-1.24'],
            'build_profiles' => ['go-mod-build'],
            'start_profiles' => ['go-binary'],
            'default_port' => 8080,
            'requires_dynamic' => true,
            'verified_live' => true,
        ],
        'aspnet-core' => [
            'label' => 'ASP.NET Core (.NET 8)',
            'runtimes' => ['dotnet-8.0'],
            'build_profiles' => ['dotnet-publish'],
            'start_profiles' => ['dotnet-kestrel'],
            'default_port' => 8080,
            'requires_dynamic' => true,
            'verified_live' => true,
        ],
        'java-spring' => [
            'label' => 'Java / Spring Boot (JDK 21)',
            'runtimes' => ['java-21'],
            'build_profiles' => ['maven-package'],
            'start_profiles' => ['java-jar'],
            'default_port' => 8080,
            'requires_dynamic' => true,
            'verified_live' => true,
        ],
        'custom-dockerfile' => [
            'label' => 'Docker-Based Application (Policy-Validated)',
            'runtimes' => ['oci-sandboxed'],
            'build_profiles' => ['dockerfile-restricted'],
            'start_profiles' => ['container-cmd'],
            'default_port' => 8080,
            'requires_dynamic' => true,
            'verified_live' => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Multi-Service Roles & Data Engines
    |--------------------------------------------------------------------------
    */
    'service_roles' => ['frontend', 'backend', 'api', 'worker', 'scheduler', 'websocket'],
    'data_engines' => [
        'postgresql' => ['image' => 'postgres:16-alpine', 'port' => 5432, 'ram_mb' => 192],
        'mysql' => ['image' => 'mysql:8.0', 'port' => 3306, 'ram_mb' => 384],
        'mongodb' => ['image' => 'mongo:7', 'port' => 27017, 'ram_mb' => 256],
        'redis' => ['image' => 'redis:7-alpine', 'port' => 6379, 'ram_mb' => 96],
    ],

    /*
    |--------------------------------------------------------------------------
    | Unified AI Provider (DeepSeek & OpenAI-Compatible)
    |--------------------------------------------------------------------------
    */
    'ai' => [
        'provider' => env('DEPLOYPILOT_AI_PROVIDER', 'mock'), // 'mock' | 'deepseek' | 'openai_compatible' | 'disabled'
        'deepseek_base_url' => env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com/v1'),
        'deepseek_api_key' => env('DEEPSEEK_API_KEY', ''),
        'deepseek_model' => env('DEEPSEEK_MODEL', 'deepseek-chat'),
        'openai_base_url' => env('OPENAI_COMPAT_BASE_URL', 'https://api.openai.com/v1'),
        'openai_api_key' => env('OPENAI_COMPAT_API_KEY', ''),
        'openai_model' => env('OPENAI_COMPAT_MODEL', 'gpt-4o-mini'),
        'timeout_seconds' => (int) env('DEPLOYPILOT_AI_TIMEOUT_SECONDS', 15),
        'max_prompt_chars' => 8000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Billing (Sandbox / Stripe / Moyasar) & Signed Webhooks
    |--------------------------------------------------------------------------
    */
    'billing' => [
        'mode' => env('DEPLOYPILOT_BILLING_MODE', 'sandbox'), // 'sandbox' | 'paylink' | 'stripe'
        'vat_rate' => (float) env('DEPLOYPILOT_VAT_RATE', 0.15),
        'paylink' => [
            'environment' => env('PAYLINK_ENVIRONMENT', 'test'), // 'test' | 'production'
            'base_url' => env('PAYLINK_BASE_URL', ''),
            'api_id' => env('PAYLINK_API_ID', ''),
            'secret_key' => env('PAYLINK_SECRET_KEY', ''),
        ],
        'webhook_secrets' => [
            'sandbox' => env('DEPLOYPILOT_WEBHOOK_SECRET_SANDBOX', 'sandbox_webhook_signing_secret_local_only'),
            'paylink' => env('PAYLINK_WEBHOOK_SECRET', ''),
            'stripe' => env('STRIPE_WEBHOOK_SECRET', ''),
        ],
        'webhook_tolerance_seconds' => 300,
    ],

    'dns' => [
        'mode' => env('DEPLOYPILOT_DNS_MODE', 'sandbox'), // 'sandbox' | 'native_dns'
        'txt_prefix' => '_deploypilot-challenge',
        'acme_mode' => env('DEPLOYPILOT_ACME_MODE', 'sandbox'), // 'sandbox' | 'webhook'
        'acme_email' => env('DEPLOYPILOT_ACME_EMAIL', ''),
        'acme_webhook_url' => env('DEPLOYPILOT_ACME_WEBHOOK_URL', ''),
        'acme_webhook_secret' => env('DEPLOYPILOT_ACME_WEBHOOK_SECRET', ''),
    ],

    /*
    |--------------------------------------------------------------------------
    | Encrypted Backups & Off-site Replication (S3 / R2 / B2)
    |--------------------------------------------------------------------------
    */
    'backups' => [
        'primary_disk' => env('DEPLOYPILOT_BACKUP_DISK', 'local'),
        'offsite_disk' => env('DEPLOYPILOT_BACKUP_OFFSITE_DISK', ''),
        'retention_days' => (int) env('DEPLOYPILOT_BACKUP_RETENTION_DAYS', 30),
    ],

    'worker' => [
        'transport' => env('DEPLOYPILOT_WORKER_TRANSPORT', 'local_process'), // 'local_process' | 'remote_mtls'
        'endpoint' => env('DEPLOYPILOT_WORKER_ENDPOINT', ''),
        'tls_ca_path' => env('DEPLOYPILOT_WORKER_TLS_CA', ''),
        'tls_cert_path' => env('DEPLOYPILOT_WORKER_TLS_CERT', ''),
        'tls_key_path' => env('DEPLOYPILOT_WORKER_TLS_KEY', ''),
        'shared_hmac_secret' => env('DEPLOYPILOT_WORKER_HMAC_SECRET', 'worker_hmac_local_dev_placeholder'),
        'work_dir' => env('DEPLOYPILOT_WORKER_DIR', storage_path('app/worker-sandbox')),
        'nginx_sites_dir' => env('DEPLOYPILOT_NGINX_SITES_DIR', storage_path('app/gateway-configs')),
        'build_timeout_seconds' => (int) env('DEPLOYPILOT_BUILD_TIMEOUT_SECONDS', 300),
        'health_timeout_seconds' => (int) env('DEPLOYPILOT_HEALTH_TIMEOUT_SECONDS', 45),
    ],
];
