<?php

declare(strict_types=1);

namespace App\Domain\Deployments;

use App\Domain\Security\VulnerabilityAndDockerfileScanner;
use App\Domain\Security\ZipValidationReport;
use InvalidArgumentException;

class FrameworkDetector
{
    public function __construct(
        private readonly ManifestValidator $manifestValidator,
        private readonly VulnerabilityAndDockerfileScanner $scanner,
    ) {}

    /**
     * Deterministically analyze a validated ZipValidationReport across all 14 supported stacks,
     * multi-folder monorepos, multi-service topologies, and data service dependencies without executing code.
     *
     * @return array{
     *   framework: string,
     *   runtime: string,
     *   is_monorepo: bool,
     *   manifest: array<string, mixed>,
     *   build_plan: array<string, mixed>,
     *   required_env: array<int, string>,
     *   required_services: array<int, array{type: string, name: string}>,
     *   detected_services: array<int, array<string, mixed>>,
     *   vulnerability_findings: array<int, array<string, string>>,
     *   warnings: array<int, string>,
     *   has_db_migrations: bool
     * }
     */
    public function detect(ZipValidationReport $report, ?string $preferredFramework = null): array
    {
        if (! $report->valid) {
            throw new InvalidArgumentException('Cannot run detector on an invalid ZIP report.');
        }

        [$rootDir, $relativeEntries, $relativeMetadata] = $this->normalizeRootPrefix($report->entries, $report->metadataFiles);

        $warnings = $report->warnings;
        $hasDbMigrations = $this->detectMigrationFiles($relativeEntries);
        $vulnerabilityFindings = $this->scanner->scanMetadataDependencies($relativeMetadata);

        foreach ($vulnerabilityFindings as $vf) {
            $warnings[] = "[{$vf['severity']}] {$vf['package']}: {$vf['advisory']}";
        }

        // 1. Explicit deploypilot.json manifest (schema v1 or v2 multi-service)
        if (isset($relativeMetadata['deploypilot.json'])) {
            $manifest = $this->manifestValidator->validateJson($relativeMetadata['deploypilot.json']);
            if ($manifest['root_dir'] === '.' && $rootDir !== '.') {
                $manifest['root_dir'] = $rootDir;
            }
            if ($rootDir !== '.' && ! empty($manifest['components'])) {
                foreach ($manifest['components'] as &$comp) {
                    $cRoot = (string) ($comp['root_dir'] ?? '.');
                    $comp['root_dir'] = $cRoot === '.' ? $rootDir : "{$rootDir}/{$cRoot}";
                }
                unset($comp);
            }

            if ($manifest['framework'] === 'custom-dockerfile') {
                $dfKey = $this->findMetadataKey($relativeMetadata, 'Dockerfile');
                if ($dfKey === null) {
                    throw new InvalidArgumentException('Manifest specifies custom-dockerfile, but no Dockerfile exists in archive.');
                }
                $this->scanner->assertSafeCustomDockerfile($relativeMetadata[$dfKey]);
            }

            $envExampleKeys = $this->extractRequiredKeysFromEnvExample($relativeMetadata['.env.example'] ?? '');
            $requiredEnv = array_values(array_unique(array_merge($manifest['required_env'], $envExampleKeys)));
            $manifest['required_env'] = $requiredEnv;
            $components = (array) ($manifest['components'] ?? []);

            return [
                'framework' => (string) $manifest['framework'],
                'runtime' => (string) $manifest['runtime'],
                'is_monorepo' => count($components) > 1,
                'manifest' => $manifest,
                'build_plan' => $this->compileBuildPlan($manifest, $hasDbMigrations, 'manifest'),
                'required_env' => $requiredEnv,
                'required_services' => $manifest['services'],
                'detected_services' => $components,
                'vulnerability_findings' => $vulnerabilityFindings,
                'warnings' => $warnings,
                'has_db_migrations' => $hasDbMigrations,
            ];
        }

        // 2. Multi-Folder Monorepo Detection (e.g. frontend/ + backend/, web/ + api/ + worker/ + ws/)
        $monorepo = $this->detectMonorepoComponents($rootDir, $relativeEntries, $relativeMetadata);
        if ($monorepo !== null) {
            $manifest = $monorepo['manifest'];

            return [
                'framework' => (string) $manifest['framework'],
                'runtime' => (string) $manifest['runtime'],
                'is_monorepo' => true,
                'manifest' => $manifest,
                'build_plan' => $this->compileBuildPlan($manifest, $hasDbMigrations, 'monorepo_detector'),
                'required_env' => $manifest['required_env'],
                'required_services' => $manifest['services'],
                'detected_services' => $manifest['components'],
                'vulnerability_findings' => $vulnerabilityFindings,
                'warnings' => array_merge($warnings, $monorepo['warnings']),
                'has_db_migrations' => $hasDbMigrations,
            ];
        }

        // 3. Single-Directory Universal 14-Stack Deterministic Detector
        $single = $this->detectDirectoryStack($rootDir, $relativeEntries, $relativeMetadata, $preferredFramework);
        $manifest = $single['manifest'];
        $warnings = array_merge($warnings, $single['warnings']);

        return [
            'framework' => (string) $manifest['framework'],
            'runtime' => (string) $manifest['runtime'],
            'is_monorepo' => false,
            'manifest' => $manifest,
            'build_plan' => $this->compileBuildPlan($manifest, $hasDbMigrations, 'detector'),
            'required_env' => $manifest['required_env'],
            'required_services' => $manifest['services'],
            'detected_services' => $manifest['components'] ?? [],
            'vulnerability_findings' => $vulnerabilityFindings,
            'warnings' => $warnings,
            'has_db_migrations' => $hasDbMigrations,
        ];
    }

