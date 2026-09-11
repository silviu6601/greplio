<?php

namespace App\Services\Greplio\CustomerSuccess;

use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertType;
use App\Constants\GreplioCapability;
use App\Constants\ReportLocationScope;
use App\Constants\ReportPeriodType;
use App\Constants\ReviewReplyDraftStatus;
use App\Models\BusinessIssue;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationVisibilitySnapshot;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\AlertNotificationDispatcherService;
use App\Services\Greplio\Billing\GreplioEntitlementService;
use App\Services\Greplio\GreplioAlertService;
use App\Services\Greplio\GreplioManagerBriefService;
use App\Services\Greplio\Outcomes\GreplioOutcomeIntelligenceService;
use App\Services\Greplio\Portfolio\GreplioNeedsYouService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Step 22A — canonical persisted customer-success summaries.
 *
 * One canonical WEEKLY GREPLIO BRIEF per tenant/week and one FIRST MONTH WITH
 * GREPLIO summary per tenant, persisted as weekly_reports rows with a
 * deterministic material fingerprint. Safe internal work happens on schedule
 * (no page renders, no logins). Optional bounded AI prose is NOT used in V1:
 * summary copy is deterministic customer language built only from persisted
 * facts, so unchanged facts cost 0 AI calls and 0 notifications.
 */
class GreplioCustomerSummaryService
{
    public const KIND_WEEKLY = ReportPeriodType::CUSTOMER_WEEKLY;

    public const KIND_FIRST_MONTH = ReportPeriodType::FIRST_MONTH;

    public const FIRST_MONTH_DAYS = 30;

