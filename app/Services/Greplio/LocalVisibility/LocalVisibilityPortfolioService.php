<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Constants\GreplioLocalVisibilityActionKind;
use App\Constants\GreplioLocalVisibilitySystemAction;
use App\Constants\LocationStatus;
use App\Filament\Dashboard\Pages\ContentIdeas;
use App\Filament\Dashboard\Pages\GoogleProfileHealth;
use App\Filament\Dashboard\Pages\LocalVisibility;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Models\Location;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 31B — the all-location Local Visibility contract.
 *
 * Deterministic measurements own every state; the stored Step 31A analysis only
 * supplies the explanation and the prioritised next step. Every active location
 * appears, including thin, failed and never-measured ones.
 */
class LocalVisibilityPortfolioService
{
    /** Geographic views answer different questions, so they are never merged. */
    public const VIEW_NEAR = 'near';

    public const VIEW_AREA = 'area';

    public const STATE_STRONG = 'STRONG';

    public const STATE_MIXED = 'MIXED';

    public const STATE_WEAK = 'WEAK';

    public const STATE_NOT_ENOUGH_DATA = 'NOT_ENOUGH_DATA';

    public const STATE_NOT_MEASURED = 'NOT_MEASURED';

    /** Recurrence is judged on this recent window, not lifetime history. */
    public const COMPETITOR_RECURRENCE_WINDOW_DAYS = 35;

