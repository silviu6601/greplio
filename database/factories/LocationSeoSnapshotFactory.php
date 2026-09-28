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
            // A random 0 added a "no Google posts" issue and made issue-count
            // assertions flaky; tests that need the cadence signal set 0.
            'posts_count' => fake()->numberBetween(1, 10),
            'latest_post_at' => now()->subDays(fake()->numberBetween(1, 20)),
            'days_since_latest_post' => fake()->numberBetween(1, 20),
            'main_image_present' => true,
            'logo_present' => true,
            /*
             * Step 45B — a random 4 made Photo-count assertions flaky (4 < the
             * PHOTO_MINIMUM of 5). Keep the default deterministic-safe; tests
             * that need a low-photo signal set the value explicitly.
             */
            'total_photos' => fake()->numberBetween(5, 40),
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
