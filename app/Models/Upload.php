<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Upload extends Model
{
    use HasUuids;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'uploaded_by_user_id',
        'agent_session_id',
        'source_type',
        'status',
        'storage_disk',
        'storage_key',
        'max_bytes',
        'uploaded_bytes',
        'chunk_count',
        'is_resumable',
        'actual_bytes',
        'expected_sha256',
        'actual_sha256',
        'signature_nonce',
        'expires_at',
        'completed_at',
        'retention_expires_at',
        'deleted_from_storage_at',
        'rejection_code',
        'rejection_reason',
    ];

    protected $hidden = [
        'signature_nonce',
    ];

    protected function casts(): array
    {
        return [
            'max_bytes' => 'integer',
            'uploaded_bytes' => 'integer',
            'chunk_count' => 'integer',
            'is_resumable' => 'boolean',
            'actual_bytes' => 'integer',
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
            'retention_expires_at' => 'datetime',
            'deleted_from_storage_at' => 'datetime',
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

    public function artifact(): HasOne
    {
        return $this->hasOne(Artifact::class);
    }

    public function analyses(): HasMany
    {
        return $this->hasMany(Analysis::class);
    }
}
