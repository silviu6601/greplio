<?php

namespace Database\Factories;

use App\Constants\ReviewSyncStatus;
use App\Models\Location;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewSyncRun>
 */
class ReviewSyncRunFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'tenant_id' => function (array $attributes) {
                return Location::query()->find($attributes['location_id'])?->tenant_id ?? Tenant::factory();
            },
            'external_location_identity_id' => null,
            'provider_slug' => fake()->randomElement(['fake', 'dataforseo', 'google-business-profile']),
            'status' => fake()->randomElement([
                ReviewSyncStatus::PENDING,
                ReviewSyncStatus::RUNNING,
                ReviewSyncStatus::COMPLETED,
                ReviewSyncStatus::FAILED,
            ]),
            'started_at' => fake()->dateTimeBetween('-1 week'),
            'finished_at' => fake()->optional()->dateTimeBetween('-1 week'),
            'requested_depth' => fake()->numberBetween(0, 100),
            'reviews_found' => fake()->numberBetween(0, 50),
            'new_reviews_count' => fake()->numberBetween(0, 10),
            'updated_reviews_count' => fake()->numberBetween(0, 10),
            'error_message' => null,
            'raw_task_id' => fake()->optional()->uuid(),
            'cursor' => fake()->optional()->sha1(),
            'metadata' => [
                'source' => 'factory',
            ],
        ];
    }
}
