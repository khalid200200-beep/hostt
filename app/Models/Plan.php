<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Plan extends Model
{
    use HasUuids;

    protected $fillable = [
        'code',
        'name_ar',
        'name_en',
        'price_monthly_sar',
        'currency',
        'is_market_test',
        'is_active',
        'max_projects',
        'max_ram_mb',
        'max_storage_mb',
        'max_databases',
        'allows_dynamic_runtime',
        'allows_custom_domains',
        'ai_monthly_quota',
        'build_minutes_monthly',
    ];

    protected function casts(): array
    {
        return [
            'is_market_test' => 'boolean',
            'is_active' => 'boolean',
            'allows_dynamic_runtime' => 'boolean',
            'allows_custom_domains' => 'boolean',
            'price_monthly_sar' => 'integer',
            'max_projects' => 'integer',
            'max_ram_mb' => 'integer',
            'max_storage_mb' => 'integer',
            'max_databases' => 'integer',
            'ai_monthly_quota' => 'integer',
            'build_minutes_monthly' => 'integer',
        ];
    }
}
