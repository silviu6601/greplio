<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\ReputationSourceLocation;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReputationSourceLocation>
 */
class ReputationSourceLocationFactory extends Factory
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
            'location_id' => Location::factory(),
            'source' => 'yelp',
            'external_location_id' => 'yelp-business-'.fake()->unique()->numerify('######'),
            'status' => 'matched',
        ];
    }
}
