<?php

namespace App\Services\Greplio;

use App\Filament\Dashboard\Pages\CustomerSummary;
use App\Filament\Dashboard\Pages\HqIntelligence;
use App\Filament\Dashboard\Pages\Overview;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\MonthlyValueReviews\MonthlyValueReviewResource;
use App\Filament\Dashboard\Widgets\GreplioManagerWidget;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\CustomerSuccess\GreplioCustomerSummaryService;
use App\Services\Greplio\CustomerSuccess\GreplioMonthlyValueReviewService;
use Carbon\CarbonImmutable;

/**
 * Step 24A — at-a-glance executive dashboard COMPOSITION.
 *
 * Owns no facts and no new scoring: it composes the canonical manager brief,
 * the Step 22A customer-success facts bundle and the canonical location
 * performance math into the small amount of view data the executive cockpit
 * needs. Pure reads; zero AI, zero provider calls, zero writes on render.
 * Repeated calls inside one request are memoized with once() so several
 * widgets on the same page share the same queries.
 */
class GreplioExecutiveDashboardService
{
    /**
     * Mirrors GreplioOperationalHealthService::SYNC_STALE_HOURS — the Step 22A
     * freshness contract for a confirmed Google profile sync.
     */
    private const STALE_SYNC_HOURS = 30;

    /**
     * Request-scoped memoization. The service is registered as a singleton, so
     * the widgets rendering in the same request share these reads.
     *
     * @var array<string, mixed>
     */
    private array $memo = [];

    public function __construct(
        private readonly GreplioManagerBriefService $manager,
        private readonly GreplioCustomerSummaryService $summaries,
        private readonly LocationPerformanceTableService $performance,
        private readonly GreplioDashboardTrendService $trend,
        private readonly GreplioMonthlyValueReviewService $monthlyReviews,
    ) {}

    public function isValidPeriod(string $period): bool
    {
        return GreplioDashboardTrendService::isValidPeriod($period);
    }

