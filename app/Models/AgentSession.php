<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AgentSession extends Model
{
    use HasUuids;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'created_by_user_id',
        'pairing_code_hash',
        'status',
        'approved_by_user_id',
        'approved_at',
        'exchanged_at',
        'revoked_at',
        'expires_at',
        'client_metadata',
    ];

    protected $hidden = [
        'pairing_code_hash',
    ];

    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
            'exchanged_at' => 'datetime',
            'revoked_at' => 'datetime',
            'expires_at' => 'datetime',
            'client_metadata' => 'array',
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

    public function accessTokens(): HasMany
    {
        return $this->hasMany(AccessToken::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null || $this->status === 'revoked';
    }
}
