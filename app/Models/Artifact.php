<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Artifact extends Model
{
    use HasUuids;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'upload_id',
        'source_type',
        'sha256_digest',
        'size_bytes',
        'uncompressed_bytes',
        'file_count',
        'storage_disk',
        'storage_key',
        'immutable_locked_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'uncompressed_bytes' => 'integer',
            'file_count' => 'integer',
            'immutable_locked_at' => 'datetime',
            'expires_at' => 'datetime',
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

    public function upload(): BelongsTo
    {
        return $this->belongsTo(Upload::class);
    }
}
