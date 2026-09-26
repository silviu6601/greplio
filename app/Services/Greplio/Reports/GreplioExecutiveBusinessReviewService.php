<?php

namespace App\Services\Greplio\Reports;

use App\Constants\CustomerIssueStatus;
use App\Constants\GreplioAlertType;
use App\Constants\LocationStatus;
use App\Constants\ReportLocationScope;
use App\Constants\ReportPeriodType;
use App\Models\CustomerIssue;
use App\Models\GoogleProfileHealthIssue;
use App\Models\Location;
use App\Models\ManagerActivityEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Dashboard\DashboardOrchestrationService;
use App\Services\Greplio\GreplioAlertService;
use App\Services\Greplio\GreplioDashboardMetricsService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Step 43 — the Executive Business Review.
 *
 * One deterministic contract layered over existing canonical truth. It never
 * recomputes a business metric of its own: the portfolio snapshot comes from
 * GreplioDashboardMetricsService, the period facts and per-location rows from
 * the canonical ReportTruthPacketBuilder, the human-attention sections from the
 * canonical DashboardOrchestrationService briefing, and "what Greplio handled"
 * from the Step 42 manager activity log. Zero AI, zero provider calls.
 *
 * Period identity (tenant, kind, period_start, period_end, scope) makes a
 * generated review immutable historical evidence: the same closed period is
 * never rewritten.
 */
class GreplioExecutiveBusinessReviewService
{
    public const KIND = ReportPeriodType::EXECUTIVE_REVIEW;

    public const VERSION = 'step43:v1';

    /** 30 days is the primary executive review. */
    public const WINDOW_MONTH = '30d';

    public const WINDOW_WEEK = '7d';

    public const WINDOWS = [self::WINDOW_MONTH, self::WINDOW_WEEK];

    private const MAX_NEEDS_YOU = 5;

    private const MAX_READY = 5;

    private const MAX_WATCHING = 4;

    private const MAX_FOCUS = 3;

    private const MAX_CHANGES = 12;

    public function __construct(
        private readonly ReportTruthPacketBuilder $packets,
        private readonly GreplioDashboardMetricsService $metrics,
        private readonly DashboardOrchestrationService $dashboard,
    ) {}

    /**
     * @return array{start: CarbonImmutable, end: CarbonImmutable, label: string, timezone: string}
     */
    public function periodFor(Tenant $tenant, string $window, ?CarbonImmutable $now = null): array
    {
        $now = $now ?? CarbonImmutable::now();
        $timezone = $this->timezoneFor($tenant);
        $localNow = $now->setTimezone($timezone);

        if ($window === self::WINDOW_WEEK) {
            $start = $localNow->startOfWeek(CarbonInterface::MONDAY)->subWeek();
            $end = $start->endOfWeek(CarbonInterface::SUNDAY)->endOfDay();
            $label = __(':start – :end', [
                'start' => $start->format('M j'),
                'end' => $end->format('M j, Y'),
            ]);

            return ['start' => $start, 'end' => $end, 'label' => $label, 'timezone' => $timezone];
        }

        $start = $localNow->startOfMonth()->subMonthNoOverflow();
        $end = $start->endOfMonth()->endOfDay();

        return ['start' => $start, 'end' => $end, 'label' => $start->format('F Y'), 'timezone' => $timezone];
    }

