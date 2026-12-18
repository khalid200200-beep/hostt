<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectServiceModel extends Model
{
    use HasUuids;

    protected $table = 'project_services';

    protected $fillable = [
        'tenant_id',
        'project_id',
        'name',
        'role',
        'framework',
        'runtime',
        'root_dir',
        'port',
        'health_path',
        'build_profile',
        'start_profile',
        'cpu_millicores',
        'ram_limit_mb',
        'status',
        'container_identifier',
        'upstream_port',
        'image_digest',
    ];

    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'cpu_millicores' => 'integer',
            'ram_limit_mb' => 'integer',
            'upstream_port' => 'integer',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
