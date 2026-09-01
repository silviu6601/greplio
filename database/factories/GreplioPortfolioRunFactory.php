<?php

namespace Database\Factories;

use App\Models\GreplioPortfolioRun;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GreplioPortfolioRun>
 */
class GreplioPortfolioRunFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'trigger_type' => 'scheduled',
            'started_at' => now(),
            'status' => 'running',
        ];
    }
}
