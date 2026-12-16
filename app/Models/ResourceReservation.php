<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ResourceReservation extends Model
{
    use HasUuids;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'deployment_id',
        'server_id',
        'ram_mb',
        'storage_mb',
        'cpu_millicores',
        'status',
        'released_at',
    ];

    protected function casts(): array
    {
        return [
            'ram_mb' => 'integer',
            'storage_mb' => 'integer',
            'cpu_millicores' => 'integer',
            'released_at' => 'datetime',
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
}
