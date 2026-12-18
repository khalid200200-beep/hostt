<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Project extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'tenant_id',
        'name',
        'slug',
        'subdomain',
        'framework',
        'detection_mode',
        'deploy_method',
        'status',
        'current_release_id',
        'ram_limit_mb',
        'cpu_limit_millicores',
        'storage_limit_mb',
        'suspended_reason',
        'network_identifier',
        'auto_rollback_enabled',
    ];

    protected function casts(): array
    {
        return [
            'ram_limit_mb' => 'integer',
            'cpu_limit_millicores' => 'integer',
            'storage_limit_mb' => 'integer',
            'auto_rollback_enabled' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function currentRelease(): BelongsTo
    {
        return $this->belongsTo(Release::class, 'current_release_id');
    }

    public function agentSessions(): HasMany
    {
        return $this->hasMany(AgentSession::class);
    }

    public function accessTokens(): HasMany
    {
        return $this->hasMany(AccessToken::class);
    }

    public function uploads(): HasMany
    {
        return $this->hasMany(Upload::class);
    }

    public function artifacts(): HasMany
    {
        return $this->hasMany(Artifact::class);
    }

    public function analyses(): HasMany
    {
        return $this->hasMany(Analysis::class);
    }

    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class);
    }

    public function releases(): HasMany
    {
        return $this->hasMany(Release::class);
    }

    public function environmentVariables(): HasMany
    {
        return $this->hasMany(EnvironmentVariable::class);
    }

    public function databaseResources(): HasMany
    {
        return $this->hasMany(DatabaseResource::class);
    }

    public function services(): HasMany
    {
        return $this->hasMany(ProjectServiceModel::class);
    }

    public function persistentVolumes(): HasMany
    {
        return $this->hasMany(PersistentVolume::class);
    }

    public function resourceMetrics(): HasMany
    {
        return $this->hasMany(ResourceMetric::class);
    }

    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class);
    }

    public function publicUrl(): string
    {
        return 'https://'.$this->subdomain;
    }

    public function dockerNetworkName(): string
    {
        if ($this->network_identifier) {
            return $this->network_identifier;
        }

        return 'dp-net-'.substr(str_replace('-', '', $this->id), 0, 12);
    }
}