    /**
     * Detect a stack within a normalized directory scope across all 14 supported technologies.
     *
     * @param  array<int, string>  $entries
     * @param  array<string, string>  $metadata
     * @return array{manifest: array<string, mixed>, warnings: array<int, string>}
     */
    private function detectDirectoryStack(string $rootDir, array $entries, array $metadata, ?string $preferredFramework = null): array
    {
        $warnings = [];
        $envExampleKeys = $this->extractRequiredKeysFromEnvExample($metadata['.env.example'] ?? '');

        // Explicit custom-dockerfile preference check first
        if ($preferredFramework === 'custom-dockerfile' && isset($metadata['Dockerfile'])) {
            $this->scanner->assertSafeCustomDockerfile($metadata['Dockerfile']);
            $manifest = $this->makeManifest('custom-dockerfile', 'oci-sandboxed', $rootDir, 8080, '/health', 'dockerfile-restricted', 'container-cmd', [], $envExampleKeys);

            return ['manifest' => $manifest, 'warnings' => $warnings];
        }

        // 1. Laravel + MySQL
        if (isset($metadata['composer.json']) && in_array('artisan', $entries, true)) {
            $composer = json_decode($metadata['composer.json'], true) ?: [];
            $requires = array_merge((array) ($composer['require'] ?? []), (array) ($composer['require-dev'] ?? []));
            if (isset($requires['laravel/framework'])) {
                if (! isset($metadata['composer.lock'])) {
                    $warnings[] = 'composer.lock is missing; deterministic lockfile builds are strongly recommended.';
                }
                $requiredEnv = array_values(array_unique(array_merge(
                    ['APP_KEY', 'DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'],
                    $envExampleKeys
                )));
                $services = [['type' => 'mysql', 'name' => 'main']];
                if (isset($requires['predis/predis'])) {
                    $services[] = ['type' => 'redis', 'name' => 'cache'];
                }
                $manifest = $this->makeManifest(
                    'laravel-mysql',
                    'php-8.3-fpm',
                    $rootDir,
                    8080,
                    '/up',
                    'composer-lockfile',
                    'php-fpm-nginx-nonroot',
                    $services,
                    $requiredEnv,
                    ['/app/storage/app']
                );

                return ['manifest' => $manifest, 'warnings' => $warnings];
            }
        }

        // 2. WordPress + MySQL
        $hasWpCoreMarkers = in_array('wp-login.php', $entries, true)
            || in_array('wp-config-sample.php', $entries, true)
            || in_array('wp-config.php', $entries, true)
            || $this->hasPathPrefix($entries, 'wp-content/');
        if ($hasWpCoreMarkers) {
            $requiredEnv = array_values(array_unique(array_merge(
                ['WORDPRESS_DB_HOST', 'WORDPRESS_DB_NAME', 'WORDPRESS_DB_USER', 'WORDPRESS_DB_PASSWORD'],
                $envExampleKeys
            )));
            $manifest = $this->makeManifest(
                'wordpress',
                'php-8.3-wordpress',
                $rootDir,
                8080,
                '/',
                'wordpress-overlay',
                'wordpress-nonroot',
                [['type' => 'mysql', 'name' => 'main']],
                $requiredEnv,
                ['/var/www/html/wp-content/uploads']
            );

            return ['manifest' => $manifest, 'warnings' => $warnings];
        }

        // 3. ASP.NET Core (.NET 8)
        $csprojKey = $this->findExtensionKey($metadata, '.csproj');
        if ($csprojKey !== null && ! str_contains($csprojKey, '/')) {
            $manifest = $this->makeManifest(
                'aspnet-core',
                'dotnet-8.0',
                $rootDir,
                8080,
                '/health',
                'dotnet-publish',
                'dotnet-kestrel',
                [],
                $envExampleKeys
            );

            return ['manifest' => $manifest, 'warnings' => $warnings];
        }

        // 4. Java / Spring Boot (Maven pom.xml)
        if (isset($metadata['pom.xml']) && str_contains(strtolower($metadata['pom.xml']), 'spring-boot')) {
            $services = $this->inferServicesFromText($metadata['pom.xml']);
            $manifest = $this->makeManifest(
                'java-spring',
                'java-21',
                $rootDir,
                8080,
                '/health',
                'maven-package',
                'java-jar',
                $services,
                $envExampleKeys
            );

            return ['manifest' => $manifest, 'warnings' => $warnings];
        }

        // 5. Go (go.mod)
        if (isset($metadata['go.mod'])) {
            $services = $this->inferServicesFromText($metadata['go.mod']);
            $manifest = $this->makeManifest(
                'go-http',
                'go-1.24',
                $rootDir,
                8080,
                '/health',
                'go-mod-build',
                'go-binary',
                $services,
                $envExampleKeys
            );

            return ['manifest' => $manifest, 'warnings' => $warnings];
        }

        // 6 & 7. Python (Django vs FastAPI)
        if (isset($metadata['requirements.txt'])) {
            $reqLower = strtolower($metadata['requirements.txt']);
            $services = $this->inferServicesFromText($reqLower);

            if (str_contains($reqLower, 'django') && in_array('manage.py', $entries, true)) {
                $manifest = $this->makeManifest(
                    'python-django',
                    'python-3.12',
                    $rootDir,
                    8000,
                    '/health/',
                    'pip-requirements',
                    'gunicorn-django',
                    $services,
                    $envExampleKeys
                );

                return ['manifest' => $manifest, 'warnings' => $warnings];
            }

            if (str_contains($reqLower, 'fastapi')) {
                $manifest = $this->makeManifest(
                    'python-fastapi',
                    'python-3.12',
                    $rootDir,
                    8000,
                    '/health',
                    'pip-requirements',
                    'uvicorn-server',
                    $services,
                    $envExampleKeys
                );

                return ['manifest' => $manifest, 'warnings' => $warnings];
            }
        }

        // 8, 9, 10, 11, 12. Node.js ecosystem (Next.js, Angular, Vue.js, React/Vite, Node/Express)
        if (isset($metadata['package.json'])) {
            $pkg = json_decode($metadata['package.json'], true) ?: [];
            $deps = array_merge((array) ($pkg['dependencies'] ?? []), (array) ($pkg['devDependencies'] ?? []));
            $hasLock = isset($metadata['package-lock.json'])
                || isset($metadata['pnpm-lock.yaml'])
                || isset($metadata['yarn.lock']);

            if (! $hasLock) {
                $warnings[] = 'No Node lockfile (package-lock.json / pnpm-lock.yaml / yarn.lock) found.';
            }

            if (isset($deps['next'])) {
                $manifest = $this->makeManifest('nextjs', 'node-22', $rootDir, 3000, '/', 'nextjs-standalone', 'nextjs-server', [], $envExampleKeys);

                return ['manifest' => $manifest, 'warnings' => $warnings];
            }

            if (isset($metadata['angular.json']) || isset($deps['@angular/core'])) {
                $manifest = $this->makeManifest('angular', 'node-22', $rootDir, 8080, '/', 'angular-static-build', 'nginx-spa-unprivileged', [], $envExampleKeys);

                return ['manifest' => $manifest, 'warnings' => $warnings];
            }

            if (isset($deps['vue'])) {
                $manifest = $this->makeManifest('vuejs', 'node-22', $rootDir, 8080, '/', 'vue-static-build', 'nginx-spa-unprivileged', [], $envExampleKeys);

                return ['manifest' => $manifest, 'warnings' => $warnings];
            }

            if (isset($deps['vite']) && (isset($deps['react']) || isset($deps['react-dom']))) {
                $manifest = $this->makeManifest('react-vite', 'node-22', $rootDir, 8080, '/', 'vite-static-build', 'nginx-spa-unprivileged', [], $envExampleKeys);

                return ['manifest' => $manifest, 'warnings' => $warnings];
            }

            if (isset($deps['express']) || isset($deps['ws']) || isset($pkg['scripts']['start'])) {
                $services = $this->inferNodeServices($deps, $envExampleKeys);
                $manifest = $this->makeManifest('node-express', 'node-22', $rootDir, 3000, '/health', 'node-lockfile', 'npm-start', $services, $envExampleKeys);

                return ['manifest' => $manifest, 'warnings' => $warnings];
            }
        }

        // 13. Custom Sandboxed Dockerfile
        if (isset($metadata['Dockerfile'])) {
            $this->scanner->assertSafeCustomDockerfile($metadata['Dockerfile']);
            $healthPath = in_array('health.json', $entries, true) ? '/health.json' : '/health';
            $manifest = $this->makeManifest(
                'custom-dockerfile',
                'oci-sandboxed',
                $rootDir,
                8080,
                $healthPath,
                'dockerfile-restricted',
                'container-cmd',
                [],
                $envExampleKeys
            );

            return ['manifest' => $manifest, 'warnings' => $warnings];
        }

        // 14. HTML / CSS / JS Static Site
        if (in_array('index.html', $entries, true) || in_array('public/index.html', $entries, true)) {
            $staticRoot = in_array('index.html', $entries, true)
                ? $rootDir
                : ($rootDir === '.' ? 'public' : $rootDir.'/public');

            $manifest = $this->makeManifest('html-static', 'nginx-static-1.27', $staticRoot, 8080, '/', 'static-copy', 'nginx-unprivileged');

            return ['manifest' => $manifest, 'warnings' => $warnings];
        }

        if ($preferredFramework !== null) {
            throw new InvalidArgumentException("Unable to verify required project files for selected framework '{$preferredFramework}'.");
        }

        throw new InvalidArgumentException(
            'Could not detect a supported DeployPilot V2 framework across the 14 verified stacks. Add deploypilot.json or required project files.'
        );
    }

