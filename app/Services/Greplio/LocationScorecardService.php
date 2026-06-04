<?php

namespace App\Services\Greplio;

use App\Constants\LocationScoreRiskLevel;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;

class LocationScorecardService
{
    /**
     * @var array<int, array{score: int, risk_level: string, metrics: array<string, int|float>, recommended_actions: array<int, string>}>
     */
    private array $scorecardCache = [];

    /**
     * @return array{
     *     score: int,
     *     risk_level: string,
     *     metrics: array<string, int|float>,
     *     recommended_actions: array<int, string>
     * }
     */
    public function scorecardForLocation(Location $location): array
    {
        if (isset($this->scorecardCache[$location->id])) {
            return $this->scorecardCache[$location->id];
        }

        $metrics = $this->metrics($location);
        $score = $this->score($metrics);

        return $this->scorecardCache[$location->id] = [
            'score' => $score,
            'risk_level' => $this->riskLevel($score),
            'metrics' => $metrics,
            'recommended_actions' => $this->recommendedActions($metrics),
        ];
    }

    /**
     * @return array{
     *     average_rating: float,
     *     review_volume: int,
     *     current_public_rating: float|null,
     *     public_review_count: int|null,
     *     total_photos: int|null,
     *     unanswered_reviews: int,
     *     risky_reviews: int,
     *     open_risk_alerts: int,
     *     reply_drafts_needing_approval: int
     * }
     */
    private function metrics(Location $location): array
    {
        $reviewsQuery = Review::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id);
        $snapshot = $this->latestProfileSnapshot($location);

        return [
            'average_rating' => $snapshot?->rating ?? round((float) (clone $reviewsQuery)->avg('rating'), 2),
            'review_volume' => $snapshot?->review_count ?? (clone $reviewsQuery)->count(),
            'current_public_rating' => $snapshot?->rating,
            'public_review_count' => $snapshot?->review_count,
            'total_photos' => $snapshot?->total_photos,
            'unanswered_reviews' => (clone $reviewsQuery)->where('is_answered', false)->count(),
            'risky_reviews' => (clone $reviewsQuery)->where('is_risky', true)->count(),
            'open_risk_alerts' => ReviewRiskAlert::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->where('status', ReviewRiskAlertStatus::OPEN)
                ->count(),
            'reply_drafts_needing_approval' => ReviewReplyDraft::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->where('status', ReviewReplyDraftStatus::NEEDS_APPROVAL)
                ->count(),
        ];
    }

    private function latestProfileSnapshot(Location $location): ?BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();
    }

    /**
     * @param  array<string, int|float>  $metrics
     */
    private function score(array $metrics): int
    {
        if ($metrics['review_volume'] === 0) {
            return 50;
        }

        $score = 100;
        $score -= (5 - $metrics['average_rating']) * 12;
        $score -= min(15, max(0, 10 - $metrics['review_volume']));
        $score -= min(20, $metrics['unanswered_reviews'] * 5);
        $score -= min(25, $metrics['risky_reviews'] * 10);
        $score -= min(20, $metrics['open_risk_alerts'] * 7);
        $score -= min(15, $metrics['reply_drafts_needing_approval'] * 5);

        return max(0, min(100, (int) round($score)));
    }

    private function riskLevel(int $score): string
    {
        if ($score >= 80) {
            return LocationScoreRiskLevel::LOW;
        }

        if ($score >= 50) {
            return LocationScoreRiskLevel::MEDIUM;
        }

        return LocationScoreRiskLevel::HIGH;
    }

    /**
     * @param  array<string, int|float>  $metrics
     * @return array<int, string>
     */
    private function recommendedActions(array $metrics): array
    {
        $actions = [];

        if ($metrics['review_volume'] < 10) {
            $actions[] = 'Increase review volume for a more reliable location score.';
        }

        if ($metrics['average_rating'] < 4) {
            $actions[] = 'Review recent low-rated feedback and address recurring service issues.';
        }

        if ($metrics['unanswered_reviews'] > 0) {
            $actions[] = 'Reply to unanswered reviews.';
        }

        if ($metrics['open_risk_alerts'] > 0 || $metrics['risky_reviews'] > 0) {
            $actions[] = 'Triage risky reviews and resolve open risk alerts.';
        }

        if ($metrics['reply_drafts_needing_approval'] > 0) {
            $actions[] = 'Approve or revise reply drafts waiting for approval.';
        }

        if ($actions === []) {
            $actions[] = 'Maintain response quality and keep monitoring new reviews.';
        }

        return $actions;
    }
}