    /**
     * Generate (or return the already-finalized) review for the closed period.
     *
     * @return array{status: string, review: WeeklyReport|null, facts: array<string, mixed>, notification_created: bool, ai_calls: int}
     */
    public function generate(
        Tenant $tenant,
        string $window = self::WINDOW_MONTH,
        ?User $user = null,
        ?CarbonImmutable $now = null,
        bool $force = false,
        bool $notify = true,
    ): array {
        $window = in_array($window, self::WINDOWS, true) ? $window : self::WINDOW_MONTH;
        $now = $now ?? CarbonImmutable::now();
        $user = $user ?? $this->representativeUser($tenant);
        $locationIds = $this->locationIds($tenant);
        $period = $this->periodFor($tenant, $window, $now);

        $existing = $this->reviewForPeriod($tenant, $period['start'], $period['end']);

        if ($existing instanceof WeeklyReport && ! $force) {
            // Historical evidence: a finalized review is returned untouched.
            return [
                'status' => 'unchanged',
                'review' => $existing,
                'facts' => is_array($existing->facts) ? $existing->facts : [],
                'notification_created' => false,
                'ai_calls' => 0,
            ];
        }

        $facts = $this->factsFor($tenant, $user, $locationIds, $period, $window, $now);
        $fingerprint = $this->fingerprint($facts);

        $values = [
            'period_end' => $period['end']->toDateString(),
            'location_scope' => ReportLocationScope::ALL,
            'location_ids' => null,
            'location_scope_key' => ReportLocationScope::ALL,
            'summary_text' => implode("\n", $facts['executive_summary']),
            'metrics' => $this->metricsSnapshot($facts),
            'facts' => $facts,
            'recommended_actions' => $facts['focus_next'],
            'generated_at' => $now,
            'material_fingerprint' => $fingerprint,
            'lifecycle_window' => $window,
            'status' => 'current',
            'ai_used' => false,
            'ai_model' => null,
        ];

        $key = [
            'tenant_id' => $tenant->id,
            'period_type' => self::KIND,
            'period_start' => $period['start']->toDateString(),
        ];

        if ($existing instanceof WeeklyReport) {
            $existing->forceFill($values)->save();
            $review = $existing;
        } else {
            $review = WeeklyReport::query()->create(array_merge($key, $values));
        }

        $notificationCreated = false;
        if ($notify && ! (bool) $tenant->is_demo) {
            $notificationCreated = $this->notifyReady($tenant, $review, $window, $fingerprint);
        }

        return [
            'status' => $existing instanceof WeeklyReport ? 'regenerated' : 'created',
            'review' => $review,
            'facts' => $facts,
            'notification_created' => $notificationCreated,
            'ai_calls' => 0,
        ];
    }