    public function periodLabel(string $period): string
    {
        return GreplioDashboardTrendService::periodLabel($period);
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function facts(Tenant $tenant, User $user, array $locationIds, string $period): array
    {
        return $this->remember('facts', [$tenant->id, $user->id, $period, $locationIds], function () use ($tenant, $user, $locationIds, $period): array {
            $now = CarbonImmutable::now();

            return $this->summaries->factsFor(
                $tenant,
                $user,
                $locationIds,
                GreplioDashboardTrendService::periodStart($period, $now),
                $now,
                $now,
                null,
                false,
            );
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function managerBrief(Tenant $tenant, User $user): array
    {
        return $this->remember(
            'manager',
            [$tenant->id, $user->id],
            fn (): array => $this->manager->briefFor($tenant, $user),
        );
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function performance(Tenant $tenant, array $locationIds, string $period): array
    {
        return $this->remember(
            'performance',
            [$tenant->id, $period, $locationIds],
            fn (): array => $this->performance->executiveSummary(
                (int) $tenant->id,
                $locationIds,
                GreplioDashboardTrendService::periodStart($period),
            ),
        );
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function reputationTrend(Tenant $tenant, array $locationIds, string $period): array
    {
        return $this->remember(
            'reputation_trend',
            [$tenant->id, $period, $locationIds],
            fn (): array => $this->trend->reputationTrend((int) $tenant->id, $locationIds, $period),
        );
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function reviewActivity(Tenant $tenant, array $locationIds, string $period): array
    {
        return $this->remember(
            'review_activity',
            [$tenant->id, $period, $locationIds],
            fn (): array => $this->trend->reviewActivity((int) $tenant->id, $locationIds, $period),
        );
    }

    public function currentMonthlyReview(Tenant $tenant): ?WeeklyReport
    {
        return $this->remember(
            'monthly_review',
            [$tenant->id],
            fn (): ?WeeklyReport => $this->monthlyReviews->currentReview($tenant),
        );
    }

    /**
     * @param  array<int, mixed>  $keyParts
     */
    private function remember(string $bucket, array $keyParts, callable $callback): mixed
    {
        $key = $bucket.'|'.implode('|', array_map(
            static fn (mixed $part): string => is_array($part) ? implode(',', $part) : (string) $part,
            $keyParts,
        ));

        return $this->memo[$key] ??= $callback();
    }

    public function summaryUrl(Tenant $tenant): string
    {
        return CustomerSummary::getUrl([], true, 'dashboard', tenant: $tenant);
    }

    public function monthlyReviewUrl(Tenant $tenant): ?string
    {
        $review = $this->currentMonthlyReview($tenant);

        return $review === null
            ? null
            : MonthlyValueReviewResource::getUrl('view', ['record' => $review], true, 'dashboard', tenant: $tenant);
    }

    public function monthlyReviewLabel(Tenant $tenant): ?string
    {
        $facts = (array) ($this->currentMonthlyReview($tenant)?->facts ?? []);

        return $facts['period_label'] ?? null;
    }

    public function locationComparisonUrl(Tenant $tenant): string
    {
        return HqIntelligence::getUrl([], true, 'dashboard', tenant: $tenant);
    }

    public function allLocationsUrl(Tenant $tenant): string
    {
        return LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant);
    }

    public function detailedAnalyticsUrl(Tenant $tenant): string
    {
        return Overview::getUrl([], true, 'dashboard', tenant: $tenant);
    }

    /**
     * Overall status for the dashboard hero. Uses existing canonical signals:
     * operational connection health outranks ordinary growth work, then the
     * manager action/attention state, then a calm monitoring state.
     *
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function status(Tenant $tenant, User $user, array $locationIds, string $period): array
    {
        $brief = $this->managerBrief($tenant, $user);
        $facts = $this->facts($tenant, $user, $locationIds, $period);
        $needsYou = array_values($brief['needs_you'] ?? []);
        $actions = $this->canonicalActions($brief);
        $primaryNeed = $actions[0] ?? null;

        $criticalOperational = collect($facts['operational_health']['items'] ?? [])
            ->first(fn (array $row): bool => ($row['state'] ?? null) === 'critical');
        $connectionNeed = collect($needsYou)->firstWhere('key', 'google_connection');

        if ($criticalOperational !== null) {
            return [
                'key' => 'connection_problem',
                'label' => __('Connection problem'),
                'headline' => __('Google connection needs attention'),
                'detail' => __('Greplio cannot confirm current Google data for your business. Reconnect to keep monitoring accurate.'),
                'tone' => 'danger',
                'can_identify_action' => true,
                'primary_cta' => [
                    'label' => __('Fix Google connection'),
                    'url' => $this->link($connectionNeed['link'] ?? 'locations', $tenant),
                ],
                'secondary_links' => [],
            ];
        }

        $status = (string) ($brief['status'] ?? 'unknown');

        if ($status === GreplioManagerBriefService::STATUS_ACTION_REQUIRED || ($primaryNeed['tone'] ?? null) === 'danger') {
            return [
                'key' => 'action_required',
                'label' => __('Action required'),
                'headline' => (string) ($primaryNeed['title'] ?? $brief['summary_line'] ?? __('Some reviews need your decision')),
                'detail' => (string) ($primaryNeed['detail'] ?? ($brief['summary_line'] ?? '')),
                'tone' => 'danger',
                'can_identify_action' => true,
                'primary_cta' => $primaryNeed !== null
                    ? ['label' => __('Review now'), 'url' => $this->link((string) $primaryNeed['link'], $tenant)]
                    : null,
                'secondary_links' => $this->secondaryActions($actions, $tenant),
            ];
        }

        if ($status === GreplioManagerBriefService::STATUS_NEEDS_ATTENTION || $needsYou !== []) {
            return [
                'key' => 'attention_needed',
                'label' => __('Attention needed'),
                'headline' => (string) ($primaryNeed['title'] ?? $brief['summary_line'] ?? __('A few things could use a look')),
                'detail' => (string) ($primaryNeed['detail'] ?? ''),
                'tone' => 'warning',
                'can_identify_action' => true,
                'primary_cta' => $primaryNeed !== null
                    ? ['label' => __('Open'), 'url' => $this->link((string) $primaryNeed['link'], $tenant)]
                    : null,
                'secondary_links' => $this->secondaryActions($actions, $tenant),
            ];
        }

        if ($status === GreplioManagerBriefService::STATUS_ONBOARDING || ($brief['empty'] ?? false) === true) {
            return [
                'key' => 'setup_required',
                'label' => __('Setup required'),
                'headline' => (string) ($brief['summary_line'] ?? __('Finish setup to start monitoring Google')),
                'detail' => __('Add a location and connect its Google profile so Greplio can monitor it.'),
                'tone' => 'neutral',
                'can_identify_action' => true,
                'primary_cta' => [
                    'label' => __('Add location'),
                    'url' => $this->link('add_location', $tenant),
                ],
                'secondary_links' => [],
            ];
        }

        return [
            'key' => 'monitoring_normally',
            'label' => __('Monitoring normally'),
            'headline' => __('Everything important is under control'),
            'detail' => trans_choice(
                '{1} Greplio is monitoring your location and will flag anything that needs you.|[2,*] Greplio is monitoring all :count locations and will flag anything that needs you.',
                count($locationIds),
                ['count' => count($locationIds)],
            ),
            'tone' => 'positive',
            'can_identify_action' => false,
            'primary_cta' => null,
            'secondary_links' => [],
        ];
    }

    /**
     * Canonical action list for the hero: manager "needs you" items first,
     * then the manager's location-named findings. Nothing new is derived.
     *
     * @param  array<string, mixed>  $brief
     * @return array<int, array{title: string, detail: string, link: string}>
     */
    private function canonicalActions(array $brief): array
    {
        $actions = [];

        foreach (($brief['needs_you'] ?? []) as $item) {
            if (blank($item['title'] ?? null)) {
                continue;
            }

            $actions[] = [
                'title' => (string) $item['title'],
                'detail' => (string) ($item['detail'] ?? ''),
                'link' => (string) ($item['link'] ?? 'reviews'),
            ];
        }

        foreach (($brief['found'] ?? []) as $item) {
            $text = (string) ($item['text'] ?? '');

            if ($text === '') {
                continue;
            }

            $actions[] = [
                'title' => $text,
                'detail' => '',
                'link' => $this->foundLinkKey((string) ($item['key'] ?? 'reviews')),
            ];
        }

        return array_values(array_filter($actions, static fn (array $action): bool => $action['title'] !== ''));
    }

    private function foundLinkKey(string $foundKey): string
    {
        return match ($foundKey) {
            'reviews_decision', 'recent_unanswered' => 'reviews',
            'profile_health' => 'profile_health',
            'content_gap' => 'google_posts',
            'no_locations' => 'add_location',
            default => 'reviews',
        };
    }

    /**
     * Maximum four headline KPIs. Owner rating and monitoring facts come from
     * canonical owner/profile data; review counts are synced review activity.
     *
     * @param  array<int, int>  $locationIds
     * @return array<int, array<string, mixed>>
     */
    public function kpis(Tenant $tenant, User $user, array $locationIds, string $period): array
    {
        $facts = $this->facts($tenant, $user, $locationIds, $period);
        $performance = $this->performance($tenant, $locationIds, $period);
        $periodLabel = $this->periodLabel($period);
        $rating = $performance['rating'];
        $ratingChange = $performance['rating_change'];
        $ownerDelta = $performance['review_growth_absolute'];
        $reviewGrowth = $performance['review_growth_percent'];
        // Step 24A.2.1 — ONE canonical period low-star metric: 1★ + 2★ rows
        // observed in the selected period, same scope and boundary as the
        // distribution context and the All Locations table.
        $lowStarReviews = (int) ($performance['star_counts'][1] ?? 0) + (int) ($performance['star_counts'][2] ?? 0);
        // Same source as the numerator: observed period reviews with a 1★–5★
        // rating (the denominator for the low-star share everywhere).
        $periodReviews = (int) array_sum($performance['star_counts'] ?? []);
        $ratingSemantic = $this->movementSemantic($ratingChange, materialAt: 0.05);
        $growthSemantic = $this->movementSemantic($reviewGrowth, materialAt: 0.05);

        $cards = [
            [
                'key' => 'rating',
                'value' => $rating === null ? '—' : number_format((float) $rating, 2, '.', ''),
                'label' => __('Google rating'),
                'context' => $rating === null
                    ? __('Waiting for Google profile data')
                    : $this->ratingContext($ratingChange, $periodLabel),
                'direction' => $this->movementDirection($ratingChange, materialAt: 0.005),
                'semantic' => $ratingSemantic,
                'tooltip' => __('Change in your Google rating during the selected period.'),
                'tone' => $ratingSemantic,
            ],
            [
                'key' => 'new_reviews',
                'value' => $ownerDelta === null
                    ? '—'
                    : ($ownerDelta > 0 ? '+' : '').number_format($ownerDelta),
                'label' => __('Total review growth'),
                'context' => $this->reviewGrowthContext($reviewGrowth, $periodLabel),
                'direction' => $this->movementDirection($reviewGrowth, materialAt: 0.05),
                'semantic' => $growthSemantic,
                'tooltip' => __('Change in the total number of Google reviews during the selected period.'),
                'tone' => $growthSemantic,
            ],
            [
                'key' => 'low_star',
                'value' => (string) $lowStarReviews,
                'label' => __('Low-star reviews'),
                'context' => $this->lowStarContext($lowStarReviews, $periodReviews, $periodLabel),
                'direction' => null,
                'semantic' => $lowStarReviews > 0 ? 'warning' : 'neutral',
                'tooltip' => __('1★ and 2★ reviews observed in the selected period.'),
                'tone' => $lowStarReviews > 0 ? 'warning' : 'neutral',
            ],
        ];

        if ((bool) ($facts['single_location'] ?? false)) {
            $lastSync = $performance['last_profile_sync_at'];
            $stale = $lastSync !== null
                && CarbonImmutable::instance($lastSync)->lt(CarbonImmutable::now()->subHours(self::STALE_SYNC_HOURS));
            $cards[] = [
                'key' => 'google_sync',
                'value' => $lastSync !== null
                    ? CarbonImmutable::instance($lastSync)->diffForHumans(short: true)
                    : __('Not yet'),
                'label' => __('Last Google sync'),
                'context' => $lastSync === null
                    ? __('Waiting for first sync')
                    : ($stale ? __('Data may be out of date') : __('Google profile data current')),
                'direction' => null,
                'semantic' => $stale ? 'warning' : 'neutral',
                'tooltip' => __('Latest confirmed Google profile data for your business.'),
                'tone' => $stale ? 'warning' : 'neutral',
            ];

            return $cards;
        }

        $criticalOperational = collect($facts['operational_health']['items'] ?? [])
            ->contains(fn (array $row): bool => ($row['state'] ?? null) === 'critical');
        $allMonitored = (int) $performance['monitored_count'] >= (int) $performance['locations_count'];
        $monitoringSemantic = $criticalOperational ? 'danger' : ($allMonitored ? 'positive' : 'warning');

        $cards[] = [
            'key' => 'monitoring',
            'value' => (int) $performance['monitored_count'].' / '.(int) $performance['locations_count'],
            'label' => __('Locations monitored'),
            'context' => (string) $performance['status_line'],
            'direction' => null,
            'semantic' => $monitoringSemantic,
            'tooltip' => __('Locations with current Google profile data.'),
            'tone' => $monitoringSemantic,
        ];

        return $cards;
    }

    /**
     * Current (all-time) owner star distribution plus a light period context.
     *
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function distribution(Tenant $tenant, array $locationIds, string $period): array
    {
        return $this->remember('distribution', [$tenant->id, $period, $locationIds], function () use ($tenant, $locationIds, $period): array {
            $performance = $this->performance($tenant, $locationIds, $period);
            $counts = $performance['current_star_counts'] ?? [];
            $total = (int) array_sum($counts);

            $rows = collect(range(5, 1))
                ->map(function (int $star) use ($counts, $total): array {
                    $count = (int) ($counts[$star] ?? 0);

                    return [
                        'star' => $star,
                        'count' => $count,
                        'percent' => $total > 0 ? round(($count / $total) * 100, 1) : null,
                    ];
                })
                ->values()
                ->all();

            $periodCounts = $performance['star_counts'] ?? [];
            $periodTotal = (int) array_sum($periodCounts);
            $periodLowStar = (int) ($periodCounts[1] ?? 0) + (int) ($periodCounts[2] ?? 0);

            return [
                'total' => $total,
                'has_data' => $total > 0,
                'rows' => $rows,
                'period_label' => $this->periodLabel($period),
                'period_new_reviews' => $periodTotal,
                'period_low_star_percent' => $periodTotal > 0
                    ? (int) round(($periodLowStar / $periodTotal) * 100)
                    : null,
                'coverage_locations' => (int) ($performance['current_distribution_locations'] ?? 0),
                'coverage_total' => (int) ($performance['locations_count'] ?? 0),
                'aria_label' => $total === 0
                    ? __('No Google review distribution available yet.')
                    : __('Current Google review distribution: :distribution.', [
                        'distribution' => collect($rows)
                            ->map(fn (array $row): string => $row['star'].' stars '.number_format((float) $row['percent'], 1).' percent')
                            ->implode(', '),
                    ]),
            ];
        });
    }

    /**
     * All-locations table + collapsed per-location detail rows, ordered
     * attention-first using existing signals (no new location score).
     *
     * @param  array<int, int>  $locationIds
     * @return array<int, array<string, mixed>>
     */
    public function locations(Tenant $tenant, User $user, array $locationIds, string $period): array
    {
        return $this->remember('locations', [$tenant->id, $user->id, $period, $locationIds], function () use ($tenant, $user, $locationIds, $period): array {
            $performance = $this->performance($tenant, $locationIds, $period);
            $managerLocations = collect($this->managerBrief($tenant, $user)['locations'] ?? [])
                ->keyBy('id');
            $managerAttention = $this->managerAttentionByLocation($tenant, $user);
            $staleBefore = CarbonImmutable::now()->subDays(7);

            // Customer-visible links must use the canonical route key (uuid),
            // never the numeric database id.
            $locationRouteKeys = Location::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('id', $locationIds)
                ->get()
                ->keyBy('id')
                ->map(fn (Location $location): string => $location->getRouteKey());

            $rows = collect($performance['locations'] ?? [])
                ->map(function (array $row) use ($managerLocations, $managerAttention, $staleBefore, $tenant, $locationRouteKeys): array {
                    $lastSync = $row['last_profile_sync_at'] ?? null;
                    $lastSyncAt = $lastSync === null ? null : CarbonImmutable::instance($lastSync);
                    $healthy = (bool) ($managerLocations->get($row['location_id'])['healthy'] ?? false);
                    $managerKnown = $managerLocations->has($row['location_id']);
                    $stars = $row['star_counts'] ?? [];
                    $total = (int) ($row['total_reviews'] ?? 0);
                    $monitoringIssue = $lastSyncAt === null || $lastSyncAt->lt($staleBefore);

                    $status = match (true) {
                        ($managerAttention[$row['location_id']]['level'] ?? null) === 'action_required' => 'action_required',
                        $monitoringIssue => 'monitoring_issue',
                        ($managerAttention[$row['location_id']]['level'] ?? null) === 'needs_attention',
                        $managerKnown && ! $healthy => 'needs_attention',
                        default => 'healthy',
                    };

                    $statusMeta = match ($status) {
                        'action_required' => ['label' => __('Action required'), 'tone' => 'danger', 'rank' => 0],
                        'monitoring_issue' => ['label' => __('Monitoring issue'), 'tone' => 'warning', 'rank' => 1],
                        'needs_attention' => ['label' => __('Needs attention'), 'tone' => 'warning', 'rank' => 2],
                        default => ['label' => __('Healthy'), 'tone' => 'positive', 'rank' => 3],
                    };

                    return [
                        'location_id' => (int) $row['location_id'],
                        'name' => (string) $row['location_name'],
                        'city' => $row['city'],
                        'rating' => $row['current_rating'],
                        'rating_change' => $row['rating_change'],
                        'rating_change_direction' => $this->movementDirection($row['rating_change'], materialAt: 0.005),
                        'rating_change_semantic' => $this->movementSemantic($row['rating_change'], materialAt: 0.05),
                        'total_reviews' => $row['total_reviews'],
                        'review_growth_absolute' => $row['review_growth_absolute'],
                        'new_reviews' => (int) ($row['reviews_in_period'] ?? 0),
                        'review_growth_percent' => $row['review_growth_percent'],
                        'review_growth_direction' => $this->movementDirection($row['review_growth_percent'], materialAt: 0.05),
                        'review_growth_semantic' => $this->movementSemantic($row['review_growth_percent'], materialAt: 0.05),
                        'low_star_reviews' => (int) ($row['low_star_in_period'] ?? 0),
                        'status' => $status,
                        'status_label' => $statusMeta['label'],
                        'status_tone' => $statusMeta['tone'],
                        'attention_rank' => $statusMeta['rank'],
                        'last_profile_sync_at' => $lastSync,
                        'monitored' => $lastSyncAt !== null,
                        'unanswered_reviews' => (int) ($row['unanswered_reviews'] ?? 0),
                        'pending_reply_drafts' => (int) ($row['pending_reply_drafts'] ?? 0),
                        'open_risk_alerts' => (int) ($row['open_risk_alerts'] ?? 0),
                        'replies_prepared' => (int) ($row['replies_prepared'] ?? 0),
                        'posts_prepared' => (int) ($row['posts_prepared'] ?? 0),
                        'posts_published' => (int) ($row['posts_published'] ?? 0),
                        'star_rows' => collect(range(5, 1))->map(function (int $star) use ($stars, $total): array {
                            $count = (int) ($stars[$star] ?? 0);

                            return [
                                'star' => $star,
                                'count' => $count,
                                'percent' => $total > 0 ? round(($count / $total) * 100, 1) : null,
                            ];
                        })->values()->all(),
                        'url' => $locationRouteKeys->has((int) $row['location_id'])
                            ? LocationResource::getUrl('view', ['record' => $locationRouteKeys->get((int) $row['location_id'])], true, 'dashboard', tenant: $tenant)
                            : LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
                    ];
                })
                ->sortBy([
                    ['attention_rank', 'asc'],
                    ['low_star_reviews', 'desc'],
                    ['name', 'asc'],
                ])
                ->values()
                ->all();

            return $rows;
        });
    }

    private function movementDirection(float|int|null $value, float $materialAt): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = (float) $value;

        return match (true) {
            $value >= $materialAt => 'up',
            $value <= -$materialAt => 'down',
            default => 'flat',
        };
    }

    private function movementSemantic(float|int|null $value, float $materialAt): string
    {
        if ($value === null) {
            return 'neutral';
        }

        $value = (float) $value;

        return match (true) {
            $value >= $materialAt => 'positive',
            $value <= -$materialAt => 'warning',
            default => 'neutral',
        };
    }

    /**
     * High-value work Greplio prepared during the selected period.
     *
     * @param  array<int, int>  $locationIds
     * @return array{period_label: string, items: array<int, array<string, mixed>>, has_items: bool, summary_url: string}
     */
    public function valueBlock(Tenant $tenant, User $user, array $locationIds, string $period): array
    {
        $facts = $this->facts($tenant, $user, $locationIds, $period);
        $prepared = $facts['prepared'] ?? [];

        $candidates = [
            ['key' => 'reply_drafts', 'label' => __('Replies prepared'), 'line_label' => __('replies prepared'), 'link' => 'reviews'],
            ['key' => 'google_post_drafts', 'label' => __('Google posts prepared'), 'line_label' => __('Google posts prepared'), 'link' => 'google_posts'],
            ['key' => 'google_posts_published', 'label' => __('Posts published'), 'line_label' => __('posts published'), 'link' => 'google_posts'],
            ['key' => 'issues_resolved', 'label' => __('Issues resolved'), 'line_label' => __('issues resolved'), 'link' => 'growth_and_issues'],
            ['key' => 'tasks_completed', 'label' => __('Actions completed'), 'line_label' => __('actions completed'), 'link' => 'staff_tasks'],
        ];

        $items = [];

        foreach ($candidates as $candidate) {
            $count = (int) ($prepared[$candidate['key']] ?? 0);

            if ($count <= 0) {
                continue;
            }

            $items[] = [
                'key' => $candidate['key'],
                'label' => $candidate['label'],
                'line_label' => $candidate['line_label'],
                'value' => $count,
                'url' => $this->link($candidate['link'], $tenant),
            ];
        }

        return [
            'period_label' => $this->periodLabel($period),
            'items' => array_slice($items, 0, 4),
            'has_items' => $items !== [],
            'summary_url' => $this->summaryUrl($tenant),
        ];
    }

    /**
     * Locations needing attention, ordered from the canonical manager brief
     * (unhealthy locations first) and described with the manager's own
     * location-named findings. No second location-scoring algorithm.
     *
     * @param  array<int, int>  $locationIds
     * @return array{is_single_location: bool, rows: array<int, array<string, mixed>>, signals: array<int, array<string, mixed>>, has_rows: bool, view_all_url: string}
     */
    public function attention(Tenant $tenant, User $user, array $locationIds, string $period): array
    {
        $brief = $this->managerBrief($tenant, $user);
        $facts = $this->facts($tenant, $user, $locationIds, $period);
        $performance = $this->performance($tenant, $locationIds, $period);
        $singleLocation = (bool) ($facts['single_location'] ?? false);
        $rowsByName = [];

        $locations = collect($performance['locations'] ?? [])
            ->keyBy('location_id');

        foreach ($this->managerAttentionByLocation($tenant, $user) as $locationId => $attention) {
            $performanceRow = $locations->get($locationId);

            if ($performanceRow === null) {
                continue;
            }

            $reason = $attention['reason'] !== ''
                ? ['text' => $attention['reason'], 'tone' => $attention['tone'], 'link' => $attention['link']]
                : $this->attentionReason($performanceRow);

            if ($reason === null) {
                continue;
            }

            $rowsByName[$locationId] = [
                'location_id' => $locationId,
                'location_name' => $performanceRow['location_name'],
                'city' => $performanceRow['city'],
                'reason' => $reason['text'],
                'tone' => $reason['tone'],
                'url' => $this->link($reason['link'], $tenant, $performanceRow),
            ];
        }

        $rows = array_slice(array_values($rowsByName), 0, 3);

        return [
            'is_single_location' => $singleLocation,
            'rows' => $singleLocation ? [] : $rows,
            'signals' => $singleLocation ? $this->singleLocationSignals($brief, $facts, $tenant) : [],
            'has_rows' => $singleLocation ? false : $rows !== [],
            'view_all_url' => $this->allLocationsUrl($tenant),
        ];
    }

    /**
     * Canonical per-location manager attention evidence. The attention block
     * and the All Locations status column both read this map, so a location
     * can never be "Healthy" in one place and "Action required" in another.
     *
     * @return array<int, array{level: string, reason: string, tone: string, link: string}>
     */
    private function managerAttentionByLocation(Tenant $tenant, User $user): array
    {
        $brief = $this->managerBrief($tenant, $user);
        $named = collect($brief['locations'] ?? [])
            ->mapWithKeys(fn (array $row): array => [(int) $row['id'] => (string) $row['name']])
            ->sortByDesc(fn (string $name): int => mb_strlen($name));
        $map = [];

        foreach (($brief['found'] ?? []) as $item) {
            $text = (string) ($item['text'] ?? '');

            if ($text === '') {
                continue;
            }

            $locationId = $named->keys()->first(
                fn (int $id): bool => mb_stripos($text, (string) $named->get($id)) !== false,
            );

            if ($locationId === null) {
                continue;
            }

            $level = ($item['key'] ?? null) === 'reviews_decision' ? 'action_required' : 'needs_attention';

            // Keep the strongest evidence for a location: a decision-grade
            // finding must not be downgraded by a later softer finding.
            if (($map[$locationId]['level'] ?? null) === 'action_required') {
                continue;
            }

            $map[$locationId] = [
                'level' => $level,
                'reason' => $text,
                'tone' => ($item['tone'] ?? null) === 'danger' ? 'danger' : 'warning',
                'link' => $this->foundLinkKey((string) ($item['key'] ?? 'reviews')),
            ];
        }

        foreach (($brief['locations'] ?? []) as $locationRow) {
            $locationId = (int) $locationRow['id'];

            if (($locationRow['healthy'] ?? true) === true || isset($map[$locationId])) {
                continue;
            }

            $map[$locationId] = [
                'level' => 'needs_attention',
                'reason' => '',
                'tone' => 'warning',
                'link' => 'reviews',
            ];
        }

        return $map;
    }

    private function ratingContext(?float $ratingChange, string $periodLabel): string
    {
        if ($ratingChange === null) {
            return __('No earlier rating to compare yet');
        }

        if (abs($ratingChange) < 0.005) {
            return __('No change in :period', ['period' => strtolower($periodLabel)]);
        }

        return __(':change in :period', [
            'change' => ($ratingChange > 0 ? '+' : '').number_format($ratingChange, 2, '.', ''),
            'period' => strtolower($periodLabel),
        ]);
    }

    private function reviewGrowthContext(?float $growth, string $periodLabel): string
    {
        if ($growth === null) {
            return __('No earlier total to compare · :period', ['period' => strtolower($periodLabel)]);
        }

        if (abs($growth) < 0.05) {
            return __('No change in total reviews · :period', ['period' => strtolower($periodLabel)]);
        }

        return __(':change% · :period', [
            'change' => ($growth > 0 ? '+' : '').number_format($growth, 1, '.', ''),
            'period' => strtolower($periodLabel),
        ]);
    }

    private function lowStarContext(int $lowStar, int $newReviews, string $periodLabel): string
    {
        if ($newReviews <= 0) {
            return __('1–2★ · :period', ['period' => strtolower($periodLabel)]);
        }

        return __(':percent% of observed reviews · :period', [
            'percent' => (int) round(($lowStar / $newReviews) * 100),
            'period' => strtolower($periodLabel),
        ]);
    }

    /**
     * @param  array<int, array{title: string, detail: string, link: string}>  $actions
     * @return array<int, array<string, string>>
     */
    private function secondaryActions(array $actions, Tenant $tenant): array
    {
        return collect(array_slice($actions, 1, 2))
            ->map(fn (array $item): array => [
                'label' => $item['title'],
                'url' => $this->link($item['link'], $tenant),
            ])
            ->filter(fn (array $item): bool => $item['label'] !== '')
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{text: string, tone: string, link: string}|null
     */
    private function attentionReason(array $row): ?array
    {
        if ((int) $row['unanswered_reviews'] > 0) {
            return [
                'text' => trans_choice(
                    '{1} :count review still needs a reply|[2,*] :count reviews still need replies',
                    (int) $row['unanswered_reviews'],
                    ['count' => (int) $row['unanswered_reviews']],
                ),
                'tone' => 'warning',
                'link' => 'reviews',
            ];
        }

        if ((int) $row['open_risk_alerts'] > 0) {
            return [
                'text' => trans_choice(
                    '{1} open review alert|[2,*] :count open review alerts',
                    (int) $row['open_risk_alerts'],
                    ['count' => (int) $row['open_risk_alerts']],
                ),
                'tone' => 'danger',
                'link' => 'risk_alerts',
            ];
        }

        if ((int) $row['pending_reply_drafts'] > 0) {
            return [
                'text' => trans_choice(
                    '{1} reply is waiting for your approval|[2,*] :count replies are waiting for your approval',
                    (int) $row['pending_reply_drafts'],
                    ['count' => (int) $row['pending_reply_drafts']],
                ),
                'tone' => 'warning',
                'link' => 'reviews',
            ];
        }

        return null;
    }

    /**
     * Single-location tenants get the same canonical manager signals without
     * portfolio wording: what needs you, plus what changed in the period.
     *
     * @param  array<string, mixed>  $brief
     * @param  array<string, mixed>  $facts
     * @return array<int, array<string, mixed>>
     */
    private function singleLocationSignals(array $brief, array $facts, Tenant $tenant): array
    {
        $signals = [];

        foreach (array_slice($this->canonicalActions($brief), 0, 2) as $item) {
            $signals[] = [
                'text' => $item['title'],
                'url' => $this->link($item['link'], $tenant),
            ];
        }

        if ((int) ($facts['changes']['important_new_reviews'] ?? 0) > 0) {
            $signals[] = [
                'text' => trans_choice(
                    '{1} low-star or sensitive review arrived :period|[2,*] :count low-star or sensitive reviews arrived :period',
                    (int) $facts['changes']['important_new_reviews'],
                    [
                        'count' => (int) $facts['changes']['important_new_reviews'],
                        'period' => strtolower($this->periodLabelFromFacts($facts)),
                    ],
                ),
                'url' => $this->link('reviews', $tenant),
            ];
        }

        return array_slice($signals, 0, 3);
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function periodLabelFromFacts(array $facts): string
    {
        $start = $facts['period_start'] ?? null;
        $end = $facts['period_end'] ?? null;

        return is_string($start) && is_string($end)
            ? __('last :count days', ['count' => CarbonImmutable::parse($start)->diffInDays(CarbonImmutable::parse($end)) + 1])
            : __('recently');
    }

    /**
     * @param  array<string, mixed>  $locationRow
     */
    private function link(string $key, Tenant $tenant, array $locationRow = []): string
    {
        $managerLink = GreplioManagerWidget::linkUrlFor($key, $tenant);

        if ($managerLink !== null) {
            return $managerLink;
        }

        $locationId = $locationRow['location_id'] ?? null;

        return match ($key) {
            'monthly_review' => $this->monthlyReviewUrl($tenant) ?? $this->summaryUrl($tenant),
            'customer_summary' => $this->summaryUrl($tenant),
            'hq' => $this->locationComparisonUrl($tenant),
            'overview' => $this->detailedAnalyticsUrl($tenant),
            'locations', 'add_location' => $locationId !== null
                ? LocationResource::getUrl('view', ['record' => $locationId], true, 'dashboard', tenant: $tenant)
                : $this->allLocationsUrl($tenant),
            default => $this->allLocationsUrl($tenant),
        };
    }
}
