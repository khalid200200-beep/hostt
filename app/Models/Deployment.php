<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Deployment extends Model
{
    use HasUuids;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'artifact_id',
        'analysis_id',
        'release_id',
        'previous_release_id',
        'target_rollback_release_id',
        'triggered_by_type',
        'triggered_by_id',
        'idempotency_key',
        'state',
        'provider',
        'build_plan',
        'service_topology',
        'candidate_endpoint',
        'health_check_status',
        'health_check_attempts',
        'requires_db_migration_approval',
        'db_migration_approved_at',
        'error_code',
        'error_message',
        'ai_diagnosis',
        'started_at',
        'completed_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'build_plan' => 'array',
            'service_topology' => 'array',
            'ai_diagnosis' => 'array',
            'requires_db_migration_approval' => 'boolean',
            'db_migration_approved_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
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

    public function artifact(): BelongsTo
    {
        return $this->belongsTo(Artifact::class);
    }

    public function analysis(): BelongsTo
    {
        return $this->belongsTo(Analysis::class);
    }

    public function release(): BelongsTo
    {
        return $this->belongsTo(Release::class, 'release_id');
    }

    public function previousRelease(): BelongsTo
    {
        return $this->belongsTo(Release::class, 'previous_release_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(DeploymentEvent::class);
    }

    public function isTerminal(): bool
    {
        return in_array($this->state, ['LIVE', 'FAILED', 'CANCELLED', 'SUSPENDED'], true);
    }
}
