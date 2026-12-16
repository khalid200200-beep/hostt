<?php

declare(strict_types=1);

namespace App\Domain\Deployments;

use App\Domain\Security\ZipValidationReport;
use InvalidArgumentException;

class FrameworkDetector
{
    public function __construct(
        private readonly ManifestValidator $manifestValidator
    ) {}

    /**
     * Deterministically analyze a validated ZipValidationReport without executing any code.
     *
     * @return array{
     *   framework: string,
     *   runtime: string,
     *   manifest: array<string, mixed>,
     *   build_plan: array<string, mixed>,
     *   required_env: array<int, string>,
     *   required_services: array<int, array{type: string, name: string}>,
     *   warnings: array<int, string>,
     *   has_db_migrations: bool
     * }
     */
    public function detect(ZipValidationReport $report, ?string $preferredFramework = null): array
    {
        if (! $report->valid) {
            throw new InvalidArgumentException('Cannot run detector on an invalid ZIP report.');
        }

        // Normalize common single top-level folder prefix if all entries share it
        [$rootDir, $relativeEntries, $relativeMetadata] = $this->normalizeRootPrefix($report->entries, $report->metadataFiles);

        $warnings = $report->warnings;
        $hasDbMigrations = $this->detectMigrationFiles($relativeEntries);

        // 1. If deploypilot.json exists, validate strictly against official schema first!
        if (isset($relativeMetadata['deploypilot.json'])) {
            $manifest = $this->manifestValidator->validateJson($relativeMetadata['deploypilot.json']);
            if ($manifest['root_dir'] === '.' && $rootDir !== '.') {
                $manifest['root_dir'] = $rootDir;
            }

            $envExampleKeys = $this->extractRequiredKeysFromEnvExample($relativeMetadata['.env.example'] ?? '');
            $requiredEnv = array_values(array_unique(array_merge($manifest['required_env'], $envExampleKeys)));
            $manifest['required_env'] = $requiredEnv;

            return [
                'framework' => (string) $manifest['framework'],
                'runtime' => (string) $manifest['runtime'],
                'manifest' => $manifest,
                'build_plan' => $this->compileBuildPlan($manifest, $hasDbMigrations, 'manifest'),
                'required_env' => $requiredEnv,
                'required_services' => $manifest['services'],
                'warnings' => $warnings,
                'has_db_migrations' => $hasDbMigrations,
            ];
        }

        // 2. Deterministic file/lockfile/dependency inspection (zero code execution)
        $envExampleKeys = $this->extractRequiredKeysFromEnvExample($relativeMetadata['.env.example'] ?? '');

        // Check Laravel + MySQL
        if (isset($relativeMetadata['composer.json']) && in_array('artisan', $relativeEntries, true)) {
            $composer = json_decode($relativeMetadata['composer.json'], true) ?: [];
            $requires = array_merge((array) ($composer['require'] ?? []), (array) ($composer['require-dev'] ?? []));
            if (isset($requires['laravel/framework'])) {
                if (! isset($relativeMetadata['composer.lock'])) {
                    $warnings[] = 'composer.lock is missing; deterministic lockfile builds are strongly recommended.';
                }
                $requiredEnv = array_values(array_unique(array_merge(
                    ['APP_KEY', 'DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'],
                    $envExampleKeys
                )));
                $manifest = [
                    'schema_version' => 1,
                    'framework' => 'laravel-mysql',
                    'runtime' => 'php-8.3-fpm',
                    'root_dir' => $rootDir,
                    'port' => 8080,
                    'health_path' => '/up',
                    'build_profile' => 'composer-lockfile',
                    'start_profile' => 'php-fpm-nginx-nonroot',
                    'services' => [['type' => 'mysql', 'name' => 'main']],
                    'required_env' => $requiredEnv,
                    'persistent_paths' => ['/app/storage/app'],
                ];

                return [
                    'framework' => 'laravel-mysql',
                    'runtime' => 'php-8.3-fpm',
                    'manifest' => $manifest,
                    'build_plan' => $this->compileBuildPlan($manifest, $hasDbMigrations, 'detector'),
                    'required_env' => $requiredEnv,
                    'required_services' => $manifest['services'],
                    'warnings' => $warnings,
                    'has_db_migrations' => $hasDbMigrations,
                ];
            }
        }

        // Check Node-based frameworks (Next.js, React/Vite, Node/Express)
        if (isset($relativeMetadata['package.json'])) {
            $pkg = json_decode($relativeMetadata['package.json'], true) ?: [];
            $deps = array_merge((array) ($pkg['dependencies'] ?? []), (array) ($pkg['devDependencies'] ?? []));
            $hasLock = isset($relativeMetadata['package-lock.json'])
                || isset($relativeMetadata['pnpm-lock.yaml'])
                || isset($relativeMetadata['yarn.lock']);

            if (! $hasLock) {
                $warnings[] = 'No Node lockfile (package-lock.json / pnpm-lock.yaml / yarn.lock) found.';
            }

            if (isset($deps['next'])) {
                $manifest = [
                    'schema_version' => 1,
                    'framework' => 'nextjs',
                    'runtime' => 'node-22',
                    'root_dir' => $rootDir,
                    'port' => 3000,
                    'health_path' => '/',
                    'build_profile' => 'nextjs-standalone',
                    'start_profile' => 'nextjs-server',
                    'services' => [],
                    'required_env' => $envExampleKeys,
                    'persistent_paths' => [],
                ];

                return [
                    'framework' => 'nextjs',
                    'runtime' => 'node-22',
                    'manifest' => $manifest,
                    'build_plan' => $this->compileBuildPlan($manifest, false, 'detector'),
                    'required_env' => $envExampleKeys,
                    'required_services' => [],
                    'warnings' => $warnings,
                    'has_db_migrations' => false,
                ];
            }

            if (isset($deps['vite']) && (isset($deps['react']) || isset($deps['react-dom']))) {
                $manifest = [
                    'schema_version' => 1,
                    'framework' => 'react-vite',
                    'runtime' => 'node-22',
                    'root_dir' => $rootDir,
                    'port' => 8080,
                    'health_path' => '/',
                    'build_profile' => 'vite-static-build',
                    'start_profile' => 'nginx-spa-unprivileged',
                    'services' => [],
                    'required_env' => $envExampleKeys,
                    'persistent_paths' => [],
                ];

                return [
                    'framework' => 'react-vite',
                    'runtime' => 'node-22',
                    'manifest' => $manifest,
                    'build_plan' => $this->compileBuildPlan($manifest, false, 'detector'),
                    'required_env' => $envExampleKeys,
                    'required_services' => [],
                    'warnings' => $warnings,
                    'has_db_migrations' => false,
                ];
            }

            if (isset($deps['express']) || isset($pkg['scripts']['start'])) {
                $services = [];
                if (isset($deps['pg']) || in_array('DATABASE_URL', $envExampleKeys, true)) {
                    $services[] = ['type' => 'postgresql', 'name' => 'main'];
                } elseif (isset($deps['mysql2'])) {
                    $services[] = ['type' => 'mysql', 'name' => 'main'];
                }

                $manifest = [
                    'schema_version' => 1,
                    'framework' => 'node-express',
                    'runtime' => 'node-22',
                    'root_dir' => $rootDir,
                    'port' => 3000,
                    'health_path' => '/health',
                    'build_profile' => 'node-lockfile',
                    'start_profile' => 'npm-start',
                    'services' => $services,
                    'required_env' => $envExampleKeys,
                    'persistent_paths' => [],
                ];

                return [
                    'framework' => 'node-express',
                    'runtime' => 'node-22',
                    'manifest' => $manifest,
                    'build_plan' => $this->compileBuildPlan($manifest, false, 'detector'),
                    'required_env' => $envExampleKeys,
                    'required_services' => $services,
                    'warnings' => $warnings,
                    'has_db_migrations' => false,
                ];
            }
        }

        // Check HTML/CSS/JS Static Site
        if (in_array('index.html', $relativeEntries, true) || in_array('public/index.html', $relativeEntries, true)) {
            $staticRoot = in_array('index.html', $relativeEntries, true)
                ? $rootDir
                : ($rootDir === '.' ? 'public' : $rootDir.'/public');

            $manifest = [
                'schema_version' => 1,
                'framework' => 'html-static',
                'runtime' => 'nginx-static-1.27',
                'root_dir' => $staticRoot,
                'port' => 8080,
                'health_path' => '/',
                'build_profile' => 'static-copy',
                'start_profile' => 'nginx-unprivileged',
                'services' => [],
                'required_env' => [],
                'persistent_paths' => [],
            ];

            return [
                'framework' => 'html-static',
                'runtime' => 'nginx-static-1.27',
                'manifest' => $manifest,
                'build_plan' => $this->compileBuildPlan($manifest, false, 'detector'),
                'required_env' => [],
                'required_services' => [],
                'warnings' => $warnings,
                'has_db_migrations' => false,
            ];
        }

        if ($preferredFramework !== null) {
            throw new InvalidArgumentException("Unable to verify required project files for selected framework '{$preferredFramework}'.");
        }

        throw new InvalidArgumentException(
            'Could not detect a supported MVP framework (HTML/CSS/JS, React/Vite, Node/Express, Next.js, or Laravel + MySQL). Add deploypilot.json or required project files.'
        );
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
            'template' => "templates/{$framework}/Dockerfile.tpl",
            'runtime' => $manifest['runtime'],
            'root_dir' => $manifest['root_dir'],
            'build_profile' => $manifest['build_profile'],
            'start_profile' => $manifest['start_profile'],
            'port' => (int) $manifest['port'],
            'health_path' => (string) $manifest['health_path'],
            'non_root_uid' => 65532,
            'read_only_rootfs' => $framework !== 'laravel-mysql',
            'cap_drop' => ['ALL'],
            'no_new_privileges' => true,
            'has_db_migrations' => $hasDbMigrations,
            'requires_migration_approval' => $framework === 'laravel-mysql' && $hasDbMigrations,
        ];
    }

    /**
     * Extract unassigned or placeholder keys from .env.example without guessing credentials.
     *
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

            // Treat blank values or sensitive keys as required customer configuration
            if ($val === '' || preg_match('/(?:KEY|SECRET|PASSWORD|TOKEN|DATABASE_URL|DB_HOST|DB_PASS)/', $key)) {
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
        if (in_array($prefix, ['public', 'src', 'app', 'database'], true)) {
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
