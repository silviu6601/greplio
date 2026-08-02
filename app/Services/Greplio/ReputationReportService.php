<?php

namespace App\Services\Greplio;

use App\Constants\ReportLocationScope;
use App\Constants\ReportPeriodType;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\WeeklyReport;
use App\Services\Greplio\Reporting\QrScanMetricsService;
use App\Services\Greplio\Reporting\ReviewRequestMetricsService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class ReputationReportService
{
    /**
     * @param  array<int, int|string>  $locationIds
     */
    public function generateDailyReport(Tenant $tenant, Carbon $date, array $locationIds = []): WeeklyReport
    {
        $date = CarbonImmutable::instance($date);

        return $this->generateReport(
            $tenant,
            ReportPeriodType::DAILY,
            $date->startOfDay(),
            $date->endOfDay(),
            $locationIds,
        );
    }

    /**
     * @param  array<int, int|string>  $locationIds
     */
    public function generateWeeklyReport(Tenant $tenant, Carbon $weekStartOrDate, array $locationIds = []): WeeklyReport
    {
        $weekStartOrDate = CarbonImmutable::instance($weekStartOrDate);

        return $this->generateReport(
            $tenant,
            ReportPeriodType::WEEKLY,
            $weekStartOrDate->startOfWeek()->startOfDay(),
            $weekStartOrDate->endOfWeek()->endOfDay(),
            $locationIds,
        );
    }

    /**
     * @param  array<int, int|string>  $locationIds
     */
    public function generateMonthlyReport(Tenant $tenant, Carbon $month, array $locationIds = []): WeeklyReport
    {
        $month = CarbonImmutable::instance($month);

        return $this->generateReport(
            $tenant,
            ReportPeriodType::MONTHLY,
            $month->startOfMonth()->startOfDay(),
            $month->endOfMonth()->endOfDay(),
            $locationIds,
        );
    }

    /**
     * @param  array<int, int|string>  $locationIds
     */
    public function generateCustomReport(Tenant $tenant, Carbon $start, Carbon $end, array $locationIds = []): WeeklyReport
    {
        return $this->generateReport(
            $tenant,
            ReportPeriodType::CUSTOM,
            CarbonImmutable::instance($start)->startOfDay(),
            CarbonImmutable::instance($end)->endOfDay(),
            $locationIds,
        );
    }

    /**
     * @param  array<int, int|string>  $locationIds
     */
    public function generateReport(Tenant $tenant, string $periodType, DateTimeInterface|string $periodStart, DateTimeInterface|string $periodEnd, array $locationIds = []): WeeklyReport
    {
        $periodStart = $this->normalizeStart($periodStart);
        $periodEnd = $this->normalizeEnd($periodEnd);
        $scope = $this->resolveLocationScope($tenant, $locationIds);

        $metrics = $this->metricsForTenant($tenant, $periodStart, $periodEnd, $scope['location_ids']);
        $recommendedActions = $this->recommendedActions($metrics);

        return WeeklyReport::query()->updateOrCreate([
            'tenant_id' => $tenant->id,
            'period_type' => $periodType,
            'period_start' => $periodStart->toDateString(),
            'period_end' => $periodEnd->toDateString(),
            'location_scope_key' => $scope['location_scope_key'],
        ], [
            'location_scope' => $scope['location_scope'],
            'location_ids' => $scope['stored_location_ids'],
            'summary_text' => $this->summaryText($metrics, $periodType, $scope['location_scope']),
            'metrics' => $metrics,
            'recommended_actions' => $recommendedActions,
            'generated_at' => now(),
        ]);
    }

    /**
     * @param  array<int, int|string>  $locationIds
     * @return array<string, mixed>
     */
    public function metricsForLocations(Tenant $tenant, DateTimeInterface|string $periodStart, DateTimeInterface|string $periodEnd, array $locationIds): array
    {
        $locationIds = collect($locationIds)
            ->filter(fn (int|string|null $locationId): bool => $locationId !== null && $locationId !== '')
            ->map(fn (int|string $locationId): int => (int) $locationId)
            ->unique()
            ->sort()
            ->values()
            ->all();

        return $this->metricsForTenant(
            $tenant,
            $this->normalizeStart($periodStart),
            $this->normalizeEnd($periodEnd),
            $locationIds,
        );
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @return array<int, string>
     */
    public function recommendedActionsForMetrics(array $metrics): array
    {
        return $this->recommendedActions($metrics);
    }

    /**
     * @param  array<string, mixed>  $metrics
     */
    public function summaryTextForMetrics(array $metrics, string $periodType, string $locationScope): string
    {
        return $this->summaryText($metrics, $periodType, $locationScope);
    }

    /**
     * @param  array<int, int|string>  $locationIds
     * @return array{location_scope: string, location_ids: array<int, int>, stored_location_ids: ?array<int, int>, location_scope_key: string}
     */
    private function resolveLocationScope(Tenant $tenant, array $locationIds): array
    {
        $locationIds = collect($locationIds)
            ->filter(fn (int|string|null $locationId): bool => $locationId !== null && $locationId !== '')
            ->map(fn (int|string $locationId): int => (int) $locationId)
            ->unique()
            ->sort()
            ->values()
            ->all();

        if ($locationIds === []) {
            return [
                'location_scope' => ReportLocationScope::ALL,
                'location_ids' => Location::query()
                    ->where('tenant_id', $tenant->id)
                    ->orderBy('id')
                    ->pluck('id')
                    ->map(fn (int|string $locationId): int => (int) $locationId)
                    ->all(),
                'stored_location_ids' => null,
                'location_scope_key' => ReportLocationScope::ALL,
            ];
        }

        $tenantLocationIds = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (int|string $locationId): int => (int) $locationId)
            ->all();

        if ($tenantLocationIds !== $locationIds) {
            throw new InvalidArgumentException('Report location ids must belong to the tenant.');
        }

        $locationScope = count($locationIds) === 1
            ? ReportLocationScope::SINGLE
            : ReportLocationScope::SELECTED;

        return [
            'location_scope' => $locationScope,
            'location_ids' => $locationIds,
            'stored_location_ids' => $locationIds,
            'location_scope_key' => $locationScope.':'.implode(',', $locationIds),
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function metricsForTenant(Tenant $tenant, CarbonImmutable $periodStart, CarbonImmutable $periodEnd, array $locationIds): array
    {
        $reviewsQuery = $this->periodReviewsQuery($tenant, $periodStart, $periodEnd, $locationIds);
        $locationMetrics = $this->locationMetrics($tenant, $periodStart, $periodEnd, $locationIds);
        $profileMetrics = $this->profileMetrics($locationMetrics);

        return [
            'period_start' => $periodStart->toDateString(),
            'period_end' => $periodEnd->toDateString(),
            'location_ids' => $locationIds,
            'total_new_reviews' => (clone $reviewsQuery)->count(),
            'average_rating' => round((float) (clone $reviewsQuery)->avg('rating'), 2),
            'unanswered_reviews' => (clone $reviewsQuery)->where('is_answered', false)->count(),
            'risky_reviews' => (clone $reviewsQuery)->where('is_risky', true)->count(),
            'profile_snapshot_metrics' => $profileMetrics,
            'current_public_rating' => $profileMetrics['current_public_rating'],
            'public_review_count' => $profileMetrics['public_review_count'],
            'total_photos' => $profileMetrics['total_photos'],
            'profile_completeness_signals' => $profileMetrics['profile_completeness_signals'],
            'open_risk_alerts' => ReviewRiskAlert::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->where('status', ReviewRiskAlertStatus::OPEN)
                ->count(),
            'reply_drafts_needing_approval' => ReviewReplyDraft::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->where('status', ReviewReplyDraftStatus::NEEDS_APPROVAL)
                ->count(),
            'reputation_tasks_completed' => ReputationTask::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->where('status', ReputationTaskStatus::COMPLETED)
                ->whereBetween('completed_at', [$periodStart, $periodEnd])
                ->count(),
            'open_tasks' => ReputationTask::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->whereIn('status', [
                    ReputationTaskStatus::OPEN,
                    ReputationTaskStatus::IN_PROGRESS,
                ])
                ->count(),
            'overdue_tasks' => ReputationTask::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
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
                ->whereIn('location_id', $locationIds)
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
            'qr_scan_metrics' => $this->qrPortfolioMetrics($tenant, $locationIds),
            'review_request_metrics' => $this->reviewRequestPortfolioMetrics($tenant, $locationIds),
            'qr_location_metrics' => $this->qrBatchLocationMetrics($tenant, $locationIds),
            'review_request_location_metrics' => $this->reviewRequestBatchLocationMetrics($tenant, $locationIds),
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function periodReviewsQuery(Tenant $tenant, CarbonImmutable $periodStart, CarbonImmutable $periodEnd, array $locationIds): Builder
    {
        return Review::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where(function (Builder $query) use ($periodStart, $periodEnd): void {
                $query->whereBetween('reviewed_at', [$periodStart, $periodEnd])
                    ->orWhere(function (Builder $query) use ($periodStart, $periodEnd): void {
                        $query->whereNull('reviewed_at')
                            ->whereBetween('created_at', [$periodStart, $periodEnd]);
                    });
            });
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, array<string, int|float|string>>
     */
    private function locationMetrics(Tenant $tenant, CarbonImmutable $periodStart, CarbonImmutable $periodEnd, array $locationIds): Collection
    {
        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->orderBy('name')
            ->get()
            ->map(function (Location $location) use ($tenant, $periodStart, $periodEnd): array {
                $reviewsQuery = $this->periodReviewsQuery($tenant, $periodStart, $periodEnd, [$location->id]);
                $snapshot = $this->latestProfileSnapshot($location);

                $metrics = [
                    'location_id' => $location->id,
                    'location_name' => $location->name,
                    'new_reviews' => (clone $reviewsQuery)->count(),
                    'average_rating' => round((float) (clone $reviewsQuery)->avg('rating'), 2),
                    'unanswered_reviews' => (clone $reviewsQuery)->where('is_answered', false)->count(),
                    'risky_reviews' => (clone $reviewsQuery)->where('is_risky', true)->count(),
                    'current_public_rating' => $snapshot?->rating,
                    'public_review_count' => $snapshot?->review_count,
                    'total_photos' => $snapshot?->total_photos,
                    'profile_completeness_signals' => $this->profileCompletenessSignals($snapshot),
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

                $qrMetrics = app(QrScanMetricsService::class)->locationMetrics($tenant, $location);
                $metrics['qr_total_scans'] = $qrMetrics['qr_total_scans'];
                $metrics['qr_active_assets_count'] = $qrMetrics['qr_active_assets_count'];
                $metrics['qr_total_assets_count'] = $qrMetrics['qr_total_assets_count'];
                $metrics['qr_last_scanned_at'] = $qrMetrics['qr_last_scanned_at'];

                $rrMetrics = app(ReviewRequestMetricsService::class)->locationMetrics($tenant, $location);
                $metrics['review_requests_total_campaigns'] = $rrMetrics['review_requests_total_campaigns'];
                $metrics['review_requests_total_sent'] = $rrMetrics['review_requests_total_sent'];
                $metrics['review_requests_total_failed'] = $rrMetrics['review_requests_total_failed'];
                $metrics['review_requests_last_sent_at'] = $rrMetrics['review_requests_last_sent_at'];

                return array_merge($metrics, [
                    'score' => $this->score($metrics),
                ]);
            });
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $locationMetrics
     * @return array{
     *     current_public_rating: float|null,
     *     public_review_count: int,
     *     total_photos: int,
     *     profile_completeness_signals: array<string, int>
     * }
     */
    private function profileMetrics(Collection $locationMetrics): array
    {
        $locationsWithRatings = $locationMetrics->filter(fn (array $metrics): bool => $metrics['current_public_rating'] !== null);
        $publicReviewCount = (int) $locationMetrics->sum(fn (array $metrics): int => (int) ($metrics['public_review_count'] ?? 0));
        $weightedRatingTotal = $locationsWithRatings->sum(fn (array $metrics): float => ((float) $metrics['current_public_rating']) * max(1, (int) ($metrics['public_review_count'] ?? 0)));
        $weightedRatingCount = $locationsWithRatings->sum(fn (array $metrics): int => max(1, (int) ($metrics['public_review_count'] ?? 0)));
        $signals = [
            'missing_website' => 0,
            'missing_phone' => 0,
            'missing_hours' => 0,
            'low_photo_count' => 0,
            'stale_snapshot' => 0,
        ];

        foreach ($locationMetrics as $metrics) {
            foreach ($signals as $signal => $count) {
                if (($metrics['profile_completeness_signals'][$signal] ?? false) === true) {
                    $signals[$signal] = $count + 1;
                }
            }
        }

        return [
            'current_public_rating' => $weightedRatingCount > 0 ? round($weightedRatingTotal / $weightedRatingCount, 2) : null,
            'public_review_count' => $publicReviewCount,
            'total_photos' => (int) $locationMetrics->sum(fn (array $metrics): int => (int) ($metrics['total_photos'] ?? 0)),
            'profile_completeness_signals' => $signals,
        ];
    }

    /**
     * @return array<string, bool>
     */
    private function profileCompletenessSignals(?BusinessProfileSnapshot $snapshot): array
    {
        return [
            'missing_website' => $snapshot === null || blank($snapshot->website),
            'missing_phone' => $snapshot === null || blank($snapshot->phone),
            'missing_hours' => $snapshot === null || blank($snapshot->work_hours),
            'low_photo_count' => $snapshot === null || ($snapshot->total_photos ?? 0) < 5,
            'stale_snapshot' => $snapshot === null || $snapshot->synced_at === null || $snapshot->synced_at->lt(now()->subDays(14)),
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
            $actions[] = 'Launch a review request push to increase fresh feedback this period.';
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
            $actions[] = 'Close overdue and open reputation tasks before the next report review.';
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
    private function summaryText(array $metrics, string $periodType, string $locationScope): string
    {
        return sprintf(
            '%s HQ report for %s to %s across %s: %d new reviews, %.2f average rating, %d public reviews, %d total photos, %d unanswered reviews, %d risky reviews, %d open risk alerts, %d reply drafts needing approval, %d completed reputation tasks, and %d overdue/open tasks.',
            ucfirst($periodType),
            $metrics['period_start'],
            $metrics['period_end'],
            str_replace('_', ' ', $locationScope),
            $metrics['total_new_reviews'],
            $metrics['average_rating'],
            $metrics['public_review_count'],
            $metrics['total_photos'],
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

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function qrPortfolioMetrics(Tenant $tenant, array $locationIds): array
    {
        return app(QrScanMetricsService::class)->portfolioMetrics($tenant, $locationIds);
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, array<string, mixed>>
     */
    private function qrBatchLocationMetrics(Tenant $tenant, array $locationIds): Collection
    {
        return app(QrScanMetricsService::class)->batchLocationMetrics($tenant, $locationIds);
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function reviewRequestPortfolioMetrics(Tenant $tenant, array $locationIds): array
    {
        return app(ReviewRequestMetricsService::class)->portfolioMetrics($tenant, $locationIds);
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, array<string, mixed>>
     */
    private function reviewRequestBatchLocationMetrics(Tenant $tenant, array $locationIds): Collection
    {
        return app(ReviewRequestMetricsService::class)->batchLocationMetrics($tenant, $locationIds);
    }
}
