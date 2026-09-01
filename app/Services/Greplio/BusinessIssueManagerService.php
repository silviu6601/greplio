<?php

namespace App\Services\Greplio;

use App\Constants\GreplioTrustActorType;
use App\Constants\GreplioTrustEventType;
use App\Constants\LocationStatus;
use App\Constants\ReputationTaskStatus;
use App\Models\BusinessIssue;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\Tenant;
use App\Services\Greplio\Autonomy\GreplioTrustRecordService;
use App\Services\Greplio\Operations\GreplioOperationsActionService;
use App\Services\Greplio\ReviewProviders\ReviewSourceRegistry;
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

    /**
     * Severe/policy themes where a SINGLE review already matters (Step 14A /
     * Review Manager semantics): no cross-source or recurrence confirmation
     * required.
     */
    private const SEVERE_SINGLE_EVIDENCE_THEMES = [
        'discrimination',
        'abuse',
        'harassment',
        'threat',
        'threats',
        'fraud',
        'fraud_theft',
        'safety',
        'illegal',
        'policy_violation',
    ];

    /** Themes with a concrete operational action owner (Staff Task). */
    private const OPERATIONAL_THEMES = [
        'wait_time', 'staff', 'cleanliness', 'communication', 'service',
        'billing', 'food_quality', 'atmosphere', 'price', 'pricing', 'booking', 'avoidance',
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
            $severeSingle = in_array($theme, self::SEVERE_SINGLE_EVIDENCE_THEMES, true);
            if ($currentCount >= 1 && ($severeSingle || $currentCount >= $minCurrent || $previousCount >= 2)) {
                $themes[$theme] = ['current' => $currentCount, 'previous' => $previousCount];
            }
        }

        return $themes;
    }

    /**
     * Step 14A — per-source evidence counts for one theme at one location.
     *
     * @return array<string, int> source slug => count
     */
    private function themeSourceCounts(Location $location, string $theme, Carbon $from, ?Carbon $to): array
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

        $registry = app(ReviewSourceRegistry::class);
        $sources = [];
        foreach (ReviewAnalysisResult::query()->whereIn('review_id', $reviewIds->all())->with('review')->get() as $result) {
            if (! in_array($theme, (array) ($result->complaint_categories ?? []), true)) {
                continue;
            }
            $source = $result->review !== null
                ? $registry->sourceFor((string) $result->review->provider_slug)
                : 'unknown';
            $sources[$source] = ($sources[$source] ?? 0) + 1;
        }

        ksort($sources);

        return $sources;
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
        $evidenceSources = $this->themeSourceCounts($location, $theme, now()->subDays(30), null);
        $crossSourceStatus = $this->crossSourceStatus($evidenceSources);
        $issueMetadata = ['theme' => $theme, 'cross_source_status' => $crossSourceStatus];

        if ($issue === null) {
            $issue = BusinessIssue::create([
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
                'metadata' => $issueMetadata,
                'evidence_sources' => $evidenceSources,
            ]);
            app(GreplioTrustRecordService::class)->record(
                $location->tenant,
                'internal_analysis',
                GreplioTrustEventType::OBSERVED,
                $location->id,
                'business_issues',
                'business_issue',
                (int) $issue->id,
                null,
                null,
                GreplioTrustActorType::GREPLIO,
                null,
                sprintf('Recurring %s issue observed (%d mentions in 30 days).', $theme, $counts['current']),
            );

            return $issue;
        }

        $priorCrossSource = $issue->metadata['cross_source_status'] ?? 'single_source';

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
            // Step 11A — reopen the SAME durable issue lineage and preserve
            // the previous resolution date for history.
            $metadata = is_array($issue->metadata) ? $issue->metadata : [];
            if ($issue->resolved_at !== null) {
                $metadata['previous_resolved_at'] = $issue->resolved_at->toDateTimeString();
            }
            $data['status'] = BusinessIssue::STATUS_OPEN;
            $data['resolved_at'] = null;
            $data['metadata'] = $metadata;
            app(GreplioTrustRecordService::class)->record(
                $location->tenant,
                'internal_analysis',
                GreplioTrustEventType::REOPENED,
                $location->id,
                'business_issues',
                'business_issue',
                (int) $issue->id,
                null,
                null,
                GreplioTrustActorType::GREPLIO,
                null,
                'Resolved issue recurred with fresh review evidence; same durable issue lineage reopened.',
            );
        }

        $data['evidence_sources'] = $evidenceSources;
        $data['metadata'] = array_merge(
            is_array($data['metadata'] ?? null) ? $data['metadata'] : (is_array($issue->metadata) ? $issue->metadata : []),
            ['cross_source_status' => $crossSourceStatus],
        );

        $issue->update($data);

        if ($priorCrossSource !== 'multi_source_confirmed' && $crossSourceStatus === 'multi_source_confirmed') {
            app(GreplioTrustRecordService::class)->record(
                $location->tenant,
                'internal_analysis',
                GreplioTrustEventType::MULTI_SOURCE_ISSUE_OBSERVED,
                $location->id,
                'business_issues',
                'business_issue',
                (int) $issue->id,
                null,
                null,
                GreplioTrustActorType::GREPLIO,
                null,
                sprintf('Issue "%s" now has evidence across %d review sources.', $theme, count($evidenceSources)),
            );
        }

        return $issue;
    }

    /**
     * Deterministic cross-source signal (Step 14A).
     *
     * @param  array<string, int>  $evidenceSources
     */
    private function crossSourceStatus(array $evidenceSources): string
    {
        $sources = array_filter($evidenceSources, fn (int $count): bool => $count > 0);
        $sourceCount = count($sources);
        if ($sourceCount >= 2) {
            return 'multi_source_confirmed';
        }

        return 'single_source';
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
        $existingTask = $issue->action_resource_id !== null
            ? ReputationTask::query()->find((int) $issue->action_resource_id)
            : null;

        if (($existingTask !== null && ! in_array($existingTask->status, [ReputationTaskStatus::COMPLETED, ReputationTaskStatus::SKIPPED], true))
            || ! in_array($issue->issue_type, self::OPERATIONAL_THEMES, true)) {
            return false;
        }

        $task = app(GreplioOperationsActionService::class)->prepareForIssue($issue);
        if ($task === null) {
            return false;
        }

        app(GreplioOperationsActionService::class)->assign($issue->tenant, $task->refresh());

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
                $metadata = is_array($issue->metadata) ? $issue->metadata : [];
                $metadata['action_completed_at'] = $task->completed_at?->toDateTimeString() ?? now()->toDateTimeString();
                $issue->update([
                    'action_status' => BusinessIssue::ACTION_COMPLETED,
                    'status' => BusinessIssue::STATUS_MONITORING,
                    // Like-for-like baseline: the 30 days BEFORE the action
                    // was prepared.
                    'baseline_value' => $issue->previous_period_count,
                    'outcome_metric' => $issue->issue_type.'_mentions_last_30d',
                    'outcome_state' => BusinessIssue::OUTCOME_AWAITING_DATA,
                    'metadata' => array_merge($metadata, [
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

            // Step 11A — never compare an incomplete post-action window as
            // final. Early signal counts are shown without labeling outcome.
            $windowDays = (int) config('services.greplio.operations.outcome_window_days', 30);
            $windowStart = $issue->action_prepared_at ?? Carbon::parse($issue->metadata['action_completed_at'] ?? now());
            if (now()->lt(Carbon::parse($windowStart)->copy()->addDays($windowDays))) {
                $metadata = is_array($issue->metadata) ? $issue->metadata : [];
                $metadata['early_current_value'] = $current;
                $issue->update([
                    'outcome_state' => BusinessIssue::OUTCOME_AWAITING_DATA,
                    'current_value' => $current,
                    'metadata' => $metadata,
                ]);
                $updated++;

                continue;
            }

            $outcomeState = match (true) {
                $current === 0 => BusinessIssue::OUTCOME_NOT_RECURRING,
                $baseline === 0 && $current > 0 => BusinessIssue::OUTCOME_WORSENING,
                $current < $baseline => BusinessIssue::OUTCOME_IMPROVING,
                $current > $baseline => BusinessIssue::OUTCOME_WORSENING,
                default => BusinessIssue::OUTCOME_NO_CHANGE,
            };

            if ($outcomeState === BusinessIssue::OUTCOME_NOT_RECURRING) {
                $metadata = is_array($issue->metadata) ? $issue->metadata : [];
                if ($issue->resolved_at !== null) {
                    $metadata['previous_resolved_at'] = $issue->resolved_at->toDateTimeString();
                }
                $issue->update([
                    'outcome_state' => $outcomeState,
                    'current_value' => $current,
                    'outcome_observed_at' => now(),
                    'status' => BusinessIssue::STATUS_RESOLVED,
                    'resolved_at' => now(),
                    'metadata' => $metadata,
                ]);
                app(GreplioTrustRecordService::class)->record(
                    $location->tenant,
                    'internal_analysis',
                    GreplioTrustEventType::RESOLVED,
                    $location->id,
                    'business_issues',
                    'business_issue',
                    (int) $issue->id,
                    null,
                    null,
                    GreplioTrustActorType::GREPLIO,
                    null,
                    'Issue no longer recurring in the full post-action observation window.',
                );
            } else {
                $issue->update([
                    'outcome_state' => $outcomeState,
                    'current_value' => $current,
                    'outcome_observed_at' => now(),
                    'status' => $outcomeState === BusinessIssue::OUTCOME_IMPROVING
                        ? BusinessIssue::STATUS_IMPROVING
                        : BusinessIssue::STATUS_MONITORING,
                ]);
                app(GreplioTrustRecordService::class)->record(
                    $location->tenant,
                    'internal_analysis',
                    $outcomeState === BusinessIssue::OUTCOME_IMPROVING
                        ? GreplioTrustEventType::SIGNAL_IMPROVING
                        : ($outcomeState === BusinessIssue::OUTCOME_WORSENING
                            ? GreplioTrustEventType::SIGNAL_WORSENING
                            : GreplioTrustEventType::OUTCOME_OBSERVED),
                    $location->id,
                    'business_issues',
                    'business_issue',
                    (int) $issue->id,
                    null,
                    null,
                    GreplioTrustActorType::GREPLIO,
                    null,
                    'Post-action review signal: '.str_replace('_', ' ', (string) $outcomeState).'.',
                );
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
