<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BackupRecord extends Model
{
    use HasUuids;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'scope',
        'storage_location',
        'encrypted',
        'checksum_sha256',
        'size_bytes',
        'status',
        'retention_until',
        'restored_tested_at',
    ];

    protected function casts(): array
    {
        return [
            'encrypted' => 'boolean',
            'size_bytes' => 'integer',
            'retention_until' => 'datetime',
            'restored_tested_at' => 'datetime',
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
