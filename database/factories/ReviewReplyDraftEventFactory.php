<?php

namespace Database\Factories;

use App\Constants\ReviewReplyDraftEventType;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReplyDraftEvent;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewReplyDraftEvent>
 */
class ReviewReplyDraftEventFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'review_reply_draft_id' => ReviewReplyDraft::factory(),
            'tenant_id' => function (array $attributes) {
                return ReviewReplyDraft::query()->find($attributes['review_reply_draft_id'])?->tenant_id ?? Tenant::factory();
            },
            'location_id' => function (array $attributes) {
                return ReviewReplyDraft::query()->find($attributes['review_reply_draft_id'])?->location_id;
            },
            'review_id' => function (array $attributes) {
                return ReviewReplyDraft::query()->find($attributes['review_reply_draft_id'])?->review_id ?? Review::factory();
            },
            'user_id' => null,
            'event_type' => ReviewReplyDraftEventType::READY_TO_PUBLISH,
            'from_status' => null,
            'to_status' => null,
            'message' => null,
            'metadata' => [],
        ];
    }
}