    /**
     * @param  array<int, int>  $locationIds
     */
    public function generateWeeklyBrief(
        Tenant $tenant,
        ?User $user = null,
        ?CarbonImmutable $now = null,
        bool $notify = true,
        ?array $locationIds = null,
    ): array {
        $now = $now ?? CarbonImmutable::now();
        $user = $user ?? $this->representativeUser($tenant);
        $locationIds = $locationIds ?? $this->locationIds($tenant, $user);
        $lifecycle = app(GreplioCustomerLifecycleService::class)->stateFor($tenant, $now);

        if (! $lifecycle['available'] || $lifecycle['went_live_at'] === null) {
            return ['status' => 'skipped', 'reason' => 'no_go_live_timestamp', 'brief' => null, 'ai_calls' => 0, 'notification_created' => false];
        }

        [$start, $end] = $this->weeklyPeriod($tenant, $now, $lifecycle);
        $facts = $this->factsFor($tenant, $user, $locationIds, $start, $end, $now, $lifecycle['window'], false);

        return $this->persistSummary($tenant, self::KIND_WEEKLY, $start, $end, $facts, $lifecycle['window'], $notify);
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    public function generateFirstMonthSummary(
        Tenant $tenant,
        ?User $user = null,
        ?CarbonImmutable $now = null,
        bool $notify = true,
        ?array $locationIds = null,
    ): array {
        $now = $now ?? CarbonImmutable::now();
        $user = $user ?? $this->representativeUser($tenant);
        $locationIds = $locationIds ?? $this->locationIds($tenant, $user);
        $lifecycle = app(GreplioCustomerLifecycleService::class)->stateFor($tenant, $now);

        if (! $lifecycle['available'] || $lifecycle['went_live_at'] === null || ($lifecycle['age_days'] ?? 0) < self::FIRST_MONTH_DAYS) {
            return ['status' => 'skipped', 'reason' => 'first_month_not_due', 'brief' => null, 'ai_calls' => 0, 'notification_created' => false];
        }

        $wentLive = CarbonImmutable::parse($lifecycle['went_live_at']);
        $start = $wentLive->startOfDay();
        $end = $wentLive->addDays(self::FIRST_MONTH_DAYS)->endOfDay();
        $facts = $this->factsFor($tenant, $user, $locationIds, $start, $end, $now, 'DAY_15_30', true);

        return $this->persistSummary($tenant, self::KIND_FIRST_MONTH, $start, $end, $facts, 'DAY_15_30', $notify);
    }

    /**
     * @return array<string, mixed>
     */
    public function factsFor(
        Tenant $tenant,
        ?User $user,
        array $locationIds,
        CarbonImmutable $periodStart,
        CarbonImmutable $periodEnd,
        CarbonImmutable $now,
        ?string $window = null,
        bool $firstMonth = false,
    ): array {
        $entitlements = app(GreplioEntitlementService::class);
        $sections = [];
        $locationCount = count($locationIds);

        $changes = [];
        $reviewsQuery = Review::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereBetween('created_at', [$periodStart, $periodEnd]);
        $newReviews = (clone $reviewsQuery)->count();
        $importantNewReviews = (clone $reviewsQuery)
            ->where(function (Builder $query): void {
                $query->where('rating', '<=', 2)->orWhere('is_risky', true);
            })
            ->count();
        $unansweredNew = (clone $reviewsQuery)->where('is_answered', false)->count();

        $replyDrafts = ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereBetween('created_at', [$periodStart, $periodEnd]);
        $repliesPrepared = (clone $replyDrafts)->count();
        $repliesCompleted = (clone $replyDrafts)
            ->where('status', ReviewReplyDraftStatus::APPROVED)
            ->whereBetween('approved_at', [$periodStart, $periodEnd])
            ->count();

        $posts = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('suggestion_type', 'google_post')
            ->whereBetween('created_at', [$periodStart, $periodEnd]);
        $postsPrepared = (clone $posts)->whereIn('publish_status', [
            'draft',
            'ready',
            'submitted',
            'waiting_for_google',
            'published',
            'needs_attention',
        ])->count();
        $postsPublished = (clone $posts)
            ->where('publish_status', 'published')
            ->whereNotNull('provider_confirmed_at')
            ->whereBetween('provider_confirmed_at', [$periodStart, $periodEnd])
            ->count();

        $issues = BusinessIssue::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds);
        $issuesFound = (clone $issues)->whereBetween('created_at', [$periodStart, $periodEnd])->count();
        $issuesResolved = (clone $issues)
            ->where('status', BusinessIssue::STATUS_RESOLVED)
            ->whereBetween('resolved_at', [$periodStart, $periodEnd])
            ->count();
        $issuesOpen = (clone $issues)->whereIn('status', [
            BusinessIssue::STATUS_OPEN,
            BusinessIssue::STATUS_ACTION_PREPARED,
            BusinessIssue::STATUS_ACTION_IN_PROGRESS,
            BusinessIssue::STATUS_MONITORING,
            BusinessIssue::STATUS_IMPROVING,
        ])->count();

        $tasks = ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds);
        $tasksCreated = (clone $tasks)->whereBetween('created_at', [$periodStart, $periodEnd])->count();
        $tasksCompleted = (clone $tasks)
            ->whereNotNull('completed_at')
            ->whereBetween('completed_at', [$periodStart, $periodEnd])
            ->count();

        $facts = [
            'period_start' => $periodStart->toDateString(),
            'period_end' => $periodEnd->toDateString(),
            'window' => $window,
            'first_month' => $firstMonth,
            'sample_data' => (bool) $tenant->is_demo,
            'location_count' => $locationCount,
            'single_location' => $locationCount === 1,
            'generated_at' => $now->toDateTimeString(),
            'changes' => [
                'new_reviews' => $newReviews,
                'important_new_reviews' => $importantNewReviews,
                'unanswered_new_reviews' => $unansweredNew,
            ],
            'prepared' => [
                'reply_drafts' => $repliesPrepared,
                'replies_completed' => $repliesCompleted,
                'google_post_drafts' => $postsPrepared,
                'google_posts_published' => $postsPublished,
                'issues_found' => $issuesFound,
                'issues_resolved' => $issuesResolved,
                'tasks_created' => $tasksCreated,
                'tasks_completed' => $tasksCompleted,
            ],
            'open_state' => [
                'issues_open' => $issuesOpen,
                'tasks_open' => ReputationTask::query()
                    ->where('tenant_id', $tenant->id)
                    ->whereIn('location_id', $locationIds)
                    ->whereIn('status', ['open', 'in_progress', 'overdue'])
                    ->count(),
            ],
        ];

