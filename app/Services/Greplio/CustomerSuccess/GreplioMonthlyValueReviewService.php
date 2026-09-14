<?php

namespace App\Services\Greplio\CustomerSuccess;

use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertType;
use App\Constants\GreplioCapability;
use App\Constants\ReportLocationScope;
use App\Constants\ReportPeriodType;
use App\Constants\ReportScheduleCadence;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewSyncStatus;
use App\Models\BusinessIssue;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationVisibilitySnapshot;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\AlertNotificationDispatcherService;
use App\Services\Greplio\Billing\GreplioEntitlementService;
use App\Services\Greplio\GreplioAlertService;
use App\Services\Greplio\GreplioManagerBriefService;
use App\Services\Greplio\GreplioNextBestActionService;
use App\Services\Greplio\Outcomes\GreplioOutcomeIntelligenceService;
use App\Services\Greplio\Portfolio\GreplioNeedsYouService;
use App\Services\Greplio\Reports\ReportScheduleService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 23A — canonical executive monthly value review + renewal proof.
 *
 * One persisted, client-ready monthly review per tenant/month/scope, built
 * from a deterministic fact bundle over existing Greplio sources
 * (Step 22A summaries, Step 17A outcomes, Step 13A/11A managers, Step 5A
 * Next Best Action, reviews, profile health, Google Posts, Local Visibility
 * and the Step 22A operational health service). Deterministic V1: the whole
 * report is useful without AI, so generation costs zero AI calls and the
 * surface never generates anything on render.
 */
class GreplioMonthlyValueReviewService
{
    public const KIND = ReportPeriodType::MONTHLY_VALUE_REVIEW;

    public const HORIZON = '30d';

