<?php

namespace App\Services\Greplio;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;

class ReviewOperationsMetricsService
{
    /**
     * @return array{
     *     total_reviews: int,
     *     new_reviews_this_week: int,
     *     unanswered_reviews: int,
     *     open_risk_alerts: int,
     *     reply_drafts_needing_approval: int,
     *     average_rating: float,
     *     risky_reviews: int
     * }
     */
    public function metricsForTenant(Tenant $tenant): array
    {
        $reviewsQuery = Review::query()
            ->where('tenant_id', $tenant->id);

        return [
            'total_reviews' => (clone $reviewsQuery)->count(),
            'new_reviews_this_week' => (clone $reviewsQuery)
                ->where('created_at', '>=', now()->startOfWeek())
                ->count(),
            'unanswered_reviews' => (clone $reviewsQuery)
                ->where('is_answered', false)
                ->count(),
            'open_risk_alerts' => ReviewRiskAlert::query()
                ->where('tenant_id', $tenant->id)
                ->where('status', ReviewRiskAlertStatus::OPEN)
                ->count(),
            'reply_drafts_needing_approval' => ReviewReplyDraft::query()
                ->where('tenant_id', $tenant->id)
                ->where('status', ReviewReplyDraftStatus::NEEDS_APPROVAL)
                ->count(),
            'average_rating' => round((float) (clone $reviewsQuery)->avg('rating'), 2),
            'risky_reviews' => (clone $reviewsQuery)
                ->where('is_risky', true)
                ->count(),
        ];
    }
}
