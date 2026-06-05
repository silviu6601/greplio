<?php

namespace Database\Factories;

use App\Constants\ReviewSentiment;
use App\Models\Location;
use App\Models\Review;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Review>
 */
class ReviewFactory extends Factory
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
            'external_review_id' => fake()->unique()->uuid(),
            'review_url' => fake()->optional()->url(),
            'reviewer_name' => fake()->name(),
            'reviewer_profile_url' => fake()->optional()->url(),
            'reviewer_profile_image_url' => fake()->optional()->imageUrl(),
            'rating' => fake()->numberBetween(1, 5),
            'rating_max' => 5,
            'review_text' => fake()->paragraph(),
            'original_review_text' => null,
            'original_language' => 'en',
            'reviewed_at' => now()->subDays(fake()->numberBetween(0, 90))->setTime(12, 0),
            'owner_reply_text' => null,
            'owner_answer' => null,
            'original_owner_answer' => null,
            'owner_replied_at' => null,
            'owner_answered_at' => null,
            'is_answered' => false,
            'has_owner_answer' => false,
            'local_guide' => null,
            'reviewer_reviews_count' => null,
            'reviewer_photos_count' => null,
            'images_count' => 0,
            'source_payload_hash' => null,
            'source_synced_at' => null,
            'sentiment' => fake()->randomElement([
                ReviewSentiment::POSITIVE,
                ReviewSentiment::NEUTRAL,
                ReviewSentiment::NEGATIVE,
            ]),
            'is_risky' => false,
            'risk_score' => null,
            'synced_at' => now(),
            'raw_payload' => [
                'source' => 'factory',
            ],
        ];
    }
}
