<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\LocationSeoEventOpportunity;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LocationSeoEventOpportunity>
 */
class LocationSeoEventOpportunityFactory extends Factory
{
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'source_type' => 'seasonal_calendar',
            'title' => fake()->sentence(4),
            'summary' => fake()->sentence(12),
            'event_date' => now()->addDays(fake()->numberBetween(5, 35))->toDateString(),
            'start_date' => null,
            'end_date' => null,
            'city' => fake()->city(),
            'state' => fake()->stateAbbr(),
            'country' => fake()->countryCode(),
            'category_match' => ['general'],
            'source_url' => null,
            'source_domain' => null,
            'relevance_score' => 70,
            'confidence_score' => 80,
            'status' => 'discovered',
            'discovered_at' => now(),
            'metadata' => ['safe' => true],
        ];
    }
}
