<?php

namespace App\Services\Greplio\CustomerSuccess;

use App\Constants\ReviewReplyDraftStatus;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\Tenant;
use Carbon\CarbonImmutable;

/**
 * Step 22A — meaningful aging of customer-required work.
 *
 * Uses real timestamps/severity and never nags daily: this read model only
 * reports work that has been waiting past a conservative threshold. It is
 * consumed by summaries and the Needs You composition, and it never writes.
 */
class GreplioStaleApprovalService
{
    public const REPLY_STALE_DAYS = 3;

    public const POST_STALE_DAYS = 7;

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array<string, mixed>>
     */
    public function staleItems(Tenant $tenant, array $locationIds, ?CarbonImmutable $now = null): array
    {
        $now = $now ?? CarbonImmutable::now();
        $items = [];

        $drafts = ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereIn('status', [ReviewReplyDraftStatus::NEEDS_APPROVAL, ReviewReplyDraftStatus::PENDING_REVIEW])
            ->with(['review', 'location'])
            ->get();

        foreach ($drafts as $draft) {
            $waitingDays = (int) max(0, CarbonImmutable::instance($draft->created_at)->startOfDay()->diffInDays($now->startOfDay()));
            $review = $draft->review;
            $location = $draft->location;
            $important = $review instanceof Review && ((int) $review->rating <= 2 || (bool) $review->is_risky);
            $threshold = $important ? min(self::REPLY_STALE_DAYS, 2) : self::REPLY_STALE_DAYS;

            if ($waitingDays >= $threshold) {
                $items[] = [
                    'type' => 'review_reply_approval',
                    'title' => $important ? 'Important review reply has been waiting' : 'Review reply has been waiting',
                    'detail' => $location instanceof Location ? $location->name : null,
                    'location_id' => (int) $draft->location_id,
                    'review_reply_draft_id' => (int) $draft->id,
                    'waiting_days' => $waitingDays,
                    'severity' => $important ? 'important' : 'normal',
                ];
            }
        }

        $posts = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereIn('publish_status', ['ready', 'draft'])
            ->with('location')
            ->get();

        foreach ($posts as $post) {
            $scheduledPast = $post->scheduled_for !== null && CarbonImmutable::parse($post->scheduled_for)->lt($now);
            $waitingDays = (int) max(0, CarbonImmutable::instance($post->created_at)->startOfDay()->diffInDays($now->startOfDay()));
            $location = $post->location;

            if ($scheduledPast || $waitingDays >= self::POST_STALE_DAYS) {
                $items[] = [
                    'type' => 'google_post_approval',
                    'title' => $scheduledPast ? 'Prepared Google Post has passed its planned window' : 'Prepared Google Post has been waiting',
                    'detail' => $location instanceof Location ? $location->name : null,
                    'location_id' => (int) $post->location_id,
                    'post_id' => (int) $post->id,
                    'waiting_days' => $waitingDays,
                    'severity' => $scheduledPast ? 'important' : 'normal',
                ];
            }
        }

        return array_slice($items, 0, 5);
    }
}