        if ($entitlements->canUse($tenant, GreplioCapability::OUTCOME_INTELLIGENCE)) {
            $sections[] = 'outcomes';
            $outcomes = app(GreplioOutcomeIntelligenceService::class);
            $issues = $outcomes->issueStability($tenant, $locationIds, '90d')['issues'];
            $actions = $outcomes->actionOutcomes($tenant, $locationIds, '90d')['associations'];
            $facts['outcomes'] = [
                'resolved_stable' => collect($issues)
                    ->filter(fn (array $row): bool => in_array($row['stability_class'] ?? null, ['resolved_and_stable', 'recovered'], true))
                    ->count(),
                'improving' => collect($actions)
                    ->filter(fn (array $row): bool => in_array($row['outcome_state'] ?? null, ['improving', 'sustained_improvement'], true))
                    ->count(),
                'no_measurable_change' => collect($actions)
                    ->filter(fn (array $row): bool => ($row['outcome_state'] ?? null) === 'no_measurable_change')
                    ->count(),
                'causality' => 'not_claimed',
            ];
        }

        $needsYou = $user !== null ? app(GreplioNeedsYouService::class)->summaryFor($tenant, $user) : null;
        $facts['needs_you'] = [
            'priority_action' => $needsYou['priority']['action_type'] ?? null,
            'priority_title' => $needsYou['priority']['title'] ?? null,
            'secondary_count' => count($needsYou['secondary'] ?? []),
        ];

        $manager = $user !== null
            ? app(GreplioManagerBriefService::class)->briefFor($tenant, $user)
            : ['status' => 'unknown', 'metrics' => []];
        $facts['business_health'] = [
            'status' => $manager['status'] ?? 'unknown',
            'attention_locations' => (int) ($manager['metrics']['locations_needing_attention'] ?? 0),
            'profile_health_issues' => (int) ($manager['metrics']['profile_health_issues'] ?? 0),
        ];

        $operational = app(GreplioOperationalHealthService::class)->healthFor($tenant, $locationIds, $now);
        $facts['operational_health'] = [
            'attention_count' => collect($operational['operational'])
                ->filter(fn (array $row): bool => in_array($row['state'], ['attention', 'critical'], true))
                ->count(),
            'items' => array_slice($operational['operational'], 0, 4),
        ];

        if ($entitlements->canUse($tenant, GreplioCapability::LOCAL_VISIBILITY)) {
            $visibilitySnapshots = LocationVisibilitySnapshot::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->whereBetween('created_at', [$periodStart, $periodEnd])
                ->count();
            if ($visibilitySnapshots > 0) {
                $sections[] = 'visibility';
                $facts['visibility'] = [
                    'observations' => $visibilitySnapshots,
                    'measured' => true,
                ];
            }
        }

        $facts['sections'] = $sections;