    public function __construct(
        private readonly LocalVisibilityMetricsService $metrics,
        private readonly LocationAccessService $locationAccess,
        private readonly LocalVisibilitySearchQuality $searchQuality,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function portfolio(Tenant $tenant, User $user): array
    {
        /*
         * Step 31B.2 — the slide-over evaluates its schema closures many times
         * per render, so the portfolio is memoized once per request.
         */
        $cacheKey = 'greplio.local_visibility.portfolio.'.$tenant->id.'.'.$user->id;

        if (app()->bound($cacheKey)) {
            /** @var array<string, mixed> $cached */
            $cached = app($cacheKey);

            return $cached;
        }

        $locationIds = $this->locationAccess->accessibleLocationIds($user, $tenant);

        $rows = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->orderBy('id')
            ->get()
            ->map(fn (Location $location): array => $this->row($location, $tenant))
            ->values();

        $result = [
            'rows' => $rows->all(),
            'summary' => $this->summary($rows),
            'cost' => $this->costProjection($rows),
            'cadence_days' => (int) config('services.greplio.local_visibility.refresh_cadence_days', 7),
            'competitor_window_days' => self::COMPETITOR_RECURRENCE_WINDOW_DAYS,
        ];

        app()->instance($cacheKey, $result);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function row(Location $location, ?Tenant $tenant = null): array
    {
        $metrics = $this->metrics->forLocation($location);
        $engine = app(LocalVisibilityIntelligenceEngine::class);
        /*
         * Step 31C — only a stored analysis whose canonical context still
         * matches may be shown. A repaired search set or a geography change
         * invalidates the old text instead of leaving it on screen.
         */
        $intelligenceState = $engine->storedState($location, $metrics);
        $payload = $engine->currentPayload($location, $metrics);

        $failureCount = LocationVisibilitySnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereNull('invalidated_at')
            ->where('status', '!=', 'success')
            ->count();

        $truth = app(LocalVisibilityLocationTruthService::class)->forLocation($location);
        $nearState = $this->viewState($metrics['near_business']);
        $areaState = $this->viewState($metrics['broader_area']);
        $trendState = $this->metrics->trendLabel((string) ($metrics['trend']['state'] ?? ''));
        $enoughData = $metrics['observations_count'] >= LocalVisibilityMetricsService::MIN_OBSERVATIONS_FOR_JUDGEMENT;
        $needsRefresh = $metrics['data_state'] === LocalVisibilityMetricsService::DATA_STALE;

        /*
         * Step 31B.1 — a location whose geography is not trusted shows a review
         * state and never reaches the analyst with suspect measurements.
         */
        if ($truth['state'] !== LocalVisibilityLocationTruthService::STATE_TRUSTED) {
            $payload = null;
            $enoughData = false;
            $nearState = self::STATE_NOT_MEASURED;
            $areaState = self::STATE_NOT_MEASURED;
            $trendState = LocalVisibilityMetricsService::TREND_UNKNOWN;
        }

        $nextStep = $this->nextStep($location, $tenant, $metrics, $payload, $enoughData, $needsRefresh, $truth, $intelligenceState);

        return [
            'location_id' => (int) $location->id,
            'location' => (string) $location->name,
            /* Never repeat a city the verified profile does not support. */
            'city' => $truth['state'] === LocalVisibilityLocationTruthService::STATE_TRUSTED ? (string) ($location->city ?? '') : '',
            'near_state' => $nearState,
            'near_label' => $this->stateLabel($nearState),
            'area_state' => $areaState,
            'area_label' => $this->stateLabel($areaState),
            'trend' => $trendState,
            'trend_label' => $this->trendLabel($trendState),
            'enough_data' => $enoughData,
            'needs_refresh' => $needsRefresh,
            'data_state' => $metrics['data_state'],
            'location_truth_state' => $truth['state'],
            'location_truth_message' => $truth['customer_message'],
            'location_review_url' => $truth['state'] === LocalVisibilityLocationTruthService::STATE_TRUSTED || $tenant === null
                ? null
                : LocationResource::getUrl('edit', ['record' => $location], true, 'dashboard', $tenant),
            'measurement_failures' => $failureCount,
            'measurement_failure_notice' => $failureCount > 0 && $metrics['observations_count'] === 0
                ? __('Could not measure — Greplio will retry')
                : null,
            'last_checked' => $metrics['last_measured_at'],
            'last_checked_label' => $this->lastCheckedLabel($metrics['last_measured_at'], $metrics['data_age_days']),
            'biggest_opportunity' => $enoughData
                ? ($payload['biggest_opportunity'] ?? $metrics['biggest_measured_gap']['plain_language'] ?? null)
                : null,
            'opportunity_unavailable' => __('We need a few more measurements before identifying a reliable visibility opportunity.'),
            'headline' => $payload['headline'] ?? null,
            /*
             * Step 31C — a location with enough measurements is never told
             * "not enough data" just because its stored analysis is stale:
             * the deterministic measured facts take over until Greplio
             * refreshes the analysis.
             */
            'what_i_found' => $enoughData
                ? (array_slice(array_values(array_filter((array) ($payload['what_i_found'] ?? []), 'is_string')), 0, 3) ?: $this->measuredFacts($metrics))
                : [],
            'what_it_means' => $enoughData ? ($payload['what_it_means'] ?? null) : null,
            'data_warning' => $payload['data_warning'] ?? null,
            'next_step' => $nextStep,
            'searches' => $this->searchRows($location, $metrics),
            'competitors' => $this->competitors($location, $metrics),
            'competitor_window_days' => self::COMPETITOR_RECURRENCE_WINDOW_DAYS,
            'strongest_search' => $metrics['strongest_search']['term'] ?? null,
            'weakest_search' => $metrics['weakest_search']['term'] ?? null,
            'observations' => (int) $metrics['observations_count'],
            'intelligence_state' => $intelligenceState,
            'last_intelligence_at' => ($storedAt = $engine->storedFor($location)?->generated_at) !== null
                ? Carbon::parse((string) $storedAt)->toIso8601String()
                : null,
        ];
    }

    /**
     * Provider cost projection from the actual configuration and the actual
     * eligible locations. Nothing here is hardcoded: the caller reports the
     * numbers this returns.
     *
     * @param  Collection<int, array<string, mixed>>|null  $rows
     * @return array<string, mixed>
     */
    public function costProjection(?Collection $rows = null): array
    {
        $searchesPerLocation = max(1, (int) config('services.greplio.local_visibility.max_terms_per_location', 3));
        $views = 2;
        $runsPerMonth = round(365.25 / 12 / 7, 2);
        $costPerCall = 0.002;

        $trusted = $rows === null
            ? Location::query()
                ->where('status', LocationStatus::ACTIVE)
                ->whereNotNull('latitude')
                ->whereNotNull('longitude')
                ->get()
                ->filter(fn (Location $location): bool => app(LocalVisibilityLocationTruthService::class)->isTrusted($location))
                ->count()
            : $rows->where('location_truth_state', LocalVisibilityLocationTruthService::STATE_TRUSTED)->count();

        $maxCallsPerWeek = $trusted * $searchesPerLocation * $views;
        $costPerWeek = round($maxCallsPerWeek * $costPerCall, 4);

        return [
            'eligible_locations' => $trusted,
            'searches_per_location' => $searchesPerLocation,
            'views' => $views,
            'max_calls_per_week' => $maxCallsPerWeek,
            'current_expected_calls_per_week' => $maxCallsPerWeek,
            'cost_per_call' => $costPerCall,
            'cost_per_week' => $costPerWeek,
            'runs_per_month' => $runsPerMonth,
            'projected_monthly_cost' => round($costPerWeek * $runsPerMonth, 4),
            'formula' => 'eligible_locations × searches_per_location × views = calls/week; × $'.number_format($costPerCall, 3).' = cost/week; × '.(string) $runsPerMonth.' weekly runs per month (365.25 / 12 / 7) = monthly projection.',
        ];
    }

    /**
     * Deterministic per-view state. A missing geographic view is never dressed
     * up as a result: it is either "not measured yet" or "not enough data yet".
     *
     * @param  array{found: int, total: int, average_observed_position: float|null}  $slice
     */
    public function viewState(array $slice): string
    {
        $total = (int) ($slice['total'] ?? 0);

        if ($total === 0) {
            return self::STATE_NOT_MEASURED;
        }

        if ($total < LocalVisibilityMetricsService::MIN_OBSERVATIONS_FOR_JUDGEMENT) {
            return self::STATE_NOT_ENOUGH_DATA;
        }

        $found = (int) ($slice['found'] ?? 0);
        $ratio = $found / max(1, $total);

        if ($ratio < 0.5) {
            return self::STATE_WEAK;
        }

        if ($ratio >= 0.7 && ($slice['average_observed_position'] ?? null) !== null && $slice['average_observed_position'] <= 5.0) {
            return self::STATE_STRONG;
        }

        return self::STATE_MIXED;
    }

    public function stateLabel(string $state): string
    {
        return match ($state) {
            self::STATE_STRONG => __('Strong'),
            self::STATE_MIXED => __('Mixed'),
            self::STATE_WEAK => __('Needs attention'),
            self::STATE_NOT_ENOUGH_DATA => __('Not enough data yet'),
            default => __('Not measured yet'),
        };
    }

    public function stateColor(string $state): string
    {
        return match ($state) {
            self::STATE_STRONG => 'success',
            self::STATE_MIXED => 'warning',
            self::STATE_WEAK => 'danger',
            self::STATE_NOT_ENOUGH_DATA => 'gray',
            default => 'gray',
        };
    }

    public function trendLabel(string $trend): string
    {
        return match ($trend) {
            LocalVisibilityMetricsService::TREND_IMPROVING => __('Improving'),
            LocalVisibilityMetricsService::TREND_DECLINING => __('Declining'),
            LocalVisibilityMetricsService::TREND_STABLE => __('Stable'),
            default => __('Not enough history'),
        };
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function summary(Collection $rows): array
    {
        $viewReady = fn (array $row, string $key): bool => in_array($row[$key], [
            self::STATE_STRONG,
            self::STATE_MIXED,
            self::STATE_WEAK,
        ], true);

        $nearReady = $rows->filter(fn (array $row): bool => $viewReady($row, 'near_state'))->count();
        $areaReady = $rows->filter(fn (array $row): bool => $viewReady($row, 'area_state'))->count();
        $fullReady = $rows->filter(fn (array $row): bool => $viewReady($row, 'near_state') && $viewReady($row, 'area_state'))->count();
        $trendReady = $rows->filter(fn (array $row): bool => $row['trend'] !== LocalVisibilityMetricsService::TREND_UNKNOWN)->count();

        return [
            'locations_total' => $rows->count(),
            'near_view_ready' => $nearReady,
            'area_view_ready' => $areaReady,
            'full_visibility_ready' => $fullReady,
            'gathering_data' => $rows->count() - $fullReady,
            'trend_ready' => $trendReady,
            'needing_refresh' => $rows->where('needs_refresh', true)->count(),
            'location_review_needed' => $rows->where('location_truth_state', '!=', LocalVisibilityLocationTruthService::STATE_TRUSTED)->count(),
            /* Kept for callers that still ask for the older key. */
            'with_enough_data' => $rows->where('enough_data', true)->count(),
        ];
    }

    /**
     * One action, tied to an existing Greplio workflow. When Greplio is already
     * handling the follow-up, the row says so instead of creating a new task.
     *
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     */
    private function nextStep(
        Location $location,
        ?Tenant $tenant,
        array $metrics,
        ?array $payload,
        bool $enoughData,
        bool $needsRefresh,
        array $truth,
        string $intelligenceState = LocalVisibilityIntelligenceEngine::STATE_CURRENT,
    ): array {
        $tenant ??= Tenant::query()->find($location->tenant_id);

        /*
         * Step 31B.1 — a location whose geography is not trusted is never
         * measured automatically; the customer reviews the location instead.
         */
        if ($truth['state'] !== LocalVisibilityLocationTruthService::STATE_TRUSTED) {
            return $this->customerStep([
                'title' => __('Review location information'),
                'why' => (string) ($truth['customer_message'] ?? __('Greplio needs a trustworthy market before measuring this location.')),
                'action_type' => 'LOCATION_REVIEW',
                'url' => $tenant !== null
                    ? LocationResource::getUrl('edit', ['record' => $location], true, 'dashboard', $tenant)
                    : null,
                'note' => __('Greplio pauses measurements for this location until its market is confirmed.'),
            ]);
        }

        /*
         * Step 31C — measurement maintenance is Greplio's job. A malformed
         * tracked search is replaced by Greplio, never assigned to the owner.
         */
        $quality = $this->searchQuality->auditLocation($location);

        if ($quality['rejected'] !== []) {
            return $this->systemStep(
                GreplioLocalVisibilitySystemAction::REPLACE_BAD_TRACKED_SEARCH,
                __('One tracked search is not a natural customer query, so Greplio is replacing it.'),
                $quality['rejected'],
            );
        }

        if (! $enoughData) {
            return $this->systemStep(
                GreplioLocalVisibilitySystemAction::WAIT_FOR_MORE_DATA,
                __('Greplio needs a few more sampled searches before it can judge this location.'),
            );
        }

        if ($needsRefresh) {
            return $this->systemStep(
                GreplioLocalVisibilitySystemAction::REFRESH_MEASUREMENTS,
                __('The last measurements are older than the weekly cadence.'),
            );
        }

        /*
         * A measured location that has never been sampled from the wider area
         * view: Greplio adds that measurement itself.
         */
        if ((int) ($metrics['broader_area']['total'] ?? 0) === 0
            && (int) ($metrics['near_business']['total'] ?? 0) > 0) {
            return $this->systemStep(
                GreplioLocalVisibilitySystemAction::ADD_MISSING_AREA_MEASUREMENT,
                __('Greplio is adding the missing wider-area measurement for this location.'),
            );
        }

        /*
         * Step 31C — a stored analysis whose canonical context moved is never
         * shown as if it were current; Greplio refreshes it automatically.
         */
        if ($intelligenceState === LocalVisibilityIntelligenceEngine::STATE_STALE) {
            return $this->systemStep(
                GreplioLocalVisibilitySystemAction::REFRESH_ANALYSIS,
                __('The measured context for this location changed, so Greplio is updating its analysis.'),
            );
        }

        $step = is_array($payload['recommended_next_step'] ?? null) ? $payload['recommended_next_step'] : null;
        $actionType = (string) ($step['action_type'] ?? LocalVisibilityIntelligenceEngine::ACTION_MONITOR);

        /* Maintenance recommendations from the analyst stay internal too. */
        $systemAction = match ($actionType) {
            LocalVisibilityIntelligenceEngine::ACTION_REFRESH_MEASUREMENTS => GreplioLocalVisibilitySystemAction::REFRESH_MEASUREMENTS,
            LocalVisibilityIntelligenceEngine::ACTION_TRACK_SEARCH => GreplioLocalVisibilitySystemAction::REPLACE_BAD_TRACKED_SEARCH,
            LocalVisibilityIntelligenceEngine::ACTION_MONITOR => GreplioLocalVisibilitySystemAction::MONITOR_NEXT_CYCLE,
            default => null,
        };

        if ($systemAction !== null) {
            return $this->systemStep(
                $systemAction,
                (string) ($step['why'] ?? ''),
            );
        }

        return $this->customerStep([
            'title' => (string) ($step['title'] ?? __('Monitor this location')),
            'why' => (string) ($step['why'] ?? ''),
            'action_type' => $actionType,
            'url' => $this->actionUrl($actionType, $tenant),
            'note' => $actionType === LocalVisibilityIntelligenceEngine::ACTION_NO_ACTION
                ? __('No action needed from you.')
                : null,
        ]);
    }

    /**
     * Work Greplio performs itself: never a customer task, never a footer CTA.
     *
     * @param  array<int, array<string, mixed>>  $evidence
     * @return array<string, mixed>
     */
    private function systemStep(string $systemAction, string $why, array $evidence = []): array
    {
        return [
            'title' => GreplioLocalVisibilitySystemAction::customerMessage($systemAction),
            'why' => $why,
            'action_type' => $systemAction,
            'url' => null,
            'note' => __('No action needed from you.'),
            'kind' => GreplioLocalVisibilityActionKind::SYSTEM_ACTION,
            'system_action' => $systemAction,
            'customer_action' => null,
            'system_evidence' => $evidence,
        ];
    }

    /**
     * A real business action the owner may need to review.
     *
     * @param  array<string, mixed>  $step
     * @return array<string, mixed>
     */
    private function customerStep(array $step): array
    {
        return [
            'title' => (string) $step['title'],
            'why' => (string) ($step['why'] ?? ''),
            'action_type' => (string) $step['action_type'],
            'url' => $step['url'] ?? null,
            'note' => $step['note'] ?? null,
            'kind' => GreplioLocalVisibilityActionKind::CUSTOMER_BUSINESS_ACTION,
            'system_action' => null,
            'customer_action' => (string) $step['action_type'],
            'system_evidence' => [],
        ];
    }

    private function actionUrl(string $actionType, ?Tenant $tenant): ?string
    {
        if ($tenant === null) {
            return null;
        }

        return match ($actionType) {
            LocalVisibilityIntelligenceEngine::ACTION_PROFILE_HEALTH => GoogleProfileHealth::getUrl([], true, 'dashboard', $tenant),
            LocalVisibilityIntelligenceEngine::ACTION_CONTENT_IDEA => ContentIdeas::getUrl([], true, 'dashboard', $tenant),
            LocalVisibilityIntelligenceEngine::ACTION_REVIEW_GROWTH => ReviewRequestCampaignResource::getUrl('index', [], true, 'dashboard', $tenant),
            LocalVisibilityIntelligenceEngine::ACTION_REFRESH_MEASUREMENTS,
            LocalVisibilityIntelligenceEngine::ACTION_TRACK_SEARCH => LocalVisibility::getUrl([], true, 'dashboard', $tenant),
            default => null,
        };
    }

    /**
     * Plain-language search rows for the drawer: the query plus its near and
     * area observations. No coordinates, no origin slugs, no internal taxonomy.
     *
     * @param  array<string, mixed>  $metrics
     * @return array<int, array<string, mixed>>
     */
    /**
     * Deterministic measured facts used when no analysis payload is current.
     *
     * Plain language, measured numbers only: the same contract the analyst is
     * allowed to describe, produced without an AI call.
     *
     * @param  array<string, mixed>  $metrics
     * @return array<int, string>
     */
    private function measuredFacts(array $metrics): array
    {
        $facts = [];
        $views = [
            'near' => [__('Near your business'), (array) ($metrics['near_business'] ?? [])],
            'area' => [__('Across your area'), (array) ($metrics['broader_area'] ?? [])],
        ];

        foreach ($views as [$label, $view]) {
            $total = (int) ($view['total'] ?? 0);

            if ($total === 0) {
                continue;
            }

            $found = (int) ($view['found'] ?? 0);
            $average = $view['average_observed_position'] ?? null;

            $facts[] = $average === null
                ? __(':view, you were found in :found of :total sampled searches.', ['view' => $label, 'found' => $found, 'total' => $total])
                : __(':view, you were found in :found of :total sampled searches (average observed position :position).', [
                    'view' => $label,
                    'found' => $found,
                    'total' => $total,
                    'position' => $average,
                ]);
        }

        $weakest = $metrics['weakest_search']['term'] ?? null;

        if (filled($weakest)) {
            $facts[] = __('Your weakest measured search is ":term".', ['term' => (string) $weakest]);
        }

        return array_slice($facts, 0, 3);
    }

    private function searchRows(Location $location, array $metrics): array
    {
        $snapshots = LocationVisibilitySnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereNull('invalidated_at')
            ->where('status', 'success')
            ->get();

        /** @var array<string, string> $sourceTypes */
        $sourceTypes = LocationVisibilityTerm::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->pluck('source_type', 'term')
            ->all();

        return collect($metrics['searches'])
            ->filter(fn (array $row): bool => ($row['active'] ?? false) === true)
            /*
             * Step 31C — a malformed tracked search ("dental dental clinic
             * iași") is Greplio's problem to repair, never a customer
             * opportunity, so it never reaches a customer-facing surface.
             */
            ->reject(fn (array $row): bool => ! $this->searchQuality->isUsableTerm(
                $location,
                (string) $row['term'],
                $sourceTypes[(string) $row['term']] ?? null,
            ))
            ->map(function (array $row) use ($snapshots): array {
                return [
                    'term' => (string) $row['term'],
                    'observations' => (int) $row['observations'],
                    'near' => $this->viewCell($snapshots, (string) $row['term'], 'near'),
                    'area' => $this->viewCell($snapshots, (string) $row['term'], 'area'),
                    'trend' => $this->searchTrend($snapshots, (string) $row['term']),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, LocationVisibilitySnapshot>  $snapshots
     * @return array<string, mixed>
     */
    private function viewCell(Collection $snapshots, string $term, string $view): array
    {
        $rows = $snapshots->filter(fn (LocationVisibilitySnapshot $snapshot): bool => $this->termMatches($snapshot, $term)
            && ($view === 'near'
                ? $this->originIsNear($snapshot)
                : ! $this->originIsNear($snapshot)));
        $found = $rows->where('target_found', true);
        $positions = $found->pluck('target_position')->filter()->map(fn (mixed $value): int => (int) $value);

        return [
            'observed' => $rows->count(),
            'found' => $found->count(),
            'best' => $positions->min(),
            'label' => $rows->isEmpty()
                ? __('Not measured yet')
                : ($found->isEmpty()
                    ? __('Not seen in this sample')
                    : __('Found').' #'.$positions->min()),
        ];
    }

    /**
     * @param  Collection<int, LocationVisibilitySnapshot>  $snapshots
     */
    private function searchTrend(Collection $snapshots, string $term): string
    {
        $rows = $snapshots
            ->filter(fn (LocationVisibilitySnapshot $snapshot): bool => $this->termMatches($snapshot, $term) && $snapshot->target_found === true && $snapshot->target_position !== null)
            ->sortBy('searched_at')
            ->values();

        if ($rows->count() < 2) {
            return __('Not enough history');
        }

        $change = (int) $rows->last()->target_position - (int) $rows->first()->target_position;

        return match (true) {
            $change <= -2 => __('Improving'),
            $change >= 2 => __('Declining'),
            default => __('Stable'),
        };
    }

    private function termMatches(LocationVisibilitySnapshot $snapshot, string $term): bool
    {
        static $terms = [];

        if (! isset($terms[$snapshot->tracked_term_id])) {
            $terms[$snapshot->tracked_term_id] = (string) optional($snapshot->trackedTerm)->term;
        }

        return $terms[$snapshot->tracked_term_id] === $term;
    }

    private function originIsNear(LocationVisibilitySnapshot $snapshot): bool
    {
        return ! str_starts_with((string) $snapshot->search_origin_label, 'market_reference');
    }

    /**
     * Competitors that recur inside the recent measurement window only.
     *
     * @param  array<string, mixed>  $metrics
     * @return array<int, array<string, mixed>>
     */
    private function competitors(Location $location, array $metrics): array
    {
        if ($metrics['observations_count'] === 0) {
            return [];
        }

        $windowStart = now()->subDays(self::COMPETITOR_RECURRENCE_WINDOW_DAYS);

        $snapshotIds = LocationVisibilitySnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereNull('invalidated_at')
            ->where('status', 'success')
            ->where('searched_at', '>=', $windowStart)
            ->pluck('id');

        if ($snapshotIds->isEmpty()) {
            /* No measurement inside the window: fall back to the newest sample set. */
            $snapshotIds = LocationVisibilitySnapshot::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->whereNull('invalidated_at')
                ->where('status', 'success')
                ->orderByDesc('searched_at')
                ->limit(10)
                ->pluck('id');
        }

        $ownName = mb_strtolower(trim((string) $location->name));

        return LocationVisibilityResult::query()
            ->whereIn('snapshot_id', $snapshotIds)
            ->get()
            ->groupBy(fn (LocationVisibilityResult $result): string => mb_strtolower(trim((string) $result->business_name)))
            ->reject(fn (Collection $group, string $name): bool => $name === '' || $name === $ownName)
            ->map(function (Collection $group): array {
                /** @var LocationVisibilityResult $best */
                $best = $group->sortBy('position')->first();

                return [
                    'name' => (string) $best->business_name,
                    'occurrences' => $group->count(),
                    'best_observed_position' => (int) $best->position,
                    'rating' => $best->rating_value !== null ? (float) $best->rating_value : null,
                    'review_count' => $best->votes_count !== null ? (int) $best->votes_count : null,
                ];
            })
            ->sortByDesc('occurrences')
            ->take(3)
            ->values()
            ->all();
    }

    private function lastCheckedLabel(?string $lastMeasuredAt, ?int $ageDays): string
    {
        if ($lastMeasuredAt === null) {
            return __('Not measured yet');
        }

        $date = Carbon::parse($lastMeasuredAt);

        if ($ageDays === 0) {
            return __('Today');
        }

        if ($ageDays === 1) {
            return __('Yesterday');
        }

        return $date->toFormattedDateString();
    }
}
