<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewAnalysisResult>
 */
class ReviewAnalysisResultFactory extends Factory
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
            'review_analysis_source_id' => null,
            'analysis_version' => 'v1',
            'sentiment' => 'positive',
            'risk_score' => 5,
            'risk_level' => 'none',
            'reply_needed' => false,
            'detected_language' => 'en',
            'topics' => ['general'],
            'complaint_categories' => [],
            'praise_categories' => ['general'],
            'review_highlights' => [],
            'owner_reply_quality' => 'not_applicable',
            'recommended_action' => 'no_action_needed',
            'summary' => 'Positive 5-star review mentioning general. No action needed.',
            'analyzed_at' => now(),
        ];
    }
}
