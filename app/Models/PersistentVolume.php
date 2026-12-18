<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PersistentVolume extends Model
{
    use HasUuids;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'service_name',
        'name',
        'mount_path',
        'size_quota_mb',
        'used_mb',
        'docker_volume_name',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'size_quota_mb' => 'integer',
            'used_mb' => 'float',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
