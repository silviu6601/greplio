<?php

namespace App\Services\Greplio\Outcomes;

use App\Constants\GreplioAssociationStrength;
use App\Constants\GreplioDataMaturity;
use App\Constants\GreplioFollowThroughState;
use App\Constants\GreplioOutcomeState;
use App\Models\BusinessIssue;
use App\Models\GreplioTrustRecord;
use App\Models\Location;
use App\Models\LocationVisibilitySnapshot;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewRequestCampaign;
use App\Models\Tenant;
use App\Services\Greplio\ReviewRequestCampaignOutcomeService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 17A — deterministic business outcome intelligence (longitudinal read
 * model).
 *
 * Consumes persisted canonical data only. Never calls providers, never uses
 * AI to classify success, never changes BusinessIssue/NBA state, never
 * claims causation. Like-for-like windows and explicit sustained states.
 */
class GreplioOutcomeIntelligenceService
{
    public const SAMPLE_THRESHOLD = 5;

    public const WINDOW_DAYS = 30;

    public function __construct(
        private ReviewRequestCampaignOutcomeService $campaignOutcomes,
    ) {}

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function locationTrends(Tenant $tenant, array $locationIds, string $horizon = '90d', ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $rows = [];
        foreach ($locationIds as $locationId) {
            $rows[(int) $locationId] = [
                'location_id' => (int) $locationId,
                'horizon' => $horizon,
                'review_velocity' => $this->reviewVelocityState($tenant, (int) $locationId, $now),
                'average_rating' => $this->ratingState($tenant, (int) $locationId, $now),
                'negative_theme' => $this->negativeThemeState($tenant, (int) $locationId, $now),
                'issue_resolution' => $this->issueStability($tenant, [(int) $locationId], $horizon, $now)['issues'],
                'operations_follow_through' => $this->operationsFollowThrough($tenant, [(int) $locationId], $now)['locations'][0] ?? [],
            ];
        }

        return [
            'horizon' => $horizon,
            'locations' => $rows,
            'no_opaque_score' => true,
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function issueStability(Tenant $tenant, array $locationIds, string $horizon = '90d', ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $issues = BusinessIssue::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('status', '!=', BusinessIssue::STATUS_DISMISSED)
            ->with('location')
            ->get();

        $rows = [];
        foreach ($issues as $issue) {
            $reopens = GreplioTrustRecord::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $issue->location_id)
                ->where('event_type', 'reopened')
                ->where('resource_type', 'business_issue')
                ->where('resource_id', $issue->id)
                ->count();
            $previouslyResolved = (bool) ($issue->metadata['previous_resolved_at'] ?? false);

            $state = $this->issueStabilityState($issue, $reopens, $previouslyResolved, $now);
            $rows[] = [
                'issue_id' => (int) $issue->id,
                'location_id' => (int) $issue->location_id,
                'location_name' => (string) ($issue->location?->name ?? ''),
                'issue_type' => $issue->issue_type,
                'issue_key' => $issue->issue_key,
                'status' => $issue->status,
                'first_observed_at' => $issue->first_observed_at?->toDateString(),
                'last_observed_at' => $issue->last_observed_at?->toDateString(),
                'resolved_at' => $issue->resolved_at?->toDateString(),
                'evidence_before' => [
                    'previous_period_count' => (int) ($issue->previous_period_count ?? 0),
                    'current_period_count' => (int) ($issue->current_period_count ?? 0),
                ],
                'days_without_recurrence' => $issue->resolved_at !== null
                    ? max(0, (int) $issue->resolved_at->diffInDays($now))
                    : null,
                'reopened' => $issue->status !== BusinessIssue::STATUS_RESOLVED && ($reopens > 0 || $previouslyResolved),
                'reopen_count' => $reopens,
                'current_state' => $state,
                'stability_class' => $state,
                'causality' => 'not_claimed',
            ];
        }

        return ['issues' => $rows];
    }

    /**
     * Completed-action -> outcome associations. Causality always NOT_CLAIMED.
     *
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function actionOutcomes(Tenant $tenant, array $locationIds, string $horizon = '90d', ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $tasks = ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereNotNull('completed_at')
            ->whereNotNull('business_issue_id')
            ->with('businessIssue', 'location')
            ->get();

        $rows = [];
        foreach ($tasks as $task) {
            $issue = $task->businessIssue;
            if ($issue === null) {
                continue;
            }
            $rows[] = $this->actionOutcomeFor($task, $issue, $now);
        }

        return [
            'associations' => $rows,
            'with_sufficient_outcome_data' => collect($rows)->filter(fn (array $row): bool => $row['association_strength'] !== GreplioAssociationStrength::INSUFFICIENT_DATA)->count(),
            'causality_claimed' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function actionOutcomeFor(ReputationTask $task, BusinessIssue $issue, Carbon $now): array
    {
        $completedAt = $task->completed_at;
        $window = self::WINDOW_DAYS;

        $baseline = $this->issueEvidenceBetween($task->tenant_id, (int) $task->location_id, $issue->issue_type, $completedAt->copy()->subDays($window), $completedAt);
        $post1 = $this->issueEvidenceBetween($task->tenant_id, (int) $task->location_id, $issue->issue_type, $completedAt, $completedAt->copy()->addDays($window));
        $post2 = $this->issueEvidenceBetween($task->tenant_id, (int) $task->location_id, $issue->issue_type, $completedAt->copy()->addDays($window), $completedAt->copy()->addDays($window * 2));

        $completePost = $completedAt->copy()->addDays($window)->lte($now);
        $secondPost = $completedAt->copy()->addDays($window * 2)->lte($now);
        if (! $completePost) {
            $outcome = GreplioOutcomeState::INSUFFICIENT_DATA;
            $strength = GreplioAssociationStrength::INSUFFICIENT_DATA;
        } else {
            $outcome = $this->compareCounts($baseline, $post1);
            $strength = $secondPost
                ? ($outcome === GreplioOutcomeState::IMPROVING
                    ? GreplioAssociationStrength::SUSTAINED_TEMPORAL_ASSOCIATION
                    : GreplioAssociationStrength::TEMPORAL_ASSOCIATION)
                : GreplioAssociationStrength::TEMPORAL_ASSOCIATION;
        }

        return [
            'action_id' => (int) $task->id,
            'location_id' => (int) $task->location_id,
            'location_name' => (string) ($task->location?->name ?? ''),
            'issue_type' => $issue->issue_type,
            'action_type' => (string) $task->action_type,
            'completed_at' => $completedAt->toDateString(),
            'baseline_window' => $completedAt->copy()->subDays($window)->toDateString().'..'.$completedAt->toDateString(),
            'post_window' => $completedAt->toDateString().'..'.$completedAt->copy()->addDays($window)->toDateString(),
            'baseline_signal' => $baseline,
            'post_signal' => $post1,
            'second_post_signal' => $secondPost ? $post2 : null,
            'change' => $post1 - $baseline,
            'outcome_state' => $outcome,
            'association_strength' => $strength,
            'complete_post_window' => $completePost,
            'second_post_window_complete' => $secondPost,
            'causality' => 'not_claimed',
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function actionTypeLearning(Tenant $tenant, array $locationIds, ?Carbon $now = null): array
    {
        $associations = $this->actionOutcomes($tenant, $locationIds, 'all', $now)['associations'];
        $grouped = collect($associations)->groupBy('action_type');
        $rows = [];
        foreach ($grouped as $actionType => $rowsForType) {
            $withData = $rowsForType->filter(fn (array $row): bool => $row['association_strength'] !== GreplioAssociationStrength::INSUFFICIENT_DATA);
            $rows[] = [
                'action_type' => (string) $actionType,
                'actions_completed' => $rowsForType->count(),
                'with_sufficient_outcome_data' => $withData->count(),
                'followed_by_improving' => $withData->filter(fn (array $row): bool => in_array($row['outcome_state'], [GreplioOutcomeState::IMPROVING, GreplioOutcomeState::SUSTAINED_IMPROVEMENT], true))->count(),
                'followed_by_no_change' => $withData->filter(fn (array $row): bool => $row['outcome_state'] === GreplioOutcomeState::NO_MEASURABLE_CHANGE)->count(),
                'followed_by_worsening' => $withData->filter(fn (array $row): bool => in_array($row['outcome_state'], [GreplioOutcomeState::WORSENING, GreplioOutcomeState::SUSTAINED_WORSENING], true))->count(),
                'insufficient_data' => $rowsForType->filter(fn (array $row): bool => $row['association_strength'] === GreplioAssociationStrength::INSUFFICIENT_DATA)->count(),
                'sample_sufficient' => $withData->count() >= self::SAMPLE_THRESHOLD,
                'sample_size' => $withData->count(),
            ];
        }

        return [
            'action_types' => $rows,
            'sample_threshold' => self::SAMPLE_THRESHOLD,
            'rates_only_when_sample_sufficient' => true,
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function operationsFollowThrough(Tenant $tenant, array $locationIds, ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $locations = [];
        foreach ($locationIds as $locationId) {
            $tasks = ReputationTask::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $locationId)
                ->get();
            $completed = $tasks->filter(fn (ReputationTask $task): bool => $task->completed_at !== null);
            $onTime = $completed->filter(fn (ReputationTask $task): bool => $task->due_at === null || $task->completed_at->lte($task->due_at));
            $overdue = $tasks->filter(fn (ReputationTask $task): bool => $task->due_at !== null && $task->due_at->lt($now) && $task->completed_at === null);
            $escalated = $tasks->filter(fn (ReputationTask $task): bool => ($task->metadata['escalated'] ?? false) || $task->status === 'escalated');
            $monitoring = $tasks->filter(fn (ReputationTask $task): bool => $task->status === 'monitoring' || $task->status === 'in_progress');
            $completionTimes = $completed->filter(fn (ReputationTask $task): bool => $task->started_at !== null)
                ->map(fn (ReputationTask $task): float => max(0.0, (float) $task->started_at->diffInSeconds($task->completed_at) / 86400));

            $total = $tasks->count();
            $onTimeRatio = $completed->count() > 0 ? $onTime->count() / $completed->count() : null;
            $followThrough = $total < 3 ? GreplioFollowThroughState::INSUFFICIENT_DATA
                : ($completed->count() === 0
                    ? ($overdue->count() > 0 ? GreplioFollowThroughState::NEEDS_ATTENTION : GreplioFollowThroughState::INSUFFICIENT_DATA)
                    : ($onTimeRatio === null ? GreplioFollowThroughState::NEEDS_ATTENTION
                    : ($onTimeRatio >= 0.8 ? GreplioFollowThroughState::CONSISTENT_FOLLOW_THROUGH
                        : ($onTimeRatio >= 0.5 ? GreplioFollowThroughState::MIXED_FOLLOW_THROUGH
                            : GreplioFollowThroughState::NEEDS_ATTENTION))));

            $locations[] = [
                'location_id' => (int) $locationId,
                'tasks_assigned' => $total,
                'tasks_completed' => $completed->count(),
                'completed_on_time' => $onTime->count(),
                'overdue' => $overdue->count(),
                'escalated' => $escalated->count(),
                'monitoring' => $monitoring->count(),
                'average_completion_days' => $completionTimes->isNotEmpty()
                    ? round($completionTimes->average(), 1)
                    : null,
                'follow_through_state' => $followThrough,
                'no_staff_quality_judgment' => true,
            ];
        }

        return ['locations' => $locations];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function reviewGrowthLongitudinal(Tenant $tenant, array $locationIds, ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $locations = [];
        foreach ($locationIds as $locationId) {
            $velocity = $this->reviewVelocityByWindow($tenant, (int) $locationId, $now);
            $campaigns = ReviewRequestCampaign::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $locationId)
                ->where('sent_count', '>', 0)
                ->get()
                ->map(fn (ReviewRequestCampaign $campaign): array => $this->campaignOutcomes->outcomeFor($campaign))
                ->values()
                ->all();
            $locations[] = [
                'location_id' => (int) $locationId,
                'velocity_windows' => $velocity['windows'],
                'velocity_state' => $this->reviewVelocityState($tenant, (int) $locationId, $now)['state'],
                'campaigns_with_sends' => count($campaigns),
                'campaign_temporal_associations' => $campaigns,
                'attribution' => 'not_claimed',
            ];
        }

        return ['locations' => $locations];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function visibilityLongitudinal(Tenant $tenant, array $locationIds, ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $rows = [];
        foreach ($locationIds as $locationId) {
            $snapshots = LocationVisibilitySnapshot::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $locationId)
                ->orderBy('searched_at')
                ->get()
                ->groupBy(fn (LocationVisibilitySnapshot $row): string => ($row->tracked_term_id ?? 0).'|'.($row->metadata['origin_role'] ?? 'legacy'));
            foreach ($snapshots as $key => $group) {
                $rows[] = $this->visibilityTermRow($locationId, $key, $group->sortByDesc('searched_at')->values(), $now);
            }
        }

        return ['terms' => $rows];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function portfolioOutcomes(Tenant $tenant, array $locationIds, string $horizon = '90d', ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $stability = $this->issueStability($tenant, $locationIds, $horizon, $now)['issues'];
        $actions = $this->actionOutcomes($tenant, $locationIds, $horizon, $now);
        $followThrough = $this->operationsFollowThrough($tenant, $locationIds, $now)['locations'];
        $actionsCompleted = (int) collect($followThrough)->sum('tasks_completed');

        $stable = collect($stability)->filter(fn (array $row): bool => in_array($row['stability_class'], [GreplioOutcomeState::RESOLVED_AND_STABLE, GreplioOutcomeState::RECOVERED], true));
        $reopened = collect($stability)->filter(fn (array $row): bool => $row['reopened']);
        $persistent = collect($stability)->filter(function (array $row): bool {
            if ($row['stability_class'] === GreplioOutcomeState::RELAPSED) {
                return true;
            }
            if (! in_array($row['stability_class'], [GreplioOutcomeState::NEVER_IMPROVED, GreplioOutcomeState::TEMPORARY_IMPROVEMENT], true)) {
                return false;
            }
            // Persistent means unresolved despite repeated completed action.
            $linkedActions = ReputationTask::query()
                ->where('business_issue_id', $row['issue_id'])
                ->whereNotNull('completed_at')
                ->count();

            return $linkedActions >= 2;
        });

        return [
            'horizon' => $horizon,
            'period_summary' => [
                'issues_resolved_stable' => $stable->count(),
                'issues_reopened' => $reopened->count(),
                'actions_completed' => $actionsCompleted,
                'actions_with_outcome_data' => $actions['with_sufficient_outcome_data'],
                'actions_followed_by_improving' => collect($actions['associations'])->filter(fn (array $row): bool => in_array($row['outcome_state'], [GreplioOutcomeState::IMPROVING, GreplioOutcomeState::SUSTAINED_IMPROVEMENT], true))->count(),
                'actions_followed_by_no_change' => collect($actions['associations'])->filter(fn (array $row): bool => $row['outcome_state'] === GreplioOutcomeState::NO_MEASURABLE_CHANGE)->count(),
                'actions_followed_by_worsening' => collect($actions['associations'])->filter(fn (array $row): bool => in_array($row['outcome_state'], [GreplioOutcomeState::WORSENING, GreplioOutcomeState::SUSTAINED_WORSENING], true))->count(),
            ],
            'sustained_improvements' => $stable->values()->all(),
            'worsening_signals' => $this->worseningLocations($tenant, $locationIds, $now),
            'reopened_issues' => $reopened->values()->all(),
            'persistent_issues' => $persistent->values()->all(),
            'execution_bottlenecks' => collect($followThrough)
                ->filter(fn (array $row): bool => $row['follow_through_state'] === GreplioFollowThroughState::NEEDS_ATTENTION)
                ->values()
                ->all(),
            'data_maturity' => $this->dataMaturity($tenant, $locationIds, $now),
            'causality' => 'not_claimed',
            'no_opaque_score' => true,
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    public function dataMaturity(Tenant $tenant, array $locationIds, ?Carbon $now = null): string
    {
        $now = $now ?? now();
        $oldestIssue = BusinessIssue::query()->where('tenant_id', $tenant->id)->whereIn('location_id', $locationIds)->min('first_observed_at');
        $completed = ReputationTask::query()->where('tenant_id', $tenant->id)->whereIn('location_id', $locationIds)->whereNotNull('completed_at')->count();
        $reviews = Review::query()->where('tenant_id', $tenant->id)->whereIn('location_id', $locationIds)->count();
        $historyDays = $oldestIssue !== null ? max(0, (int) $now->diffInDays(Carbon::parse($oldestIssue))) : 0;

        $periods = $historyDays >= 180 ? 6 : intdiv($historyDays, self::WINDOW_DAYS);
        if ($historyDays >= 180 && $completed >= 10 && $reviews >= 100) {
            return GreplioDataMaturity::RICH_HISTORY;
        }
        if ($historyDays >= 90 && $completed >= 5) {
            return GreplioDataMaturity::SUFFICIENT;
        }
        if ($historyDays >= 60 || $periods >= 2) {
            return GreplioDataMaturity::DEVELOPING;
        }

        return GreplioDataMaturity::EARLY;
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function comparableLocations(Tenant $tenant, array $locationIds): array
    {
        $locations = Location::query()->where('tenant_id', $tenant->id)->whereIn('id', $locationIds)->get();
        $rows = [];
        foreach ($locations as $a) {
            foreach ($locations as $b) {
                if ((int) $a->id >= (int) $b->id) {
                    continue;
                }
                $sameGroup = $a->locationGroups()->pluck('location_groups.id')->intersect($b->locationGroups()->pluck('location_groups.id'))->isNotEmpty();
                $rows[] = [
                    'location_a' => (int) $a->id,
                    'location_b' => (int) $b->id,
                    'comparability' => $sameGroup ? 'comparable' : 'partially_comparable',
                    'basis' => $sameGroup ? 'location_group' : 'same_tenant_only',
                    'sufficient_history' => true,
                ];
            }
        }
        $rows = collect($rows)
            ->sortBy(fn (array $row): array => [$row['location_a'], $row['location_b']])
            ->values()
            ->all();

        return ['pairs' => $rows];
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    public function fingerprint(Tenant $tenant, array $locationIds, string $horizon = '90d', ?Carbon $now = null): string
    {
        $portfolio = $this->portfolioOutcomes($tenant, $locationIds, $horizon, $now);
        $stable = collect($portfolio['sustained_improvements'])->pluck('issue_id')->sort()->values()->all();
        $reopened = collect($portfolio['reopened_issues'])->pluck('issue_id')->sort()->values()->all();
        $persistent = collect($portfolio['persistent_issues'])->pluck('issue_id')->sort()->values()->all();

        return hash('sha256', json_encode([
            'horizon' => $horizon,
            'stable' => $stable,
            'reopened' => $reopened,
            'persistent' => $persistent,
            'worsening' => array_column($portfolio['worsening_signals'], 'location_id'),
            'maturity' => $portfolio['data_maturity'],
            'period' => $now?->toDateString(),
            'prompt_version' => 'outcome-intelligence-v1',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    // ── internals ────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function reviewVelocityState(Tenant $tenant, int $locationId, Carbon $now): array
    {
        $windows = $this->reviewVelocityByWindow($tenant, $locationId, $now);
        $counts = $windows['windows'];
        $current = $counts[0]['count'] ?? null;
        $previous = $counts[1]['count'] ?? null;
        $prior = $counts[2]['count'] ?? null;
        if ($current === null || $previous === null) {
            return ['state' => GreplioOutcomeState::INSUFFICIENT_DATA, 'windows' => $counts];
        }
        $oldest = Review::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $locationId)
            ->min('reviewed_at');
        $hasPriorBaseline = $oldest !== null && Carbon::parse($oldest)->lt($now->copy()->subDays(self::WINDOW_DAYS));
        if (! $hasPriorBaseline) {
            return ['state' => GreplioOutcomeState::INSUFFICIENT_DATA, 'windows' => $counts];
        }
        $state = $this->compareCounts($previous, $current);
        if ($prior !== null && ($state === GreplioOutcomeState::IMPROVING || $state === GreplioOutcomeState::WORSENING)) {
            $second = $this->compareCounts($prior, $previous);
            if ($second === $state) {
                $state = $state === GreplioOutcomeState::IMPROVING
                    ? GreplioOutcomeState::SUSTAINED_IMPROVEMENT
                    : GreplioOutcomeState::SUSTAINED_WORSENING;
            }
        }

        return ['state' => $state, 'windows' => $counts];
    }

    /**
     * @return array<string, mixed>
     */
    private function ratingState(Tenant $tenant, int $locationId, Carbon $now): array
    {
        $rows = Review::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $locationId)
            ->where('reviewed_at', '>=', $now->copy()->subDays(self::WINDOW_DAYS * 3))
            ->get(['rating', 'reviewed_at'])
            ->groupBy(fn (Review $review): int => (int) floor($now->diffInDays($review->reviewed_at) / self::WINDOW_DAYS));

        $buckets = [];
        for ($i = 0; $i < 3; $i++) {
            $bucket = $rows->get($i);
            $buckets[] = $bucket !== null && $bucket->isNotEmpty() ? round((float) $bucket->avg('rating'), 2) : null;
        }
        $current = $buckets[0];
        $previous = $buckets[1];
        if ($current === null || $previous === null) {
            return ['state' => GreplioOutcomeState::INSUFFICIENT_DATA, 'windows' => $buckets];
        }
        $diff = $current - $previous;
        $state = abs($diff) < 0.1 ? GreplioOutcomeState::NO_MEASURABLE_CHANGE : ($diff > 0 ? GreplioOutcomeState::IMPROVING : GreplioOutcomeState::WORSENING);

        return ['state' => $state, 'windows' => $buckets];
    }

