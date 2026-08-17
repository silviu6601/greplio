<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\ReviewProviderMapping;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewProviderMapping>
 */
class ReviewProviderMappingFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $location = Location::factory()->create();

        return [
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider' => 'bundlesocial',
            'provider_team_id' => 'team_'.fake()->uuid(),
            'provider_social_account_id' => 'sa_'.fake()->uuid(),
            'provider_review_id' => 'rev_'.fake()->uuid(),
            'external_review_id' => 'accounts/'.fake()->numberBetween(100000, 999999).'/locations/'.fake()->numberBetween(100000, 999999).'/reviews/'.fake()->uuid(),
            'external_destination_id' => 'accounts/'.fake()->numberBetween(100000, 999999).'/locations/'.fake()->numberBetween(100000, 999999),
            'verification_method' => 'EXACT',
            'verified_at' => now(),
            'status' => 'eligible',
            'metadata' => ['source' => 'factory'],
        ];
    }
}
