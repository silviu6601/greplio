<?php

namespace App\Services\Greplio\Operations;

use App\Constants\GreplioTrustActorType;
use App\Constants\GreplioTrustEventType;
use App\Constants\HqInitiativeStatus;
use App\Models\BusinessIssue;
use App\Models\HqOperationsInitiative;
use App\Models\Tenant;
use App\Services\Greplio\Autonomy\GreplioTrustRecordService;
use Illuminate\Support\Collection;

/**
 * Step 11A — cross-location HQ initiatives.
 *
 * Only recommended when the same normalized issue appears at >= 2 locations
 * with meaningful current evidence. An initiative never replaces per-location
 * actions, and its completion never claims issue resolution.
 */
class HqOperationsInitiativeService
{
    public const MIN_LOCATIONS = 2;

    public function __construct(
        private readonly GreplioTrustRecordService $trust,
    ) {}

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, array<string, mixed>>
     */
    public function patternsFor(Tenant $tenant, array $locationIds): Collection
    {
        $issues = BusinessIssue::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereIn('status', [
                BusinessIssue::STATUS_OPEN,
                BusinessIssue::STATUS_ACTION_PREPARED,
                BusinessIssue::STATUS_ACTION_IN_PROGRESS,
                BusinessIssue::STATUS_MONITORING,
                BusinessIssue::STATUS_IMPROVING,
            ])
            ->where('current_period_count', '>', 0)
            ->get();

        return $issues
            ->groupBy('issue_type')
            ->filter(fn (Collection $group): bool => $group->pluck('location_id')->unique()->count() >= self::MIN_LOCATIONS)
            ->map(function (Collection $group, string $issueType): array {
                $locations = $group->pluck('location_id')->unique()->values()->all();

                return [
                    'issue_type' => $issueType,
                    'location_ids' => $locations,
                    'location_count' => count($locations),
                    'issue_ids' => $group->pluck('id')->map(fn (mixed $id): int => (int) $id)->values()->all(),
                    'current_counts' => $group->pluck('current_period_count')->sum(),
                    'previous_counts' => $group->pluck('previous_period_count')->sum(),
                    'open_actions' => $group->filter(fn (BusinessIssue $issue): bool => $issue->action_resource_id !== null && $issue->action_status !== BusinessIssue::ACTION_COMPLETED)->count(),
                    'completed_actions' => $group->filter(fn (BusinessIssue $issue): bool => $issue->action_status === BusinessIssue::ACTION_COMPLETED)->count(),
                ];
            })
            ->values();
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    public function refresh(Tenant $tenant, array $locationIds): int
    {
        $created = 0;

        foreach ($this->patternsFor($tenant, $locationIds) as $pattern) {
            $initiative = HqOperationsInitiative::query()->firstOrNew([
                'tenant_id' => $tenant->id,
                'issue_type' => $pattern['issue_type'],
                'status' => HqInitiativeStatus::ACTIVE,
            ]);

            $initiative->fill([
                'title' => __('Reduce :issue complaints across locations', ['issue' => str_replace('_', ' ', $pattern['issue_type'])]),
                'affected_location_ids' => $pattern['location_ids'],
                'source_issue_ids' => $pattern['issue_ids'],
            ]);
            $initiative->save();

            if ($initiative->wasRecentlyCreated) {
                $created++;
                $this->trust->record(
                    $tenant,
                    'internal_analysis',
                    GreplioTrustEventType::DECIDED,
                    null,
                    'hq_operations',
                    'hq_operations_initiative',
                    (int) $initiative->id,
                    null,
                    null,
                    GreplioTrustActorType::GREPLIO,
                    null,
                    sprintf('Cross-location initiative created for %s affecting %d locations.', $pattern['issue_type'], $pattern['location_count']),
                );
            }
        }

        return $created;
    }

    /**
     * @return array<string, mixed>
     */
    public function outcomeSummary(Tenant $tenant, HqOperationsInitiative $initiative): array
    {
        $locationIds = $initiative->affected_location_ids ?? [];
        $issues = BusinessIssue::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('issue_type', $initiative->issue_type)
            ->get();

        return [
            'locations_affected' => count($locationIds),
            'locations_improving' => $issues->filter(fn (BusinessIssue $issue): bool => $issue->status === BusinessIssue::STATUS_IMPROVING)->count(),
            'locations_still_recurring' => $issues->filter(fn (BusinessIssue $issue): bool => in_array($issue->status, [
                BusinessIssue::STATUS_OPEN,
                BusinessIssue::STATUS_ACTION_PREPARED,
                BusinessIssue::STATUS_ACTION_IN_PROGRESS,
                BusinessIssue::STATUS_MONITORING,
            ], true))->count(),
            'locations_resolved' => $issues->filter(fn (BusinessIssue $issue): bool => $issue->status === BusinessIssue::STATUS_RESOLVED)->count(),
        ];
    }
}
