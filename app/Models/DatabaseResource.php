<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

class DatabaseResource extends Model
{
    use HasUuids;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'engine',
        'name',
        'status',
        'host',
        'port',
        'database_name',
        'username',
        'encrypted_password',
        'storage_quota_mb',
        'container_identifier',
        'volume_identifier',
        'network_identifier',
    ];

    protected $hidden = [
        'encrypted_password',
    ];

    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'storage_quota_mb' => 'integer',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function decryptPasswordForRuntime(): string
    {
        return Crypt::decryptString($this->encrypted_password);
    }
}