    /**
     * Detect multi-folder monorepo structures (e.g. frontend/ + backend/, web/ + api/ + worker/ + scheduler/ + ws/).
     *
     * @param  array<int, string>  $entries
     * @param  array<string, string>  $metadata
     * @return array{manifest: array<string, mixed>, warnings: array<int, string>}|null
     */
    private function detectMonorepoComponents(string $baseRoot, array $entries, array $metadata): ?array
    {
        // Do not treat standard single-app directories as monorepo services
        if (isset($metadata['package.json']) || isset($metadata['composer.json']) || isset($metadata['requirements.txt']) || isset($metadata['go.mod']) || isset($metadata['pom.xml'])) {
            $rootPkg = isset($metadata['package.json']) ? (json_decode($metadata['package.json'], true) ?: []) : [];
            if (empty($rootPkg['workspaces'])) {
                return null;
            }
        }

        $candidateDirs = [
            'frontend' => 'frontend',
            'web' => 'frontend',
            'client' => 'frontend',
            'backend' => 'backend',
            'api' => 'api',
            'server' => 'backend',
            'worker' => 'worker',
            'scheduler' => 'scheduler',
            'websocket' => 'websocket',
            'ws' => 'websocket',
        ];

        $components = [];
        $allServices = [];
        $allRequiredEnv = $this->extractRequiredKeysFromEnvExample($metadata['.env.example'] ?? '');
        $warnings = [];

        foreach ($candidateDirs as $folder => $defaultRole) {
            $subEntries = [];
            foreach ($entries as $e) {
                if (str_starts_with($e, $folder.'/')) {
                    $subEntries[] = substr($e, strlen($folder) + 1);
                }
            }
            if ($subEntries === []) {
                continue;
            }

            $subMeta = [];
            foreach ($metadata as $k => $v) {
                if (str_starts_with($k, $folder.'/')) {
                    $subMeta[substr($k, strlen($folder) + 1)] = $v;
                }
            }

            $compRoot = $baseRoot === '.' ? $folder : "{$baseRoot}/{$folder}";
            try {
                $detected = $this->detectDirectoryStack($compRoot, $subEntries, $subMeta);
            } catch (InvalidArgumentException) {
                continue;
            }

            $m = $detected['manifest'];
            $warnings = array_merge($warnings, $detected['warnings']);
            $allRequiredEnv = array_values(array_unique(array_merge($allRequiredEnv, $m['required_env'])));
            foreach ($m['services'] as $svc) {
                $allServices[$svc['type'].':'.$svc['name']] = $svc;
            }

            $startProfile = $m['start_profile'];
            $port = (int) $m['port'];
            $healthPath = (string) $m['health_path'];

            if ($defaultRole === 'worker') {
                $port = null;
                $healthPath = null;
                if ($m['framework'] === 'node-express' && in_array('worker.js', $subEntries, true)) {
                    $startProfile = 'node-worker';
                } elseif ($m['framework'] === 'python-fastapi' && in_array('worker.py', $subEntries, true)) {
                    $startProfile = 'python-worker';
                }
            } elseif ($defaultRole === 'scheduler') {
                $port = null;
                $healthPath = null;
                if ($m['framework'] === 'node-express' && in_array('scheduler.js', $subEntries, true)) {
                    $startProfile = 'node-scheduler';
                } elseif ($m['framework'] === 'python-fastapi' && in_array('scheduler.py', $subEntries, true)) {
                    $startProfile = 'python-scheduler';
                }
            } elseif ($defaultRole === 'websocket' && $m['framework'] === 'node-express' && in_array('ws-server.js', $subEntries, true)) {
                $startProfile = 'node-websocket';
            }

            $components[] = [
                'name' => $defaultRole === 'frontend' ? 'frontend' : $folder,
                'role' => $defaultRole,
                'framework' => $m['framework'],
                'runtime' => $m['runtime'],
                'root_dir' => $compRoot,
                'port' => $port,
                'health_path' => $healthPath,
                'build_profile' => $m['build_profile'],
                'start_profile' => $startProfile,
                'ram_limit_mb' => 256,
            ];
        }

        if (count($components) < 2) {
            return null;
        }

        // Choose primary routed component (prefer frontend -> api -> backend -> first networked)
        $primary = $components[0];
        foreach (['frontend', 'api', 'backend', 'websocket'] as $preferredRole) {
            foreach ($components as $c) {
                if ($c['role'] === $preferredRole && $c['port'] !== null) {
                    $primary = $c;
                    break 2;
                }
            }
        }

        $manifest = [
            'schema_version' => 2,
            'framework' => $primary['framework'],
            'runtime' => $primary['runtime'],
            'root_dir' => $primary['root_dir'],
            'port' => $primary['port'] ?? 8080,
            'health_path' => $primary['health_path'] ?? '/',
            'build_profile' => $primary['build_profile'],
            'start_profile' => $primary['start_profile'],
            'services' => array_values($allServices),
            'components' => $components,
            'required_env' => $allRequiredEnv,
            'persistent_paths' => [],
        ];

        return ['manifest' => $manifest, 'warnings' => $warnings];
    }

