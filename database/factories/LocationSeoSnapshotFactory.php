<?php

namespace Database\Factories;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LocationSeoSnapshot>
 */
class LocationSeoSnapshotFactory extends Factory
{
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'business_profile_snapshot_id' => BusinessProfileSnapshot::factory(),
            'source' => 'dataforseo',
            'posts_count' => fake()->numberBetween(0, 10),
            'latest_post_at' => now()->subDays(fake()->numberBetween(1, 20)),
            'days_since_latest_post' => fake()->numberBetween(1, 20),
            'main_image_present' => true,
            'logo_present' => true,
            'total_photos' => fake()->numberBetween(4, 40),
            'rating' => fake()->randomFloat(2, 3, 5),
            'review_count' => fake()->numberBetween(1, 500),
            'categories' => ['Restaurant'],
            'profile_completeness_score' => 90,
            'missing_profile_fields' => [],
            'synced_at' => now(),
            'metadata' => ['safe' => true],
        ];
    }
}
