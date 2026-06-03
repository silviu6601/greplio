<?php

namespace Database\Factories;

use App\Constants\ReviewReplyDraftStatus;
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
            'status' => ReviewReplyDraftStatus::DRAFT,
            'draft_text' => 'Thank you for sharing your feedback.',
            'generator_slug' => 'local-deterministic',
            'metadata' => [
                'source' => 'factory',
            ],
            'approved_by_user_id' => null,
            'approved_at' => null,
            'rejected_by_user_id' => null,
            'rejected_at' => null,
            'rejection_reason' => null,
        ];
    }
}