    /**
     * @param  array<int, array{type: string, name: string}>  $services
     * @param  array<int, string>  $requiredEnv
     * @param  array<int, string>  $persistentPaths
     * @return array<string, mixed>
     */
    private function makeManifest(
        string $framework,
        string $runtime,
        string $rootDir,
        int $port,
        string $healthPath,
        string $buildProfile,
        string $startProfile,
        array $services = [],
        array $requiredEnv = [],
        array $persistentPaths = [],
    ): array {
        return [
            'schema_version' => 2,
            'framework' => $framework,
            'runtime' => $runtime,
            'root_dir' => $rootDir,
            'port' => $port,
            'health_path' => $healthPath,
            'build_profile' => $buildProfile,
            'start_profile' => $startProfile,
            'services' => $services,
            'components' => [],
            'required_env' => $requiredEnv,
            'persistent_paths' => $persistentPaths,
        ];
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed>
     */
    private function compileBuildPlan(array $manifest, bool $hasDbMigrations, string $source): array
    {
        $framework = (string) $manifest['framework'];

        return [
            'source' => $source,
            'framework' => $framework,
            'template' => $framework === 'custom-dockerfile' ? 'Dockerfile (policy-validated)' : "templates/{$framework}/Dockerfile.tpl",
            'runtime' => $manifest['runtime'],
            'root_dir' => $manifest['root_dir'],
            'build_profile' => $manifest['build_profile'],
            'start_profile' => $manifest['start_profile'],
            'port' => (int) $manifest['port'],
            'health_path' => (string) $manifest['health_path'],
            'components' => $manifest['components'] ?? [],
            'services' => $manifest['services'] ?? [],
            'persistent_paths' => $manifest['persistent_paths'] ?? [],
            'non_root_uid' => in_array($framework, ['html-static', 'react-vite', 'vuejs', 'angular'], true) ? 101 : 65532,
            'read_only_rootfs' => ! in_array($framework, ['laravel-mysql', 'wordpress', 'python-django', 'nextjs'], true),
            'cap_drop' => ['ALL'],
            'no_new_privileges' => true,
            'has_db_migrations' => $hasDbMigrations,
            'requires_migration_approval' => $framework === 'laravel-mysql' && $hasDbMigrations,
        ];
    }

    /**
     * @param  array<string, mixed>  $deps
     * @param  array<int, string>  $envExampleKeys
     * @return array<int, array{type: string, name: string}>
     */
    private function inferNodeServices(array $deps, array $envExampleKeys): array
    {
        $services = [];
        if (isset($deps['pg']) || in_array('DATABASE_URL', $envExampleKeys, true)) {
            $services[] = ['type' => 'postgresql', 'name' => 'main'];
        } elseif (isset($deps['mysql2']) || isset($deps['mysql'])) {
            $services[] = ['type' => 'mysql', 'name' => 'main'];
        }
        if (isset($deps['mongodb']) || isset($deps['mongoose']) || in_array('MONGODB_URI', $envExampleKeys, true)) {
            $services[] = ['type' => 'mongodb', 'name' => 'docstore'];
        }
        if (isset($deps['redis']) || isset($deps['ioredis']) || in_array('REDIS_URL', $envExampleKeys, true)) {
            $services[] = ['type' => 'redis', 'name' => 'cache'];
        }

        return $services;
    }

    /**
     * @return array<int, array{type: string, name: string}>
     */
    private function inferServicesFromText(string $text): array
    {
        $lower = strtolower($text);
        $services = [];
        if (str_contains($lower, 'psycopg') || str_contains($lower, 'asyncpg') || str_contains($lower, 'postgresql') || str_contains($lower, 'pgx')) {
            $services[] = ['type' => 'postgresql', 'name' => 'main'];
        } elseif (str_contains($lower, 'pymysql') || str_contains($lower, 'mysqlclient') || str_contains($lower, 'mysql-connector') || str_contains($lower, 'go-sql-driver/mysql')) {
            $services[] = ['type' => 'mysql', 'name' => 'main'];
        }
        if (str_contains($lower, 'pymongo') || str_contains($lower, 'motor') || str_contains($lower, 'mongo-driver')) {
            $services[] = ['type' => 'mongodb', 'name' => 'docstore'];
        }
        if (str_contains($lower, 'redis')) {
            $services[] = ['type' => 'redis', 'name' => 'cache'];
        }

        return $services;
    }

    /**
     * @return array<int, string>
     */
    private function extractRequiredKeysFromEnvExample(string $content): array
    {
        if (trim($content) === '') {
            return [];
        }

        $required = [];
        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || ! str_contains($trimmed, '=')) {
                continue;
            }

            [$key, $val] = explode('=', $trimmed, 2);
            $key = trim($key);
            $val = trim($val, " \t\"'");

            if (! preg_match('/^[A-Z][A-Z0-9_]{1,63}$/', $key)) {
                continue;
            }

            if ($val === '' || preg_match('/(?:KEY|SECRET|PASSWORD|TOKEN|DATABASE_URL|MONGODB_URI|REDIS_URL|DB_HOST|DB_PASS)/', $key)) {
                $required[] = $key;
            }
        }

