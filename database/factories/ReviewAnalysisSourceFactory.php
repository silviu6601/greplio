<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewAnalysisSource;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewAnalysisSource>
 */
class ReviewAnalysisSourceFactory extends Factory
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
            'review_id' => Review::factory(),
            'source_provider_slug' => 'dataforseo',
            'source_payload_hash' => hash('sha256', fake()->uuid()),
            'input_json' => [
                'review_text' => fake()->sentence(),
                'rating_value' => 5,
                'rating_max' => 5,
                'review_highlights' => [],
            ],
            'input_schema_version' => 1,
            'generated_at' => now(),
            'expires_at' => null,
        ];
    }
}
