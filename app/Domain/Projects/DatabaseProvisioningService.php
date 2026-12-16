<?php

declare(strict_types=1);

namespace App\Domain\Projects;

use App\Domain\Identity\AuthContext;
use App\Domain\Security\ApiProblemException;
use App\Domain\Security\AuditLogger;
use App\Models\DatabaseResource;
use App\Models\EnvironmentVariable;
use App\Models\Project;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DatabaseProvisioningService
{
    public function __construct(
        private readonly AuditLogger $auditLogger
    ) {}

    public function provisionDatabase(
        Project $project,
        string $engine,
        string $name,
        AuthContext $ctx,
        bool $injectEnvironment = true,
    ): DatabaseResource {
        if (! in_array($engine, ['postgresql', 'mysql'], true)) {
            throw new ApiProblemException(422, 'UNSUPPORTED_DB_ENGINE', 'Supported template engines are postgresql and mysql.');
        }

        if (! preg_match('/^[a-z][a-z0-9_]{1,31}$/', $name)) {
            throw new ApiProblemException(422, 'INVALID_DB_NAME', 'Database resource name must match ^[a-z][a-z0-9_]{1,31}$.');
        }

        return DB::transaction(function () use ($project, $engine, $name, $ctx, $injectEnvironment) {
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
                    "Your current plan allows at most {$maxDbs} managed database(s)."
                );
            }

            if (DatabaseResource::query()->where('project_id', $project->id)->where('name', $name)->exists()) {
                throw new ApiProblemException(409, 'DATABASE_NAME_EXISTS', "Database '{$name}' already exists on this project.");
            }

            $shortProj = substr(str_replace('-', '', $project->id), 0, 10);
            $dbName = "dp_{$shortProj}_{$name}";
            $username = "u_{$shortProj}_".strtolower(Str::random(4));
            $rawPassword = Str::random(32);
            $host = $engine === 'postgresql' ? 'pg-isolated.deploypilot.internal' : 'mysql-isolated.deploypilot.internal';
            $port = $engine === 'postgresql' ? 5432 : 3306;

            $dbResource = DatabaseResource::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'engine' => $engine,
                'name' => $name,
                'status' => 'ready',
                'host' => $host,
                'port' => $port,
                'database_name' => $dbName,
                'username' => $username,
                'encrypted_password' => Crypt::encryptString($rawPassword),
                'storage_quota_mb' => min(1024, (int) ($project->storage_limit_mb / 2)),
            ]);

            if ($injectEnvironment) {
                $scheme = $engine === 'postgresql' ? 'postgresql' : 'mysql';
                $dsn = "{$scheme}://{$username}:{$rawPassword}@{$host}:{$port}/{$dbName}";

                $pairs = $engine === 'postgresql'
                    ? ['DATABASE_URL' => $dsn]
                    : [
                        'DB_HOST' => $host,
                        'DB_PORT' => (string) $port,
                        'DB_DATABASE' => $dbName,
                        'DB_USERNAME' => $username,
                        'DB_PASSWORD' => $rawPassword,
                    ];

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
                metadata: ['engine' => $engine, 'name' => $name, 'database_name' => $dbName]
            );

            return $dbResource;
        });
    }
}