        return array_values(array_unique($required));
    }

    /**
     * @param  array<int, string>  $entries
     */
    private function detectMigrationFiles(array $entries): bool
    {
        foreach ($entries as $entry) {
            if (str_starts_with($entry, 'database/migrations/') && str_ends_with($entry, '.php')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $entries
     */
    private function hasPathPrefix(array $entries, string $prefix): bool
    {
        foreach ($entries as $e) {
            if (str_starts_with($e, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, string>  $metadata
     */
    private function findMetadataKey(array $metadata, string $basename): ?string
    {
        if (isset($metadata[$basename])) {
            return $basename;
        }
        foreach (array_keys($metadata) as $k) {
            if (basename($k) === $basename) {
                return $k;
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $metadata
     */
    private function findExtensionKey(array $metadata, string $ext): ?string
    {
        foreach (array_keys($metadata) as $k) {
            if (str_ends_with(strtolower($k), $ext)) {
                return $k;
            }
        }

        return null;
    }

    /**
     * @param  array<int, string>  $entries
     * @param  array<string, string>  $metadata
     * @return array{0: string, 1: array<int, string>, 2: array<string, string>}
     */
    private function normalizeRootPrefix(array $entries, array $metadata): array
    {
        $topSegments = [];
        foreach ($entries as $entry) {
            if (! str_contains($entry, '/')) {
                return ['.', $entries, $metadata];
            }
            $topSegments[explode('/', $entry, 2)[0]] = true;
        }

        if (count($topSegments) !== 1) {
            return ['.', $entries, $metadata];
        }

        $prefix = (string) array_key_first($topSegments);
        if (in_array($prefix, ['public', 'src', 'app', 'database', 'wp-content', 'frontend', 'backend', 'api'], true)) {
            return ['.', $entries, $metadata];
        }

        $strippedEntries = array_map(
            fn (string $e) => substr($e, strlen($prefix) + 1),
            $entries
        );

        $strippedMeta = [];
        foreach ($metadata as $k => $v) {
            $newKey = str_starts_with($k, $prefix.'/') ? substr($k, strlen($prefix) + 1) : $k;
            $strippedMeta[$newKey] = $v;
        }

        return [$prefix, $strippedEntries, $strippedMeta];
    }
}
