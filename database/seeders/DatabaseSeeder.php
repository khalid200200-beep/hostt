<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Intentionally seeds ONLY system plans and local sandbox capacity baseline.
        // No synthetic customer data is seeded as fake live tenants per mandatory rule.
        $this->call([
            PlanSeeder::class,
        ]);
    }
}