        return $facts;
    }

    /**
     * Deterministic fingerprint over the material fact subset only.
     *
     * @param  array<string, mixed>  $facts
     */
    public function fingerprint(array $facts): string
    {
        $material = [
            'changes' => $facts['changes'] ?? [],
            'prepared' => $facts['prepared'] ?? [],
            'open_state' => $facts['open_state'] ?? [],
            'outcomes' => $facts['outcomes'] ?? [],
            'needs_you' => $facts['needs_you'] ?? [],
            'business_health' => $facts['business_health'] ?? [],
            'operational' => collect($facts['operational_health']['items'] ?? [])
                ->map(fn (array $row): array => ['type' => $row['type'], 'state' => $row['state']])
                ->all(),
            'visibility' => $facts['visibility'] ?? [],
            'location_count' => $facts['location_count'] ?? 0,
            'single_location' => $facts['single_location'] ?? false,
            'sample_data' => $facts['sample_data'] ?? false,
        ];

        return hash('sha256', json_encode($material));
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array{status: string, brief: WeeklyReport, notification_created: bool, ai_calls: int}
     */
    private function persistSummary(
        Tenant $tenant,
        string $kind,
        CarbonImmutable $periodStart,
        CarbonImmutable $periodEnd,
        array $facts,
        string $window,
        bool $notify,
    ): array {
        $fingerprint = $this->fingerprint($facts);
        // Step 22A: one canonical brief per tenant + period. The first-month
        // windows use a rolling week-to-date period_end, so period_end must
        // never be part of the brief identity or every daily run would create
        // a second brief for the same week.
        $key = [
            'tenant_id' => $tenant->id,
            'period_type' => $kind,
            'period_start' => $periodStart->toDateString(),
            'location_scope_key' => ReportLocationScope::ALL,
        ];
        $existing = $this->canonicalExistingSummary($key);
        $fingerprintChanged = $existing === null || $existing->material_fingerprint !== $fingerprint;

        if ($existing !== null && $existing->material_fingerprint === $fingerprint) {
            $this->refreshPeriodEnd($existing, $periodEnd);

            return ['status' => 'unchanged', 'brief' => $existing, 'notification_created' => false, 'ai_calls' => 0];
        }

        $summaryText = $this->summaryText($facts, $kind);
        $values = [
            'period_end' => $periodEnd->toDateString(),
            'location_scope' => ReportLocationScope::ALL,
            'location_ids' => null,
            'summary_text' => $summaryText,
            'metrics' => $facts,
            'facts' => $facts,
            'recommended_actions' => $this->recommendedActions($facts),
            'generated_at' => now(),
            'material_fingerprint' => $fingerprint,
            'lifecycle_window' => $window,
            'status' => 'current',
            'ai_used' => false,
            'ai_model' => null,
        ];

        if ($existing instanceof WeeklyReport) {
            $existing->forceFill($values)->save();
            $brief = $existing;
        } else {
            $brief = WeeklyReport::query()->create(array_merge($key, $values));
        }

        $notificationCreated = false;
        if ($notify && ! (bool) $tenant->is_demo && $fingerprintChanged) {
            $notificationCreated = $this->notifyBriefReady($tenant, $brief, $kind, $fingerprint);
        }

        return ['status' => $existing === null ? 'created' : 'updated', 'brief' => $brief, 'notification_created' => $notificationCreated, 'ai_calls' => 0];
    }

    /**
     * Keep the week-to-date window current without creating another brief or
     * emitting another notification.
     */
    private function refreshPeriodEnd(WeeklyReport $brief, CarbonImmutable $periodEnd): void
    {
        $endDate = $periodEnd->toDateString();

        if (CarbonImmutable::parse((string) $brief->period_end)->toDateString() === $endDate) {
            return;
        }

        $brief->forceFill(['period_end' => $endDate])->save();
    }

    /**
     * Resolve the single canonical brief for a tenant + period. Rows created
     * before the stable week identity existed are kept as history but marked
     * superseded so exactly one current brief keeps updating.
     *
     * @param  array<string, mixed>  $key
     */
    private function canonicalExistingSummary(array $key): ?WeeklyReport
    {
        $rows = WeeklyReport::query()
            ->where($key)
            ->orderByDesc('generated_at')
            ->orderByDesc('id')
            ->get();

        $staleIds = $rows
            ->skip(1)
            ->filter(fn (WeeklyReport $row): bool => $row->status !== 'superseded')
            ->pluck('id');

        if ($staleIds->isNotEmpty()) {
            WeeklyReport::query()->whereIn('id', $staleIds->all())->update(['status' => 'superseded']);
        }

        return $rows->first();
    }

    private function notifyBriefReady(Tenant $tenant, WeeklyReport $brief, string $kind, string $fingerprint): bool
    {
        $periodStart = CarbonImmutable::parse((string) $brief->period_start)->toDateString();
        $alertKey = 'customer-success:'.$kind.':'.$tenant->id.':'.$periodStart.':'.$fingerprint;
        $alert = app(GreplioAlertService::class)->createAlert(
            $tenant,
            null,
            GreplioAlertType::WEEKLY_REPORT,
            $alertKey,
            [
                'severity' => GreplioAlertSeverity::INFO,
                'title' => $kind === self::KIND_FIRST_MONTH ? 'Your first month with Greplio is ready' : 'Your weekly Greplio brief is ready',
                'message' => $kind === self::KIND_FIRST_MONTH
                    ? 'A summary of your first 30 days with Greplio is waiting for you.'
                    : 'A short summary of what changed, what Greplio prepared, and what needs you is waiting.',
                'metadata' => [
                    'weekly_report_id' => (int) $brief->id,
                    'period_type' => $kind,
                    'period_start' => $periodStart,
                    'material_fingerprint' => $fingerprint,
                ],
            ],
        );

        $dispatcher = app(AlertNotificationDispatcherService::class);
        $dispatched = 0;
        foreach ($tenant->users()->where('is_blocked', false)->get() as $user) {
            if ($user instanceof User && $user->canAccessTenant($tenant)) {
                $dispatched += count($dispatcher->dispatchAlert($alert, $user));
            }
        }

        return $dispatched > 0 || GreplioAlert::query()->whereKey($alert->id)->exists();
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function summaryText(array $facts, string $kind): string
    {
        $lines = [];
        $sample = (bool) ($facts['sample_data'] ?? false);
        $prefix = $kind === self::KIND_FIRST_MONTH ? 'First month with Greplio' : 'Weekly Greplio brief';
        $lines[] = ($sample ? 'Sample data: ' : '').$prefix.' — '.($facts['period_start'] ?? '').' to '.($facts['period_end'] ?? '');

        $changes = $facts['changes'] ?? [];
        if ((int) ($changes['new_reviews'] ?? 0) > 0) {
            $lines[] = sprintf('Found %d new review%s%s.', $changes['new_reviews'], $changes['new_reviews'] === 1 ? '' : 's', (int) ($changes['important_new_reviews'] ?? 0) > 0 ? sprintf(' (%d important)', $changes['important_new_reviews']) : '');
        }
        if ((int) ($changes['unanswered_new_reviews'] ?? 0) > 0) {
            $lines[] = sprintf('%d new review%s still need%s a reply.', $changes['unanswered_new_reviews'], $changes['unanswered_new_reviews'] === 1 ? '' : 's', $changes['unanswered_new_reviews'] === 1 ? 's' : '');
        }

        $prepared = $facts['prepared'] ?? [];
        $preparedBits = [];
        foreach ([
            'reply_drafts' => 'reply draft%s prepared',
            'google_post_drafts' => 'Google Post draft%s prepared',
            'issues_found' => 'issue%s found',
            'tasks_created' => 'action%s created',
        ] as $key => $format) {
            $count = (int) ($prepared[$key] ?? 0);
            if ($count > 0) {
                $preparedBits[] = sprintf($format, $count === 1 ? '' : 's');
            }
        }
        if ($preparedBits !== []) {
            $lines[] = 'Greplio prepared: '.implode(', ', $preparedBits).'.';
        }

        $doneBits = [];
        foreach ([
            'replies_completed' => 'reply%s approved',
            'google_posts_published' => 'Google Post%s published',
            'issues_resolved' => 'issue%s resolved',
            'tasks_completed' => 'action%s completed',
        ] as $key => $format) {
            $count = (int) ($prepared[$key] ?? 0);
            if ($count > 0) {
                $doneBits[] = sprintf($format, $count === 1 ? '' : 's');
            }
        }
        if ($doneBits !== []) {
            $lines[] = 'Completed: '.implode(', ', $doneBits).'.';
        }

        $needsYou = $facts['needs_you'] ?? [];
        if (filled($needsYou['priority_title'] ?? null)) {
            $lines[] = 'Needs you: '.$needsYou['priority_title'].'.';
        } elseif ((int) ($needsYou['secondary_count'] ?? 0) > 0) {
            $lines[] = sprintf('%d other item%s need%s your attention.', $needsYou['secondary_count'], $needsYou['secondary_count'] === 1 ? '' : 's', $needsYou['secondary_count'] === 1 ? 's' : '');
        }

        $outcomes = $facts['outcomes'] ?? [];
        if ((int) ($outcomes['resolved_stable'] ?? 0) > 0) {
            $lines[] = sprintf('%d issue%s resolved and stable after action — observed, not claimed as caused.', $outcomes['resolved_stable'], $outcomes['resolved_stable'] === 1 ? '' : 's');
        }

        $operational = $facts['operational_health'] ?? [];
        if ((int) ($operational['attention_count'] ?? 0) > 0) {
            $lines[] = 'Operational note: some Greplio background work needs attention (see monitoring status).';
        }

        if (count($lines) === 1) {
            $lines[] = $sample
                ? 'Sample data only — this shows how weekly summaries look.'
                : 'Nothing material changed in this period. Greplio keeps monitoring.';
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<int, array<string, string>>
     */
    private function recommendedActions(array $facts): array
    {
        $actions = [];
        $needsYou = $facts['needs_you'] ?? [];
        if (filled($needsYou['priority_title'] ?? null)) {
            $actions[] = ['title' => (string) $needsYou['priority_title'], 'kind' => 'needs_you'];
        }
        if ((int) ($facts['operational_health']['attention_count'] ?? 0) > 0) {
            $actions[] = ['title' => 'Check Greplio operational status', 'kind' => 'operational'];
        }
        if ($actions === []) {
            $actions[] = ['title' => 'Nothing needs you right now', 'kind' => 'monitor'];
        }

        return $actions;
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function weeklyPeriod(Tenant $tenant, CarbonImmutable $now, array $lifecycle): array
    {
        $wentLive = CarbonImmutable::parse($lifecycle['went_live_at'])->startOfDay();
        $ageDays = (int) $lifecycle['age_days'];

        if ($ageDays <= 30) {
            $weekIndex = max(0, intdiv(max(0, $ageDays - 1), 7));
            $start = $wentLive->addDays($weekIndex * 7)->startOfDay();
            $end = min($wentLive->addDays(($weekIndex + 1) * 7)->endOfDay(), $now->endOfDay());

            return [$start, $end];
        }

        $start = $now->startOfWeek()->startOfDay();
        $end = $now->endOfWeek()->endOfDay();

        return [$start, $end];
    }

    private function representativeUser(Tenant $tenant): ?User
    {
        $user = $tenant->users()
            ->where('is_blocked', false)
            ->orderByDesc('id')
            ->first();

        return $user instanceof User ? $user : null;
    }

    /**
     * @return array<int, int>
     */
    private function locationIds(Tenant $tenant, ?User $user): array
    {
        if ($user === null) {
            return Location::query()
                ->where('tenant_id', $tenant->id)
                ->pluck('id')
                ->map(fn (int|string $id): int => (int) $id)
                ->values()
                ->all();
        }

        return app(LocationAccessService::class)
            ->accessibleLocationIds($user, $tenant)
            ->map(fn (int|string $id): int => (int) $id)
            ->values()
            ->all();
    }
}
