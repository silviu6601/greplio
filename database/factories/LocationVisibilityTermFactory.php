<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\LocationVisibilityTerm;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LocationVisibilityTerm>
 */
class LocationVisibilityTermFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $term = strtolower(fake()->words(3, true));

        return [
            'tenant_id' => Tenant::factory(),
            'location_id' => Location::factory(),
            'term' => $term,
            'source_type' => LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY,
            'source_id' => null,
            'is_active' => true,
            'metadata' => [
                'provenance' => 'derived from GBP primary category and location city in test fixture',
            ],
        ];
    }
}
