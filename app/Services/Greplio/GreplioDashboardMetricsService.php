<?php

namespace App\Services\Greplio;

use App\Constants\ReputationTaskStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\Location;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRiskAlert;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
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
        $previousPeriodReviews = (clone $reviews)->whereBetween('created_at', $this->previousPeriod($start, $end));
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

        $stats = [
            'reputation_score' => $this->reputationScore($snapshots, $tenant, $locationIds, $start, $end),
            'stats' => [
                'canonical_average_rating' => $this->canonicalAverageRating($snapshots),
                'google_rating' => $this->canonicalAverageRating($snapshots),
                'canonical_total_reviews' => $snapshots->sum(fn (BusinessProfileSnapshot $snapshot): int => (int) ($snapshot->review_count ?? 0)),
                'google_total_reviews' => $snapshots->sum(fn (BusinessProfileSnapshot $snapshot): int => (int) ($snapshot->review_count ?? 0)),
                'weighted_average_rating' => $this->canonicalAverageRating($snapshots),
                'profile_snapshot_count' => $profileSnapshotCount,
                'missing_profile_snapshot_count' => count($locationsMissingSnapshots),
                'locations_missing_profile_snapshot' => count($locationsMissingSnapshots),
                'last_profile_sync_at' => $lastProfileSyncAt,
                'last_review_sync_at' => $lastReviewSyncAt,
                'new_reviews_in_period' => (clone $periodReviews)->count(),
                'new_reviews_current_period' => (clone $periodReviews)->count(),
                'new_reviews_previous_period' => (clone $previousPeriodReviews)->count(),
                'new_review_change_percent' => $this->percentChange((clone $previousPeriodReviews)->count(), (clone $periodReviews)->count()),
                'unanswered_reviews' => (clone $reviews)->where('is_answered', false)->count(),
                'average_response_time' => null,
                'risky_reviews' => (clone $reviews)->where('is_risky', true)->count(),
                'open_risk_alerts' => $this->openRiskAlertsQuery($tenant, $locationIds)->count(),
                'urgent_risk_alerts' => $this->openRiskAlertsQuery($tenant, $locationIds)->whereIn('severity', ['high', 'critical'])->count(),
                'high_critical_alerts' => $this->openRiskAlertsQuery($tenant, $locationIds)->whereIn('severity', ['high', 'critical'])->count(),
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
                    ->where(fn (Builder $query): Builder => $query->whereNull('latest_post_at')->orWhere('days_since_latest_post', '>=', 30))
                    ->distinct('location_id')
                    ->count('location_id'),
                'locations_needing_photos' => LocationSeoSnapshot::query()
                    ->where('tenant_id', $tenant->id)
                    ->whereIn('location_id', $locationIds)
                    ->where(fn (Builder $query): Builder => $query->whereNull('total_photos')->orWhere('total_photos', '<', 5)->orWhere('main_image_present', false))
                    ->distinct('location_id')
                    ->count('location_id'),
                'qr_scans' => null,
                'review_requests_sent' => ReviewRequestCampaignRecipient::query()
                    ->where('tenant_id', $tenant->id)
                    ->whereIn('location_id', $locationIds)
                    ->whereBetween('sent_at', [$start, $end])
                    ->count(),
                'review_link_clicks' => null,
                'review_conversion_rate' => null,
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
            'urgent_alerts' => $this->urgentAlerts($tenant, $locationIds),
            'what_needs_attention' => $this->whatNeedsAttention($tenant, $locationIds, count($locationsMissingSnapshots)),
            'recent_activity' => $this->recentActivity($tenant, $locationIds),
            'review_activity_over_time' => $activityOverTime,
            'growth_summary' => $this->growthSummary($tenant, $locationIds, $end),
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
            'growth_funnel' => $this->growthFunnel($tenant, $locationIds, $start, $end, (clone $periodReviews)->count()),
            'profile_health' => $this->profileHealth($tenant, $locationIds, $profileSnapshotCount, $staleProfileSnapshotCount),
            'recommended_actions' => $this->recommendedActions($tenant, $locationIds, count($locationsMissingSnapshots)),
        ];

        $stats['stats']['reputation_score'] = $stats['reputation_score'];

        return $stats;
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
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function previousPeriod(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $days = max(1, (int) $start->diffInDays($end) + 1);
        $previousEnd = $start->subSecond();

        return [$previousEnd->subDays($days - 1)->startOfDay(), $previousEnd];
    }

    private function percentChange(int $previous, int $current): ?int
    {
        if ($previous === 0) {
            return $current === 0 ? null : 100;
        }

        return (int) round((($current - $previous) / $previous) * 100);
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array{label: string, reviews: int, delta: int, percent_delta: ?int, previous_reviews: int, state: string}>
     */
    private function growthSummary(Tenant $tenant, array $locationIds, CarbonImmutable $end): array
    {
        return collect([
            ['label' => '24h', 'days' => 1],
            ['label' => '7d', 'days' => 7],
            ['label' => '31d', 'days' => 31],
        ])->map(function (array $window) use ($tenant, $locationIds, $end): array {
            $days = (int) $window['days'];
            $currentStart = $end->subDays($days)->addSecond();
            $previousEnd = $currentStart->subSecond();
            $previousStart = $previousEnd->subDays($days)->addSecond();
            $current = $this->reviewQuery($tenant, $locationIds)
                ->whereBetween('created_at', [$currentStart, $end])
                ->count();
            $previous = $this->reviewQuery($tenant, $locationIds)
                ->whereBetween('created_at', [$previousStart, $previousEnd])
                ->count();
            $percentDelta = $this->percentChange($previous, $current);

            return [
                'label' => (string) $window['label'],
                'reviews' => $current,
                'delta' => $current - $previous,
                'percent_delta' => $percentDelta,
                'previous_reviews' => $previous,
                'state' => $previous === 0
                    ? ($current === 0 ? 'no_prior_data' : 'started_tracking')
                    : 'compared',
            ];
        })->all();
    }

    /**
     * @param  Collection<int, BusinessProfileSnapshot>  $snapshots
     * @param  array<int, int>  $locationIds
     */
    private function reputationScore(Collection $snapshots, Tenant $tenant, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): ?int
    {
        $rating = $this->canonicalAverageRating($snapshots);

        if ($rating === null) {
            return null;
        }

        $newReviews = $this->reviewQuery($tenant, $locationIds)->whereBetween('created_at', [$start, $end])->count();
        $unanswered = $this->reviewQuery($tenant, $locationIds)->where('is_answered', false)->count();
        $urgentAlerts = $this->openRiskAlertsQuery($tenant, $locationIds)->whereIn('severity', ['high', 'critical'])->count();
        $taskCompletionRate = $this->taskCompletionRate($tenant, $locationIds, $start, $end);
        $profileScore = $snapshots->isEmpty() ? 0 : max(0, 100 - ($this->locationsNeedingProfileAttention($locationIds, $snapshots) * 15));

        $ratingQuality = min(100, max(0, ($rating / 5) * 100));
        $reviewGrowth = min(100, $newReviews * 10);
        $responseHealth = max(0, 100 - ($unanswered * 10));
        $riskHealth = max(0, 100 - ($urgentAlerts * 20));
        $taskHealth = $taskCompletionRate ?? ($this->openTasksQuery($tenant, $locationIds)->exists() ? 50 : 100);

        return (int) round(
            ($ratingQuality * 0.35)
            + ($reviewGrowth * 0.20)
            + ($responseHealth * 0.15)
            + ($riskHealth * 0.15)
            + ($taskHealth * 0.10)
            + ($profileScore * 0.05)
        );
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
     * @param  array<int, int>  $locationIds
     */
    private function pendingReplyDraftsQuery(Tenant $tenant, array $locationIds): Builder
    {
        return ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereIn('status', [ReviewReplyDraftStatus::PENDING_REVIEW, ReviewReplyDraftStatus::NEEDS_APPROVAL]);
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
     * @return array<int, array<string, mixed>>
     */
    private function urgentAlerts(Tenant $tenant, array $locationIds): array
    {
        return $this->openRiskAlertsQuery($tenant, $locationIds)
            ->with(['location:id,name', 'review:id,reviewer_name,rating,review_text,reviewed_at'])
            ->whereIn('severity', ['high', 'critical'])
            ->latest('created_at')
            ->limit(5)
            ->get(['id', 'location_id', 'review_id', 'severity', 'category', 'summary', 'created_at'])
            ->map(fn (ReviewRiskAlert $alert): array => [
                'id' => $alert->id,
                'location' => $alert->location?->name,
                'summary' => $alert->summary ?: str((string) $alert->review?->review_text)->limit(90)->toString(),
                'theme' => $alert->category,
                'severity' => $alert->severity,
                'age' => $alert->created_at?->diffForHumans(),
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
            ['label' => __('Locations without profile sync'), 'value' => $missingProfileSnapshotCount, 'tone' => 'warning', 'source' => __('Business Profile snapshot')],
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
            ['label' => __('Business Profile sync completed'), 'happened_at' => BusinessProfileSyncRun::query()->where('tenant_id', $tenant->id)->whereIn('location_id', $locationIds)->latest('finished_at')->value('finished_at'), 'source' => __('Business Profile sync')],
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
                $openRiskCount = $this->openRiskAlertsQuery($tenant, [$location->id])->count();
                $openTasksCount = $this->openTasksQuery($tenant, [$location->id])->count();
                $profileHealth = $snapshot === null ? null : max(0, 100 - ((int) ($snapshot->website === null) * 20) - ((int) ($snapshot->main_image_url === null) * 20) - ((int) ($snapshot->is_claimed === false) * 30));
                $status = $this->locationStatus($snapshot?->rating, $openRiskCount, $openTasksCount, $profileHealth);

                return [
                    'location_id' => $location->id,
                    'location' => $location->name,
                    'profile_rating' => $snapshot?->rating,
                    'profile_review_count' => $snapshot?->review_count,
                    'total_reviews' => $snapshot?->review_count,
                    'new_reviews' => (clone $reviews)->whereBetween('created_at', [$start, $end])->count(),
                    'unanswered_count' => (clone $reviews)->where('is_answered', false)->count(),
                    'pending_drafts_count' => $this->pendingReplyDraftsQuery($tenant, [$location->id])->count(),
                    'open_risk_count' => $openRiskCount,
                    'risk_alerts' => $openRiskCount,
                    'open_tasks_count' => $openTasksCount,
                    'tasks_completed' => ReputationTask::query()
                        ->where('tenant_id', $tenant->id)
                        ->where('location_id', $location->id)
                        ->where('status', ReputationTaskStatus::COMPLETED)
                        ->whereBetween('created_at', [$start, $end])
                        ->count(),
                    'qr_scans' => null,
                    'profile_health' => $profileHealth,
                    'status' => $status,
                    'score' => $this->locationScore($snapshot?->rating, (clone $reviews)->whereBetween('created_at', [$start, $end])->count(), $openRiskCount, $openTasksCount, $profileHealth),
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
                    'profile_status' => $snapshot === null ? __('Waiting for sync') : __('Synced'),
                    'source' => $snapshot === null ? __('Waiting for Business Profile sync') : __('Business Profile snapshot'),
                ];
            })
            ->sortByDesc('profile_review_count')
            ->values()
            ->all();
    }

    private function locationStatus(?float $rating, int $openRiskCount, int $openTasksCount, ?int $profileHealth): string
    {
        if ($openRiskCount >= 3 || ($rating !== null && $rating < 3.5)) {
            return 'Critical';
        }

        if ($openRiskCount > 0 || $openTasksCount >= 5 || ($profileHealth !== null && $profileHealth < 60)) {
            return 'Needs attention';
        }

        if (($rating !== null && $rating < 4.2) || $openTasksCount > 0) {
            return 'Watch';
        }

        if ($rating !== null && $rating >= 4.6 && ($profileHealth ?? 100) >= 80) {
            return 'Great';
        }

        return 'Healthy';
    }

    private function locationScore(?float $rating, int $newReviews, int $openRiskCount, int $openTasksCount, ?int $profileHealth): ?int
    {
        if ($rating === null && $profileHealth === null) {
            return null;
        }

        return (int) round(
            ((($rating ?? 0) / 5) * 45)
            + min(20, $newReviews * 4)
            + max(0, 20 - ($openRiskCount * 6))
            + max(0, 10 - ($openTasksCount * 2))
            + (($profileHealth ?? 0) * 0.05)
        );
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array{label: string, value: ?int, available: bool, source: string}>
     */
    private function growthFunnel(Tenant $tenant, array $locationIds, CarbonImmutable $start, CarbonImmutable $end, int $newReviews): array
    {
        $sent = ReviewRequestCampaignRecipient::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereBetween('sent_at', [$start, $end])
            ->count();
        $hasQrAssets = ReviewRequestAsset::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->exists();

        return [
            ['label' => __('Review requests sent'), 'value' => $sent, 'available' => $sent > 0, 'source' => __('Review request recipients')],
            ['label' => __('QR / link scans'), 'value' => null, 'available' => false, 'source' => $hasQrAssets ? __('QR scan tracking not yet available') : __('QR assets not used yet')],
            ['label' => __('Review link clicks'), 'value' => null, 'available' => false, 'source' => __('Link click tracking not yet available')],
            ['label' => __('New reviews'), 'value' => $newReviews, 'available' => $newReviews > 0, 'source' => __('Synced reviews')],
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function profileHealth(Tenant $tenant, array $locationIds, int $profileSnapshotCount, int $staleProfileSnapshotCount): array
    {
        $openSuggestions = $this->openSeoSuggestionsQuery($tenant, $locationIds)->count();
        $locationsNeedingPhotos = LocationSeoSnapshot::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where(fn (Builder $query): Builder => $query->whereNull('total_photos')->orWhere('total_photos', '<', 5)->orWhere('main_image_present', false))
            ->distinct('location_id')
            ->count('location_id');
        $score = $profileSnapshotCount === 0 ? null : max(0, 100 - ($staleProfileSnapshotCount * 15) - ($openSuggestions * 5) - ($locationsNeedingPhotos * 10));

        return [
            'score' => $score,
            'missing_photos' => $locationsNeedingPhotos,
            'stale_profiles' => $staleProfileSnapshotCount,
            'open_seo_suggestions' => $openSuggestions,
            'high_priority_seo_suggestions' => $this->openSeoSuggestionsQuery($tenant, $locationIds)->whereIn('priority', ['high', 'critical'])->count(),
            'sync_status' => $this->profileSyncStatus($locationIds, $profileSnapshotCount, $staleProfileSnapshotCount),
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array{title: string, reason: string, priority: string, route: ?string}>
     */
    private function recommendedActions(Tenant $tenant, array $locationIds, int $missingProfileSnapshotCount): array
    {
        $actions = collect();

        $unanswered = $this->reviewQuery($tenant, $locationIds)->where('is_answered', false)->count();
        if ($unanswered > 0) {
            $actions->push(['title' => __('Reply to unanswered reviews'), 'reason' => __('Fast owner replies help customers see that HQ is listening.'), 'priority' => 'High', 'route' => 'reviews']);
        }

        $urgentAlerts = $this->openRiskAlertsQuery($tenant, $locationIds)->whereIn('severity', ['high', 'critical'])->count();
        if ($urgentAlerts > 0) {
            $actions->push(['title' => __('Review urgent reputation alerts'), 'reason' => __('Risky reviews should be checked before replies are published.'), 'priority' => 'Critical', 'route' => 'risk_alerts']);
        }

        $overdue = $this->overdueTasksQuery($tenant, $locationIds)->count();
        if ($overdue > 0) {
            $actions->push(['title' => __('Complete overdue staff tasks'), 'reason' => __('Open follow-up work can delay fixes at weak locations.'), 'priority' => 'High', 'route' => 'tasks']);
        }

        if (ReviewRequestAsset::query()->where('tenant_id', $tenant->id)->whereIn('location_id', $locationIds)->doesntExist()) {
            $actions->push(['title' => __('Create QR review assets'), 'reason' => __('QR signs give customers an easy honest-feedback path without email or SMS.'), 'priority' => 'Medium', 'route' => 'qr_assets']);
        }

        if ($this->openSeoSuggestionsQuery($tenant, $locationIds)->exists()) {
            $actions->push(['title' => __('Review SEO suggestions'), 'reason' => __('Profile suggestions are advisory and should be confirmed before publishing.'), 'priority' => 'Medium', 'route' => 'seo_suggestions']);
        }

        if ($missingProfileSnapshotCount > 0) {
            $actions->push(['title' => __('Wait for or retry profile sync'), 'reason' => __('Official rating and total reviews appear after Business Profile snapshots sync.'), 'priority' => 'Medium', 'route' => 'business_profiles']);
        }

        return $actions->take(6)->values()->all();
    }
}