    public function currentReview(Tenant $tenant, ?string $window = null): ?WeeklyReport
    {
        return WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', self::KIND)
            ->when($window !== null, fn ($query) => $query->where('lifecycle_window', $window))
            ->orderByDesc('period_end')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return Collection<int, WeeklyReport>
     */
    public function historyFor(Tenant $tenant, int $limit = 24): Collection
    {
        return WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', self::KIND)
            ->orderByDesc('period_start')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Deterministic fact bundle. Everything traces to a persisted canonical row.
     *
     * @param  array{start: CarbonImmutable, end: CarbonImmutable, label: string, timezone: string}  $period
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function factsFor(
        Tenant $tenant,
        ?User $user,
        array $locationIds,
        array $period,
        string $window,
        CarbonImmutable $now,
    ): array {
        $start = $period['start'];
        $end = $period['end'];
        $utcStart = $start->setTimezone('UTC');
        $utcEnd = $end->setTimezone('UTC');
        $periodType = $window === self::WINDOW_WEEK ? 'weekly' : 'monthly';

        $packet = $this->packets->build($tenant, $utcStart, $utcEnd, $locationIds, $periodType);
        $stats = $this->metrics->metricsForTenant($tenant, $locationIds, null, $utcStart, $utcEnd)['stats'] ?? [];
        $brief = $this->dashboard->brief($tenant, $user, null, $window === self::WINDOW_WEEK ? 7 : 30);

        $handled = $this->handledFacts($tenant, $locationIds, $utcStart, $utcEnd);
        $changes = $this->changeFacts($tenant, $packet, $locationIds, $utcStart, $utcEnd, $period, $window);
        $locations = $this->locationComparison($packet, $brief, $locationIds);
        $needsYou = $this->attentionItems($brief['needs_you'] ?? [], self::MAX_NEEDS_YOU);
        $ready = $this->attentionItems($brief['ready_for_you'] ?? [], self::MAX_READY);
        $watching = $this->attentionItems($brief['watching'] ?? [], self::MAX_WATCHING);

        /*
         * Truth rule: without a canonical official profile measurement there is
         * no rating and no review total — never a fabricated zero.
         */
        $hasOfficialMeasurement = ($stats['canonical_average_rating'] ?? null) !== null;

        $portfolio = [
            'average_rating' => $hasOfficialMeasurement ? $stats['canonical_average_rating'] : null,
            'total_reviews' => $hasOfficialMeasurement ? ($stats['canonical_total_reviews'] ?? null) : null,
            'new_reviews_period' => $packet['reviews']['new_reviews_period'] ?? null,
            'locations_monitored' => (int) ($packet['greplio_work']['locations_monitored'] ?? count($locationIds)),
            'locations_total' => count($locationIds),
            'open_customer_issues' => $stats['open_customer_issues'] ?? null,
            'profile_issues' => $this->openProfileIssues($tenant, $locationIds),
            'needs_you' => count($brief['needs_you'] ?? []),
            'ready_for_you' => count($brief['ready_for_you'] ?? []),
            'pending_reply_drafts' => $stats['pending_reply_drafts'] ?? null,
            'reportable_reviews' => $stats['reportable_reviews'] ?? null,
        ];

        $facts = [
            'contract' => 'greplio-executive-business-review:'.self::VERSION,
            'version' => self::VERSION,
            'window' => $window,
            'window_label' => $window === self::WINDOW_WEEK ? __('Last 7 days') : __('Last 30 days'),
            'period' => [
                'start' => $start->toDateString(),
                'end' => $end->toDateString(),
                'label' => $period['label'],
                'timezone' => $period['timezone'],
                'previous_start' => $packet['period']['previous_start'] ?? null,
                'previous_end' => $packet['period']['previous_end'] ?? null,
            ],
            'generated_at' => $now->toDateTimeString(),
            'sample_data' => (bool) $tenant->is_demo,
            'location_count' => count($locationIds),
            'portfolio_snapshot' => $portfolio,
            'executive_summary' => [],
            'what_changed' => $changes,
            'greplio_handled' => $handled,
            'needs_you' => $needsYou,
            'ready_for_you' => $ready,
            'watching' => $watching,
            'location_comparison' => $locations,
            'focus_next' => [],
            'evidence_sources' => [
                'portfolio_snapshot' => 'business_profile_snapshots (latest) + dashboard metrics service',
                'period_facts' => 'greplio-report-truth-packet:v1 (reviews, profile snapshots, customer issues)',
                'greplio_handled' => 'manager_activity_entries (Step 42 factual work log)',
                'attention' => 'DashboardOrchestrationService::brief (canonical owner + state)',
                'focus_next' => 'canonical NEEDS_YOU items with their existing action URL',
                'causality' => 'not_claimed',
            ],
        ];

        $facts['focus_next'] = $this->focusNext($needsYou, $ready, $locations);
        $facts['executive_summary'] = $this->summaryLines($tenant, $facts);

        return $facts;
    }

    public function fingerprint(array $facts): string
    {
        $material = [
            'contract' => $facts['contract'] ?? null,
            'period' => $facts['period'] ?? [],
            'portfolio_snapshot' => $facts['portfolio_snapshot'] ?? [],
            'what_changed' => $facts['what_changed'] ?? [],
            'greplio_handled' => $facts['greplio_handled']['totals'] ?? [],
            'needs_you' => array_map(fn (array $item): string => (string) ($item['what'] ?? ''), $facts['needs_you'] ?? []),
            'ready_for_you' => array_map(fn (array $item): string => (string) ($item['what'] ?? ''), $facts['ready_for_you'] ?? []),
            'focus_next' => array_map(fn (array $item): string => (string) ($item['what'] ?? ''), $facts['focus_next'] ?? []),
        ];

        return hash('sha256', json_encode($material, JSON_UNESCAPED_UNICODE));
    }

    /**
     * The stored row is the report: rendering never recomputes or refreshes.
     *
     * @return array<string, mixed>
     */
    public function viewModelFor(WeeklyReport $report): array
    {
        $facts = $this->factsOf($report);

        return [
            'kind' => 'executive_business_review',
            'meta' => [
                'report_id' => (int) $report->id,
                'type_label' => __('Business review'),
                'origin' => ReportPeriodCanonicalizer::ORIGIN_EXECUTIVE_REVIEW,
                'origin_label' => __('Automatic'),
                'canonical' => true,
                'scope_label' => __('All locations'),
                'generated_at' => $report->generated_at !== null
                    ? CarbonImmutable::instance($report->generated_at)->toIso8601String()
                    : null,
                'window_label' => $facts['window_label'] ?? null,
                'material_fingerprint' => (string) $report->material_fingerprint,
            ],
            'tenant_name' => (string) ($report->tenant?->name ?? ''),
            'period' => $facts['period'] ?? [
                'start' => CarbonImmutable::instance($report->period_start)->toDateString(),
                'end' => CarbonImmutable::instance($report->period_end)->toDateString(),
                'label' => CarbonImmutable::instance($report->period_start)->format('F Y'),
            ],
            'executive_summary' => $facts['executive_summary'] ?? [],
            'portfolio_snapshot' => $facts['portfolio_snapshot'] ?? [],
            'what_changed' => $facts['what_changed'] ?? [],
            'greplio_handled' => $facts['greplio_handled'] ?? ['totals' => [], 'categories' => [], 'locations' => []],
            'needs_you' => $facts['needs_you'] ?? [],
            'ready_for_you' => $facts['ready_for_you'] ?? [],
            'watching' => $facts['watching'] ?? [],
            'location_comparison' => $facts['location_comparison'] ?? [],
            'focus_next' => $facts['focus_next'] ?? [],
            'evidence_sources' => $facts['evidence_sources'] ?? [],
        ];
    }

    /**
     * The stored facts snapshot, always shaped as a string-keyed array.
     *
     * @return array<string, mixed>
     */
    public function factsOf(WeeklyReport $report): array
    {
        $facts = $report->facts;

        return is_array($facts) ? $facts : [];
    }

    public function timezoneFor(Tenant $tenant): string
    {
        $tenantTimezone = $tenant->getAttribute('timezone');
        if (is_string($tenantTimezone) && trim($tenantTimezone) !== '') {
            return $tenantTimezone;
        }

        $locationTimezone = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereNotNull('timezone')
            ->where('timezone', '!=', '')
            ->orderBy('id')
            ->value('timezone');

        if (is_string($locationTimezone) && trim($locationTimezone) !== '') {
            return $locationTimezone;
        }

        return (string) config('app.timezone', 'UTC');
    }

    private function reviewForPeriod(Tenant $tenant, CarbonImmutable $start, CarbonImmutable $end): ?WeeklyReport
    {
        return WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', self::KIND)
            ->whereDate('period_start', $start->toDateString())
            ->whereDate('period_end', $end->toDateString())
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return array<int, int>
     */
    private function locationIds(Tenant $tenant): array
    {
        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', LocationStatus::ACTIVE)
            ->orderBy('name')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function representativeUser(Tenant $tenant): ?User
    {
        $ownerId = $tenant->getAttribute('operations_default_owner_user_id');

        if (is_numeric($ownerId)) {
            $owner = User::query()->find((int) $ownerId);
            if ($owner instanceof User && $owner->canAccessTenant($tenant)) {
                return $owner;
            }
        }

        foreach ($tenant->users()->where('is_blocked', false)->orderBy('users.id')->get() as $candidate) {
            if ($candidate instanceof User && $candidate->canAccessTenant($tenant)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function handledFacts(Tenant $tenant, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $entries = ManagerActivityEntry::query()
            ->with('location:id,name')
            ->where('tenant_id', $tenant->id)
            /*
             * Manager activity is often tenant-scoped (location_id null) because
             * the canonical manager works portfolio-wide. It still belongs to
             * this portfolio, so it is included alongside location-scoped rows.
             */
            ->when($locationIds !== [], fn ($query) => $query->where(function ($query) use ($locationIds): void {
                $query->whereIn('location_id', $locationIds)->orWhereNull('location_id');
            }))
            ->whereBetween('occurred_at', [$start, $end])
            ->orderBy('occurred_at')
            ->get();

        $categories = [];
        foreach ($entries->groupBy('activity_type') as $type => $rows) {
            $categories[] = [
                'activity_type' => (string) $type,
                'manager' => (string) ($rows->first()->canonical_manager ?? 'Greplio'),
                'count' => $rows->count(),
                'latest_at' => $rows->max(fn (ManagerActivityEntry $row): ?string => $row->occurred_at !== null
                    ? Carbon::parse((string) $row->occurred_at)->toIso8601String()
                    : null),
                'example' => (string) ($rows->last()->display_summary ?? ''),
            ];
        }

        usort($categories, fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        $locations = [];
        foreach ($entries->groupBy('location_id') as $locationId => $rows) {
            $locations[] = [
                'location_id' => $locationId === '' ? null : (int) $locationId,
                'location_name' => (string) ($rows->first()->location?->name ?? __('All locations')),
                'count' => $rows->count(),
            ];
        }
        usort($locations, fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return [
            'total' => $entries->count(),
            'totals' => $categories,
            'categories' => $categories,
            'locations' => $locations,
            'source' => 'manager_activity_entries',
            'samples' => $entries
                ->sortByDesc('occurred_at')
                ->take(8)
                ->map(fn (ManagerActivityEntry $row): array => [
                    'summary' => (string) $row->display_summary,
                    'manager' => (string) $row->canonical_manager,
                    'location' => $row->location?->name,
                    'occurred_at' => $row->occurred_at !== null
                        ? Carbon::parse((string) $row->occurred_at)->toIso8601String()
                        : null,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Period changes, each with explicit CURRENT / PREVIOUS states and a source.
     * A delta is only shown when a defensible previous value exists.
     *
     * @param  array<string, mixed>  $packet
     * @param  array<int, int>  $locationIds
     * @param  array{start: CarbonImmutable, end: CarbonImmutable, label: string, timezone: string}  $period
     * @return array<int, array<string, mixed>>
     */
    private function changeFacts(
        Tenant $tenant,
        array $packet,
        array $locationIds,
        CarbonImmutable $start,
        CarbonImmutable $end,
        array $period,
        string $window,
    ): array {
        $changes = [];
        $reviews = $packet['reviews'];

        $changes[] = [
            'what_changed' => __('New reviews monitored'),
            'location' => __('All locations'),
            'current_state' => (string) ($reviews['new_reviews_period'] ?? 0),
            'previous_state' => isset($reviews['new_reviews_previous_period'])
                ? (string) $reviews['new_reviews_previous_period']
                : null,
            'period' => $period['label'],
            'source' => __('Synced review activity (reviews.reviewed_at)'),
            'kind' => 'period_change',
        ];

        foreach ($packet['profile']['rating_changed_locations'] ?? [] as $row) {
            $changes[] = [
                'what_changed' => __('Official Google rating changed'),
                'location' => (string) $row['location_name'],
                'current_state' => number_format((float) $row['to'], 2),
                'previous_state' => number_format((float) $row['from'], 2),
                'period' => $period['label'],
                'source' => __('Google profile snapshots (latest two)'),
                'kind' => 'period_change',
            ];
        }

        foreach ($packet['profile']['review_count_changed_locations'] ?? [] as $row) {
            $changes[] = [
                'what_changed' => __('Official Google review count changed'),
                'location' => (string) $row['location_name'],
                'current_state' => (string) $row['to'],
                'previous_state' => (string) $row['from'],
                'period' => $period['label'],
                'source' => __('Google profile snapshots (latest two)'),
                'kind' => 'period_change',
            ];
        }

        $issuesOpened = CustomerIssue::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereBetween('created_at', [$start, $end])
            ->count();
        $issuesResolved = CustomerIssue::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('status', CustomerIssueStatus::RESOLVED)
            ->whereBetween('resolved_at', [$start, $end])
            ->count();

        if ($issuesOpened > 0) {
            $changes[] = [
                'what_changed' => __('Customer problems opened'),
                'location' => __('All locations'),
                'current_state' => (string) $issuesOpened,
                'previous_state' => null,
                'period' => $period['label'],
                'source' => __('Customer Issues (customer_issues.created_at)'),
                'kind' => 'period_change',
            ];
        }

        if ($issuesResolved > 0) {
            $changes[] = [
                'what_changed' => __('Customer problems resolved'),
                'location' => __('All locations'),
                'current_state' => (string) $issuesResolved,
                'previous_state' => null,
                'period' => $period['label'],
                'source' => __('Customer Issues (customer_issues.resolved_at)'),
                'kind' => 'period_change',
            ];
        }

        $profileResolved = GoogleProfileHealthIssue::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereNotNull('verified_fixed_at')
            ->whereBetween('verified_fixed_at', [$start, $end])
            ->count();
        if ($profileResolved > 0) {
            $changes[] = [
                'what_changed' => __('Google profile problems verified fixed'),
                'location' => __('All locations'),
                'current_state' => (string) $profileResolved,
                'previous_state' => null,
                'period' => $period['label'],
                'source' => __('GoogleProfileHealthIssue.verified_fixed_at'),
                'kind' => 'period_change',
            ];
        }

        foreach ($packet['outcomes']['observed'] ?? [] as $key => $value) {
            if (! is_numeric($value) || (int) $value <= 0) {
                continue;
            }

            $changes[] = [
                'what_changed' => (string) str((string) $key)->headline()->replace('_', ' '),
                'location' => __('All locations'),
                'current_state' => (string) $value,
                'previous_state' => null,
                'period' => $period['label'],
                'source' => __('Canonical report outcome observations'),
                'kind' => 'period_change',
            ];
        }

        return array_slice($changes, 0, self::MAX_CHANGES);
    }

    /**
     * @param  array<int, array<string, mixed>>  $needsYou
     * @param  array<int, array<string, mixed>>  $ready
     * @param  array<int, array<string, mixed>>  $locations
     * @return array<int, array<string, mixed>>
     */
    private function focusNext(array $needsYou, array $ready, array $locations): array
    {
        $focus = [];

        foreach (array_merge($needsYou, $ready) as $item) {
            if (count($focus) >= self::MAX_FOCUS) {
                break;
            }

            $focus[] = [
                'what' => (string) ($item['what'] ?? ''),
                'area' => (string) ($item['area'] ?? ''),
                'location' => (string) ($item['location'] ?? __('All locations')),
                'why' => (string) ($item['why'] ?? ''),
                'action_label' => (string) ($item['action_label'] ?? __('Open')),
                'action_url' => $item['action_url'] ?? null,
                'state' => (string) ($item['state'] ?? DashboardOrchestrationService::STATE_NEEDS_YOU),
                'source' => (string) ($item['source'] ?? 'dashboard brief'),
            ];
        }

        if ($focus === [] && $locations !== []) {
            // Nothing actionable: point at the location with the most open
            // problems, using its own canonical row (no invented advice).
            $top = collect($locations)->sortByDesc('open_customer_issues')->first();
            if (is_array($top) && (int) ($top['open_customer_issues'] ?? 0) > 0) {
                $focus[] = [
                    'what' => __('Review open customer problems'),
                    'area' => __('Customer Issues'),
                    'location' => (string) $top['location_name'],
                    'why' => __('This location has the most open customer problems in the portfolio.'),
                    'action_label' => __('Open Customer Issues'),
                    'action_url' => $top['issues_url'] ?? null,
                    'state' => DashboardOrchestrationService::STATE_NEEDS_YOU,
                    'source' => 'customer_issues',
                ];
            }
        }

        return $focus;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function attentionItems(array $items, int $limit): array
    {
        return collect($items)
            ->take($limit)
            ->map(fn (array $item): array => [
                'what' => (string) ($item['title'] ?? ''),
                'area' => (string) ($item['canonical_owner'] ?? $item['source_manager'] ?? ''),
                'location' => (string) ($item['location_name'] ?? __('All locations')),
                'why' => (string) ($item['reason'] ?? ''),
                'action_label' => (string) ($item['cta_label'] ?? __('Open')),
                'action_url' => $item['cta_url'] ?? null,
                'state' => (string) ($item['customer_state'] ?? DashboardOrchestrationService::STATE_NEEDS_YOU),
                'source' => 'dashboard_brief',
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $brief
     * @param  array<int, int>  $locationIds
     * @return array<int, array<string, mixed>>
     */
    private function locationComparison(array $packet, array $brief, array $locationIds): array
    {
        $profiles = collect($packet['profile']['locations'] ?? [])->keyBy('location_id');
        $attention = collect(array_merge(
            $brief['needs_you'] ?? [],
            $brief['ready_for_you'] ?? [],
            $brief['watching'] ?? [],
        ));

        $openIssues = CustomerIssue::query()
            ->whereIn('location_id', $locationIds)
            ->whereNotIn('status', [CustomerIssueStatus::RESOLVED, CustomerIssueStatus::DISMISSED])
            ->selectRaw('location_id, count(*) as aggregate')
            ->groupBy('location_id')
            ->pluck('aggregate', 'location_id');

        $openProfileIssues = GoogleProfileHealthIssue::query()
            ->whereIn('location_id', $locationIds)
            ->whereNull('verified_fixed_at')
            ->selectRaw('location_id, count(*) as aggregate')
            ->groupBy('location_id')
            ->pluck('aggregate', 'location_id');

        $rows = [];
        foreach ($packet['locations'] ?? [] as $row) {
            $locationId = (int) $row['location_id'];
            $profile = $profiles->get($locationId, []);
            $locationItems = $attention->filter(fn (array $item): bool => (int) ($item['location_id'] ?? 0) === $locationId);

            $rows[] = [
                'location_id' => $locationId,
                'location_name' => (string) $row['location_name'],
                'rating' => $profile['rating'] ?? null,
                'total_reviews' => $profile['total_reviews'] ?? null,
                'new_reviews_period' => (int) ($row['new_reviews_period'] ?? 0),
                'new_reviews_previous_period' => (int) ($row['new_reviews_previous_period'] ?? 0),
                'open_customer_issues' => (int) ($openIssues[$locationId] ?? 0),
                'profile_issues' => (int) ($openProfileIssues[$locationId] ?? 0),
                'needs_attention_count' => $locationItems
                    ->filter(fn (array $item): bool => ($item['customer_state'] ?? '') === DashboardOrchestrationService::STATE_NEEDS_YOU)
                    ->count(),
                'ready_count' => $locationItems
                    ->filter(fn (array $item): bool => ($item['customer_state'] ?? '') === DashboardOrchestrationService::STATE_READY_FOR_YOU)
                    ->count(),
                'status' => (string) ($row['status'] ?? 'NO_ACTION'),
                'reason' => $row['reason'] ?? null,
            ];
        }

        return $rows;
    }

    private function openProfileIssues(Tenant $tenant, array $locationIds): int
    {
        return GoogleProfileHealthIssue::query()
            ->where('tenant_id', $tenant->id)
            ->when($locationIds !== [], fn ($query) => $query->whereIn('location_id', $locationIds))
            ->whereNull('verified_fixed_at')
            ->count();
    }

    /**
     * @return array<int, string>
     */
    private function summaryLines(Tenant $tenant, array $facts): array
    {
        $portfolio = $facts['portfolio_snapshot'];
        $lines = [];

        $lines[] = trans_choice(
            'This period across :count location|This period across :count locations',
            (int) $facts['location_count'],
            ['count' => (int) $facts['location_count']],
        );

        if ($portfolio['average_rating'] !== null && $portfolio['total_reviews'] !== null) {
            $lines[] = __('Official Google rating :rating across :reviews reviews', [
                'rating' => number_format((float) $portfolio['average_rating'], 2),
                'reviews' => number_format((int) $portfolio['total_reviews']),
            ]);
        }

        $lines[] = trans_choice(
            ':count new review was monitored|:count new reviews were monitored',
            (int) $portfolio['new_reviews_period'],
            ['count' => (int) $portfolio['new_reviews_period']],
        );

        if ((int) $portfolio['open_customer_issues'] > 0) {
            $lines[] = trans_choice(
                ':count customer problem is open|:count customer problems are open',
                (int) $portfolio['open_customer_issues'],
                ['count' => (int) $portfolio['open_customer_issues']],
            );
        }

        if ((int) $portfolio['profile_issues'] > 0) {
            $lines[] = trans_choice(
                ':count profile issue needs attention|:count profile issues need attention',
                (int) $portfolio['profile_issues'],
                ['count' => (int) $portfolio['profile_issues']],
            );
        }

        if ((int) $portfolio['ready_for_you'] > 0) {
            $lines[] = trans_choice(
                ':count item is ready for you|:count items are ready for you',
                (int) $portfolio['ready_for_you'],
                ['count' => (int) $portfolio['ready_for_you']],
            );
        }

        $handled = (int) ($facts['greplio_handled']['total'] ?? 0);
        $lines[] = $handled > 0
            ? trans_choice(
                'Greplio completed :count background management action|Greplio completed :count background management actions',
                $handled,
                ['count' => $handled],
            )
            : __('Greplio recorded no background management actions in this period.');

        return $lines;
    }

    /**
     * Compact persisted metrics block (the stored report's `metrics` column).
     *
     * @return array<string, mixed>
     */
    private function metricsSnapshot(array $facts): array
    {
        return [
            'window' => $facts['window'],
            'period_start' => $facts['period']['start'] ?? null,
            'period_end' => $facts['period']['end'] ?? null,
            'portfolio' => $facts['portfolio_snapshot'],
            'handled_total' => $facts['greplio_handled']['total'] ?? 0,
            'changes' => count($facts['what_changed'] ?? []),
            'needs_you' => count($facts['needs_you'] ?? []),
            'ready_for_you' => count($facts['ready_for_you'] ?? []),
            'location_count' => $facts['location_count'] ?? 0,
        ];
    }

    private function notifyReady(Tenant $tenant, WeeklyReport $review, string $window, string $fingerprint): bool
    {
        $alertKey = 'executive-review:'.$tenant->id.':'.$window.':'.$review->period_start.':'.$fingerprint;

        $alert = app(GreplioAlertService::class)->createAlert(
            $tenant,
            null,
            GreplioAlertType::MONTHLY_REPORT,
            $alertKey,
            [
                'title' => __('Your business review is ready'),
                'message' => $window === self::WINDOW_WEEK
                    ? __('A short review of the past week is waiting for you.')
                    : __('Your monthly business review is waiting for you.'),
                'metadata' => [
                    'weekly_report_id' => (int) $review->id,
                    'period_type' => self::KIND,
                    'window' => $window,
                    'material_fingerprint' => $fingerprint,
                ],
            ],
        );

        return (bool) $alert->wasRecentlyCreated;
    }
}
