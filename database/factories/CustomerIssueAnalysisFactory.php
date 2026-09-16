<?php

namespace Database\Factories;

use App\Constants\CustomerIssueCode;
use App\Constants\CustomerIssuePriority;
use App\Constants\CustomerIssueReplyTiming;
use App\Models\CustomerIssueAnalysis;
use App\Models\Location;
use App\Models\Review;
use App\Models\Tenant;
use App\Services\Greplio\CustomerIssues\CustomerIssueIntelligenceEngine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerIssueAnalysis>
 */
class CustomerIssueAnalysisFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'location_id' => Location::factory(),
            'review_id' => Review::factory(),
            'prompt_version' => CustomerIssueIntelligenceEngine::PROMPT_VERSION,
            'playbook_version' => 'bundled-customer-recovery:v1',
            'provider' => 'deepseek',
            'model' => 'deepseek-v4-pro',
            'needs_business_action' => true,
            'priority' => CustomerIssuePriority::NEEDS_ATTENTION,
            'primary_issue_code' => CustomerIssueCode::WAIT_TIME,
            'issue_codes' => [CustomerIssueCode::WAIT_TIME],
            'what_happened' => 'The guest waited far longer than expected for their order.',
            'recommended_next_step' => 'Check the kitchen timing for that evening shift.',
            'reply_timing' => CustomerIssueReplyTiming::CHECK_THEN_REPLY,
            'customer_recovery_goal' => 'Show the guest the wait is being fixed.',
            'things_to_check' => ['Kitchen ticket times'],
            'policy_review_needed' => false,
            'policy_reason' => null,
            'sensitive' => false,
            'recurrence' => [
                'last_30_days' => 0,
                'previous_30_days' => 0,
                'last_90_days' => 0,
                'trend' => 'flat',
                'insight' => null,
            ],
            'input_tokens' => 1200,
            'output_tokens' => 400,
            'latency_ms' => 4200,
            'contract_valid' => true,
            'failure_reason' => null,
            'analyzed_at' => now(),
            'review_occurred_at' => now()->subDays(7),
        ];
    }
}
