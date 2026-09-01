<?php

namespace App\Services\Greplio\Outcomes;

use App\Constants\GreplioOutcomeState;
use App\Constants\ManagementLearningPatternType;
use App\Models\ReputationTask;
use App\Models\Tenant;
use Illuminate\Support\Carbon;

/**
 * Step 17A — deterministic management learning.
 *
 * Bounded patterns derived from Outcome Intelligence + canonical operations
 * history. No AI selects patterns, no black box, no staff-quality judgment.
 * Every finding carries sample size, facts, limitation, and actionability.
 */
class GreplioManagementLearningService
{
    public const MIN_PATTERN_SAMPLE = 3;

    public function __construct(
        private GreplioOutcomeIntelligenceService $outcomes,
    ) {}

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function patterns(Tenant $tenant, array $locationIds, string $horizon = '90d', ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $portfolio = $this->outcomes->portfolioOutcomes($tenant, $locationIds, $horizon, $now);
        $actionTypes = $this->outcomes->actionTypeLearning($tenant, $locationIds, $now)['action_types'];
        $stability = $portfolio['reopened_issues'];
        $persistent = $portfolio['persistent_issues'];
        $bottlenecks = $portfolio['execution_bottlenecks'];

        $patterns = [];

        foreach ($actionTypes as $row) {
            if ($row['followed_by_improving'] >= self::MIN_PATTERN_SAMPLE) {
                $patterns[] = $this->contract(
                    ManagementLearningPatternType::REPEATED_SUCCESSFUL_ASSOCIATION,
                    'tenant',
                    $locationIds,
                    'action_type:'.$row['action_type'],
                    $row['with_sufficient_outcome_data'],
                    $horizon,
                    sprintf('%d comparable completed action(s) of type "%s" were followed by improving signals in the following observation window.',
                        $row['followed_by_improving'],
                        $row['action_type']),
                    'temporal_association_only',
                    'Association, not causation; sample may combine different locations.',
                    'operations_review',
                );
            }
            if ($row['followed_by_no_change'] >= self::MIN_PATTERN_SAMPLE && $row['followed_by_improving'] < 2) {
                $patterns[] = $this->contract(
                    ManagementLearningPatternType::REPEATED_NO_CHANGE,
                    'tenant',
                    $locationIds,
                    'action_type:'.$row['action_type'],
                    $row['with_sufficient_outcome_data'],
                    $horizon,
                    sprintf('%d comparable completed action(s) of type "%s" were followed by no measurable signal change.',
                        $row['followed_by_no_change'],
                        $row['action_type']),
                    'temporal_association_only',
                    'Association, not causation; consider a different operational approach.',
                    'operations_review',
                );
            }
        }

        $reopenedCount = count($stability);
        if ($reopenedCount >= 2) {
            $patterns[] = $this->contract(
                ManagementLearningPatternType::RELAPSE_PATTERN,
                'tenant',
                $locationIds,
                'issue_reopen',
                $reopenedCount,
                $horizon,
                sprintf('%d issue(s) reopened after resolution; same durable issue lineage preserved.', $reopenedCount),
                'lineage_fact',
                'Reopening reflects canonical issue/trust state; no causal reason inferred.',
                'operations_hq_review',
            );
        }

        foreach ($persistent as $issue) {
            $linkedActions = ReputationTask::query()
                ->where('tenant_id', $tenant->id)
                ->where('business_issue_id', $issue['issue_id'])
                ->whereNotNull('completed_at')
                ->count();
            if ($linkedActions >= 2) {
                $patterns[] = $this->contract(
                    ManagementLearningPatternType::REPEATED_ACTION_NO_CLEAR_IMPROVEMENT,
                    'location',
                    [$issue['location_id']],
                    'issue_type:'.$issue['issue_type'],
                    $linkedActions,
                    $horizon,
                    sprintf('Issue "%s" at location %s remains without clear improvement after %d completed action(s).',
                        $issue['issue_type'],
                        $issue['location_name'],
                        $linkedActions),
                    'temporal_association_only',
                    'Signal improvement not observed; do not repeat the identical action without review.',
                    'operations_hq_review',
                );
            }
        }

        foreach ($bottlenecks as $location) {
            if ($location['tasks_assigned'] >= 3 && $location['tasks_completed'] > 0) {
                $patterns[] = $this->contract(
                    ManagementLearningPatternType::EXECUTION_BOTTLENECK,
                    'location',
                    [$location['location_id']],
                    'task_execution',
                    $location['tasks_assigned'],
                    $horizon,
                    sprintf('Location %d: %d task(s) assigned, %d completed, %d overdue; follow-through state %s.',
                        $location['location_id'],
                        $location['tasks_assigned'],
                        $location['tasks_completed'],
                        $location['overdue'],
                        $location['follow_through_state']),
                    'workflow_facts',
                    'Workflow execution facts only; not a staff quality judgment.',
                    'operations_review',
                );
            }
        }

        // Comparable location outliers within the same location group.
        $pairs = $this->outcomes->comparableLocations($tenant, $locationIds)['pairs'];
        foreach ($pairs as $pair) {
            if ($pair['comparability'] !== 'comparable') {
                continue;
            }
            $trends = $this->outcomes->locationTrends($tenant, [$pair['location_a'], $pair['location_b']], $horizon, $now)['locations'];
            $aState = $trends[$pair['location_a']]['review_velocity']['state'] ?? GreplioOutcomeState::INSUFFICIENT_DATA;
            $bState = $trends[$pair['location_b']]['review_velocity']['state'] ?? GreplioOutcomeState::INSUFFICIENT_DATA;
            if ($aState === GreplioOutcomeState::SUSTAINED_IMPROVEMENT && in_array($bState, [GreplioOutcomeState::WORSENING, GreplioOutcomeState::SUSTAINED_WORSENING], true)) {
                $patterns[] = $this->contract(
                    ManagementLearningPatternType::COMPARABLE_LOCATION_OUTLIER,
                    'location_group',
                    [$pair['location_a'], $pair['location_b']],
                    'review_velocity',
                    2,
                    $horizon,
                    sprintf('Within a comparable location group, location %d shows sustained review growth while location %d is worsening.', $pair['location_a'], $pair['location_b']),
                    'temporal_association_only',
                    'Same group comparability only; unrelated markets are never compared.',
                    'hq_review',
                );
            }
        }

        if ($patterns === []) {
            $patterns[] = $this->contract(
                ManagementLearningPatternType::INSUFFICIENT_DATA,
                'tenant',
                $locationIds,
                'all',
                0,
                $horizon,
                'No management learning pattern is supported by the current historical data.',
                'none',
                'Longitudinal intelligence requires more completed actions and observation periods.',
                'monitor',
            );
        }

        return [
            'patterns' => array_slice($patterns, 0, 5),
            'data_maturity' => $portfolio['data_maturity'],
            'derived_deterministically' => true,
            'no_ai_pattern_selection' => true,
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function contract(
        string $patternType,
        string $scope,
        array $locationIds,
        string $signal,
        int $sampleSize,
        string $horizon,
        string $facts,
        string $association,
        string $limitation,
        string $actionability,
    ): array {
        return [
            'pattern_type' => $patternType,
            'scope' => $scope,
            'locations' => $locationIds,
            'signal' => $signal,
            'sample_size' => $sampleSize,
            'time_period' => $horizon,
            'facts' => $facts,
            'association' => $association,
            'limitation' => $limitation,
            'actionability' => $actionability,
        ];
    }
}
