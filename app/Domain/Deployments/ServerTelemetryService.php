<?php

declare(strict_types=1);

namespace App\Domain\Deployments;

use App\Infrastructure\Providers\WorkerRpcClient;
use App\Models\Project;
use App\Models\ResourceMetric;
use App\Models\Server;

class ServerTelemetryService
{
    public function __construct(
        private readonly WorkerRpcClient $workerClient
    ) {}

    /**
     * Refresh a Server record from real Linux host /proc/meminfo, disk_free_space, and sys_getloadavg
     * when use_live_host_telemetry is true OR when running in real_docker mode without synthetic overrides.
     */
    public function syncHostTelemetry(Server $server, bool $forceLiveSample = false): Server
    {
        if (! $forceLiveSample && ! $server->use_live_host_telemetry) {
            return $server;
        }

        $memInfo = $this->readLinuxMemInfo();
        $diskFreeBytes = @disk_free_space(base_path());
        $diskFreeGb = $diskFreeBytes !== false ? (int) floor($diskFreeBytes / (1024 * 1024 * 1024)) : $server->disk_free_gb;
        $loads = function_exists('sys_getloadavg') ? (sys_getloadavg() ?: [0.0]) : [0.0];

        $server->update([
            'total_vcpu' => $this->readCpuCount() ?: $server->total_vcpu,
            'total_ram_mb' => $memInfo['mem_total_mb'] ?: $server->total_ram_mb,
            'mem_available_mb' => $memInfo['mem_available_mb'] ?: $server->mem_available_mb,
            'disk_free_gb' => $diskFreeGb,
            'load_average' => round((float) ($loads[0] ?? 0.0), 2),
            'measured_at' => now(),
        ]);

        return $server->fresh();
    }

    /**
     * Sample real live container CPU/RAM/Network usage for a project and persist to resource_metrics.
     *
     * @return array<int, ResourceMetric>
     */
    public function collectProjectMetrics(Project $project): array
    {
        $recorded = [];

        if (config('deploypilot.deployment_provider') === 'real_docker') {
            try {
                $resp = $this->workerClient->invoke([
                    'operation' => 'collect_metrics',
                    'project_id' => $project->id,
                ], 20.0);

                $samples = (array) ($resp['result']['samples'] ?? []);
                foreach ($samples as $sample) {
                    if (! is_array($sample)) {
                        continue;
                    }
                    $cName = (string) ($sample['container_identifier'] ?? '');
                    $svcName = $this->inferServiceNameFromContainer($cName);
                    $recorded[] = ResourceMetric::query()->create([
                        'tenant_id' => $project->tenant_id,
                        'project_id' => $project->id,
                        'service_name' => $svcName,
                        'container_identifier' => $cName,
                        'cpu_percent' => (float) ($sample['cpu_percent'] ?? 0.0),
                        'ram_used_mb' => (float) ($sample['ram_used_mb'] ?? 0.0),
                        'ram_limit_mb' => (int) ($sample['ram_limit_mb'] ?? $project->ram_limit_mb),
                        'disk_used_mb' => 0.0,
                        'network_rx_kb' => (int) ($sample['network_rx_kb'] ?? 0),
                        'network_tx_kb' => (int) ($sample['network_tx_kb'] ?? 0),
                        'recorded_at' => now(),
                    ]);
                }
            } catch (\Throwable) {
                // Fail safely without disrupting application control flow
            }
        }

        return $recorded;
    }

    /**
     * Safely prune ONLY DeployPilot-labeled dangling build images without touching other host images.
     *
     * @return array<string, mixed>
     */
    public function pruneTemporaryBuildArtifacts(): array
    {
        if (config('deploypilot.deployment_provider') !== 'real_docker') {
            return ['pruned' => true, 'mode' => 'non_docker'];
        }

        $resp = $this->workerClient->invoke([
            'operation' => 'prune_dangling_build_cache',
        ], 35.0);

        return (array) ($resp['result'] ?? []);
    }

    /**
     * @return array{mem_total_mb: int, mem_available_mb: int}
     */
    public function readLinuxMemInfo(): array
    {
        if (! is_readable('/proc/meminfo')) {
            return ['mem_total_mb' => 0, 'mem_available_mb' => 0];
        }

        $raw = (string) file_get_contents('/proc/meminfo');
        $totalKb = 0;
        $availKb = 0;

        if (preg_match('/^MemTotal:\s+(\d+)\s+kB/m', $raw, $m1)) {
            $totalKb = (int) $m1[1];
        }
        if (preg_match('/^MemAvailable:\s+(\d+)\s+kB/m', $raw, $m2)) {
            $availKb = (int) $m2[1];
        }

        return [
            'mem_total_mb' => (int) floor($totalKb / 1024),
            'mem_available_mb' => (int) floor($availKb / 1024),
        ];
    }

    private function readCpuCount(): int
    {
        if (! is_readable('/proc/cpuinfo')) {
            return 0;
        }
        $raw = (string) file_get_contents('/proc/cpuinfo');

        return max(1, preg_match_all('/^processor\s*:/m', $raw));
    }

    private function inferServiceNameFromContainer(string $containerName): string
    {
        if (str_starts_with($containerName, 'dp-db-')) {
            $parts = explode('-', $containerName, 4);

            return 'db-'.($parts[3] ?? 'main');
        }
        if (str_starts_with($containerName, 'dp-svc-')) {
            $parts = explode('-', $containerName);

            return $parts[3] ?? 'service';
        }

        return 'app';
    }
}
