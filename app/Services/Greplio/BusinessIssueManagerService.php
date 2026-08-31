<?php

namespace App\Services\Greplio;

use App\Constants\LocationStatus;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReputationTaskType;
use App\Models\BusinessIssue;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Step 6A — durable Issue -> Action -> Outcome manager.
 *
 * Deterministically detects recurring negative themes from stored review
 * analysis evidence (never from raw review text), updates ONE durable issue
 * per (tenant, location, theme), routes a concrete operational action to the
 * existing Staff Task system, and computes like-for-like outcomes after the
 * action is completed. No external sends, no causal attribution.
 */
class BusinessIssueManagerService
{
    public const SOURCE_REVIEW_THEME = 'review_theme';

    /** Categories that are not real customer themes. */
    private const NON_THEME_CATEGORIES = ['general', 'low_rating'];

    /** Themes with a concrete operational action owner (Staff Task). */
    private const OPERATIONAL_THEMES = [
        'wait_time', 'staff', 'cleanliness', 'communication', 'service',
        'billing', 'food_quality', 'atmosphere', 'price', 'booking', 'avoidance',
    ];

    /**
     * Deterministic refresh: detect/update issues, prepare actions, update
     * outcomes. Returns a summary; zero AI, zero provider calls.
     *
     * @param  array<int, int>|null  $locationIds
     * @return array<string, mixed>
     */
    public function refresh(Tenant $tenant, ?array $locationIds = null): array
    {
        $query = Location::query()->where('tenant_id', $tenant->id)->where('status', LocationStatus::ACTIVE);
        if ($locationIds !== null) {
            $query->whereIn('id', $locationIds);
        }

        $issuesCreated = 0;
        $issuesUpdated = 0;
        $actionsPrepared = 0;
        $outcomesUpdated = 0;

        foreach ($query->get() as $location) {
            foreach ($this->detectedThemes($location) as $theme => $counts) {
                $issue = $this->upsertIssue($location, $theme, $counts);
                if ($issue->wasRecentlyCreated) {
                    $issuesCreated++;
                } else {
                    $issuesUpdated++;
                }

                if ($this->routeAction($issue)) {
                    $actionsPrepared++;
                }
            }

            $outcomesUpdated += $this->updateOutcomes($location);
        }

        return [
            'issues_created' => $issuesCreated,
            'issues_updated' => $issuesUpdated,
            'actions_prepared' => $actionsPrepared,
            'outcomes_updated' => $outcomesUpdated,
            'ai_calls' => 0,
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, BusinessIssue>
     */
    public function issuesFor(Tenant $tenant, array $locationIds): Collection
    {
        return BusinessIssue::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->orderByDesc('last_observed_at')
            ->get();
    }

    /**
     * Recurring negative themes for one location: complaint categories with
     * a current 30d count and previous-30d count, derived from stored
     * ReviewAnalysisResult evidence (distinct reviews).
     *
     * @return array<string, array{current: int, previous: int}>
     */
    public function detectedThemes(Location $location): array
    {
        $current = $this->themeCounts($location, now()->subDays(30), null);
        $previous = $this->themeCounts($location, now()->subDays(60), now()->subDays(30));
        $minCurrent = max(2, (int) config('services.greplio.review_growth.issue_min_current_reviews', 2));

        $themes = [];
        foreach (array_keys($current + $previous) as $theme) {
            if (in_array($theme, self::NON_THEME_CATEGORIES, true)) {
                continue;
            }

            $currentCount = $current[$theme] ?? 0;
            $previousCount = $previous[$theme] ?? 0;

            // More than one random complaint is required, unless the previous
            // window already established recurrence.
            if ($currentCount >= $minCurrent || ($currentCount >= 1 && $previousCount >= 2)) {
                $themes[$theme] = ['current' => $currentCount, 'previous' => $previousCount];
            }
        }

        return $themes;
    }

    /**
     * @return array<string, int>
     */
    private function themeCounts(Location $location, Carbon $from, ?Carbon $to): array
    {
        $reviewIds = Review::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('reviewed_at', '>=', $from)
            ->when($to !== null, fn ($query) => $query->where('reviewed_at', '<', $to))
            ->pluck('id');

        if ($reviewIds->isEmpty()) {
            return [];
        }

        $counts = [];
        foreach (ReviewAnalysisResult::query()->whereIn('review_id', $reviewIds->all())->get() as $result) {
            foreach ((array) ($result->complaint_categories ?? []) as $category) {
                if (is_string($category) && filled($category)) {
                    $counts[$category] = ($counts[$category] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }

    /**
     * @param  array{current: int, previous: int}  $counts
     */
    private function upsertIssue(Location $location, string $theme, array $counts): BusinessIssue
    {
        $issueKey = 'theme:'.$theme;
        $issue = BusinessIssue::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('issue_key', $issueKey)
            ->first();

        $severity = $this->severity($counts['current'], $counts['previous']);
        $title = __(':theme complaints', ['theme' => ucfirst(str_replace('_', ' ', $theme))]);
        $summary = __('In the last 30 days, :theme mentions appeared in :current reviews versus :previous in the previous comparable period.', [
            'theme' => str_replace('_', ' ', $theme),
            'current' => $counts['current'],
            'previous' => $counts['previous'],
        ]);

        if ($issue === null) {
            return BusinessIssue::create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'issue_type' => $theme,
                'issue_key' => $issueKey,
                'title' => $title,
                'summary' => $summary,
                'source_type' => self::SOURCE_REVIEW_THEME,
                'severity' => $severity,
                'status' => BusinessIssue::STATUS_OPEN,
                'evidence_count' => $counts['current'],
                'current_period_count' => $counts['current'],
                'previous_period_count' => $counts['previous'],
                'first_observed_at' => now(),
                'last_observed_at' => now(),
                'metadata' => ['theme' => $theme],
            ]);
        }

        $data = [
            'current_period_count' => $counts['current'],
            'previous_period_count' => $counts['previous'],
            'evidence_count' => $counts['current'],
            'severity' => $severity,
            'last_observed_at' => now(),
            'summary' => $summary,
        ];

        if ($counts['current'] === 0 && $issue->status !== BusinessIssue::STATUS_RESOLVED) {
            $data['status'] = BusinessIssue::STATUS_IMPROVING;
        } elseif ($counts['current'] > 0 && $issue->status === BusinessIssue::STATUS_RESOLVED) {
            $data['status'] = BusinessIssue::STATUS_OPEN;
            $data['resolved_at'] = null;
        }

        $issue->update($data);

        return $issue;
    }

    private function severity(int $current, int $previous): string
    {
        $severity = match (true) {
            $current >= 8 => 'high',
            $current >= 4 => 'medium',
            default => 'low',
        };

        if ($current > $previous) {
            $severity = $severity === 'high' ? 'high' : ($severity === 'medium' ? 'high' : 'medium');
        }

        return $severity;
    }

    private function routeAction(BusinessIssue $issue): bool
    {
        if ($issue->action_resource_id !== null
            || ! in_array($issue->issue_type, self::OPERATIONAL_THEMES, true)
            || ReputationTask::query()
                ->where('tenant_id', $issue->tenant_id)
                ->where('source_key', (string) $issue->id)
                ->exists()) {
            return false;
        }

        $task = ReputationTask::create([
            'tenant_id' => $issue->tenant_id,
            'location_id' => $issue->location_id,
            'task_type' => ReputationTaskType::INVESTIGATE_RECURRING_ISSUE,
            'status' => ReputationTaskStatus::OPEN,
            'title' => __('Investigate :theme complaints at :location', [
                'theme' => str_replace('_', ' ', $issue->issue_type),
                'location' => $issue->location->name ?? 'the location',
            ]),
            'description' => __('Customers mentioned :theme in :current reviews in the last 30 days (previous period: :previous). Investigate the operational cause and document what you find.', [
                'theme' => str_replace('_', ' ', $issue->issue_type),
                'current' => $issue->current_period_count,
                'previous' => $issue->previous_period_count,
            ]),
            'due_at' => now()->addDays(7),
            'source' => 'business_issue',
            'source_key' => (string) $issue->id,
            'metadata' => [
                'prepared_by' => 'greplio_issue_manager',
                'issue_id' => (int) $issue->id,
                'issue_type' => $issue->issue_type,
                'manager_reason' => 'Recurring negative review theme requiring an operational response.',
                'evidence' => [
                    'current_period_count' => $issue->current_period_count,
                    'previous_period_count' => $issue->previous_period_count,
                ],
            ],
        ]);

        $issue->update([
            'action_status' => BusinessIssue::ACTION_NOT_STARTED,
            'action_resource_type' => 'reputation_task',
            'action_resource_id' => (int) $task->id,
            'action_prepared_at' => now(),
            'status' => BusinessIssue::STATUS_ACTION_PREPARED,
        ]);

        Log::info('greplio.business_issue.action_prepared', [
            'tenant_id' => $issue->tenant_id,
            'location_id' => $issue->location_id,
            'issue_id' => (int) $issue->id,
            'task_id' => (int) $task->id,
            'issue_type' => $issue->issue_type,
        ]);

        return true;
    }

    /**
     * Like-for-like outcome check for issues whose staff action completed.
     */
    private function updateOutcomes(Location $location): int
    {
        $updated = 0;
        $issues = BusinessIssue::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereNotNull('action_resource_id')
            ->get();

        foreach ($issues as $issue) {
            $task = ReputationTask::query()->find((int) $issue->action_resource_id);
            $completed = $task !== null && $task->status === ReputationTaskStatus::COMPLETED;

            if ($completed && $issue->action_status !== BusinessIssue::ACTION_COMPLETED) {
                $issue->update([
                    'action_status' => BusinessIssue::ACTION_COMPLETED,
                    'status' => BusinessIssue::STATUS_MONITORING,
                    // Like-for-like baseline: the 30 days BEFORE the action
                    // was prepared.
                    'baseline_value' => $issue->previous_period_count,
                    'outcome_metric' => $issue->issue_type.'_mentions_last_30d',
                    'metadata' => array_merge(is_array($issue->metadata) ? $issue->metadata : [], [
                        'outcome_window_start' => $issue->action_prepared_at !== null
                            ? Carbon::parse($issue->action_prepared_at)->toDateTimeString()
                            : null,
                    ]),
                ]);
                $updated++;
            }

            if ($issue->action_status !== BusinessIssue::ACTION_COMPLETED) {
                $issue->update(['outcome_state' => BusinessIssue::OUTCOME_NOT_STARTED]);

                continue;
            }

            $current = $issue->action_prepared_at !== null
                ? $this->themeCountSince($location, (string) $issue->issue_type, $issue->action_prepared_at)
                : (int) $issue->current_period_count;
            $baseline = (int) $issue->baseline_value;
            $outcomeState = match (true) {
                $current === 0 => BusinessIssue::OUTCOME_NOT_RECURRING,
                $baseline === 0 && $current > 0 => BusinessIssue::OUTCOME_WORSENING,
                $current < $baseline => BusinessIssue::OUTCOME_IMPROVING,
                $current > $baseline => BusinessIssue::OUTCOME_WORSENING,
                default => BusinessIssue::OUTCOME_NO_CHANGE,
            };

            if ($outcomeState === BusinessIssue::OUTCOME_NOT_RECURRING) {
                $issue->update([
                    'outcome_state' => $outcomeState,
                    'current_value' => $current,
                    'outcome_observed_at' => now(),
                    'status' => BusinessIssue::STATUS_RESOLVED,
                    'resolved_at' => now(),
                ]);
            } else {
                $issue->update([
                    'outcome_state' => $outcomeState,
                    'current_value' => $current,
                    'outcome_observed_at' => now(),
                    'status' => $outcomeState === BusinessIssue::OUTCOME_IMPROVING
                        ? BusinessIssue::STATUS_IMPROVING
                        : BusinessIssue::STATUS_MONITORING,
                ]);
            }

            $updated++;
        }

        return $updated;
    }

    private function themeCountSince(Location $location, string $theme, Carbon $from): int
    {
        $reviewIds = Review::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('reviewed_at', '>=', $from)
            ->pluck('id');

        if ($reviewIds->isEmpty()) {
            return 0;
        }

        $count = 0;
        foreach (ReviewAnalysisResult::query()->whereIn('review_id', $reviewIds->all())->get() as $result) {
            foreach ((array) ($result->complaint_categories ?? []) as $category) {
                if ($category === $theme) {
                    $count++;
                }
            }
        }

        return $count;
    }
}
