<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Analysis extends Model
{
    use HasUuids;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'upload_id',
        'artifact_id',
        'status',
        'detected_framework',
        'detected_runtime',
        'is_monorepo',
        'manifest',
        'build_plan',
        'missing_env_keys',
        'required_services',
        'detected_services',
        'secret_findings',
        'vulnerability_findings',
        'warnings',
        'ai_assisted',
        'ai_suggestions',
        'error_code',
        'error_message',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'is_monorepo' => 'boolean',
            'manifest' => 'array',
            'build_plan' => 'array',
            'missing_env_keys' => 'array',
            'required_services' => 'array',
            'detected_services' => 'array',
            'secret_findings' => 'array',
            'vulnerability_findings' => 'array',
            'warnings' => 'array',
            'ai_assisted' => 'boolean',
            'ai_suggestions' => 'array',
            'completed_at' => 'datetime',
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

    public function artifact(): BelongsTo
    {
        return $this->belongsTo(Artifact::class);
    }
}
