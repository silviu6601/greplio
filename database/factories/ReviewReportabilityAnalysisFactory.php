<?php

namespace Database\Factories;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\ReviewReportabilityConfidence;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewReportStatus;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewReportabilityAnalysis>
 */
class ReviewReportabilityAnalysisFactory extends Factory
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
            'review_analysis_result_id' => null,
            'analysis_version' => 'v1',
            'policy_source_version' => 'bundled:factory',
            'rating' => 1,
            'status' => ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
            'recommended_policy_category' => GoogleReviewReportCategory::LOW_QUALITY_INFORMATION,
            'confidence_score' => 55,
            'confidence_level' => ReviewReportabilityConfidence::MEDIUM,
            'evidence_snippets' => ['No concrete experience described.'],
            'matched_signals' => ['generic_low_rating_text'],
            'missing_evidence' => ['Order or visit records.'],
            'recommended_google_reason' => 'Low quality information',
            'suggested_report_note' => 'This review appears to match Google’s Low quality information report category because it contains: ‘No concrete experience described.’ Please review under that category.',
            'suggested_public_response' => 'We take feedback seriously and would welcome more details so our team can investigate.',
            'owner_action_checklist' => ['Check customer records.', 'Capture relevant context before reporting.'],
            'disclaimer' => 'Greplio does not report this review automatically. Google decides whether a review violates policy.',
            'report_url' => null,
            'original_review_url_present' => false,
            'manually_reported_at' => null,
            'manually_reported_by' => null,
            'report_status' => ReviewReportStatus::NOT_REPORTED,
            'metadata' => [
                'source' => 'factory',
            ],
        ];
    }
}
