<?php

namespace Database\Factories;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\ReportabilityAction;
use App\Constants\ReportabilityVerdict;
use App\Models\Location;
use App\Models\ReportabilityIntelligenceAnalysis;
use App\Models\Review;
use App\Models\Tenant;
use App\Services\Greplio\Reportability\ReportabilityIntelligenceEngine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReportabilityIntelligenceAnalysis>
 */
class ReportabilityIntelligenceAnalysisFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'location_id' => Location::factory(),
            'review_id' => Review::factory(),
            'prompt_version' => ReportabilityIntelligenceEngine::PROMPT_VERSION,
            'policy_pack_version' => 'google-policy:test',
            'provider' => 'deepseek',
            'model' => 'deepseek-v4-pro',
            'verdict' => ReportabilityVerdict::NOT_REPORTABLE,
            'policy_category' => null,
            'plain_reason' => 'This is an ordinary customer experience complaint, not a policy problem.',
            'evidence_from_review' => [],
            'missing_evidence' => [],
            'recommended_action' => ReportabilityAction::DO_NOT_REPORT,
            'customer_guidance' => 'Reply to the customer and recover the experience.',
            'sensitive' => false,
            'contract_valid' => true,
            'failure_reason' => null,
            'input_tokens' => 1500,
            'output_tokens' => 300,
            'latency_ms' => 4200,
            'analyzed_at' => now(),
            'review_occurred_at' => now()->subDays(5),
        ];
    }

    public function strongCase(string $category = GoogleReviewReportCategory::PERSONAL_INFORMATION): self
    {
        return $this->state(fn (): array => [
            'verdict' => ReportabilityVerdict::STRONG_CASE,
            'policy_category' => $category,
            'plain_reason' => 'The review publishes a private phone number.',
            'evidence_from_review' => ['Includes a private phone number.'],
            'recommended_action' => ReportabilityAction::REPORT,
            'customer_guidance' => 'Report the review to Google for personal information.',
        ]);
    }
}
