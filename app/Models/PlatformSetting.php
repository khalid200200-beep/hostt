<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlatformSetting extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'key',
        'value',
        'updated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'array',
        ];
    }

    /**
     * @param  array<string, mixed>  $default
     * @return array<string, mixed>
     */
    public static function getValue(string $key, array $default = []): array
    {
        $row = static::query()->find($key);

        return is_array($row?->value) ? array_merge($default, $row->value) : $default;
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function putValue(string $key, array $value, ?int $userId = null): self
    {
        return static::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $value, 'updated_by_user_id' => $userId]
        );
    }
}
