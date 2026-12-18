<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ResourceMetric extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'service_name',
        'container_identifier',
        'cpu_percent',
        'ram_used_mb',
        'ram_limit_mb',
        'disk_used_mb',
        'network_rx_kb',
        'network_tx_kb',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'cpu_percent' => 'float',
            'ram_used_mb' => 'float',
            'ram_limit_mb' => 'integer',
            'disk_used_mb' => 'float',
            'network_rx_kb' => 'integer',
            'network_tx_kb' => 'integer',
            'recorded_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
