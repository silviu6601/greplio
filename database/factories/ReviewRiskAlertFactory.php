<?php

namespace Database\Factories;

use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewRiskCategory;
use App\Constants\ReviewRiskSeverity;
use App\Models\Review;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewRiskAlert>
 */
class ReviewRiskAlertFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'review_id' => Review::factory(),
            'tenant_id' => function (array $attributes) {
                return Review::query()->find($attributes['review_id'])?->tenant_id ?? Tenant::factory();
            },
            'location_id' => function (array $attributes) {
                return Review::query()->find($attributes['review_id'])?->location_id;
            },
            'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'alert_key' => 'risky_keyword:'.fake()->unique()->word(),
            'matched_keyword' => fake()->word(),
            'status' => ReviewRiskAlertStatus::OPEN,
            'severity' => ReviewRiskSeverity::MEDIUM,
            'risk_score' => fake()->numberBetween(25, 100),
            'risk_level' => 'medium',
            'sentiment' => 'negative',
            'topics' => ['service'],
            'complaint_categories' => ['service'],
            'recommended_action' => 'reply_now',
            'summary' => fake()->sentence(),
            'detected_at' => now(),
            'resolved_at' => null,
            'metadata' => [
                'source' => 'factory',
            ],
        ];
    }
}