    /**
     * Month boundaries are the tenant-local calendar month. The tenant
     * timezone is taken from the tenant when present, otherwise from the
     * earliest active location, otherwise the application timezone.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: CarbonImmutable, 3: CarbonImmutable}
     *                                                                                               [localStart, localEnd, utcStart, utcEnd]
     */
    public function monthBounds(CarbonImmutable $reference, string $timezone): array
    {
        $local = $reference->setTimezone($timezone);
        $localStart = $local->startOfMonth()->startOfDay();
        $localEnd = $local->endOfMonth()->endOfDay();

        return [$localStart, $localEnd, $localStart->setTimezone('UTC'), $localEnd->setTimezone('UTC')];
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

    /**
     * Generate (or refresh) the review for the calendar month before $now.
     *
     * @return array{status: string, review: WeeklyReport|null, notification_created: bool, ai_calls: int}
     */
    public function generatePreviousMonth(
        Tenant $tenant,
        ?User $user = null,
        ?CarbonImmutable $now = null,
        bool $notify = true,
    ): array {
        $now = $now ?? CarbonImmutable::now();
        $timezone = $this->timezoneFor($tenant);
        $localNow = $now->setTimezone($timezone);

        return $this->generateForMonth($tenant, $localNow->startOfMonth()->subMonthNoOverflow(), $user, $now, $notify);
    }

    /**
     * @return array{status: string, review: WeeklyReport|null, notification_created: bool, ai_calls: int}
     */
    public function generateForMonth(
        Tenant $tenant,
        CarbonImmutable $monthReference,
        ?User $user = null,
        ?CarbonImmutable $now = null,
        bool $notify = true,
        ?array $locationIds = null,
    ): array {
        $now = $now ?? CarbonImmutable::now();
        $user = $user ?? $this->representativeUser($tenant);
        $locationIds = $locationIds ?? $this->locationIds($tenant, $user);
        $timezone = $this->timezoneFor($tenant);

        [$localStart, $localEnd, $utcStart, $utcEnd] = $this->monthBounds($monthReference, $timezone);

        $facts = $this->factsFor($tenant, $user, $locationIds, $localStart, $localEnd, $utcStart, $utcEnd, $now, $timezone);

        return $this->persistReview($tenant, $localStart, $localEnd, $facts, $notify);
    }

    /**
     * Deterministic fact bundle. The report is explainable without AI.
     *
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function factsFor(
        Tenant $tenant,
        ?User $user,
        array $locationIds,
        CarbonImmutable $localStart,
        CarbonImmutable $localEnd,
        CarbonImmutable $utcStart,
        CarbonImmutable $utcEnd,
        CarbonImmutable $now,
        string $timezone,
    ): array {
        $locationCount = count($locationIds);
        $periodDays = (int) $localStart->diffInDays($localEnd) + 1;

        $monitoring = $this->monitoringFacts($tenant, $locationIds, $utcStart, $utcEnd, $periodDays, $timezone, $now);
        $reputation = $this->reputationFacts($tenant, $locationIds, $utcStart, $utcEnd);
        $profileHealth = $this->profileHealthFacts($tenant, $locationIds, $utcStart, $utcEnd);
        $googlePosts = $this->googlePostFacts($tenant, $locationIds, $utcStart, $utcEnd);
        $issuesTasks = $this->issueTaskFacts($tenant, $locationIds, $utcStart, $utcEnd);

        $sections = ['monitoring', 'reputation', 'profile_health', 'google_posts', 'issues_tasks'];

        $entitlements = app(GreplioEntitlementService::class);

        $outcomes = null;
        if ($entitlements->canUse($tenant, GreplioCapability::OUTCOME_INTELLIGENCE)) {
            $outcomeService = app(GreplioOutcomeIntelligenceService::class);
            $outcomeNow = Carbon::instance($now);
            $stability = $outcomeService->issueStability($tenant, $locationIds, self::HORIZON, $outcomeNow)['issues'];
            $associations = $outcomeService->actionOutcomes($tenant, $locationIds, self::HORIZON, $outcomeNow)['associations'];

            $outcomes = [
                'horizon' => self::HORIZON,
                'resolved_stable' => collect($stability)
                    ->filter(fn (array $row): bool => in_array($row['stability_class'] ?? null, ['resolved_and_stable', 'recovered'], true))
                    ->count(),
                'improving' => collect($associations)
                    ->filter(fn (array $row): bool => in_array($row['outcome_state'] ?? null, ['improving', 'sustained_improvement'], true))
                    ->count(),
                'no_measurable_change' => collect($associations)
                    ->filter(fn (array $row): bool => ($row['outcome_state'] ?? null) === 'no_measurable_change')
                    ->count(),
                'worsening' => collect($stability)
                    ->filter(fn (array $row): bool => ($row['stability_class'] ?? null) === 'reopened')
                    ->count(),
                'follow_up_due' => collect($associations)
                    ->filter(fn (array $row): bool => in_array($row['outcome_state'] ?? null, ['follow_up_due', 'not_comparable'], true))
                    ->count(),
                'causality' => 'not_claimed',
            ];
            $sections[] = 'outcomes';
        }

        $visibility = null;
        if ($entitlements->canUse($tenant, GreplioCapability::LOCAL_VISIBILITY)) {
            $visibility = $this->visibilityFacts($tenant, $locationIds, $utcStart, $utcEnd);
            if (($visibility['observations'] ?? 0) > 0) {
                $sections[] = 'local_visibility';
            } else {
                $visibility = null;
            }
        }

        $needsYou = $user !== null ? app(GreplioNeedsYouService::class)->summaryFor($tenant, $user) : null;
        $nba = $user !== null ? app(GreplioNextBestActionService::class)->determineFor($tenant, $user) : null;
        $manager = $user !== null
            ? app(GreplioManagerBriefService::class)->briefFor($tenant, $user)
            : ['status' => 'unknown', 'metrics' => []];

        $operational = app(GreplioOperationalHealthService::class)->healthFor($tenant, $locationIds, $now);
        $operationalItems = collect($operational['operational'] ?? [])->values()->all();
        $operationalAttention = collect($operationalItems)
            ->filter(fn (array $row): bool => in_array($row['state'] ?? null, ['attention', 'critical'], true));

        $priority = $nba['winner'] ?? ($needsYou['priority'] ?? null);
        $runnerUp = $nba['runner_up'] ?? null;

        $facts = [
            'period_type' => self::KIND,
            'period_start' => $localStart->toDateString(),
            'period_end' => $localEnd->toDateString(),
            'period_label' => $localStart->format('F Y'),
            'timezone' => $timezone,
            'generated_at' => $now->toDateTimeString(),
            'sample_data' => (bool) $tenant->is_demo,
            'location_count' => $locationCount,
            'single_location' => $locationCount === 1,
            'monitoring' => $monitoring,
            'reputation' => $reputation,
            'profile_health' => $profileHealth,
            'google_posts' => $googlePosts,
            'issues_tasks' => $issuesTasks,
            'outcomes' => $outcomes,
            'local_visibility' => $visibility,
            'needs_you' => [
                'priority_title' => $priority['title'] ?? null,
                'priority_summary' => $priority['summary'] ?? null,
                'priority_link' => $priority['deep_link'] ?? null,
                'priority_needs_human' => (bool) ($priority['needs_human'] ?? false),
                'secondary_count' => count($needsYou['secondary'] ?? []),
                'secondary' => array_slice($needsYou['secondary'] ?? [], 0, 3),
            ],
            'business_health' => [
                'status' => $manager['status'] ?? 'unknown',
                'attention_locations' => (int) ($manager['metrics']['locations_needing_attention'] ?? 0),
                'profile_health_issues' => (int) ($manager['metrics']['profile_health_issues'] ?? 0),
            ],
            'operational_health' => [
                'attention_count' => $operationalAttention->count(),
                'critical_count' => $operationalAttention->where('state', 'critical')->count(),
                'interrupted' => (bool) $monitoring['interrupted'],
                'items' => array_slice($operationalItems, 0, 5),
            ],
            'next_month' => [
                'priority_title' => $priority['title'] ?? null,
                'priority_summary' => $priority['summary'] ?? null,
                'priority_link' => $priority['deep_link'] ?? null,
                'supporting' => $runnerUp === null ? [] : [[
                    'title' => $runnerUp['title'] ?? null,
                    'link' => $runnerUp['deep_link'] ?? null,
                ]],
            ],
            'sections' => $sections,
        ];

        $facts['executive_summary'] = $this->executiveSummary($facts);
        $facts['summary_text'] = $this->summaryText($facts);

        return $facts;
    }

    /**
     * Deterministic material fingerprint over the monthly fact subset.
     *
     * @param  array<string, mixed>  $facts
     */
    public function fingerprint(array $facts): string
    {
        $material = [
            'monitoring' => collect($facts['monitoring'] ?? [])
                ->except(['connection_detail', 'last_successful_sync_at'])
                ->all(),
            'reputation' => $facts['reputation'] ?? [],
            'profile_health' => $facts['profile_health'] ?? [],
            'google_posts' => $facts['google_posts'] ?? [],
            'issues_tasks' => $facts['issues_tasks'] ?? [],
            'outcomes' => $facts['outcomes'] ?? [],
            'local_visibility' => $facts['local_visibility'] ?? [],
            'needs_you' => [
                'priority_title' => $facts['needs_you']['priority_title'] ?? null,
                'secondary_count' => $facts['needs_you']['secondary_count'] ?? 0,
            ],
            'business_health' => $facts['business_health'] ?? [],
            'operational' => collect($facts['operational_health']['items'] ?? [])
                ->map(fn (array $row): array => ['type' => $row['type'] ?? null, 'state' => $row['state'] ?? null])
                ->all(),
            'next_month' => $facts['next_month']['priority_title'] ?? null,
        ];

        return hash('sha256', (string) json_encode($material));
    }

    public function currentReview(Tenant $tenant): ?WeeklyReport
    {
        return WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', self::KIND)
            ->where('status', 'current')
            ->orderByDesc('period_start')
            ->orderByDesc('generated_at')
            ->first();
    }

    /**
     * @return Collection<int, WeeklyReport>
     */
    public function historyFor(Tenant $tenant, int $limit = 12, ?User $user = null): Collection
    {
        $query = WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', self::KIND)
            ->where('status', 'current')
            ->orderByDesc('period_start');

        if ($user !== null) {
            $query->where(function (Builder $scoped) use ($user, $tenant): void {
                $scoped->where('location_scope_key', ReportLocationScope::ALL);

                if (! app(LocationAccessService::class)->canViewAllLocations($user, $tenant)) {
                    $scoped->whereRaw('1 = 0');
                }
            });
        }

        return $query->limit($limit)->get();
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array{status: string, review: WeeklyReport, notification_created: bool, ai_calls: int}
     */
    private function persistReview(
        Tenant $tenant,
        CarbonImmutable $localStart,
        CarbonImmutable $localEnd,
        array $facts,
        bool $notify,
    ): array {
        // Step 23A: one canonical review per tenant/month/scope. period_end is
        // never part of the identity so a re-run can never create a second
        // current review for the same month.
        $key = [
            'tenant_id' => $tenant->id,
            'period_type' => self::KIND,
            'period_start' => $localStart->toDateString(),
            'location_scope_key' => ReportLocationScope::ALL,
        ];

        $fingerprint = $this->fingerprint($facts);
        $existing = $this->canonicalExistingReview($key);
        $fingerprintChanged = $existing === null || $existing->material_fingerprint !== $fingerprint;

        if ($existing instanceof WeeklyReport && ! $fingerprintChanged) {
            return ['status' => 'unchanged', 'review' => $existing, 'notification_created' => false, 'ai_calls' => 0];
        }

        $values = [
            'period_end' => $localEnd->toDateString(),
            'location_scope' => ReportLocationScope::ALL,
            'location_ids' => null,
            'summary_text' => (string) ($facts['summary_text'] ?? ''),
            'metrics' => $facts,
            'facts' => $facts,
            'recommended_actions' => $this->recommendedActions($facts),
            'generated_at' => now(),
            'material_fingerprint' => $fingerprint,
            'lifecycle_window' => null,
            'status' => 'current',
            'ai_used' => false,
            'ai_model' => null,
        ];

        if ($existing instanceof WeeklyReport) {
            $existing->forceFill($values)->save();
            $review = $existing;
        } else {
            $review = WeeklyReport::query()->create(array_merge($key, $values));
        }

        $notificationCreated = false;
        if ($notify && ! (bool) $tenant->is_demo && $fingerprintChanged) {
            $notificationCreated = $this->notifyReviewReady($tenant, $review, $facts, $fingerprint);
        }

        return [
            'status' => $existing === null ? 'created' : 'updated',
            'review' => $review,
            'notification_created' => $notificationCreated,
            'ai_calls' => 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $key
     */
    private function canonicalExistingReview(array $key): ?WeeklyReport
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

    /**
     * @param  array<string, mixed>  $facts
     */
    private function notifyReviewReady(Tenant $tenant, WeeklyReport $review, array $facts, string $fingerprint): bool
    {
        // Step 24H.4.1 — generation still happens, but when the customer has
        // defined their own monthly automatic report, that schedule owns
        // delivery and the legacy monthly notification must not also go out.
        if (app(ReportScheduleService::class)
            ->hasEnabledOverlappingSchedule($tenant, ReportScheduleCadence::MONTHLY)) {
            return false;
        }

        $periodStart = (string) ($facts['period_start'] ?? '');
        $periodLabel = (string) ($facts['period_label'] ?? $periodStart);
        $alertKey = 'customer-success:monthly_value_review:'.$tenant->id.':'.$periodStart.':'.$fingerprint;

        $alert = app(GreplioAlertService::class)->createAlert(
            $tenant,
            null,
            GreplioAlertType::MONTHLY_REPORT,
            $alertKey,
            [
                'severity' => GreplioAlertSeverity::INFO,
                'title' => __('Your :period Greplio review is ready', ['period' => $periodLabel]),
                'message' => __('A factual summary of what Greplio watched, prepared and completed — and what needs you next.'),
                'metadata' => [
                    'weekly_report_id' => (int) $review->id,
                    'period_type' => self::KIND,
                    'period_label' => $periodLabel,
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
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function monitoringFacts(
        Tenant $tenant,
        array $locationIds,
        CarbonImmutable $utcStart,
        CarbonImmutable $utcEnd,
        int $periodDays,
        string $timezone,
        CarbonImmutable $now,
    ): array {
        $reviewRuns = ReviewSyncRun::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereBetween('finished_at', [$utcStart, $utcEnd]);

        $completedReviewRuns = (clone $reviewRuns)->where('status', ReviewSyncStatus::COMPLETED);
        $reviewSyncDays = $completedReviewRuns->get(['finished_at'])
            ->map(fn (ReviewSyncRun $run): string => CarbonImmutable::instance($run->finished_at)->setTimezone($timezone)->toDateString())
            ->unique()
            ->count();
        $reviewLocationsMonitored = $completedReviewRuns->distinct()->count('location_id');
        $failedSyncRuns = (clone $reviewRuns)->where('status', ReviewSyncStatus::FAILED)->count();
        $lastSuccessfulSyncAt = $completedReviewRuns->max('finished_at');

        $profileRuns = BusinessProfileSyncRun::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereBetween('finished_at', [$utcStart, $utcEnd]);
        $completedProfileRuns = (clone $profileRuns)->where('status', ReviewSyncStatus::COMPLETED);
        $profileSyncDays = $completedProfileRuns->get(['finished_at'])
            ->map(fn (BusinessProfileSyncRun $run): string => CarbonImmutable::instance($run->finished_at)->setTimezone($timezone)->toDateString())
            ->unique()
            ->count();
        $failedProfileSyncRuns = (clone $profileRuns)->where('status', ReviewSyncStatus::FAILED)->count();

        $coveredDays = max($reviewSyncDays, $profileSyncDays);
        $interruptionDays = max(0, $periodDays - $coveredDays);

        $connection = collect(app(GreplioOperationalHealthService::class)->healthFor($tenant, $locationIds, $now)['operational'] ?? [])
            ->firstWhere('type', 'google_connection');

        return [
            'period_days' => $periodDays,
            'locations_expected' => count($locationIds),
            'locations_monitored' => max($reviewLocationsMonitored, $completedProfileRuns->distinct()->count('location_id')),
            'review_sync_days' => $reviewSyncDays,
            'profile_sync_days' => $profileSyncDays,
            'covered_days' => $coveredDays,
            'interruption_days' => $interruptionDays,
            'interrupted' => $interruptionDays > 0,
            'failed_sync_runs' => $failedSyncRuns + $failedProfileSyncRuns,
            'last_successful_sync_at' => $lastSuccessfulSyncAt !== null ? (string) $lastSuccessfulSyncAt : null,
            'connection_state' => $connection['state'] ?? 'ok',
            'connection_label' => $connection['label'] ?? null,
            'connection_detail' => $connection['detail'] ?? null,
            'connection_action' => $connection['action'] ?? null,
        ];
    }

    /**
     * Owner-level Google metrics (GBP profile snapshots) remain canonical; the
     * monthly review never averages incomplete review rows.
     *
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function reputationFacts(Tenant $tenant, array $locationIds, CarbonImmutable $utcStart, CarbonImmutable $utcEnd): array
    {
        $reviews = Review::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereBetween('created_at', [$utcStart, $utcEnd]);

        $newReviews = (clone $reviews)->count();
        $importantReviews = (clone $reviews)
            ->where(function (Builder $query): void {
                $query->where('rating', '<=', 2)->orWhere('is_risky', true);
            })
            ->count();
        $awaitingReply = (clone $reviews)->where('is_answered', false)->count();

        $drafts = ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereBetween('created_at', [$utcStart, $utcEnd]);
        $repliesPrepared = (clone $drafts)->count();
        $repliesApproved = ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('status', ReviewReplyDraftStatus::APPROVED)
            ->whereBetween('approved_at', [$utcStart, $utcEnd])
            ->count();

        return [
            'owner_metrics' => $this->ownerMetrics($tenant, $locationIds, $utcStart, $utcEnd),
            'new_reviews' => $newReviews,
            'important_reviews' => $importantReviews,
            'awaiting_reply' => $awaitingReply,
            'replies_prepared' => $repliesPrepared,
            'replies_approved' => $repliesApproved,
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function ownerMetrics(Tenant $tenant, array $locationIds, CarbonImmutable $utcStart, CarbonImmutable $utcEnd): array
    {
        $startRows = [];
        $endRows = [];

        foreach ($locationIds as $locationId) {
            $base = BusinessProfileSnapshot::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $locationId)
                ->whereNotNull('synced_at');

            $end = (clone $base)->where('synced_at', '<=', $utcEnd)->orderByDesc('synced_at')->first();
            $start = (clone $base)->where('synced_at', '<=', $utcStart)->orderByDesc('synced_at')->first()
                ?? (clone $base)->whereBetween('synced_at', [$utcStart, $utcEnd])->orderBy('synced_at')->first();

            if ($end instanceof BusinessProfileSnapshot) {
                $endRows[] = $end;
            }

            if ($start instanceof BusinessProfileSnapshot) {
                $startRows[] = $start;
            }
        }

        return [
            'available' => $endRows !== [],
            'locations_with_metrics' => count($endRows),
            'rating_start' => $this->weightedRating($startRows),
            'rating_end' => $this->weightedRating($endRows),
            'review_count_start' => $this->reviewCount($startRows),
            'review_count_end' => $this->reviewCount($endRows),
        ];
    }

    /**
     * @param  array<int, BusinessProfileSnapshot>  $rows
     */
    private function weightedRating(array $rows): ?float
    {
        $weighted = 0.0;
        $weight = 0;

        foreach ($rows as $row) {
            $count = max(0, (int) $row->review_count);
            $rating = (float) $row->rating;
            if ($count === 0 || $rating <= 0) {
                continue;
            }

            $weighted += $rating * $count;
            $weight += $count;
        }

        return $weight > 0 ? round($weighted / $weight, 2) : null;
    }

    /**
     * @param  array<int, BusinessProfileSnapshot>  $rows
     */
    private function reviewCount(array $rows): ?int
    {
        if ($rows === []) {
            return null;
        }

        return array_sum(array_map(fn (BusinessProfileSnapshot $row): int => max(0, (int) $row->review_count), $rows));
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function profileHealthFacts(Tenant $tenant, array $locationIds, CarbonImmutable $utcStart, CarbonImmutable $utcEnd): array
    {
        $issues = BusinessIssue::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('issue_type', 'like', 'profile_%');

        $found = (clone $issues)->whereBetween('created_at', [$utcStart, $utcEnd])->count();
        $resolved = (clone $issues)
            ->where('status', BusinessIssue::STATUS_RESOLVED)
            ->whereBetween('resolved_at', [$utcStart, $utcEnd])
            ->count();
        $open = (clone $issues)->whereIn('status', [
            BusinessIssue::STATUS_OPEN,
            BusinessIssue::STATUS_ACTION_PREPARED,
            BusinessIssue::STATUS_ACTION_IN_PROGRESS,
            BusinessIssue::STATUS_MONITORING,
            BusinessIssue::STATUS_IMPROVING,
        ])->count();
        $current = (clone $issues)
            ->whereIn('status', [
                BusinessIssue::STATUS_OPEN,
                BusinessIssue::STATUS_ACTION_PREPARED,
                BusinessIssue::STATUS_ACTION_IN_PROGRESS,
            ])
            ->orderByDesc('id')
            ->first();

        return [
            'issues_found' => $found,
            'issues_resolved' => $resolved,
            'issues_open' => $open,
            'current_issue' => $current?->issue_type !== null
                ? str((string) $current->issue_type)->replace('_', ' ')->headline()->toString()
                : null,
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function googlePostFacts(Tenant $tenant, array $locationIds, CarbonImmutable $utcStart, CarbonImmutable $utcEnd): array
    {
        $posts = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('suggestion_type', 'google_post')
            ->whereBetween('created_at', [$utcStart, $utcEnd]);

        $prepared = (clone $posts)->whereIn('publish_status', [
            'draft',
            'ready',
            'submitted',
            'waiting_for_google',
            'published',
            'needs_attention',
        ])->count();
        $approved = (clone $posts)->whereIn('publish_status', [
            'ready',
            'submitted',
            'waiting_for_google',
            'published',
        ])->count();
        $published = (clone $posts)
            ->where('publish_status', 'published')
            ->whereNotNull('provider_confirmed_at')
            ->whereBetween('provider_confirmed_at', [$utcStart, $utcEnd])
            ->count();
        $failed = (clone $posts)->where('publish_status', 'failed_retryable')->count();
        $cancelled = (clone $posts)->where('publish_status', 'rejected')->count();

        return [
            'prepared' => $prepared,
            'approved' => $approved,
            'published' => $published,
            'failed' => $failed,
            'cancelled' => $cancelled,
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function issueTaskFacts(Tenant $tenant, array $locationIds, CarbonImmutable $utcStart, CarbonImmutable $utcEnd): array
    {
        $issues = BusinessIssue::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds);
        $tasks = ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds);

        return [
            'issues_found' => (clone $issues)->whereBetween('created_at', [$utcStart, $utcEnd])->count(),
            'issues_resolved' => (clone $issues)
                ->where('status', BusinessIssue::STATUS_RESOLVED)
                ->whereBetween('resolved_at', [$utcStart, $utcEnd])
                ->count(),
            'issues_open' => (clone $issues)->whereIn('status', [
                BusinessIssue::STATUS_OPEN,
                BusinessIssue::STATUS_ACTION_PREPARED,
                BusinessIssue::STATUS_ACTION_IN_PROGRESS,
                BusinessIssue::STATUS_MONITORING,
                BusinessIssue::STATUS_IMPROVING,
            ])->count(),
            'tasks_created' => (clone $tasks)->whereBetween('created_at', [$utcStart, $utcEnd])->count(),
            'tasks_completed' => (clone $tasks)->whereNotNull('completed_at')->whereBetween('completed_at', [$utcStart, $utcEnd])->count(),
            'tasks_open' => (clone $tasks)->whereIn('status', ['open', 'in_progress', 'overdue'])->count(),
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function visibilityFacts(Tenant $tenant, array $locationIds, CarbonImmutable $utcStart, CarbonImmutable $utcEnd): array
    {
        $snapshots = LocationVisibilitySnapshot::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereBetween('searched_at', [$utcStart, $utcEnd]);

        $observations = (clone $snapshots)->count();
        $gaps = (clone $snapshots)->where('target_found', false)->count();

        return [
            'observations' => $observations,
            'locations_covered' => (clone $snapshots)->distinct()->count('location_id'),
            'gaps_observed' => $gaps,
            'measured' => $observations > 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, array<int, string>>
     */
    private function executiveSummary(array $facts): array
    {
        $reputation = $facts['reputation'] ?? [];
        $profileHealth = $facts['profile_health'] ?? [];
        $posts = $facts['google_posts'] ?? [];
        $issuesTasks = $facts['issues_tasks'] ?? [];
        $outcomes = $facts['outcomes'] ?? [];
        $visibility = $facts['local_visibility'] ?? [];

        $found = [];
        if ((int) ($reputation['important_reviews'] ?? 0) > 0) {
            $found[] = $this->countPhrase((int) $reputation['important_reviews'], 'important review', 'important reviews').' found';
        }
        if ((int) ($profileHealth['issues_found'] ?? 0) > 0) {
            $found[] = $this->countPhrase((int) $profileHealth['issues_found'], 'profile issue', 'profile issues').' found';
        }
        if ((int) ($issuesTasks['issues_found'] ?? 0) > 0) {
            $found[] = $this->countPhrase((int) $issuesTasks['issues_found'], 'business issue', 'business issues').' detected';
        }
        if ($visibility !== null && (int) ($visibility['gaps_observed'] ?? 0) > 0) {
            $found[] = $this->countPhrase((int) $visibility['gaps_observed'], 'local visibility gap', 'local visibility gaps').' observed';
        }

        $prepared = [];
        if ((int) ($reputation['replies_prepared'] ?? 0) > 0) {
            $prepared[] = $this->countPhrase((int) $reputation['replies_prepared'], 'reply draft', 'reply drafts').' prepared';
        }
        if ((int) ($posts['prepared'] ?? 0) > 0) {
            $prepared[] = $this->countPhrase((int) $posts['prepared'], 'Google Post draft', 'Google Post drafts').' prepared';
        }
        if ((int) ($issuesTasks['tasks_created'] ?? 0) > 0) {
            $prepared[] = $this->countPhrase((int) $issuesTasks['tasks_created'], 'action', 'actions').' prepared';
        }

        $completed = [];
        if ((int) ($reputation['replies_approved'] ?? 0) > 0) {
            $completed[] = $this->countPhrase((int) $reputation['replies_approved'], 'review reply', 'review replies').' approved';
        }
        if ((int) ($profileHealth['issues_resolved'] ?? 0) > 0) {
            $completed[] = $this->countPhrase((int) $profileHealth['issues_resolved'], 'profile issue', 'profile issues').' resolved';
        }
        if ((int) ($posts['published'] ?? 0) > 0) {
            $completed[] = $this->countPhrase((int) $posts['published'], 'Google Post', 'Google Posts').' published';
        }
        if ((int) ($issuesTasks['tasks_completed'] ?? 0) > 0) {
            $completed[] = $this->countPhrase((int) $issuesTasks['tasks_completed'], 'action', 'actions').' completed';
        }

        $needsAttention = [];
        if (filled($facts['needs_you']['priority_title'] ?? null)) {
            $needsAttention[] = (string) $facts['needs_you']['priority_title'];
        }
        if ((int) ($facts['operational_health']['attention_count'] ?? 0) > 0) {
            $needsAttention[] = 'Greplio operational attention required';
        }

        return [
            'found' => $found,
            'prepared' => $prepared,
            'completed' => $completed,
            'outcomes' => (int) ($outcomes['resolved_stable'] ?? 0) > 0
                ? [$this->countPhrase((int) $outcomes['resolved_stable'], 'issue', 'issues').' resolved and stable after action (observed, not claimed as caused)']
                : [],
            'needs_attention' => $needsAttention,
            'next' => array_filter([$facts['next_month']['priority_title'] ?? null]),
        ];
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function summaryText(array $facts): string
    {
        $lines = [];
        $sample = (bool) ($facts['sample_data'] ?? false);
        $lines[] = ($sample ? 'Sample data: ' : '').'Monthly Greplio value review — '.($facts['period_label'] ?? '').' ('.($facts['period_start'] ?? '').' to '.($facts['period_end'] ?? '').').';

        $monitoring = $facts['monitoring'] ?? [];
        $lines[] = $this->coverageStatement($monitoring);

        $executive = $facts['executive_summary'] ?? [];
        if (($executive['found'] ?? []) !== []) {
            $lines[] = 'What Greplio found: '.implode('; ', $executive['found']).'.';
        }
        if (($executive['prepared'] ?? []) !== []) {
            $lines[] = 'What Greplio prepared: '.implode('; ', $executive['prepared']).'.';
        }
        if (($executive['completed'] ?? []) !== []) {
            $lines[] = 'Your team completed: '.implode('; ', $executive['completed']).'.';
        }
        foreach ($executive['outcomes'] ?? [] as $outcome) {
            $lines[] = 'Observed: '.$outcome.'.';
        }
        if (($executive['needs_attention'] ?? []) !== []) {
            $lines[] = 'Needs attention: '.implode('; ', $executive['needs_attention']).'.';
        }
        $next = $executive['next'] ?? [];
        if ($next !== []) {
            $lines[] = 'Next month: '.implode('; ', $next).'.';
        }

        if (count($lines) <= 2) {
            $lines[] = $sample
                ? 'Sample data only — this is how a monthly value review looks.'
                : 'Nothing material changed this month. Greplio keeps monitoring.';
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $monitoring
     */
    public function coverageStatement(array $monitoring): string
    {
        $covered = (int) ($monitoring['covered_days'] ?? 0);
        $periodDays = max(1, (int) ($monitoring['period_days'] ?? 0));
        $interruption = (int) ($monitoring['interruption_days'] ?? 0);

        if ($interruption > 0) {
            return sprintf(
                'Monitoring coverage: interrupted for %d of %d day(s); confirmed monitoring on %d day(s). %s',
                $interruption,
                $periodDays,
                $covered,
                (string) ($monitoring['connection_detail'] ?? '')
            );
        }

        return sprintf('Monitoring coverage: confirmed monitoring on %d of %d day(s).', $covered, $periodDays);
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<int, array<string, string>>
     */
    private function recommendedActions(array $facts): array
    {
        $actions = [];
        $priority = $facts['next_month']['priority_title'] ?? null;

        if (filled($priority)) {
            $actions[] = [
                'title' => (string) $priority,
                'kind' => 'next_month',
                'url' => (string) ($facts['next_month']['priority_link'] ?? ''),
            ];
        }

        if ((int) ($facts['operational_health']['attention_count'] ?? 0) > 0) {
            $actions[] = [
                'title' => (string) ($facts['operational_health']['items'][0]['label'] ?? 'Check Greplio operational status'),
                'kind' => 'operational',
                'url' => '',
            ];
        }

        if ($actions === []) {
            $actions[] = ['title' => 'Keep monitoring — nothing needs you right now', 'kind' => 'monitor', 'url' => ''];
        }

        return $actions;
    }

    private function countPhrase(int $count, string $singular, string $plural): string
    {
        return $count.' '.($count === 1 ? $singular : $plural);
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
