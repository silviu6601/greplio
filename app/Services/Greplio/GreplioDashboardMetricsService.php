<?php

namespace App\Services\Greplio;

use App\Constants\CustomerIssueCode;
use App\Constants\CustomerIssueStatus;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\CustomerIssue;
use App\Models\Location;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRiskAlert;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Services\Greplio\CustomerIssues\CustomerIssueIntelligenceEngine;
use App\Services\Greplio\Reporting\QrScanMetricsService;
use App\Services\Greplio\Reporting\ReviewRequestMetricsService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class GreplioDashboardMetricsService
{
    /**
     * @param  array<int, int>  $accessibleLocationIds
     * @return array<string, mixed>
     */
    public function metricsForTenant(
        Tenant $tenant,
        array $accessibleLocationIds,
        ?int $locationId = null,
        ?CarbonImmutable $start = null,
        ?CarbonImmutable $end = null,
    ): array {
        $start ??= CarbonImmutable::now()->startOfMonth();
        $end ??= CarbonImmutable::now()->endOfMonth();
        $locationIds = $this->selectedLocationIds($accessibleLocationIds, $locationId);
        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->orderBy('name')
            ->get(['id', 'name', 'tenant_id']);
        $snapshots = $this->latestSnapshots($tenant, $locationIds);
        $reviews = $this->reviewQuery($tenant, $locationIds);
        $periodReviews = (clone $reviews)->whereBetween('created_at', [$start, $end]);
        $activityOverTime = $this->reviewActivityOverTime($tenant, $locationIds, $start, $end);
        $locationsMissingSnapshots = collect($locationIds)
            ->reject(fn (int $id): bool => $snapshots->has($id))
            ->values()
            ->all();
        $profileSnapshotCount = $snapshots->count();
        $lastProfileSyncAt = $this->lastProfileSyncAt($tenant, $locationIds, $snapshots);
        $lastReviewSyncAt = ReviewSyncRun::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->latest('started_at')
            ->value('started_at');
        $staleProfileSnapshotCount = $snapshots
            ->filter(fn (BusinessProfileSnapshot $snapshot): bool => $snapshot->synced_at === null || $snapshot->synced_at->lt(now()->subDays(7)))
            ->count();

        return [
            'stats' => [
                'canonical_average_rating' => $this->canonicalAverageRating($snapshots),
                'canonical_total_reviews' => $snapshots->sum(fn (BusinessProfileSnapshot $snapshot): int => (int) ($snapshot->review_count ?? 0)),
                'profile_snapshot_count' => $profileSnapshotCount,
                'locations_missing_profile_snapshot' => count($locationsMissingSnapshots),
                'last_profile_sync_at' => $lastProfileSyncAt,
                'last_review_sync_at' => $lastReviewSyncAt,
                'new_reviews_in_period' => (clone $periodReviews)->count(),
                'unanswered_reviews' => (clone $reviews)->where('is_answered', false)->count(),
                'risky_reviews' => (clone $reviews)->where('is_risky', true)->count(),
                'open_risk_alerts' => $this->openRiskAlertsQuery($tenant, $locationIds)->count(),
                'high_critical_alerts' => $this->openRiskAlertsQuery($tenant, $locationIds)->whereIn('severity', ['high', 'critical'])->count(),
                /*
                 * Step 26B — the customer-facing backlog is Customer Issues, not
                 * the legacy rule-alert rows. The legacy metrics stay untouched
                 * for reports and health scoring.
                 */
                'open_customer_issues' => $this->openCustomerIssuesQuery($tenant, $locationIds)->count(),
                'pending_reply_drafts' => $this->pendingReplyDraftsQuery($tenant, $locationIds)->count(),
                'reportable_reviews' => ReviewReportabilityAnalysis::query()
                    ->where('tenant_id', $tenant->id)
                    ->whereIn('location_id', $locationIds)
                    ->whereIn('status', [ReviewReportabilityStatus::LIKELY_REPORTABLE, ReviewReportabilityStatus::POSSIBLY_REPORTABLE, ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW])
                    ->count(),
                'open_staff_tasks' => $this->openTasksQuery($tenant, $locationIds)->count(),
                'overdue_tasks' => $this->overdueTasksQuery($tenant, $locationIds)->count(),
                'task_completion_rate' => $this->taskCompletionRate($tenant, $locationIds, $start, $end),
                'open_seo_suggestions' => $this->openSeoSuggestionsQuery($tenant, $locationIds)->count(),
                'high_priority_seo_suggestions' => $this->openSeoSuggestionsQuery($tenant, $locationIds)
                    ->whereIn('priority', ['high', 'critical'])
                    ->count(),
                'upcoming_seo_opportunities' => LocationSeoEventOpportunity::query()
                    ->where('tenant_id', $tenant->id)
                    ->whereIn('location_id', $locationIds)
                    ->whereIn('status', ['discovered', 'suggested'])
                    ->where(fn (Builder $query): Builder => $query->whereNull('event_date')->orWhereDate('event_date', '>=', now()->toDateString()))
                    ->count(),
                'locations_needing_profile_attention' => $this->locationsNeedingProfileAttention($locationIds, $snapshots),
                'profile_sync_status' => $this->profileSyncStatus($locationIds, $profileSnapshotCount, $staleProfileSnapshotCount),
                'locations_with_no_recent_posts' => LocationSeoSnapshot::query()
                    ->where('tenant_id', $tenant->id)
                    ->whereIn('location_id', $locationIds)
                    // Timestamp-derived so historical rows with a reversed
                    // (negative) days_since_latest_post cannot bypass the
                    // stale-posts signal.
                    ->where(fn (Builder $query): Builder => $query->whereNull('latest_post_at')->orWhereDate('latest_post_at', '<=', now()->subDays(30)))
                    ->distinct('location_id')
                    ->count('location_id'),
                'locations_needing_photos' => LocationSeoSnapshot::query()
                    ->where('tenant_id', $tenant->id)
                    ->whereIn('location_id', $locationIds)
                    ->where(fn (Builder $query): Builder => $query->whereNull('total_photos')->orWhere('total_photos', '<', 5)->orWhere('main_image_present', false))
                    ->distinct('location_id')
                    ->count('location_id'),
                'qr_total_scans' => $this->qrPortfolioMetrics($tenant, $locationIds)['qr_total_scans'],
                'qr_locations_with_scans' => $this->qrPortfolioMetrics($tenant, $locationIds)['qr_locations_with_scans_count'],
                'qr_locations_without_scans' => $this->qrPortfolioMetrics($tenant, $locationIds)['qr_locations_without_scans_count'],
                'qr_locations_with_active_asset' => $this->qrPortfolioMetrics($tenant, $locationIds)['qr_locations_with_active_asset'],
                'qr_locations_with_no_active_asset' => $this->qrPortfolioMetrics($tenant, $locationIds)['qr_locations_with_no_active_asset'],
                'qr_last_scanned_at' => $this->qrPortfolioMetrics($tenant, $locationIds)['qr_last_scanned_at'],
                'review_requests_total_campaigns' => $this->reviewRequestPortfolioMetrics($tenant, $locationIds)['review_requests_total_campaigns'],
                'review_requests_total_sent' => $this->reviewRequestPortfolioMetrics($tenant, $locationIds)['review_requests_total_sent'],
                'review_requests_total_failed' => $this->reviewRequestPortfolioMetrics($tenant, $locationIds)['review_requests_total_failed'],
                'review_requests_total_attempts' => $this->reviewRequestPortfolioMetrics($tenant, $locationIds)['review_requests_total_sent'] + $this->reviewRequestPortfolioMetrics($tenant, $locationIds)['review_requests_total_failed'],
                'review_requests_locations_with' => $this->reviewRequestPortfolioMetrics($tenant, $locationIds)['review_requests_locations_with'],
                'review_requests_locations_without' => $this->reviewRequestPortfolioMetrics($tenant, $locationIds)['review_requests_locations_without'],
                'review_requests_last_sent_at' => $this->reviewRequestPortfolioMetrics($tenant, $locationIds)['review_requests_last_sent_at'],
            ],
            'metadata' => [
                'data_source' => $profileSnapshotCount > 0 ? 'business_profile_snapshot' : 'no_data',
                'review_data_source' => 'synced_reviews',
                'profile_snapshot_count' => $profileSnapshotCount,
                'locations_missing_profile_snapshot' => $locationsMissingSnapshots,
                'stale_profile_snapshot_count' => $staleProfileSnapshotCount,
                'last_profile_sync_at' => $lastProfileSyncAt,
                'last_review_sync_at' => $lastReviewSyncAt,
                'enough_trend_data' => collect($activityOverTime)->where('review_count', '>', 0)->count() > 1,
                'enough_distribution_data' => $this->ratingDistribution($snapshots) !== [],
            ],
            'recent_reviews' => $this->recentReviews($tenant, $locationIds),
            'what_needs_attention' => $this->whatNeedsAttention($tenant, $locationIds, count($locationsMissingSnapshots)),
            'recent_activity' => $this->recentActivity($tenant, $locationIds),
            'review_activity_over_time' => $activityOverTime,
            'rating_distribution' => $this->ratingDistribution($snapshots),
            'review_status_distribution' => [
                'answered' => (clone $reviews)->where('is_answered', true)->count(),
                'unanswered' => (clone $reviews)->where('is_answered', false)->count(),
            ],
            'risk_distribution' => $this->riskDistribution($tenant, $locationIds),
            'locations' => $this->locationPerformance($tenant, $locations, $snapshots, $start, $end),
            'locations_missing_profile_snapshot' => $locations
                ->whereIn('id', $locationsMissingSnapshots)
                ->map(fn (Location $location): array => ['id' => $location->id, 'name' => $location->name])
                ->values()
                ->all(),
            'qr_scan_metrics' => $this->qrPortfolioMetrics($tenant, $locationIds),
            'review_request_metrics' => $this->reviewRequestPortfolioMetrics($tenant, $locationIds),
        ];
    }

    /**
     * @param  array<int, int>  $accessibleLocationIds
     * @return array<int, int>
     */
    private function selectedLocationIds(array $accessibleLocationIds, ?int $locationId): array
    {
        $ids = collect($accessibleLocationIds)->map(fn (int|string $id): int => (int) $id)->values();

        if ($locationId !== null) {
            return $ids->contains($locationId) ? [$locationId] : [];
        }

        return $ids->all();
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, BusinessProfileSnapshot>
     */
    private function latestSnapshots(Tenant $tenant, array $locationIds): Collection
    {
        return BusinessProfileSnapshot::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->orderByDesc('synced_at')
            ->orderByDesc('id')
            ->get()
            ->unique('location_id')
            ->keyBy('location_id');
    }

    /**
     * @param  Collection<int, BusinessProfileSnapshot>  $snapshots
     */
    private function canonicalAverageRating(Collection $snapshots): ?float
    {
        $weightedReviewCount = $snapshots->sum(fn (BusinessProfileSnapshot $snapshot): int => (int) ($snapshot->review_count ?? 0));

        if ($snapshots->isEmpty() || $weightedReviewCount === 0) {
            return null;
        }

        $weightedRating = $snapshots->sum(fn (BusinessProfileSnapshot $snapshot): float => (float) ($snapshot->rating ?? 0) * (int) ($snapshot->review_count ?? 0));

        return round($weightedRating / $weightedReviewCount, 2);
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function reviewQuery(Tenant $tenant, array $locationIds): Builder
    {
        return Review::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds);
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function openRiskAlertsQuery(Tenant $tenant, array $locationIds): Builder
    {
        return ReviewRiskAlert::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('status', ReviewRiskAlertStatus::OPEN);
    }

    /**
     * Step 26B — open customer-facing issues (the Customer Issues workflow),
     * scoped to the canonical classification of the current prompt version.
     *
     * @param  array<int, int>  $locationIds
     */
    private function openCustomerIssuesQuery(Tenant $tenant, array $locationIds): Builder
    {
        return CustomerIssue::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereIn('status', CustomerIssueStatus::open())
            ->whereHas('analysis', fn (Builder $analysis): Builder => $analysis
                ->where('prompt_version', CustomerIssueIntelligenceEngine::PROMPT_VERSION)
                ->where('contract_valid', true)
                ->where('primary_issue_code', '!=', CustomerIssueCode::NO_SPECIFIC_ISSUE));
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function pendingReplyDraftsQuery(Tenant $tenant, array $locationIds): Builder
    {
        return ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereIn('status', [ReviewReplyDraftStatus::PENDING_REVIEW, ReviewReplyDraftStatus::NEEDS_APPROVAL])
            ->whereDoesntHave('review', fn ($r) => $r->where('has_owner_answer', true)->orWhere('is_answered', true)->orWhereNotNull('owner_answer')->orWhereNotNull('owner_reply_text'));
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function openTasksQuery(Tenant $tenant, array $locationIds): Builder
    {
        return ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereIn('status', [ReputationTaskStatus::OPEN, ReputationTaskStatus::IN_PROGRESS, ReputationTaskStatus::OVERDUE]);
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function overdueTasksQuery(Tenant $tenant, array $locationIds): Builder
    {
        return ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where(fn (Builder $query): Builder => $query
                ->where('status', ReputationTaskStatus::OVERDUE)
                ->orWhere(fn (Builder $query): Builder => $query
                    ->whereNull('completed_at')
                    ->whereNot('status', ReputationTaskStatus::COMPLETED)
                    ->where('due_at', '<', now())));
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function openSeoSuggestionsQuery(Tenant $tenant, array $locationIds): Builder
    {
        return LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereIn('status', ['suggested', 'accepted', 'planned']);
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function taskCompletionRate(Tenant $tenant, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): ?int
    {
        $tasks = ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereBetween('created_at', [$start, $end]);
        $total = (clone $tasks)->count();

        if ($total === 0) {
            return null;
        }

        return (int) round(((clone $tasks)->where('status', ReputationTaskStatus::COMPLETED)->count() / $total) * 100);
    }

    /**
     * @param  array<int, int>  $locationIds
     * @param  Collection<int, BusinessProfileSnapshot>  $snapshots
     */
    private function lastProfileSyncAt(Tenant $tenant, array $locationIds, Collection $snapshots): mixed
    {
        return collect([
            BusinessProfileSyncRun::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->latest('started_at')
                ->value('started_at'),
            $snapshots->max('synced_at'),
        ])->filter()->sortDesc()->first();
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function profileSyncStatus(array $locationIds, int $profileSnapshotCount, int $staleProfileSnapshotCount): string
    {
        if ($locationIds === []) {
            return 'no_locations';
        }

        if ($profileSnapshotCount === 0) {
            return 'waiting_for_sync';
        }

        if ($profileSnapshotCount < count($locationIds) || $staleProfileSnapshotCount > 0) {
            return 'needs_attention';
        }

        return 'synced';
    }

    /**
     * @param  array<int, int>  $locationIds
     * @param  Collection<int, BusinessProfileSnapshot>  $snapshots
     */
    private function locationsNeedingProfileAttention(array $locationIds, Collection $snapshots): int
    {
        $missing = collect($locationIds)->reject(fn (int $id): bool => $snapshots->has($id))->count();
        $weakProfiles = $snapshots->filter(fn (BusinessProfileSnapshot $snapshot): bool => $snapshot->website === null || $snapshot->main_image_url === null || $snapshot->is_claimed === false)->count();

        return $missing + $weakProfiles;
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array{key: string, label: string, review_count: int, unanswered_reviews: int, risk_alerts: int}>
     */
    private function reviewActivityOverTime(Tenant $tenant, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        return collect($this->bucketDefinitions($start, $end))
            ->map(function (array $bucket) use ($tenant, $locationIds): array {
                $reviews = $this->reviewQuery($tenant, $locationIds)->whereBetween('created_at', [$bucket['start'], $bucket['end']]);

                return [
                    'key' => $bucket['key'],
                    'label' => $bucket['label'],
                    'review_count' => (clone $reviews)->count(),
                    'unanswered_reviews' => (clone $reviews)->where('is_answered', false)->count(),
                    'risk_alerts' => $this->openRiskAlertsQuery($tenant, $locationIds)
                        ->whereBetween('created_at', [$bucket['start'], $bucket['end']])
                        ->count(),
                ];
            })
            ->all();
    }

    /**
     * @return array<int, array{key: string, label: string, start: CarbonImmutable, end: CarbonImmutable}>
     */
    private function bucketDefinitions(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $days = max(1, (int) $start->diffInDays($end));
        $interval = $days <= 45 ? 'day' : ($days <= 180 ? 'week' : 'month');
        $cursor = $interval === 'day'
            ? $start->startOfDay()
            : ($interval === 'week' ? $start->startOfWeek() : $start->startOfMonth());
        $buckets = [];

        while ($cursor->lessThanOrEqualTo($end)) {
            $bucketEnd = match ($interval) {
                'week' => $cursor->endOfWeek(),
                'month' => $cursor->endOfMonth(),
                default => $cursor->endOfDay(),
            };
            $bucketStart = $cursor->greaterThan($start) ? $cursor : $start;
            $boundedEnd = $bucketEnd->lessThan($end) ? $bucketEnd : $end;

            $buckets[] = [
                'key' => $cursor->toDateString(),
                'label' => match ($interval) {
                    'week' => $bucketStart->format('M j').' - '.$boundedEnd->format('M j'),
                    'month' => $bucketStart->format('M Y'),
                    default => $bucketStart->format('M j'),
                },
                'start' => $bucketStart,
                'end' => $boundedEnd,
            ];

            $cursor = match ($interval) {
                'week' => $cursor->addWeek()->startOfWeek(),
                'month' => $cursor->addMonth()->startOfMonth(),
                default => $cursor->addDay()->startOfDay(),
            };
        }

        return $buckets;
    }

    /**
     * @param  Collection<int, BusinessProfileSnapshot>  $snapshots
     * @return array<int, int>
     */
    private function ratingDistribution(Collection $snapshots): array
    {
        $distribution = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];

        foreach ($snapshots as $snapshot) {
            $snapshotDistribution = $snapshot->rating_distribution;

            if (! is_array($snapshotDistribution)) {
                continue;
            }

            foreach ($distribution as $star => $count) {
                $distribution[$star] = $count + (int) ($snapshotDistribution[$star] ?? $snapshotDistribution[(string) $star] ?? 0);
            }
        }

        return array_sum($distribution) === 0 ? [] : $distribution;
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, int>
     */
    private function riskDistribution(Tenant $tenant, array $locationIds): array
    {
        return $this->openRiskAlertsQuery($tenant, $locationIds)
            ->selectRaw('severity, COUNT(*) as alerts_count')
            ->groupBy('severity')
            ->pluck('alerts_count', 'severity')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array<string, mixed>>
     */
    private function recentReviews(Tenant $tenant, array $locationIds): array
    {
        return Review::query()
            ->with('location:id,name')
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->latest('reviewed_at')
            ->latest('id')
            ->limit(8)
            ->get(['id', 'location_id', 'reviewer_name', 'rating', 'review_text', 'reviewed_at', 'is_answered', 'is_risky'])
            ->map(fn (Review $review): array => [
                'id' => $review->id,
                'location' => $review->location?->name,
                'reviewer_name' => $review->reviewer_name,
                'rating' => $review->rating,
                'excerpt' => str((string) $review->review_text)->limit(140)->toString(),
                'reviewed_at' => $review->reviewed_at,
                'is_answered' => (bool) $review->is_answered,
                'is_risky' => (bool) $review->is_risky,
            ])
            ->all();
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array{label: string, value: int, tone: string, source: string}>
     */
    private function whatNeedsAttention(Tenant $tenant, array $locationIds, int $missingProfileSnapshotCount): array
    {
        return collect([
            ['label' => __('Risky reviews'), 'value' => $this->openRiskAlertsQuery($tenant, $locationIds)->count(), 'tone' => 'danger', 'source' => __('Synced reviews')],
            ['label' => __('Unanswered reviews'), 'value' => $this->reviewQuery($tenant, $locationIds)->where('is_answered', false)->count(), 'tone' => 'warning', 'source' => __('Synced reviews')],
            ['label' => __('Pending reply drafts'), 'value' => $this->pendingReplyDraftsQuery($tenant, $locationIds)->count(), 'tone' => 'warning', 'source' => __('Drafts')],
            ['label' => __('Overdue tasks'), 'value' => $this->overdueTasksQuery($tenant, $locationIds)->count(), 'tone' => 'danger', 'source' => __('Staff tasks')],
            ['label' => __('Locations waiting for Google profile data'), 'value' => $missingProfileSnapshotCount, 'tone' => 'warning', 'source' => __('Google profile data')],
            ['label' => __('SEO suggestions ready for review'), 'value' => $this->openSeoSuggestionsQuery($tenant, $locationIds)->count(), 'tone' => 'info', 'source' => __('Advisory')],
        ])->filter(fn (array $item): bool => (int) $item['value'] > 0)
            ->values()
            ->all();
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array{label: string, happened_at: mixed, source: string}>
     */
    private function recentActivity(Tenant $tenant, array $locationIds): array
    {
        return collect([
            ['label' => __('Latest review sync completed'), 'happened_at' => ReviewSyncRun::query()->where('tenant_id', $tenant->id)->whereIn('location_id', $locationIds)->latest('finished_at')->value('finished_at'), 'source' => __('Review sync')],
            ['label' => __('Google profile data imported'), 'happened_at' => BusinessProfileSyncRun::query()->where('tenant_id', $tenant->id)->whereIn('location_id', $locationIds)->latest('finished_at')->value('finished_at'), 'source' => __('Google monitoring')],
            ['label' => __('New review imported'), 'happened_at' => Review::query()->where('tenant_id', $tenant->id)->whereIn('location_id', $locationIds)->latest('created_at')->value('created_at'), 'source' => __('Synced reviews')],
            ['label' => __('Reply draft created'), 'happened_at' => ReviewReplyDraft::query()->where('tenant_id', $tenant->id)->whereIn('location_id', $locationIds)->latest('created_at')->value('created_at'), 'source' => __('Draft')],
            ['label' => __('Risk alert opened'), 'happened_at' => ReviewRiskAlert::query()->where('tenant_id', $tenant->id)->whereIn('location_id', $locationIds)->latest('created_at')->value('created_at'), 'source' => __('Risk alert')],
            ['label' => __('SEO suggestion created'), 'happened_at' => LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->whereIn('location_id', $locationIds)->latest('created_at')->value('created_at'), 'source' => __('Advisory')],
        ])->filter(fn (array $item): bool => $item['happened_at'] !== null)
            ->sortByDesc('happened_at')
            ->take(6)
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @param  Collection<int, BusinessProfileSnapshot>  $snapshots
     * @return array<int, array<string, mixed>>
     */
    private function locationPerformance(Tenant $tenant, Collection $locations, Collection $snapshots, CarbonImmutable $start, CarbonImmutable $end): array
    {
        return $locations
            ->map(function (Location $location) use ($tenant, $snapshots, $start, $end): array {
                $snapshot = $snapshots->get($location->id);
                $reviews = $this->reviewQuery($tenant, [$location->id]);

                return [
                    'location_id' => $location->id,
                    'location' => $location->name,
                    'profile_rating' => $snapshot?->rating,
                    'profile_review_count' => $snapshot?->review_count,
                    'new_reviews' => (clone $reviews)->whereBetween('created_at', [$start, $end])->count(),
                    'unanswered_count' => (clone $reviews)->where('is_answered', false)->count(),
                    'pending_drafts_count' => $this->pendingReplyDraftsQuery($tenant, [$location->id])->count(),
                    'open_risk_count' => $this->openRiskAlertsQuery($tenant, [$location->id])->count(),
                    'open_tasks_count' => $this->openTasksQuery($tenant, [$location->id])->count(),
                    'open_seo_suggestions' => $this->openSeoSuggestionsQuery($tenant, [$location->id])->count(),
                    'last_review_sync' => ReviewSyncRun::query()
                        ->where('tenant_id', $tenant->id)
                        ->where('location_id', $location->id)
                        ->latest('started_at')
                        ->value('started_at'),
                    'last_business_profile_sync' => BusinessProfileSyncRun::query()
                        ->where('tenant_id', $tenant->id)
                        ->where('location_id', $location->id)
                        ->latest('started_at')
                        ->value('started_at'),
                    'last_profile_snapshot_at' => $snapshot?->synced_at,
                    'review_link_present' => (bool) Review::query()
                        ->where('tenant_id', $tenant->id)
                        ->where('location_id', $location->id)
                        ->whereNotNull('review_url')
                        ->exists(),
                    'profile_status' => $snapshot === null ? __('Google monitoring: Waiting') : __('Google monitoring: Synced'),
                    'source' => $snapshot === null ? __('Waiting for Google profile data') : __('latest Google profile data'),
                ];
            })
            ->sortByDesc('profile_review_count')
            ->values()
            ->all();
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
     * @return array<string, mixed>
     */
    private function reviewRequestPortfolioMetrics(Tenant $tenant, array $locationIds): array
    {
        return app(ReviewRequestMetricsService::class)->portfolioMetrics($tenant, $locationIds);
    }
}
