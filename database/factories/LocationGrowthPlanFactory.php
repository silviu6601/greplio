<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\LocationGrowthPlan;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LocationGrowthPlan>
 */
class LocationGrowthPlanFactory extends Factory
{
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'planned_services' => ['New consultation service'],
            'planned_products' => [],
            'planned_offers' => [],
            'planned_events' => [],
            'notes' => fake()->sentence(),
            'active_from' => now()->toDateString(),
            'active_until' => now()->addMonth()->toDateString(),
        ];
    }
}
