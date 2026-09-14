<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Filament\Dashboard\Widgets\LocationPerformanceTableWidget;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\GreplioDashboardMetricsService;
use App\Services\Greplio\Onboarding\GreplioOnboardingChecklistService;
use App\Services\Greplio\Reporting\LocationScorecardService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\Widget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class Overview extends Page
{
    use HasPageHelp;

    protected string $pageHelpKey = 'overview';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    /** Step 24H.3 — legacy page retired from navigation; route redirects to Dashboard. */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 40;

    protected string $view = 'filament.dashboard.pages.overview';

    public string $period = 'monthly';

    public ?string $date_from = null;

    public ?string $date_until = null;

    public ?int $location_id = null;

    public function mount(): void
    {
        // Step 24H.3 — Overview is retired. Its unique fragments moved to
        // Dashboard / Reports; the old route redirects safely.
        $this->redirect(Dashboard::getUrl(tenant: Filament::getTenant()), navigate: false);

        $this->date_from ??= now()->startOfMonth()->toDateString();
        $this->date_until ??= now()->endOfMonth()->toDateString();
    }

    /**
     * Step 24A — the detailed all-locations period matrix (1d/7d/3m/6m/12m,
     * star breakdown and per-location history) moved off the home dashboard.
     * It stays available here as the analytics drill-down; no capability was
     * removed.
     *
     * @return array<class-string<Widget>>
     */
    protected function getFooterWidgets(): array
    {
        return [LocationPerformanceTableWidget::class];
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp($this->overviewSubheadingCopy());
    }

    private function overviewSubheadingCopy(): string
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return __('Finish setup to start monitoring reviews, risks, replies, and growth opportunities.');
        }

        $service = app(GreplioOnboardingChecklistService::class);

        if (! $service->canViewChecklist($tenant, $user)) {
            return __('Reputation metrics, trends, and location rankings with filters for date range and location.');
        }

        $items = $service->checklistForTenant($tenant, $user);
        $total = count($items);
        $completed = collect($items)->where('completed', true)->count();
        $complete = $total > 0 && $completed === $total;

        if ($complete) {
            return __('Monitoring is active. Review rating trends, risk distribution, location rankings, and growth activity.');
        }

        return __('Finish setup to start monitoring reviews, risks, replies, and growth opportunities.');
    }

    public function getTitle(): string
    {
        return __('Overview');
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            self::getUrl() => __('Overview'),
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
        $accessibleLocationIds = LocationScopedDashboardResource::locationIds()
            ->map(fn (int|string $id): int => (int) $id)
            ->all();

        return app(GreplioDashboardMetricsService::class)
            ->metricsForTenant($tenant, $accessibleLocationIds, $this->location_id, $start, $end);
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
     * @return array{steps: array<int, array<string, mixed>>, completed: int, total: int, percent: int, next_label: string, next_action_label: string, next_action_url: ?string, role_notice: ?string, complete: bool}|null
     */
    public function dashboardOnboarding(): ?array
    {
        $checklist = $this->onboardingChecklist();

        if ($checklist === null) {
            return null;
        }

        $items = collect($checklist['items'])->keyBy('key');
        $roleNotice = null;

        if (! $items->has('google_profile')) {
            $roleNotice = __('Ask an owner or admin to add a location.');
            $steps = collect($checklist['items'])
                ->values()
                ->map(fn (array $item, int $index): array => [
                    'number' => $index + 1,
                    'label' => $item['title'],
                    'next_label' => $item['title'],
                    'helper' => $item['description'],
                    'icon' => 'heroicon-o-clipboard-document-check',
                    'optional' => (bool) $item['skippable'],
                    'completed' => (bool) $item['completed'],
                    'current' => false,
                    'action_url' => $item['action_url'],
                    'action_label' => $item['action_label'],
                ])
                ->all();
        } else {
            $reviewRequests = $items->get('review_request_readiness');
            $teamSetup = $items->get('invite_team_member');
            $combinedComplete = (bool) ($reviewRequests['completed'] ?? false) && (bool) ($teamSetup['completed'] ?? false);

            $steps = [
                $this->dashboardOnboardingStep(1, __('Add Location'), __('Add Location'), __('Add the location Greplio should monitor.'), 'heroicon-o-link', $items->get('google_profile')),
                $this->dashboardOnboardingStep(2, __('Confirm location'), __('Confirm location details'), __('Check review link, timezone, and profile details.'), 'heroicon-o-map-pin', $items->get('confirm_location')),
                $this->dashboardOnboardingStep(3, __('Choose business type'), __('Choose business type'), __('Use safer templates and suggestions.'), 'heroicon-o-tag', $items->get('industry_setup')),
                $this->dashboardOnboardingStep(4, __('Set Brand Voice'), __('Set Brand Voice'), __('Keep AI drafts consistent.'), 'heroicon-o-chat-bubble-left-right', $items->get('brand_voice')),
                $this->dashboardOnboardingStep(5, __('Create QR assets'), __('Create QR assets'), __('Help staff ask for honest feedback.'), 'heroicon-o-qr-code', $items->get('qr_review_assets')),
                [
                    'number' => 6,
                    'label' => __('Configure requests/team'),
                    'next_label' => __('Configure requests/team'),
                    'helper' => __('Prepare compliant follow-up workflows.'),
                    'icon' => 'heroicon-o-envelope',
                    'optional' => true,
                    'completed' => $combinedComplete,
                    'current' => false,
                    'action_url' => $reviewRequests['action_url'] ?? $teamSetup['action_url'] ?? null,
                    'action_label' => $reviewRequests['action_label'] ?? $teamSetup['action_label'] ?? __('Open setup guide'),
                ],
            ];
        }

        $currentIndex = collect($steps)->search(fn (array $step): bool => ! $step['completed']);

        if ($currentIndex !== false) {
            $steps[$currentIndex]['current'] = true;
        }

        $total = count($steps);
        $completed = collect($steps)->where('completed', true)->count();
        $next = collect($steps)->firstWhere('completed', false);
        $nextActionUrl = $next['action_url'] ?? null;

        return [
            'steps' => $steps,
            'completed' => $completed,
            'total' => $total,
            'percent' => $total === 0 ? 0 : (int) round(($completed / $total) * 100),
            'next_label' => $next['next_label'] ?? __('Setup complete. Review your dashboard, tasks, and reports.'),
            'next_action_label' => $nextActionUrl === null ? __('Open setup guide') : ($next['action_label'] ?? __('Open setup guide')),
            'next_action_url' => $nextActionUrl,
            'role_notice' => $roleNotice,
            'complete' => $total > 0 && $completed === $total,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $item
     * @return array{number: int, label: string, next_label: string, helper: string, icon: string, optional: bool, completed: bool, current: bool, action_url: ?string, action_label: string}
     */
    private function dashboardOnboardingStep(int $number, string $label, string $nextLabel, string $helper, string $icon, ?array $item): array
    {
        return [
            'number' => $number,
            'label' => $label,
            'next_label' => $nextLabel,
            'helper' => $helper,
            'icon' => $icon,
            'optional' => (bool) ($item['skippable'] ?? false),
            'completed' => (bool) ($item['completed'] ?? false),
            'current' => false,
            'action_url' => $item['action_url'] ?? null,
            'action_label' => $item['action_label'] ?? __('Open setup guide'),
        ];
    }

    public function primarySetupUrl(?array $dashboardOnboarding): string
    {
        $url = $dashboardOnboarding['next_action_url'] ?? null;

        return is_string($url) && trim($url) !== ''
            ? $url
            : SetupGreplio::getUrl();
    }

    public function primarySetupLabel(?array $dashboardOnboarding): string
    {
        $label = $dashboardOnboarding['next_action_label'] ?? null;

        return is_string($label) && trim($label) !== ''
            ? $label
            : __('Open setup guide');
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
                    'source' => $snapshot === null ? __('Waiting for Google profile data') : __('latest Google profile data'),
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
