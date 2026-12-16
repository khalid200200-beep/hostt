<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiUsage extends Model
{
    protected $table = 'ai_usage';

    public $timestamps = false;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'analysis_id',
        'provider',
        'model',
        'purpose',
        'prompt_tokens',
        'completion_tokens',
        'duration_ms',
        'schema_valid',
        'status',
        'cost_millicents',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'schema_valid' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
