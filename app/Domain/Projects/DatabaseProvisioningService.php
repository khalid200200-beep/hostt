<?php

declare(strict_types=1);

namespace App\Domain\Projects;

use App\Domain\Identity\AuthContext;
use App\Domain\Security\ApiProblemException;
use App\Domain\Security\AuditLogger;
use App\Infrastructure\Providers\WorkerRpcClient;
use App\Models\DatabaseResource;
use App\Models\EnvironmentVariable;
use App\Models\Project;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DatabaseProvisioningService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly WorkerRpcClient $workerClient,
    ) {}

    public function provisionDatabase(
        Project $project,
        string $engine,
        string $name,
        AuthContext $ctx,
        bool $injectEnvironment = true,
    ): DatabaseResource {
        if (! in_array($engine, ['postgresql', 'mysql', 'mongodb', 'redis'], true)) {
            throw new ApiProblemException(422, 'UNSUPPORTED_DB_ENGINE', 'Supported managed data engines are postgresql, mysql, mongodb, and redis.');
        }

        if (! preg_match('/^[a-z][a-z0-9_]{1,31}$/', $name)) {
            throw new ApiProblemException(422, 'INVALID_DB_NAME', 'Database resource name must match ^[a-z][a-z0-9_]{1,31}$.');
        }

        [$dbResource, $rawPassword] = DB::transaction(function () use ($project, $engine, $name) {
            Project::query()->where('id', $project->id)->lockForUpdate()->first();

            $tenant = $project->tenant()->with('activeSubscription.plan')->first();
            $plan = $tenant?->activeSubscription?->plan;
            $maxDbs = (int) ($plan?->max_databases ?? 1);

            $currentTenantDbCount = DatabaseResource::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('status', '!=', 'deleted')
                ->count();

            if ($currentTenantDbCount >= $maxDbs) {
                throw new ApiProblemException(
                    429,
                    'PLAN_DATABASE_QUOTA_EXCEEDED',
                    "Your current plan allows at most {$maxDbs} managed data service(s)."
                );
            }

            if (DatabaseResource::query()->where('project_id', $project->id)->where('name', $name)->exists()) {
                throw new ApiProblemException(409, 'DATABASE_NAME_EXISTS', "Data service '{$name}' already exists on this project.");
            }

            $shortProj = substr(str_replace('-', '', $project->id), 0, 10);
            $dbName = "dp_{$shortProj}_{$name}";
            $username = "u_{$shortProj}_".strtolower(Str::random(4));
            $rawPassword = Str::random(28);
            $host = "db-{$name}";
            $port = match ($engine) {
                'postgresql' => 5432,
                'mysql' => 3306,
                'mongodb' => 27017,
                'redis' => 6379,
            };

            $dbResource = DatabaseResource::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'engine' => $engine,
                'name' => $name,
                'status' => 'provisioning',
                'host' => $host,
                'port' => $port,
                'database_name' => $dbName,
                'username' => $username,
                'encrypted_password' => Crypt::encryptString($rawPassword),
                'storage_quota_mb' => min(1024, max(128, (int) ($project->storage_limit_mb / 2))),
            ]);

            return [$dbResource, $rawPassword];
        });

        // In real_docker mode, launch an actual isolated container attached ONLY to the project's private Docker network!
        $isRealDocker = config('deploypilot.deployment_provider') === 'real_docker';
        if ($isRealDocker) {
            try {
                $workerRes = $this->workerClient->invoke([
                    'operation' => 'provision_data_service',
                    'project_id' => $project->id,
                    'engine' => $engine,
                    'name' => $name,
                    'database_name' => $dbResource->database_name,
                    'username' => $dbResource->username,
                    'password' => $rawPassword,
                ], 120.0);

                $info = (array) ($workerRes['result'] ?? []);
                $dbResource->update([
                    'status' => 'ready',
                    'host' => (string) ($info['host'] ?? $dbResource->host),
                    'port' => (int) ($info['port'] ?? $dbResource->port),
                    'container_identifier' => $info['container_identifier'] ?? null,
                    'volume_identifier' => $info['volume_identifier'] ?? null,
                    'network_identifier' => $info['network_identifier'] ?? null,
                ]);
                if (! empty($info['network_identifier']) && $project->network_identifier === null) {
                    $project->update(['network_identifier' => (string) $info['network_identifier']]);
                }
            } catch (\Throwable $e) {
                $dbResource->delete();
                throw new ApiProblemException(500, 'DB_CONTAINER_PROVISION_FAILED', $e->getMessage());
            }
        } else {
            $dbResource->update(['status' => 'ready']);
        }

        if ($injectEnvironment) {
            $host = $dbResource->host;
            $port = $dbResource->port;
            $dbName = $dbResource->database_name;
            $username = $dbResource->username;

            $pairs = match ($engine) {
                'postgresql' => [
                    'DATABASE_URL' => "postgresql://{$username}:{$rawPassword}@{$host}:{$port}/{$dbName}",
                    'PGHOST' => $host,
                    'PGPORT' => (string) $port,
                    'PGDATABASE' => $dbName,
                    'PGUSER' => $username,
                    'PGPASSWORD' => $rawPassword,
                ],
                'mysql' => [
                    'DB_CONNECTION' => 'mysql',
                    'DB_HOST' => $host,
                    'DB_PORT' => (string) $port,
                    'DB_DATABASE' => $dbName,
                    'DB_USERNAME' => $username,
                    'DB_PASSWORD' => $rawPassword,
                    'WORDPRESS_DB_HOST' => "{$host}:{$port}",
                    'WORDPRESS_DB_NAME' => $dbName,
                    'WORDPRESS_DB_USER' => $username,
                    'WORDPRESS_DB_PASSWORD' => $rawPassword,
                ],
                'mongodb' => [
                    'MONGODB_URI' => "mongodb://{$username}:{$rawPassword}@{$host}:{$port}/{$dbName}?authSource=admin",
                ],
                'redis' => [
                    'REDIS_URL' => "redis://:{$rawPassword}@{$host}:{$port}/0",
                    'REDIS_HOST' => $host,
                    'REDIS_PORT' => (string) $port,
                    'REDIS_PASSWORD' => $rawPassword,
                ],
            };

            foreach ($pairs as $k => $v) {
                EnvironmentVariable::query()->updateOrCreate(
                    ['project_id' => $project->id, 'key' => $k],
                    [
                        'tenant_id' => $project->tenant_id,
                        'encrypted_value' => EnvironmentVariable::encryptSecret($v),
                        'value_fingerprint' => EnvironmentVariable::computeFingerprint($v),
                        'is_secret' => true,
                        'updated_by_user_id' => $ctx->user()?->id,
                    ]
                );
            }
        }

        $this->auditLogger->record(
            action: 'database.provisioned',
            targetType: 'database_resource',
            targetId: $dbResource->id,
            tenantId: $project->tenant_id,
            projectId: $project->id,
            actorType: $ctx->actorType(),
            actorId: $ctx->actorId(),
            metadata: [
                'engine' => $engine,
                'name' => $name,
                'database_name' => $dbResource->database_name,
                'real_docker' => $isRealDocker,
            ]
        );

        return $dbResource->fresh();
    }
}
