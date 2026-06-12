<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\Location;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\Onboarding\GreplioOnboardingChecklistService;
use App\Services\Greplio\Reporting\LocationScorecardService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class Overview extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Reputation Overview';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.dashboard.pages.overview';

    public string $period = 'monthly';

    public ?string $date_from = null;

    public ?string $date_until = null;

    public ?int $location_id = null;

    public function mount(): void
    {
        $this->date_from ??= now()->startOfMonth()->toDateString();
        $this->date_until ??= now()->endOfMonth()->toDateString();
    }

    public function getSubheading(): ?string
    {
        return __('Track ratings, review trends, risks, tasks, and performance across locations.');
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            self::getUrl() => __('Dashboard'),
            __('Overview'),
        ];
    }

    public function updatedPeriod(): void
    {
        if ($this->period === 'weekly') {
            $this->date_from = now()->startOfWeek()->toDateString();
            $this->date_until = now()->endOfWeek()->toDateString();
        }

        if ($this->period === 'monthly') {
            $this->date_from = now()->startOfMonth()->toDateString();
            $this->date_until = now()->endOfMonth()->toDateString();
        }
    }

    /**
     * @return array<int, string>
     */
    public function locationOptions(): array
    {
        return LocationScopedDashboardResource::locations()
            ->orderBy('name')
            ->pluck('name', 'id')
            ->mapWithKeys(fn (string $name, int|string $id): array => [(int) $id => $name])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function overviewData(): array
    {
        $tenant = Filament::getTenant();
        $start = CarbonImmutable::parse($this->date_from ?: now()->startOfMonth())->startOfDay();
        $end = CarbonImmutable::parse($this->date_until ?: now()->endOfMonth())->endOfDay();
        $locationIds = $this->locationIds();
        $reviews = Review::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds);
        $periodReviews = (clone $reviews)
            ->whereBetween('created_at', [$start, $end]);
        $latestProfileSnapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->latest('synced_at')
            ->first();

        return [
            'stats' => [
                'average_rating' => round((float) (clone $periodReviews)->avg('rating'), 2),
                'total_reviews' => (clone $reviews)->count(),
                'new_reviews' => (clone $periodReviews)->count(),
                'unanswered_reviews' => (clone $reviews)->where('is_answered', false)->count(),
                'pending_reply_drafts' => ReviewReplyDraft::query()
                    ->where('tenant_id', $tenant->id)
                    ->whereIn('location_id', $locationIds)
                    ->whereIn('status', [ReviewReplyDraftStatus::PENDING_REVIEW, ReviewReplyDraftStatus::NEEDS_APPROVAL])
                    ->count(),
                'high_critical_alerts' => ReviewRiskAlert::query()
                    ->where('tenant_id', $tenant->id)
                    ->whereIn('location_id', $locationIds)
                    ->where('status', ReviewRiskAlertStatus::OPEN)
                    ->whereIn('severity', ['high', 'critical'])
                    ->count(),
                'business_profile_rating' => $latestProfileSnapshot?->rating,
                'business_profile_review_count' => $latestProfileSnapshot?->review_count,
                'business_profile_source' => $latestProfileSnapshot === null ? __('No synced Business Profile data yet') : __('Business Profile synced'),
                'last_review_sync' => ReviewSyncRun::query()->where('tenant_id', $tenant->id)->whereIn('location_id', $locationIds)->latest('started_at')->value('started_at'),
                'last_business_profile_sync' => BusinessProfileSyncRun::query()->where('tenant_id', $tenant->id)->whereIn('location_id', $locationIds)->latest('started_at')->value('started_at'),
                'open_seo_suggestions' => LocationSeoSuggestion::query()
                    ->where('tenant_id', $tenant->id)
                    ->whereIn('location_id', $locationIds)
                    ->whereIn('status', ['suggested', 'accepted', 'planned'])
                    ->count(),
                'upcoming_seo_opportunities' => LocationSeoEventOpportunity::query()
                    ->where('tenant_id', $tenant->id)
                    ->whereIn('location_id', $locationIds)
                    ->whereIn('status', ['discovered', 'suggested'])
                    ->where(fn (Builder $query): Builder => $query->whereNull('event_date')->orWhereDate('event_date', '>=', now()->toDateString()))
                    ->count(),
                'event_based_suggestions' => LocationSeoSuggestion::query()
                    ->where('tenant_id', $tenant->id)
                    ->whereIn('location_id', $locationIds)
                    ->whereIn('suggestion_type', ['event', 'local_event_content'])
                    ->count(),
                'seasonal_suggestions' => LocationSeoSuggestion::query()
                    ->where('tenant_id', $tenant->id)
                    ->whereIn('location_id', $locationIds)
                    ->where('suggestion_type', 'seasonal_content')
                    ->count(),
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
                'high_priority_seo_suggestions' => LocationSeoSuggestion::query()
                    ->where('tenant_id', $tenant->id)
                    ->whereIn('location_id', $locationIds)
                    ->whereIn('priority', ['high', 'critical'])
                    ->whereIn('status', ['suggested', 'accepted', 'planned'])
                    ->count(),
            ],
            'star_distribution' => $this->starDistribution($reviews),
            'average_rating_over_time' => $this->averageRatingOverTime($start, $end, $locationIds),
            'star_ratings_over_time' => $this->starRatingsOverTime($start, $end, $locationIds),
            'operations_trend' => $this->operationsTrend($start, $end, $locationIds),
            'rating_trend' => $this->ratingTrend($periodReviews),
            'volume_trend' => $this->volumeTrend($periodReviews),
            'risk_distribution' => $this->riskDistribution($tenant->id, $locationIds),
            'combined_series' => $this->combinedSeries($start, $end, $locationIds),
            'locations' => $this->locationRanking($start, $end),
        ];
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, completed: int, total: int, percent: int, next: array<int, array<string, mixed>>}|null
     */
    public function onboardingChecklist(): ?array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return null;
        }

        $service = app(GreplioOnboardingChecklistService::class);

        if (! $service->canViewChecklist($tenant, $user)) {
            return null;
        }

        $items = $service->checklistForTenant($tenant, $user);
        $total = count($items);
        $completed = collect($items)->where('completed', true)->count();

        return [
            'items' => $items,
            'completed' => $completed,
            'total' => $total,
            'percent' => $total === 0 ? 0 : (int) round(($completed / $total) * 100),
            'next' => collect($items)->where('completed', false)->take(3)->values()->all(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function atRiskLocationScorecards(): array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return [];
        }

        return app(LocationScorecardService::class)
            ->scorecardsForAccessibleLocations($tenant, $user)
            ->filter(fn (array $scorecard): bool => $scorecard['health_label'] !== 'Healthy')
            ->sortBy('score')
            ->take(3)
            ->values()
            ->all();
    }

    /**
     * @return array<int, int>
     */
    private function locationIds(): array
    {
        $accessibleLocationIds = LocationScopedDashboardResource::locationIds()
            ->map(fn (int|string $id): int => (int) $id)
            ->all();

        if ($this->location_id !== null) {
            $locationId = (int) $this->location_id;

            return in_array($locationId, $accessibleLocationIds, true) ? [$locationId] : [];
        }

        return $accessibleLocationIds;
    }

    /**
     * @return array<int, int>
     */
    private function starDistribution(Builder $reviews): array
    {
        return collect([1, 2, 3, 4, 5])
            ->mapWithKeys(fn (int $rating): array => [$rating => (clone $reviews)->where('rating', $rating)->count()])
            ->all();
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array{key: string, label: string, rating: ?float, review_count: int}>
     */
    private function averageRatingOverTime(CarbonImmutable $start, CarbonImmutable $end, array $locationIds): array
    {
        return collect($this->bucketDefinitions($start, $end))
            ->map(function (array $bucket) use ($locationIds): array {
                $reviews = Review::query()
                    ->where('tenant_id', Filament::getTenant()->id)
                    ->whereIn('location_id', $locationIds)
                    ->whereBetween('created_at', [$bucket['start'], $bucket['end']]);
                $count = (clone $reviews)->count();

                return [
                    'key' => $bucket['key'],
                    'label' => $bucket['label'],
                    'rating' => $count === 0 ? null : round((float) (clone $reviews)->avg('rating'), 2),
                    'review_count' => $count,
                ];
            })
            ->all();
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array{key: string, label: string, counts: array<int, int>}>
     */
    private function starRatingsOverTime(CarbonImmutable $start, CarbonImmutable $end, array $locationIds): array
    {
        return collect($this->bucketDefinitions($start, $end))
            ->map(function (array $bucket) use ($locationIds): array {
                $reviews = Review::query()
                    ->where('tenant_id', Filament::getTenant()->id)
                    ->whereIn('location_id', $locationIds)
                    ->whereBetween('created_at', [$bucket['start'], $bucket['end']]);

                return [
                    'key' => $bucket['key'],
                    'label' => $bucket['label'],
                    'counts' => collect([1, 2, 3, 4, 5])
                        ->mapWithKeys(fn (int $rating): array => [$rating => (clone $reviews)->where('rating', $rating)->count()])
                        ->all(),
                ];
            })
            ->all();
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array{key: string, label: string, unanswered_reviews: int, high_risk_alerts: int, pending_reply_drafts: int}>
     */
    private function operationsTrend(CarbonImmutable $start, CarbonImmutable $end, array $locationIds): array
    {
        return collect($this->bucketDefinitions($start, $end))
            ->map(function (array $bucket) use ($locationIds): array {
                return [
                    'key' => $bucket['key'],
                    'label' => $bucket['label'],
                    'unanswered_reviews' => Review::query()
                        ->where('tenant_id', Filament::getTenant()->id)
                        ->whereIn('location_id', $locationIds)
                        ->whereBetween('created_at', [$bucket['start'], $bucket['end']])
                        ->where('is_answered', false)
                        ->count(),
                    'high_risk_alerts' => ReviewRiskAlert::query()
                        ->where('tenant_id', Filament::getTenant()->id)
                        ->whereIn('location_id', $locationIds)
                        ->whereBetween('created_at', [$bucket['start'], $bucket['end']])
                        ->where('status', ReviewRiskAlertStatus::OPEN)
                        ->whereIn('severity', ['high', 'critical'])
                        ->count(),
                    'pending_reply_drafts' => ReviewReplyDraft::query()
                        ->where('tenant_id', Filament::getTenant()->id)
                        ->whereIn('location_id', $locationIds)
                        ->whereBetween('created_at', [$bucket['start'], $bucket['end']])
                        ->whereIn('status', [ReviewReplyDraftStatus::PENDING_REVIEW, ReviewReplyDraftStatus::NEEDS_APPROVAL])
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
        $days = max(1, $start->diffInDays($end));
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
     * @return array<string, float>
     */
    private function ratingTrend(Builder $periodReviews): array
    {
        return (clone $periodReviews)
            ->selectRaw('DATE(created_at) as day, AVG(rating) as average_rating')
            ->groupBy('day')
            ->orderBy('day')
            ->pluck('average_rating', 'day')
            ->map(fn (mixed $rating): float => round((float) $rating, 2))
            ->all();
    }

    /**
     * @return array<string, int>
     */
    private function volumeTrend(Builder $periodReviews): array
    {
        return (clone $periodReviews)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as reviews_count')
            ->groupBy('day')
            ->orderBy('day')
            ->pluck('reviews_count', 'day')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, int>
     */
    private function riskDistribution(int $tenantId, array $locationIds): array
    {
        return ReviewRiskAlert::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->selectRaw('severity, COUNT(*) as alerts_count')
            ->groupBy('severity')
            ->pluck('alerts_count', 'severity')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, array<string, int|float>>
     */
    private function combinedSeries(CarbonImmutable $start, CarbonImmutable $end, array $locationIds): array
    {
        $reviews = Review::query()
            ->where('tenant_id', Filament::getTenant()->id)
            ->whereIn('location_id', $locationIds)
            ->whereBetween('created_at', [$start, $end]);

        $labels = (clone $reviews)
            ->selectRaw('DATE(created_at) as day')
            ->groupBy('day')
            ->orderBy('day')
            ->pluck('day')
            ->values();

        return [
            'average_rating' => $labels
                ->mapWithKeys(fn (string $day): array => [$day => round((float) (clone $reviews)->whereDate('created_at', $day)->avg('rating'), 2)])
                ->all(),
            'review_count' => $labels
                ->mapWithKeys(fn (string $day): array => [$day => (clone $reviews)->whereDate('created_at', $day)->count()])
                ->all(),
            'unanswered_reviews' => $labels
                ->mapWithKeys(fn (string $day): array => [$day => (clone $reviews)->whereDate('created_at', $day)->where('is_answered', false)->count()])
                ->all(),
            'high_risk_alerts' => $labels
                ->mapWithKeys(fn (string $day): array => [$day => ReviewRiskAlert::query()
                    ->where('tenant_id', Filament::getTenant()->id)
                    ->whereIn('location_id', $locationIds)
                    ->whereDate('created_at', $day)
                    ->whereIn('severity', ['high', 'critical'])
                    ->count()])
                ->all(),
            'pending_reply_drafts' => $labels
                ->mapWithKeys(fn (string $day): array => [$day => ReviewReplyDraft::query()
                    ->where('tenant_id', Filament::getTenant()->id)
                    ->whereIn('location_id', $locationIds)
                    ->whereDate('created_at', $day)
                    ->whereIn('status', [ReviewReplyDraftStatus::PENDING_REVIEW, ReviewReplyDraftStatus::NEEDS_APPROVAL])
                    ->count()])
                ->all(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function locationRanking(CarbonImmutable $start, CarbonImmutable $end): array
    {
        return LocationScopedDashboardResource::locations()
            ->when($this->location_id !== null, fn (Builder $query) => $query->whereKey($this->location_id))
            ->orderBy('name')
            ->get()
            ->map(function (Location $location) use ($start, $end): array {
                $reviews = Review::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id);
                $periodReviews = (clone $reviews)->whereBetween('created_at', [$start, $end]);
                $snapshot = BusinessProfileSnapshot::query()
                    ->where('tenant_id', $location->tenant_id)
                    ->where('location_id', $location->id)
                    ->latest('synced_at')
                    ->first();

                return [
                    'location' => $location->name,
                    'average_rating' => round((float) (clone $reviews)->avg('rating'), 2),
                    'review_count' => (clone $reviews)->count(),
                    'new_reviews' => (clone $periodReviews)->count(),
                    'unanswered_count' => (clone $reviews)->where('is_answered', false)->count(),
                    'pending_drafts_count' => ReviewReplyDraft::query()
                        ->where('tenant_id', $location->tenant_id)
                        ->where('location_id', $location->id)
                        ->whereIn('status', [ReviewReplyDraftStatus::PENDING_REVIEW, ReviewReplyDraftStatus::NEEDS_APPROVAL])
                        ->count(),
                    'high_risk_count' => ReviewRiskAlert::query()
                        ->where('tenant_id', $location->tenant_id)
                        ->where('location_id', $location->id)
                        ->where('status', ReviewRiskAlertStatus::OPEN)
                        ->whereIn('severity', ['high', 'critical'])
                        ->count(),
                    'profile_rating' => $snapshot?->rating,
                    'profile_review_count' => $snapshot?->review_count,
                    'last_review_sync' => ReviewSyncRun::query()
                        ->where('tenant_id', $location->tenant_id)
                        ->where('location_id', $location->id)
                        ->latest('started_at')
                        ->value('started_at'),
                    'last_business_profile_sync' => BusinessProfileSyncRun::query()
                        ->where('tenant_id', $location->tenant_id)
                        ->where('location_id', $location->id)
                        ->latest('started_at')
                        ->value('started_at'),
                    'last_synced_at' => $snapshot?->synced_at,
                    'source' => $snapshot === null ? __('Local review data') : __('Business Profile synced'),
                ];
            })
            ->sort(function (array $left, array $right): int {
                return [
                    $right['review_count'],
                    $right['high_risk_count'],
                    $left['average_rating'],
                ] <=> [
                    $left['review_count'],
                    $left['high_risk_count'],
                    $right['average_rating'],
                ];
            })
            ->values()
            ->all();
    }

    public static function canAccess(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return $tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        );
    }

    public static function getNavigationLabel(): string
    {
        return __('Overview');
    }
}
