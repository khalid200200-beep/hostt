<?php

declare(strict_types=1);

namespace App\Domain\Deployments;

use App\Domain\Identity\AuthContext;
use App\Domain\Security\ApiProblemException;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\ZipQuarantineValidator;
use App\Infrastructure\AI\AIProviderInterface;
use App\Models\Analysis;
use App\Models\Artifact;
use App\Models\Project;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class AnalysisService
{
    public function __construct(
        private readonly ZipQuarantineValidator $zipValidator,
        private readonly FrameworkDetector $detector,
        private readonly AIProviderInterface $aiProvider,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function analyzeArtifact(Project $project, Artifact $artifact, AuthContext $ctx, bool $useAi = true): Analysis
    {
        if ($artifact->project_id !== $project->id || $artifact->tenant_id !== $project->tenant_id) {
            throw new ApiProblemException(403, 'ARTIFACT_PROJECT_MISMATCH', 'Artifact does not belong to this project.');
        }

        $analysis = Analysis::query()->create([
            'tenant_id' => $project->tenant_id,
            'project_id' => $project->id,
            'upload_id' => $artifact->upload_id,
            'artifact_id' => $artifact->id,
            'status' => 'validating',
        ]);

        $localPath = $this->resolveArtifactPath($artifact);

        try {
            $report = $this->zipValidator->validateArchive($localPath);
            if (! $report->valid) {
                $analysis->update([
                    'status' => 'failed',
                    'error_code' => $report->rejectionCode ?? 'ZIP_INVALID',
                    'error_message' => $report->rejectionReason ?? 'Artifact validation failed.',
                    'completed_at' => now(),
                ]);
                throw new ApiProblemException(422, $report->rejectionCode ?? 'ZIP_INVALID', $report->rejectionReason ?? 'Artifact validation failed.');
            }

            $analysis->update(['status' => 'analyzing']);

            try {
                $detected = $this->detector->detect(
                    $report,
                    $project->detection_mode === 'manual' ? $project->framework : null
                );
            } catch (InvalidArgumentException $e) {
                $analysis->update([
                    'status' => 'failed',
                    'error_code' => 'ANALYSIS_DETECTION_FAILED',
                    'error_message' => $e->getMessage(),
                    'completed_at' => now(),
                ]);
                throw new ApiProblemException(422, 'ANALYSIS_DETECTION_FAILED', $e->getMessage());
            }

            // Check plan runtime compatibility (e.g. Static plan cannot run dynamic frameworks when deploying, flagged in warnings/status)
            $configuredKeys = $project->environmentVariables()->pluck('key')->all();
            $missingKeys = array_values(array_diff($detected['required_env'], $configuredKeys));

            // Check required database/data resources if service required
            $configuredDbs = $project->databaseResources()->where('status', 'ready')->pluck('engine')->all();
            $warnings = $detected['warnings'];
            foreach ($detected['required_services'] as $svc) {
                if (in_array($svc['type'], ['postgresql', 'mysql', 'mongodb', 'redis'], true) && ! in_array($svc['type'], $configuredDbs, true)) {
                    $warnings[] = "Project declares required service '{$svc['type']}' ({$svc['name']}); provision a managed data service or supply connection secrets.";
                }
            }

            $status = count($missingKeys) > 0 ? 'needs_configuration' : 'ready';

            $aiResult = ['assisted' => false, 'suggestions' => []];
            if ($useAi) {
                $aiResult = $this->aiProvider->adviseAnalysis($project, $analysis->id, [
                    'framework' => $detected['framework'],
                    'runtime' => $detected['runtime'],
                    'is_monorepo' => $detected['is_monorepo'] ?? false,
                    'component_count' => count($detected['detected_services'] ?? []),
                    'vulnerability_count' => count($detected['vulnerability_findings'] ?? []),
                    'missing_env_keys' => $missingKeys,
                    'has_db_migrations' => $detected['has_db_migrations'],
                    'warnings' => $warnings,
                ]);
            }

            $analysis->update([
                'status' => $status,
                'detected_framework' => $detected['framework'],
                'detected_runtime' => $detected['runtime'],
                'is_monorepo' => (bool) ($detected['is_monorepo'] ?? false),
                'manifest' => $detected['manifest'],
                'build_plan' => $detected['build_plan'],
                'missing_env_keys' => $missingKeys,
                'required_services' => $detected['required_services'],
                'detected_services' => $detected['detected_services'] ?? [],
                'secret_findings' => [],
                'vulnerability_findings' => $detected['vulnerability_findings'] ?? [],
                'warnings' => $warnings,
                'ai_assisted' => $aiResult['assisted'],
                'ai_suggestions' => $aiResult['suggestions'],
                'completed_at' => now(),
            ]);

            // Sync ProjectServiceModel rows for detected/manifest components (or primary service)
            $components = (array) ($detected['detected_services'] ?? []);
            if ($components === []) {
                $components = [[
                    'name' => 'app',
                    'role' => 'backend',
                    'framework' => $detected['framework'],
                    'runtime' => $detected['runtime'],
                    'root_dir' => (string) ($detected['manifest']['root_dir'] ?? '.'),
                    'port' => (int) ($detected['manifest']['port'] ?? 8080),
                    'health_path' => (string) ($detected['manifest']['health_path'] ?? '/'),
                    'build_profile' => (string) ($detected['manifest']['build_profile'] ?? 'static-copy'),
                    'start_profile' => (string) ($detected['manifest']['start_profile'] ?? 'nginx-unprivileged'),
                    'ram_limit_mb' => $project->ram_limit_mb,
                ]];
            }

            foreach ($components as $comp) {
                if (! is_array($comp) || empty($comp['name'])) {
                    continue;
                }
                \App\Models\ProjectServiceModel::query()->updateOrCreate(
                    ['project_id' => $project->id, 'name' => (string) $comp['name']],
                    [
                        'tenant_id' => $project->tenant_id,
                        'role' => (string) ($comp['role'] ?? 'backend'),
                        'framework' => (string) ($comp['framework'] ?? $detected['framework']),
                        'runtime' => (string) ($comp['runtime'] ?? $detected['runtime']),
                        'root_dir' => (string) ($comp['root_dir'] ?? '.'),
                        'port' => isset($comp['port']) ? (int) $comp['port'] : null,
                        'health_path' => isset($comp['health_path']) ? (string) $comp['health_path'] : null,
                        'build_profile' => (string) ($comp['build_profile'] ?? 'static-copy'),
                        'start_profile' => (string) ($comp['start_profile'] ?? 'npm-start'),
                        'ram_limit_mb' => (int) ($comp['ram_limit_mb'] ?? min(256, $project->ram_limit_mb)),
                    ]
                );
            }

            if ($project->framework === null) {
                $project->update(['framework' => $detected['framework']]);
            }

            $this->auditLogger->record(
                action: 'analysis.completed',
                targetType: 'analysis',
                targetId: $analysis->id,
                tenantId: $project->tenant_id,
                projectId: $project->id,
                actorType: $ctx->actorType(),
                actorId: $ctx->actorId(),
                metadata: [
                    'status' => $status,
                    'detected_framework' => $detected['framework'],
                    'missing_env_count' => count($missingKeys),
                ]
            );

            return $analysis->fresh();
        } finally {
            if ($artifact->storage_disk !== 'local' && is_file($localPath)) {
                @unlink($localPath);
            }
        }
    }

    /**
     * Re-evaluate an existing analysis after customer supplies missing environment variables.
     */
    public function refreshConfigurationReadiness(Analysis $analysis): Analysis
    {
        if (! in_array($analysis->status, ['needs_configuration', 'ready'], true)) {
            return $analysis;
        }

        $required = (array) ($analysis->manifest['required_env'] ?? []);
        $configured = $analysis->project->environmentVariables()->pluck('key')->all();
        $missing = array_values(array_diff($required, $configured));

        $analysis->update([
            'missing_env_keys' => $missing,
            'status' => count($missing) > 0 ? 'needs_configuration' : 'ready',
        ]);

        return $analysis->fresh();
    }

    private function resolveArtifactPath(Artifact $artifact): string
    {
        if ($artifact->storage_disk === 'local') {
            return Storage::disk('local')->path($artifact->storage_key);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'dp_art_');
        file_put_contents($tmp, Storage::disk($artifact->storage_disk)->get($artifact->storage_key));

        return $tmp;
    }
}
