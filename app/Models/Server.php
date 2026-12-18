<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Server extends Model
{
    use HasUuids;

    protected $fillable = [
        'name',
        'role',
        'endpoint_url',
        'total_vcpu',
        'total_ram_mb',
        'mem_available_mb',
        'disk_free_gb',
        'load_average',
        'active_containers',
        'min_mem_available_mb',
        'min_disk_free_gb',
        'max_load_threshold',
        'accepting_builds',
        'max_concurrent_builds',
        'active_builds',
        'use_live_host_telemetry',
        'measured_at',
    ];

    protected function casts(): array
    {
        return [
            'total_vcpu' => 'integer',
            'total_ram_mb' => 'integer',
            'mem_available_mb' => 'integer',
            'disk_free_gb' => 'integer',
            'load_average' => 'float',
            'active_containers' => 'integer',
            'min_mem_available_mb' => 'integer',
            'min_disk_free_gb' => 'integer',
            'max_load_threshold' => 'float',
            'accepting_builds' => 'boolean',
            'max_concurrent_builds' => 'integer',
            'active_builds' => 'integer',
            'use_live_host_telemetry' => 'boolean',
            'measured_at' => 'datetime',
        ];
    }

    public function checkAdmission(): array
    {
        $reasons = [];

        if (! $this->accepting_builds) {
            $reasons[] = 'Server build admission is paused by administrator.';
        }

        if ($this->active_builds >= max(1, $this->max_concurrent_builds)) {
            $reasons[] = sprintf(
                'Concurrent build limit reached (%d/%d active build(s)). Wait or queue.',
                $this->active_builds,
                max(1, $this->max_concurrent_builds)
            );
        }

        if ($this->mem_available_mb < $this->min_mem_available_mb) {
            $reasons[] = sprintf(
                'Available memory (%d MiB) is below safety floor (%d MiB).',
                $this->mem_available_mb,
                $this->min_mem_available_mb
            );
        }

        if ($this->disk_free_gb < $this->min_disk_free_gb) {
            $reasons[] = sprintf(
                'Free disk space (%d GB) is below safety floor (%d GB).',
                $this->disk_free_gb,
                $this->min_disk_free_gb
            );
        }

        if ($this->load_average > $this->max_load_threshold) {
            $reasons[] = sprintf(
                'System load (%.2f) exceeds threshold (%.2f).',
                $this->load_average,
                $this->max_load_threshold
            );
        }

        return [
            'allowed' => $reasons === [],
            'reasons' => $reasons,
        ];
    }
}
