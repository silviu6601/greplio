<?php

namespace Database\Factories;

use App\Models\HqOperationsInitiative;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<HqOperationsInitiative>
 */
class HqOperationsInitiativeFactory extends Factory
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
            'issue_type' => 'wait_time',
            'title' => 'Reduce wait time complaints',
            'status' => 'active',
            'affected_location_ids' => [],
            'source_issue_ids' => [],
        ];
    }
}
