<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeploymentEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'deployment_id',
        'from_state',
        'to_state',
        'phase',
        'level',
        'message',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function deployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class);
    }
}
