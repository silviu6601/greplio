<?php

namespace Database\Factories;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewReplyDraft>
 */
class ReviewReplyDraftFactory extends Factory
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
            'review_risk_alert_id' => null,
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
            'draft_text' => 'Thank you for sharing your feedback.',
            'generator_slug' => 'rule_based_v1',
            'source' => 'rule_based_v1',
            'tone' => 'professional',
            'language' => 'en',
            'risk_level' => 'none',
            'sentiment' => 'positive',
            'reply_strategy' => 'thank_positive',
            'requires_approval' => true,
            'metadata' => [
                'source' => 'factory',
            ],
            'approved_by_user_id' => null,
            'approved_at' => null,
            'rejected_by_user_id' => null,
            'rejected_at' => null,
            'rejection_reason' => null,
            'publish_status' => ReviewReplyPublishStatus::NOT_READY,
            'approved_for_publish_at' => null,
            'approved_for_publish_by' => null,
            'publish_blocked_reason' => null,
            'published_at' => null,
            'published_by' => null,
            'external_publish_reference' => null,
            'publish_metadata' => null,
        ];
    }
}