    /**
     * @return array<string, mixed>
     */
    private function negativeThemeState(Tenant $tenant, int $locationId, Carbon $now): array
    {
        $issues = BusinessIssue::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $locationId)
            ->where('status', '!=', BusinessIssue::STATUS_DISMISSED)
            ->get(['issue_type', 'previous_period_count', 'current_period_count']);
        $buckets = [
            'current' => (int) $issues->sum('current_period_count'),
            'previous' => (int) $issues->sum('previous_period_count'),
        ];

        return [
            'state' => $this->compareCounts($buckets['previous'], $buckets['current']),
            'windows' => $buckets,
            'issue_count' => $issues->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reviewVelocityByWindow(Tenant $tenant, int $locationId, Carbon $now): array
    {
        $windows = [];
        $currentStart = $now->copy()->subDays(self::WINDOW_DAYS);
        for ($i = 0; $i < 4; $i++) {
            $from = $currentStart->copy()->subDays(self::WINDOW_DAYS * $i);
            $to = $from->copy()->addDays(self::WINDOW_DAYS);
            $count = Review::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $locationId)
                ->where('reviewed_at', '>=', $from)
                ->where('reviewed_at', '<', $to)
                ->count();
            $windows[] = ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'count' => $count];
        }

        return ['windows' => $windows];
    }

    private function issueEvidenceBetween(int $tenantId, int $locationId, string $issueType, Carbon $from, Carbon $to): int
    {
        return Review::query()
            ->where('tenant_id', $tenantId)
            ->where('location_id', $locationId)
            ->where('reviewed_at', '>=', $from)
            ->where('reviewed_at', '<', $to)
            ->whereHas('analysisResults', function ($query) use ($issueType): void {
                $query->whereJsonContains('complaint_categories', $issueType);
            })
            ->count();
    }

    private function compareCounts(int $baseline, int $current): string
    {
        if ($baseline === 0 && $current === 0) {
            return GreplioOutcomeState::NO_MEASURABLE_CHANGE;
        }
        $ratio = $baseline > 0 ? $current / $baseline : ($current > 0 ? 2.0 : 1.0);
        if ($ratio >= 1.2) {
            return GreplioOutcomeState::WORSENING;
        }
        if ($ratio <= 0.8) {
            return GreplioOutcomeState::IMPROVING;
        }

        return GreplioOutcomeState::NO_MEASURABLE_CHANGE;
    }

    private function issueStabilityState(BusinessIssue $issue, int $reopens, bool $previouslyResolved, Carbon $now): string
    {
        if ($issue->status === BusinessIssue::STATUS_RESOLVED && $issue->resolved_at !== null) {
            $recurredAfterResolution = $issue->last_observed_at !== null
                && $issue->last_observed_at->gte($issue->resolved_at->copy()->addDays(30));
            if (! $recurredAfterResolution && $reopens === 0) {
                return GreplioOutcomeState::RESOLVED_AND_STABLE;
            }
            if ($recurredAfterResolution || $reopens > 0) {
                return GreplioOutcomeState::RESOLVED_THEN_REOPENED;
            }

            return GreplioOutcomeState::RECOVERED;
        }
        if ($previouslyResolved || $reopens > 0) {
            return GreplioOutcomeState::RELAPSED;
        }
        $outcome = $issue->outcome_state;
        if ($outcome === BusinessIssue::OUTCOME_IMPROVING) {
            return GreplioOutcomeState::TEMPORARY_IMPROVEMENT;
        }
        if ($outcome === BusinessIssue::OUTCOME_NOT_RECURRING) {
            return GreplioOutcomeState::RECOVERED;
        }

        return GreplioOutcomeState::NEVER_IMPROVED;
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array<string, mixed>>
     */
    private function worseningLocations(Tenant $tenant, array $locationIds, Carbon $now): array
    {
        $rows = [];
        foreach ($locationIds as $locationId) {
            $velocity = $this->reviewVelocityState($tenant, (int) $locationId, $now);
            $rating = $this->ratingState($tenant, (int) $locationId, $now);
            $theme = $this->negativeThemeState($tenant, (int) $locationId, $now);
            $worsening = in_array($velocity['state'], [GreplioOutcomeState::WORSENING, GreplioOutcomeState::SUSTAINED_WORSENING], true)
                || in_array($rating['state'], [GreplioOutcomeState::WORSENING, GreplioOutcomeState::SUSTAINED_WORSENING], true)
                || in_array($theme['state'], [GreplioOutcomeState::WORSENING, GreplioOutcomeState::SUSTAINED_WORSENING], true);
            if ($worsening) {
                $rows[] = [
                    'location_id' => (int) $locationId,
                    'review_velocity' => $velocity['state'],
                    'average_rating' => $rating['state'],
                    'negative_theme' => $theme['state'],
                ];
            }
        }

        return $rows;
    }

    /**
     * @param  Collection<int, LocationVisibilitySnapshot>  $group
     * @return array<string, mixed>
     */
    private function visibilityTermRow(int $locationId, string $key, Collection $group, Carbon $now): array
    {
        $latest = $group->first();
        $prior30 = $group->firstWhere('searched_at', '<=', $now->copy()->subDays(30));
        $prior90 = $group->firstWhere('searched_at', '<=', $now->copy()->subDays(90));
        $positions = $group->pluck('target_position')->filter(fn ($p) => $p !== null)->map(fn ($p): int => (int) $p)->sort()->values();
        $transitions = [];
        if ($prior30 !== null && $latest !== null) {
            $transitions['top3'] = $this->bandTransition($prior30, $latest, 3);
            $transitions['top10'] = $this->bandTransition($prior30, $latest, 10);
            $transitions['found'] = ($prior30->target_found && ! $latest->target_found) ? 'found_to_not_found' : ((! $prior30->target_found && $latest->target_found) ? 'not_found_to_found' : 'no_change');
        }

        return [
            'location_id' => $locationId,
            'signal_key' => $key,
            'latest' => [
                'searched_at' => $latest->searched_at?->toDateTimeString(),
                'target_found' => (bool) $latest->target_found,
                'target_position' => $latest->target_position,
            ],
            'prior_30d' => $prior30 !== null ? ['searched_at' => $prior30->searched_at?->toDateTimeString(), 'target_position' => $prior30->target_position, 'target_found' => (bool) $prior30->target_found] : null,
            'prior_90d' => $prior90 !== null ? ['searched_at' => $prior90->searched_at?->toDateTimeString(), 'target_position' => $prior90->target_position, 'target_found' => (bool) $prior90->target_found] : null,
            'best_position' => $positions->first(),
            'worst_position' => $positions->last(),
            'observation_count' => $group->count(),
            'transitions' => $transitions,
            'state' => ($prior30 === null || $latest === null) ? GreplioOutcomeState::INSUFFICIENT_DATA : $this->visibilityChangeState($prior30, $latest),
        ];
    }

    private function visibilityChangeState(LocationVisibilitySnapshot $prior, LocationVisibilitySnapshot $latest): string
    {
        if (! $prior->target_found && ! $latest->target_found) {
            return GreplioOutcomeState::NO_MEASURABLE_CHANGE;
        }
        if (! $prior->target_found && $latest->target_found) {
            return GreplioOutcomeState::IMPROVING;
        }
        if ($prior->target_found && ! $latest->target_found) {
            return GreplioOutcomeState::WORSENING;
        }
        $delta = (int) $latest->target_position - (int) $prior->target_position;
        if ($delta <= -1) {
            return GreplioOutcomeState::IMPROVING;
        }
        if ($delta >= 1) {
            return GreplioOutcomeState::WORSENING;
        }

        return GreplioOutcomeState::NO_MEASURABLE_CHANGE;
    }

    private function bandTransition(LocationVisibilitySnapshot $prior, LocationVisibilitySnapshot $latest, int $band): string
    {
        if ($prior->target_position === null || $latest->target_position === null) {
            return 'no_change';
        }
        if ($prior->target_position > $band && $latest->target_position <= $band) {
            return 'entered_top'.$band;
        }
        if ($prior->target_position <= $band && $latest->target_position > $band) {
            return 'left_top'.$band;
        }

        return 'no_change';
    }
}
