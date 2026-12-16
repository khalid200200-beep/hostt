<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Plan;
use App\Models\Server;
use Illuminate\Database\Seeder;

class PlanSeeder extends Seeder
{
    public function run(): void
    {
        // Market-test plans per Spec Section 12 (explicitly flagged is_market_test = true)
        $plans = [
            [
                'code' => 'static',
                'name_ar' => 'ثابت (Static - اختبار سوق)',
                'name_en' => 'Static (Market Test)',
                'price_monthly_sar' => 15,
                'max_projects' => 1,
                'max_ram_mb' => 256,
                'max_storage_mb' => 1024,
                'max_databases' => 0,
                'allows_dynamic_runtime' => false,
                'allows_custom_domains' => false,
                'ai_monthly_quota' => 10,
                'build_minutes_monthly' => 60,
            ],
            [
                'code' => 'starter',
                'name_ar' => 'بداية (Starter - اختبار سوق)',
                'name_en' => 'Starter (Market Test)',
                'price_monthly_sar' => 29,
                'max_projects' => 1,
                'max_ram_mb' => 512,
                'max_storage_mb' => 5120,
                'max_databases' => 1,
                'allows_dynamic_runtime' => true,
                'allows_custom_domains' => true,
                'ai_monthly_quota' => 30,
                'build_minutes_monthly' => 180,
            ],
            [
                'code' => 'developer',
                'name_ar' => 'مطور (Developer - اختبار سوق)',
                'name_en' => 'Developer (Market Test)',
                'price_monthly_sar' => 59,
                'max_projects' => 2,
                'max_ram_mb' => 2048,
                'max_storage_mb' => 15360,
                'max_databases' => 2,
                'allows_dynamic_runtime' => true,
                'allows_custom_domains' => true,
                'ai_monthly_quota' => 100,
                'build_minutes_monthly' => 450,
            ],
            [
                'code' => 'business',
                'name_ar' => 'أعمال (Business - اختبار سوق)',
                'name_en' => 'Business (Market Test)',
                'price_monthly_sar' => 119,
                'max_projects' => 3,
                'max_ram_mb' => 4096,
                'max_storage_mb' => 40960,
                'max_databases' => 3,
                'allows_dynamic_runtime' => true,
                'allows_custom_domains' => true,
                'ai_monthly_quota' => 250,
                'build_minutes_monthly' => 1000,
            ],
        ];

        foreach ($plans as $planData) {
            Plan::query()->updateOrCreate(
                ['code' => $planData['code']],
                array_merge($planData, [
                    'currency' => 'SAR',
                    'is_market_test' => true,
                    'is_active' => true,
                ])
            );
        }

        // Baseline server capacity snapshot from Spec Section 5 (local representation only, zero external connection)
        Server::query()->updateOrCreate(
            ['name' => 'local-dev-sandbox-node'],
            [
                'role' => 'isolated_worker',
                'total_vcpu' => 6,
                'total_ram_mb' => 11264,
                'mem_available_mb' => 9318,
                'disk_free_gb' => 151,
                'load_average' => 0.45,
                'active_containers' => 0,
                'min_mem_available_mb' => (int) config('deploypilot.admission.min_mem_available_mb', 3072),
                'min_disk_free_gb' => (int) config('deploypilot.admission.min_disk_free_gb', 25),
                'max_load_threshold' => (float) config('deploypilot.admission.max_load_threshold', 4.50),
                'accepting_builds' => true,
                'measured_at' => now(),
            ]
        );
    }
}
