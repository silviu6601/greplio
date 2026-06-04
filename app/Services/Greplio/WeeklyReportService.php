<?php

namespace App\Services\Greplio;

use App\Constants\ReputationTaskStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\WeeklyReport;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class WeeklyReportService
{
    public function generateForTenant(Tenant $tenant, DateTimeInterface|string $periodStart, DateTimeInterface|string $periodEnd): WeeklyReport
    {
        $periodStart = $this->normalizeStart($periodStart);
        $periodEnd = $this->normalizeEnd($periodEnd);

        $metrics = $this->metricsForTenant($tenant, $periodStart, $periodEnd);
        $recommendedActions = $this->recommendedActions($metrics);

        return WeeklyReport::query()->updateOrCreate([
            'tenant_id' => $tenant->id,
            'period_start' => $periodStart->toDateString(),
            'period_end' => $periodEnd->toDateString(),
        ], [
            'summary_text' => $this->summaryText($metrics),
            'metrics' => $metrics,
            'recommended_actions' => $recommendedActions,
            'generated_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function metricsForTenant(Tenant $tenant, CarbonImmutable $periodStart, CarbonImmutable $periodEnd): array
    {
        $reviewsQuery = $this->periodReviewsQuery($tenant, $periodStart, $periodEnd);
        $locationMetrics = $this->locationMetrics($tenant, $periodStart, $periodEnd);

        return [
            'period_start' => $periodStart->toDateString(),
            'period_end' => $periodEnd->toDateString(),
            'total_new_reviews' => (clone $reviewsQuery)->count(),
            'average_rating' => round((float) (clone $reviewsQuery)->avg('rating'), 2),
            'unanswered_reviews' => (clone $reviewsQuery)->where('is_answered', false)->count(),
            'risky_reviews' => (clone $reviewsQuery)->where('is_risky', true)->count(),
            'open_risk_alerts' => ReviewRiskAlert::query()
                ->where('tenant_id', $tenant->id)
                ->where('status', ReviewRiskAlertStatus::OPEN)
                ->count(),
            'reply_drafts_needing_approval' => ReviewReplyDraft::query()
                ->where('tenant_id', $tenant->id)
                ->where('status', ReviewReplyDraftStatus::NEEDS_APPROVAL)
                ->count(),
            'reputation_tasks_completed' => ReputationTask::query()
                ->where('tenant_id', $tenant->id)
                ->where('status', ReputationTaskStatus::COMPLETED)
                ->whereBetween('completed_at', [$periodStart, $periodEnd])
                ->count(),
            'open_tasks' => ReputationTask::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('status', [
                    ReputationTaskStatus::OPEN,
                    ReputationTaskStatus::IN_PROGRESS,
                ])
                ->count(),
            'overdue_tasks' => ReputationTask::query()
                ->where('tenant_id', $tenant->id)
                ->where(function (Builder $query) use ($periodEnd): void {
                    $query->where('status', ReputationTaskStatus::OVERDUE)
                        ->orWhere(function (Builder $query) use ($periodEnd): void {
                            $query->whereIn('status', [
                                ReputationTaskStatus::OPEN,
                                ReputationTaskStatus::IN_PROGRESS,
                            ])
                                ->whereNotNull('due_at')
                                ->where('due_at', '<', $periodEnd);
                        });
                })
                ->count(),
            'overdue_or_open_tasks' => ReputationTask::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('status', [
                    ReputationTaskStatus::OPEN,
                    ReputationTaskStatus::IN_PROGRESS,
                    ReputationTaskStatus::OVERDUE,
                ])
                ->count(),
            'best_performing_locations' => $locationMetrics
                ->sortBy([
                    ['score', 'desc'],
                    ['average_rating', 'desc'],
                    ['new_reviews', 'desc'],
                ])
                ->take(3)
                ->values()
                ->all(),
            'weakest_riskiest_locations' => $locationMetrics
                ->sortBy([
                    ['score', 'asc'],
                    ['open_risk_alerts', 'desc'],
                    ['risky_reviews', 'desc'],
                ])
                ->take(3)
                ->values()
                ->all(),
        ];
    }

    private function periodReviewsQuery(Tenant $tenant, CarbonImmutable $periodStart, CarbonImmutable $periodEnd): Builder
    {
        return Review::query()
            ->where('tenant_id', $tenant->id)
            ->where(function (Builder $query) use ($periodStart, $periodEnd): void {
                $query->whereBetween('reviewed_at', [$periodStart, $periodEnd])
                    ->orWhere(function (Builder $query) use ($periodStart, $periodEnd): void {
                        $query->whereNull('reviewed_at')
                            ->whereBetween('created_at', [$periodStart, $periodEnd]);
                    });
            });
    }

    /**
     * @return Collection<int, array<string, int|float|string>>
     */
    private function locationMetrics(Tenant $tenant, CarbonImmutable $periodStart, CarbonImmutable $periodEnd): Collection
    {
        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->orderBy('name')
            ->get()
            ->map(function (Location $location) use ($tenant, $periodStart, $periodEnd): array {
                $reviewsQuery = $this->periodReviewsQuery($tenant, $periodStart, $periodEnd)
                    ->where('location_id', $location->id);

                $metrics = [
                    'location_id' => $location->id,
                    'location_name' => $location->name,
                    'new_reviews' => (clone $reviewsQuery)->count(),
                    'average_rating' => round((float) (clone $reviewsQuery)->avg('rating'), 2),
                    'unanswered_reviews' => (clone $reviewsQuery)->where('is_answered', false)->count(),
                    'risky_reviews' => (clone $reviewsQuery)->where('is_risky', true)->count(),
                    'open_risk_alerts' => ReviewRiskAlert::query()
                        ->where('tenant_id', $tenant->id)
                        ->where('location_id', $location->id)
                        ->where('status', ReviewRiskAlertStatus::OPEN)
                        ->count(),
                    'reply_drafts_needing_approval' => ReviewReplyDraft::query()
                        ->where('tenant_id', $tenant->id)
                        ->where('location_id', $location->id)
                        ->where('status', ReviewReplyDraftStatus::NEEDS_APPROVAL)
                        ->count(),
                ];

                return array_merge($metrics, [
                    'score' => $this->score($metrics),
                ]);
            });
    }

    /**
     * @param  array<string, int|float|string>  $metrics
     */
    private function score(array $metrics): int
    {
        if ($metrics['new_reviews'] === 0) {
            return 50
                - min(20, $metrics['open_risk_alerts'] * 7)
                - min(15, $metrics['reply_drafts_needing_approval'] * 5);
        }

        $score = 100;
        $score -= (5 - $metrics['average_rating']) * 12;
        $score -= min(20, $metrics['unanswered_reviews'] * 5);
        $score -= min(25, $metrics['risky_reviews'] * 10);
        $score -= min(20, $metrics['open_risk_alerts'] * 7);
        $score -= min(15, $metrics['reply_drafts_needing_approval'] * 5);

        return max(0, min(100, (int) round($score)));
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @return array<int, string>
     */
    private function recommendedActions(array $metrics): array
    {
        $actions = [];

        if ($metrics['total_new_reviews'] === 0) {
            $actions[] = 'Launch a review request push to increase fresh feedback this week.';
        }

        if ($metrics['unanswered_reviews'] > 0) {
            $actions[] = 'Reply to '.$metrics['unanswered_reviews'].' unanswered reviews from this report period.';
        }

        if ($metrics['risky_reviews'] > 0 || $metrics['open_risk_alerts'] > 0) {
            $actions[] = 'Triage risky reviews and resolve open risk alerts.';
        }

        if ($metrics['reply_drafts_needing_approval'] > 0) {
            $actions[] = 'Approve or revise reply drafts waiting for approval.';
        }

        if ($metrics['overdue_or_open_tasks'] > 0) {
            $actions[] = 'Close overdue and open reputation tasks before the next weekly review.';
        }

        $weakestLocation = $metrics['weakest_riskiest_locations'][0]['location_name'] ?? null;

        if (is_string($weakestLocation)) {
            $actions[] = 'Focus first on '.$weakestLocation.', the riskiest location in this report.';
        }

        if ($actions === []) {
            $actions[] = 'Maintain current response quality and keep monitoring new reviews.';
        }

        return $actions;
    }

    /**
     * @param  array<string, mixed>  $metrics
     */
    private function summaryText(array $metrics): string
    {
        return sprintf(
            'Weekly reputation report for %s to %s: %d new reviews, %.2f average rating, %d unanswered reviews, %d risky reviews, %d open risk alerts, %d reply drafts needing approval, %d completed reputation tasks, and %d overdue/open tasks.',
            $metrics['period_start'],
            $metrics['period_end'],
            $metrics['total_new_reviews'],
            $metrics['average_rating'],
            $metrics['unanswered_reviews'],
            $metrics['risky_reviews'],
            $metrics['open_risk_alerts'],
            $metrics['reply_drafts_needing_approval'],
            $metrics['reputation_tasks_completed'],
            $metrics['overdue_or_open_tasks'],
        );
    }

    private function normalizeStart(DateTimeInterface|string $date): CarbonImmutable
    {
        return $this->toCarbonImmutable($date)->startOfDay();
    }

    private function normalizeEnd(DateTimeInterface|string $date): CarbonImmutable
    {
        return $this->toCarbonImmutable($date)->endOfDay();
    }

    private function toCarbonImmutable(DateTimeInterface|string $date): CarbonImmutable
    {
        if ($date instanceof DateTimeInterface) {
            return CarbonImmutable::instance($date);
        }

        return CarbonImmutable::parse($date);
    }
}
