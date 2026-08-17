<?php

namespace Database\Factories;

use App\Models\BundleReviewImportRun;
use App\Models\Location;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BundleReviewImportRun>
 */
class BundleReviewImportRunFactory extends Factory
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
            'external_team_id' => 'team_'.fake()->uuid(),
            'provider_social_account_id' => 'sa_'.fake()->uuid(),
            'provider_import_id' => 'imp_'.fake()->uuid(),
            'external_destination_id' => 'accounts/'.fake()->numberBetween(100000, 999999).'/locations/'.fake()->numberBetween(100000, 999999),
            'requested_count' => 100,
            'reviews_imported' => 0,
            'status' => 'pending',
            'metadata' => ['source' => 'factory'],
        ];
    }
}
