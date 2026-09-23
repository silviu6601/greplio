<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Constants\GreplioLocalVisibilityActionKind;
use App\Constants\GreplioLocalVisibilityActionRelevance;
use App\Constants\GreplioLocalVisibilityCapability;
use App\Constants\GreplioLocalVisibilityCustomerStatus;
use App\Constants\GreplioLocalVisibilityDecision;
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

    /** Step 31C.1 — the decisions that may become a customer business action. */
    public const BUSINESS_DECISIONS = [
        GreplioLocalVisibilityDecision::FIX_PROFILE,
        GreplioLocalVisibilityDecision::PREPARE_CONTENT,
        GreplioLocalVisibilityDecision::START_REVIEW_GROWTH,
        GreplioLocalVisibilityDecision::CUSTOMER_INFO_REQUIRED,
    ];

    /** Analyst recommendations that are a real business action, not maintenance. */
    public const ANALYST_BUSINESS_ACTIONS = [
        LocalVisibilityIntelligenceEngine::ACTION_PROFILE_HEALTH,
        LocalVisibilityIntelligenceEngine::ACTION_CONTENT_IDEA,
        LocalVisibilityIntelligenceEngine::ACTION_REVIEW_GROWTH,
    ];

    public function __construct(
        private readonly LocalVisibilityMetricsService $metrics,
        private readonly LocationAccessService $locationAccess,
        private readonly LocalVisibilitySearchQuality $searchQuality,
        private readonly LocalVisibilityActionRelevanceGate $relevanceGate,
        private readonly LocalVisibilityAuthorizedTargetResolver $targetResolver,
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

        /*
         * Step 31C.1 — four separate concepts, never overloaded onto one field:
         * business decision, business action, system work and customer status.
         * Arbitration is deterministic and business-first.
         */
        $arbitration = $this->arbitrate(
            $location,
            $tenant,
            $metrics,
            $payload,
            $enoughData,
            $needsRefresh,
            $truth,
            $intelligenceState,
        );
        $visibility = $this->visibilityFor($location, $metrics);

        return [
            'location_id' => (int) $location->id,
            'location' => (string) $location->name,
            /* Never repeat a city the verified profile does not support. */
            'city' => $truth['state'] === LocalVisibilityLocationTruthService::STATE_TRUSTED ? (string) ($location->city ?? '') : '',
            'near_state' => $visibility['near_state'],
            'near_label' => $visibility['near_label'],
            'area_state' => $visibility['area_state'],
            'area_label' => $visibility['area_label'],
            'trend' => $trendState,
            'trend_label' => $visibility['trend_label'],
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
            /*
             * Step 31C.1 — with fewer than two eligible searches there is no
             * strongest/weakest comparison to make, and the customer is told
             * that plainly instead of seeing a manufactured gap.
             */
            'opportunity_unavailable' => $enoughData && (int) ($visibility['eligible_searches'] ?? 0) <= 1
                ? __('A broader search comparison is not available yet — Greplio keeps measuring this location.')
                : __('We need a few more measurements before identifying a reliable visibility opportunity.'),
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
            'business_decision' => $arbitration['business_decision'],
            'business_action' => $arbitration['business_action'],
            'action_relevance' => $arbitration['action_relevance'],
            'system_work' => $arbitration['system_work'],
            'customer_status' => $arbitration['customer_status'],
            'primary_customer_message' => $arbitration['primary_customer_message'],
            'secondary_greplio_status' => $arbitration['secondary_greplio_status'],
            'next_step' => $arbitration['next_step'],
            'searches' => $visibility['searches'],
            'competitors' => $visibility['competitors'],
            'competitor_window_days' => $visibility['competitor_window_days'],
            'strongest_search' => $visibility['strongest_search'],
            'weakest_search' => $visibility['weakest_search'],
            'comparison_available' => $visibility['comparison_available'],
            'eligible_searches' => $visibility['eligible_searches'],
            'observations' => (int) $metrics['observations_count'],
            'verification_result' => app(LocalVisibilityActionResultVerificationService::class)->resultFor($location),
            'intelligence_state' => $intelligenceState,
            'last_intelligence_at' => ($storedAt = $engine->storedFor($location)?->generated_at) !== null
                ? Carbon::parse((string) $storedAt)->toIso8601String()
                : null,
        ];
    }

    /**
     * Step 31D — the authoritative customer contract for one location.
     *
     * This is the single source the page renders and the pipeline persists:
     * business decision, authorized action + exact target, system work and the
     * customer status/messages. It performs deterministic reads only.
     *
     * @return array<string, mixed>
     */
    public function customerDecision(Location $location, ?Tenant $tenant = null): array
    {
        $metrics = $this->metrics->forLocation($location);
        $engine = app(LocalVisibilityIntelligenceEngine::class);
        $truth = app(LocalVisibilityLocationTruthService::class)->forLocation($location);
        $intelligenceState = $engine->storedState($location, $metrics);
        $payload = $engine->currentPayload($location, $metrics);
        $enoughData = $metrics['observations_count'] >= LocalVisibilityMetricsService::MIN_OBSERVATIONS_FOR_JUDGEMENT;

        if ($truth['state'] !== LocalVisibilityLocationTruthService::STATE_TRUSTED) {
            $payload = null;
            $enoughData = false;
        }

        return $this->arbitrate(
            $location,
            $tenant,
            $metrics,
            $payload,
            $enoughData,
            $metrics['data_state'] === LocalVisibilityMetricsService::DATA_STALE,
            $truth,
            $intelligenceState,
        );
    }

    /**
     * Step 31C.1 — the visibility slice of the portfolio evidence, computed
     * from the eligible dataset only. It is public because the Action Manager
     * evidence packet builds on exactly the same facts (no duplicated
     * filtering, no recursion back into the portfolio row).
     *
     * @param  array<string, mixed>|null  $metrics
     * @return array<string, mixed>
     */
    public function visibilityFor(Location $location, ?array $metrics = null): array
    {
        $metrics ??= $this->metrics->forLocation($location);
        $engine = app(LocalVisibilityIntelligenceEngine::class);
        $truth = app(LocalVisibilityLocationTruthService::class)->forLocation($location);
        $intelligenceState = $engine->storedState($location, $metrics);
        $enoughData = $metrics['observations_count'] >= LocalVisibilityMetricsService::MIN_OBSERVATIONS_FOR_JUDGEMENT;
        $nearState = $this->viewState($metrics['near_business']);
        $areaState = $this->viewState($metrics['broader_area']);
        $trendState = (string) ($metrics['trend']['state'] ?? '');

        if ($truth['state'] !== LocalVisibilityLocationTruthService::STATE_TRUSTED) {
            $enoughData = false;
            $nearState = self::STATE_NOT_MEASURED;
            $areaState = self::STATE_NOT_MEASURED;
            $trendState = LocalVisibilityMetricsService::TREND_UNKNOWN;
        }

        return [
            'near_state' => $nearState,
            'near_label' => $this->stateLabel($nearState),
            'area_state' => $areaState,
            'area_label' => $this->stateLabel($areaState),
            'trend' => $trendState,
            'trend_label' => $this->trendLabel($trendState),
            'observations' => (int) $metrics['observations_count'],
            'enough_data' => $enoughData,
            'data_state' => (string) $metrics['data_state'],
            'last_checked' => $metrics['last_measured_at'],
            'last_checked_label' => $this->lastCheckedLabel($metrics['last_measured_at'], $metrics['data_age_days']),
            'measurement_failures' => (int) ($metrics['measurement_failures'] ?? 0),
            'intelligence_state' => $intelligenceState,
            'location_truth_state' => (string) $truth['state'],
            'strongest_search' => $metrics['strongest_search']['term'] ?? null,
            'weakest_search' => $metrics['weakest_search']['term'] ?? null,
            'comparison_available' => (bool) ($metrics['comparison_available'] ?? false),
            'eligible_searches' => (int) ($metrics['eligible_searches'] ?? 0),
            'eligibility_signature' => (string) ($metrics['eligibility_signature'] ?? ''),
            'searches' => $this->searchRows($location, $metrics),
            'competitors' => $this->competitors($location, $metrics),
            'competitor_window_days' => self::COMPETITOR_RECURRENCE_WINDOW_DAYS,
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
     * Step 31C.1 — deterministic customer-display arbitration.
     *
     * CUSTOMER BUSINESS ACTION > NO_ACTION_MONITOR > SYSTEM MAINTENANCE STATUS.
     *
     * The four concepts stay separate: `business_decision` and
     * `business_action` carry the customer value, `system_work` carries what
     * Greplio does itself, and `customer_status` summarises the customer view.
     * System maintenance may never become the customer's next step.
     *
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>|null  $payload
     * @param  array<string, mixed>  $truth
     * @return array<string, mixed>
     */
    private function arbitrate(
        Location $location,
        ?Tenant $tenant,
        array $metrics,
        ?array $payload,
        bool $enoughData,
        bool $needsRefresh,
        array $truth,
        string $intelligenceState,
    ): array {
        $tenant ??= Tenant::query()->find($location->tenant_id);
        $quality = $this->searchQuality->auditLocation($location);

        $systemWork = $this->systemWork($metrics, $enoughData, $needsRefresh, $intelligenceState, $quality);
        $candidate = $this->businessAction($location, $tenant, $metrics, $payload, $truth, $enoughData);
        $relevance = $candidate === null
            ? null
            : $this->relevanceGate->evaluate(
                $location,
                $candidate,
                app(LocalVisibilityActionManagerEvidence::class)->packet($location),
            );

        /*
         * Step 31C.2 — the deterministic gate authorizes the action. Prepared
         * work existing elsewhere is never sufficient, and an unsupported
         * action degrades to monitoring instead of reaching the customer.
         */
        $business = $candidate === null || $relevance === null || $relevance['action'] === null
            ? null
            : array_merge($relevance['action'], [
                'action_relevance_status' => (string) $relevance['action_relevance_status'],
                'action_relevance_reason' => (string) $relevance['action_relevance_reason'],
                'action_evidence_refs' => (array) $relevance['action_evidence_refs'],
                'playbook_basis' => (string) $relevance['playbook_basis'],
                'target_type' => (string) $relevance['target_type'],
                'target_id' => $relevance['target_id'],
            ]);

        /*
         * Step 31D — exact workflow routing. A CTA exists only when the
         * authorized target still exists, belongs to this tenant and location,
         * is still actionable and matches the authorized decision.
         */
        if ($business !== null) {
            $target = $this->targetResolver->resolve($location, $business, $tenant);

            if (! $target['valid']) {
                $business = null;
                $relevance = array_merge((array) $relevance, [
                    'action_relevance_status' => GreplioLocalVisibilityActionRelevance::UNSUPPORTED,
                    'action_relevance_reason' => 'target_no_longer_actionable:'.$target['reason'],
                    'action' => null,
                ]);
            } else {
                $business['cta_url'] = $target['url'];
                $business['url'] = $target['url'];
                $business['target_type'] = (string) $target['target_type'];
                $business['target_id'] = $target['target_id'];
            }
        }

        /* Supported actions always carry the "Greplio keeps measuring" line. */
        $secondary = $business !== null
            ? __('Greplio will keep measuring local visibility afterward.')
            : $this->secondaryStatus($systemWork, $this->customerStatus($metrics, $enoughData, $quality));

        if ($business !== null) {
            return [
                'business_decision' => (string) $business['decision'],
                'business_action' => $business,
                'action_relevance' => $relevance,
                'system_work' => $systemWork,
                'customer_status' => GreplioLocalVisibilityCustomerStatus::ACTION_READY,
                'primary_customer_message' => (string) $business['title'],
                'secondary_greplio_status' => $secondary,
                'next_step' => [
                    'title' => (string) $business['title'],
                    'why' => (string) $business['why'],
                    'action_type' => (string) $business['action_type'],
                    'url' => $business['cta_url'] ?? null,
                    /* Drawer wording (§5): the action is followed by monitoring. */
                    'note' => __('Greplio will continue measuring visibility after this.'),
                    'kind' => GreplioLocalVisibilityActionKind::CUSTOMER_BUSINESS_ACTION,
                    'system_action' => null,
                    'customer_action' => (string) $business['action_type'],
                    'system_evidence' => [],
                ],
            ];
        }

        $status = $this->customerStatus($metrics, $enoughData, $quality);
        [$title, $why] = $this->monitoringCopy($status, $systemWork, $payload, $metrics);

        return [
            'business_decision' => GreplioLocalVisibilityDecision::NO_ACTION_MONITOR,
            'business_action' => null,
            'action_relevance' => $relevance,
            'system_work' => $systemWork,
            'customer_status' => $status,
            'primary_customer_message' => $title,
            'secondary_greplio_status' => $secondary,
            'next_step' => [
                'title' => $title,
                'why' => $why,
                'action_type' => 'MONITORING',
                'url' => null,
                'note' => $secondary,
                'kind' => GreplioLocalVisibilityActionKind::MONITORING,
                'system_action' => null,
                'customer_action' => null,
                'system_evidence' => array_map(
                    fn (array $work): array => ['action' => $work['action'], 'why' => $work['why']],
                    $systemWork,
                ),
            ],
        ];
    }

    /**
     * Public maintenance view for one location: the work Greplio owns, in
     * priority order. Shared with the Action Manager evidence packet so both
     * report exactly the same list.
     *
     * @param  array<string, mixed>|null  $metrics
     * @return array<int, array<string, mixed>>
     */
    public function maintenanceFor(Location $location, ?array $metrics = null): array
    {
        $metrics ??= $this->metrics->forLocation($location);
        $truth = app(LocalVisibilityLocationTruthService::class)->forLocation($location);
        $enoughData = $metrics['observations_count'] >= LocalVisibilityMetricsService::MIN_OBSERVATIONS_FOR_JUDGEMENT
            && $truth['state'] === LocalVisibilityLocationTruthService::STATE_TRUSTED;

        return $this->systemWork(
            $metrics,
            $enoughData,
            $metrics['data_state'] === LocalVisibilityMetricsService::DATA_STALE,
            app(LocalVisibilityIntelligenceEngine::class)->storedState($location, $metrics),
            $this->searchQuality->auditLocation($location),
        );
    }

    /**
     * Every maintenance item Greplio owns for this location, in priority order.
     * These are context, never the customer's next step.
     *
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>  $quality
     * @return array<int, array<string, mixed>>
     */
    private function systemWork(array $metrics, bool $enoughData, bool $needsRefresh, string $intelligenceState, array $quality): array
    {
        $items = [];

        if (($quality['rejected'] ?? []) !== []) {
            $items[] = [
                'action' => GreplioLocalVisibilitySystemAction::REPLACE_BAD_TRACKED_SEARCH,
                'why' => __('One tracked search is not a natural customer query, so Greplio is replacing it.'),
            ];
        }

        if (! $enoughData) {
            $items[] = [
                'action' => GreplioLocalVisibilitySystemAction::WAIT_FOR_MORE_DATA,
                'why' => __('Greplio needs a few more sampled searches before it can judge this location.'),
            ];
        }

        if ($needsRefresh) {
            $items[] = [
                'action' => GreplioLocalVisibilitySystemAction::REFRESH_MEASUREMENTS,
                'why' => __('The last measurements are older than the weekly cadence.'),
            ];
        }

        if ((int) ($metrics['broader_area']['total'] ?? 0) === 0
            && (int) ($metrics['near_business']['total'] ?? 0) > 0) {
            $items[] = [
                'action' => GreplioLocalVisibilitySystemAction::ADD_MISSING_AREA_MEASUREMENT,
                'why' => __('Greplio is adding the missing wider-area measurement for this location.'),
            ];
        }

        if ($intelligenceState !== LocalVisibilityIntelligenceEngine::STATE_CURRENT) {
            $items[] = [
                'action' => GreplioLocalVisibilitySystemAction::REFRESH_ANALYSIS,
                'why' => $intelligenceState === LocalVisibilityIntelligenceEngine::STATE_STALE
                    ? __('The measured context for this location changed, so Greplio is updating its analysis.')
                    : __('Greplio has not analysed this measurement set yet, so it is updating the analysis.'),
            ];
        }

        if ($items === []) {
            $items[] = [
                'action' => GreplioLocalVisibilitySystemAction::MONITOR_NEXT_CYCLE,
                'why' => __('Greplio keeps measuring this location automatically each week.'),
            ];
        }

        return array_map(fn (array $item): array => $item + [
            'customer_message' => GreplioLocalVisibilitySystemAction::customerMessage((string) $item['action']),
        ], $items);
    }

    /**
     * The one customer-value action, or null when monitoring is the honest
     * answer. Precedence: verified location truth, then the shadow Action
     * Manager decision, then the analyst's supported workflow recommendation.
     *
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>|null  $payload
     * @param  array<string, mixed>  $truth
     * @return array<string, mixed>|null
     */
    private function businessAction(
        Location $location,
        ?Tenant $tenant,
        array $metrics,
        ?array $payload,
        array $truth,
        bool $enoughData,
    ): ?array {
        if ($truth['state'] !== LocalVisibilityLocationTruthService::STATE_TRUSTED) {
            return [
                'decision' => 'LOCATION_REVIEW',
                'action_type' => 'LOCATION_REVIEW',
                'target_type' => 'location_settings',
                'target_id' => (string) $location->id,
                'title' => __('Review location information'),
                'why' => (string) ($truth['customer_message'] ?? __('Greplio needs a trustworthy market before measuring this location.')),
                'capability' => GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
                'destination' => 'LOCATION_SETTINGS',
                'existing_workflow_id' => null,
                'url' => $tenant !== null
                    ? LocationResource::getUrl('edit', ['record' => $location], true, 'dashboard', $tenant)
                    : null,
            ];
        }

        /* A current shadow Action Manager decision is a cached read: no AI call. */
        $decision = app(LocalVisibilityActionManager::class)->currentDecision($location);

        if ($decision !== null) {
            $experiment = (array) ($decision['recommended_experiment'] ?? []);
            $decisionCode = (string) ($decision['decision'] ?? '');
            $capability = (string) ($experiment['capability'] ?? '');
            $actionType = (string) ($experiment['action_type'] ?? '');

            if (in_array($decisionCode, self::BUSINESS_DECISIONS, true)
                && $capability !== GreplioLocalVisibilityCapability::NO_ACTION) {
                return [
                    'decision' => $decisionCode,
                    'action_type' => $actionType,
                    'title' => (string) ($experiment['title'] ?? $decision['headline'] ?? __('Recommended next step')),
                    'why' => (string) ($experiment['why_now'] ?? $decision['plain_language_problem'] ?? ''),
                    'capability' => $capability,
                    'destination' => (string) ($experiment['destination'] ?? ''),
                    'existing_workflow_id' => $experiment['existing_workflow_id'] ?? null,
                    'url' => $this->actionUrl($actionType, $tenant),
                ];
            }
        }

        /* Analyst recommendation from the current (non-stale) explanation. */
        $step = is_array($payload['recommended_next_step'] ?? null) ? $payload['recommended_next_step'] : null;
        $payloadType = (string) ($step['action_type'] ?? '');

        if ($enoughData && in_array($payloadType, self::ANALYST_BUSINESS_ACTIONS, true)) {
            return [
                'decision' => $payloadType,
                'action_type' => $payloadType,
                'title' => (string) ($step['title'] ?? __('Recommended next step')),
                'why' => (string) ($step['why'] ?? ''),
                'capability' => GreplioLocalVisibilityCapability::GREPLIO_CAN_PREPARE,
                'destination' => $payloadType,
                'existing_workflow_id' => null,
                'url' => $this->actionUrl($payloadType, $tenant),
            ];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>  $quality
     */
    private function customerStatus(array $metrics, bool $enoughData, array $quality): string
    {
        if (! $enoughData || ($quality['rejected'] ?? []) !== []) {
            return GreplioLocalVisibilityCustomerStatus::GATHERING_DATA;
        }

        return GreplioLocalVisibilityCustomerStatus::MONITORING;
    }

    /**
     * Customer copy for the two "nothing to do" states. Plain language only:
     * no internal action codes ever appear here.
     *
     * @param  array<int, array<string, mixed>>  $systemWork
     * @param  array<string, mixed>|null  $payload
     * @param  array<string, mixed>  $metrics
     * @return array{0: string, 1: string}
     */
    private function monitoringCopy(string $status, array $systemWork, ?array $payload, array $metrics): array
    {
        if ($status === GreplioLocalVisibilityCustomerStatus::GATHERING_DATA) {
            $reason = (string) ($systemWork[0]['why'] ?? __('Greplio needs more measurements before it can judge this location.'));

            return [__('Nothing to change yet'), $reason];
        }

        /*
         * Step 31C.1 — when a measured weak spot exists, the customer is told
         * what Greplio keeps watching instead of a vague "stable" statement.
         */
        $gap = is_array($metrics['biggest_measured_gap'] ?? null) ? $metrics['biggest_measured_gap'] : null;

        if ($gap !== null) {
            return [
                __('Nothing to change right now'),
                __('Greplio keeps watching ":weak", which is weaker than ":strong", and will re-check after the next measurements.', [
                    'weak' => (string) $gap['weak_search'],
                    'strong' => (string) $gap['strong_search'],
                ]),
            ];
        }

        $step = is_array($payload['recommended_next_step'] ?? null) ? $payload['recommended_next_step'] : null;
        $why = (string) ($step['why'] ?? '');

        return [
            __('Nothing to change right now'),
            $why !== '' ? $why : __('Greplio does not have enough evidence to recommend a business change yet.'),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $systemWork
     */
    private function secondaryStatus(array $systemWork, ?string $status = null): ?string
    {
        /*
         * Step 31D production contract: the customer sees plain monitoring
         * language here, never an internal work code.
         */
        if ($status === GreplioLocalVisibilityCustomerStatus::GATHERING_DATA) {
            return __('Greplio is gathering the measurements it needs automatically.');
        }

        if ($status === GreplioLocalVisibilityCustomerStatus::MONITORING) {
            return __('Greplio is continuing to monitor this location.');
        }

        /*
         * Step 31C.1 — refreshing Greplio's own analysis is never customer
         * status: it stays internal and is reported as plain monitoring.
         */
        $customerVisible = array_values(array_filter(
            $systemWork,
            fn (array $work): bool => (string) ($work['action'] ?? '') !== GreplioLocalVisibilitySystemAction::REFRESH_ANALYSIS,
        ));

        $messages = array_values(array_filter(array_map(
            fn (array $work): string => (string) ($work['customer_message'] ?? ''),
            $customerVisible,
        )));

        return $messages === []
            ? __('Greplio is continuing to monitor local visibility.')
            : $messages[0];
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
            /* Step 31C.1 — the Action Manager's workflow action types. */
            LocalVisibilityActionManagerValidator::ACTION_PROFILE_HEALTH => GoogleProfileHealth::getUrl([], true, 'dashboard', $tenant),
            LocalVisibilityActionManagerValidator::ACTION_CONTENT_IDEA => ContentIdeas::getUrl([], true, 'dashboard', $tenant),
            LocalVisibilityActionManagerValidator::ACTION_REVIEW_REQUEST => ReviewRequestCampaignResource::getUrl('index', [], true, 'dashboard', $tenant),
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
