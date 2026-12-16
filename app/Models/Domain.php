<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Domain extends Model
{
    use HasUuids;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'hostname',
        'type',
        'verification_token',
        'txt_record_name',
        'verification_status',
        'ssl_status',
        'verified_at',
        'ssl_issued_at',
    ];

    protected function casts(): array
    {
        return [
            'verified_at' => 'datetime',
            'ssl_issued_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
