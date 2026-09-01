<?php

namespace Database\Factories;

use App\Constants\LocationGroupType;
use App\Models\LocationGroup;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LocationGroup>
 */
class LocationGroupFactory extends Factory
{
    protected $model = LocationGroup::class;

    public function definition(): array
    {
        return [
            'uuid' => fake()->uuid(),
            'tenant_id' => Tenant::factory(),
            'name' => fake()->city(),
            'type' => LocationGroupType::REGION,
        ];
    }
}
