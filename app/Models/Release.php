<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Release extends Model
{
    use HasUuids;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'deployment_id',
        'artifact_id',
        'version_number',
        'image_reference',
        'image_digest',
        'status',
        'routing_active',
        'container_identifier',
        'upstream_port',
        'health_result',
        'deployed_at',
    ];

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'routing_active' => 'boolean',
            'upstream_port' => 'integer',
            'health_result' => 'array',
            'deployed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function deployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class);
    }

    public function artifact(): BelongsTo
    {
        return $this->belongsTo(Artifact::class);
    }
}
