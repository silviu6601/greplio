<?php

namespace Database\Factories;

use App\Models\BusinessReview;
use App\Models\Location;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BusinessReview>
 */
class BusinessReviewFactory extends Factory
{
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'tenant_id' => Location::factory(),
            'location_id' => Location::factory(),
            'provider' => 'bundle_social',
            'external_review_id' => 'review-'.Str::uuid(),
            'rating' => fake()->numberBetween(1, 5),
            'text' => fake()->sentence(),
            'language' => 'en',
            'review_created_at' => now(),
            'content_hash' => hash('sha256', (string) fake()->sentence()),
            'reply_status' => 'unanswered',
            'sensitivity' => 'routine',
            'last_synced_at' => now(),
        ];
    }
}
