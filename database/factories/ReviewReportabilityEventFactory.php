<?php

namespace Database\Factories;

use App\Constants\ReviewReportabilityEventType;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewReportabilityEvent;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewReportabilityEvent>
 */
class ReviewReportabilityEventFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'review_reportability_analysis_id' => ReviewReportabilityAnalysis::factory(),
            'tenant_id' => function (array $attributes) {
                return ReviewReportabilityAnalysis::query()->find($attributes['review_reportability_analysis_id'])?->tenant_id ?? Tenant::factory();
            },
            'location_id' => function (array $attributes) {
                return ReviewReportabilityAnalysis::query()->find($attributes['review_reportability_analysis_id'])?->location_id;
            },
            'review_id' => function (array $attributes) {
                return ReviewReportabilityAnalysis::query()->find($attributes['review_reportability_analysis_id'])?->review_id;
            },
            'user_id' => null,
            'event_type' => ReviewReportabilityEventType::ANALYZED,
            'from_status' => null,
            'to_status' => null,
            'message' => null,
            'metadata' => [],
        ];
    }
}
