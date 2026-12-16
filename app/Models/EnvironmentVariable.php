<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

class EnvironmentVariable extends Model
{
    use HasUuids;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'key',
        'encrypted_value',
        'value_fingerprint',
        'is_secret',
        'updated_by_user_id',
    ];

    protected $hidden = [
        'encrypted_value',
    ];

    protected function casts(): array
    {
        return [
            'is_secret' => 'boolean',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public static function computeFingerprint(string $rawValue): string
    {
        $hmac = substr(hash_hmac('sha256', $rawValue, (string) config('app.key')), 0, 10);

        return 'sha256:'.$hmac;
    }

    public static function encryptSecret(string $rawValue): string
    {
        return Crypt::encryptString($rawValue);
    }

    /**
     * Internal-only decryption for runtime injection and secret redaction dictionary.
     * Never call in API serializers or views.
     */
    public function decryptForRuntime(): string
    {
        return Crypt::decryptString($this->encrypted_value);
    }
}
