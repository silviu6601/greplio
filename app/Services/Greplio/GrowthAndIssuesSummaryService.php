<?php

namespace App\Services\Greplio;

use App\Constants\LocationStatus;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReviewRequestRecipientStatus;
use App\Models\BusinessIssue;
use App\Models\CustomerDataConnection;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\DataHub\CustomerDataSourceHealthService;
use App\Services\Greplio\Operations\GreplioOperationsActionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 6A — "Growth & Issues" page summary (read-only).
 *
 * Aggregates deterministic review-growth decisions, durable issues, prepared
 * campaigns/actions, and observed outcomes. Zero provider calls, zero AI
 * calls, zero writes on render.
 */
class GrowthAndIssuesSummaryService
{
    public function __construct(
        private readonly LocationAccessService $locationAccess,
        private readonly ReviewGrowthManagerDecisionService $reviewGrowth,
        private readonly BusinessIssueManagerService $issueManager,
        private readonly GreplioProofOfValueService $proof,
        private readonly ReviewRequestAudienceService $audience,
        private readonly ReviewRequestCampaignOutcomeService $outcome,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function summaryFor(Tenant $tenant, User $user): array
    {
        $locationIds = $this->locationAccess->accessibleLocationIds($user, $tenant)
            ->map(fn (int|string $id): int => (int) $id)
            ->values()
            ->all();

        $growth = $this->reviewGrowth->decisionsForLocations($tenant, $locationIds);
        $growthPriority = $this->reviewGrowth->priorityDecision($tenant, $locationIds);
        $issues = $this->issueManager->issuesFor($tenant, $locationIds)
            ->sortByDesc('last_observed_at')
            ->values();
        $activeIssues = $issues
            ->filter(fn (BusinessIssue $issue): bool => in_array($issue->status, [
                BusinessIssue::STATUS_OPEN,
                BusinessIssue::STATUS_ACTION_PREPARED,
                BusinessIssue::STATUS_ACTION_IN_PROGRESS,
                BusinessIssue::STATUS_MONITORING,
                BusinessIssue::STATUS_IMPROVING,
            ], true))
            ->take(5)
            ->values();
        $campaigns = ReviewRequestCampaign::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('metadata->created_by', ReviewGrowthCampaignPreparationService::PREPARED_BY)
            ->orderByDesc('id')
            ->with('location.reviewRequestCampaignRecipients')
            ->get();
        $actions = ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('source', 'business_issue')
            ->with(['businessIssue', 'assignedToUser', 'location'])
            ->orderBy('due_at')
            ->get();
        $audienceRows = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->where('status', LocationStatus::ACTIVE)
            ->orderBy('name')
            ->get()
            ->map(fn (Location $location): array => [
                'location_id' => (int) $location->id,
                'location_name' => (string) $location->name,
                'counts' => $this->audience->countsForLocation($location),
            ])
            ->values();
        $sourceHealth = app(CustomerDataSourceHealthService::class)->healthForLocations($tenant, $locationIds);
        $campaignDetail = $campaigns->map(function (ReviewRequestCampaign $campaign): array {
            $recipients = $campaign->location?->reviewRequestCampaignRecipients
                ?->filter(fn (ReviewRequestCampaignRecipient $row): bool => (int) $row->campaign_id === (int) $campaign->id)
                ?? collect();

            return [
                'id' => (int) $campaign->id,
                'location_id' => (int) $campaign->location_id,
                'location_name' => $campaign->location?->name,
                'status' => (string) $campaign->status,
                'channel' => (string) $campaign->channel,
                'message_body' => (string) $campaign->message_body,
                'review_url' => (string) $campaign->review_url,
                'approved_at' => $this->dateTimeOrNull($campaign->approved_at),
                'awaiting_approval' => $campaign->awaitingApproval(),
                'sent_count' => (int) $campaign->sent_count,
                'eligible_recipients_count' => (int) $campaign->eligible_recipients_count,
                'total_recipients' => (int) $campaign->total_recipients,
                'failed_count' => (int) $campaign->failed_count,
                'skipped_count' => (int) $campaign->skipped_count,
                'delivery_state' => $recipients
                    ->filter(fn (ReviewRequestCampaignRecipient $row): bool => $row->status === ReviewRequestRecipientStatus::SENT && filled($row->delivery_state))
                    ->pluck('delivery_state')
                    ->unique()
                    ->values()
                    ->all(),
                'clicks' => (int) $recipients->sum('click_count'),
                'clicked_recipients' => $recipients->filter(fn (ReviewRequestCampaignRecipient $row): bool => $row->clicked_at !== null)->count(),
                'outcome' => $this->outcome->outcomeFor($campaign),
                'funnel' => [
                    'eligible' => $recipients->filter(fn (ReviewRequestCampaignRecipient $row): bool => $row->is_selected)->count(),
                    'sent' => (int) $campaign->sent_count,
                    'provider_accepted' => $recipients
                        ->filter(fn (ReviewRequestCampaignRecipient $row): bool => $row->status === ReviewRequestRecipientStatus::SENT && filled($row->delivery_state))
                        ->count(),
                    'delivered' => $recipients
                        ->filter(fn (ReviewRequestCampaignRecipient $row): bool => $row->delivery_state === 'delivered')
                        ->count(),
                    'clicked' => $recipients->filter(fn (ReviewRequestCampaignRecipient $row): bool => $row->clicked_at !== null)->count(),
                    'reviews_observed_after_campaign' => (int) ($this->outcome->outcomeFor($campaign)['reviews_observed_after_campaign'] ?? 0),
                    'attribution' => 'temporal_association_only',
                ],
                'prepared_at' => $this->dateTimeOrNull($campaign->created_at),
            ];
        })->values();
        $operations = $this->operationsSummary($tenant, $locationIds, $actions, $issues);

        return [
            'measured' => $growth->isNotEmpty(),
            'review_growth' => [
                'locations' => $growth->all(),
                'priority' => $growthPriority,
            ],
            'issues' => $issues->map(fn (BusinessIssue $issue): array => $this->issueRow($issue))->all(),
            'active_issues' => $activeIssues->map(fn (BusinessIssue $issue): array => $this->issueRow($issue))->all(),
            'campaigns' => $campaigns->map(fn (ReviewRequestCampaign $campaign): array => [
                'id' => (int) $campaign->id,
                'location_id' => (int) $campaign->location_id,
                'status' => (string) $campaign->status,
                'channel' => (string) $campaign->channel,
                'message_body' => (string) $campaign->message_body,
                'sent_count' => (int) $campaign->sent_count,
                'prepared_at' => $this->dateTimeOrNull($campaign->created_at),
            ])->all(),
            'campaign_detail' => $campaignDetail->all(),
            'audience' => $audienceRows->all(),
            'audience_totals' => $this->audienceTotals($audienceRows),
            'customer_data' => [
                'source_health' => $sourceHealth->all(),
                'sources' => $this->connectionSummaries($tenant, $locationIds),
            ],
            'operations' => $operations,
            'actions' => $actions->map(fn (ReputationTask $task): array => [
                'id' => (int) $task->id,
                'location_id' => (int) $task->location_id,
                'title' => (string) $task->title,
                'status' => (string) $task->status,
                'issue_id' => (int) ($task->metadata['issue_id'] ?? 0),
                'completed_at' => $this->dateTimeOrNull($task->completed_at),
            ])->all(),
            'proof' => $this->proof->summaryFor($tenant),
            'empty' => $growth->isEmpty() && $issues->isEmpty(),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private function audienceTotals(Collection $rows): array
    {
        $totals = [
            'total' => 0,
            'eligible_email' => 0,
            'eligible_sms' => 0,
            'eligible_any' => 0,
            'suppressed' => 0,
            'cooldown_excluded' => 0,
            'invalid_contact' => 0,
        ];

        foreach ($rows as $row) {
            foreach ($totals as $key => $value) {
                $totals[$key] += (int) ($row['counts'][$key] ?? 0);
            }
        }

        return $totals;
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array<string, mixed>>
     */
    private function connectionSummaries(Tenant $tenant, array $locationIds): array
    {
        return CustomerDataConnection::query()
            ->where('tenant_id', $tenant->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn (CustomerDataConnection $connection): array => [
                'id' => (int) $connection->id,
                'name' => (string) $connection->name,
                'source_type' => (string) $connection->source_type,
                'status' => (string) $connection->status,
                'last_ingestion_at' => $this->dateTimeOrNull($connection->last_ingestion_at),
                'events_received' => (int) $connection->events_received,
                'events_accepted' => (int) $connection->events_accepted,
                'events_duplicate' => (int) $connection->events_duplicate,
                'events_invalid' => (int) $connection->events_invalid,
                'events_unresolved' => (int) $connection->events_unresolved,
                'recipients_created' => (int) $connection->recipients_created,
                'recipients_updated' => (int) $connection->recipients_updated,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, ReputationTask>  $actions
     * @param  Collection<int, BusinessIssue>  $issues
     * @return array<string, mixed>
     */
    private function operationsSummary(Tenant $tenant, array $locationIds, Collection $actions, Collection $issues): array
    {
        $activeStatuses = [ReputationTaskStatus::OPEN, ReputationTaskStatus::IN_PROGRESS, ReputationTaskStatus::OVERDUE];

        return [
            'actions' => $actions->map(fn (ReputationTask $task): array => [
                'id' => (int) $task->id,
                'location_id' => (int) $task->location_id,
                'location_name' => $task->location?->name,
                'issue_id' => (int) ($task->business_issue_id ?? $task->metadata['issue_id'] ?? 0),
                'issue_type' => (string) ($task->metadata['issue_type'] ?? ''),
                'title' => (string) $task->title,
                'description' => (string) $task->description,
                'status' => (string) $task->status,
                'assigned_to_user_id' => $task->assigned_to_user_id === null ? null : (int) $task->assigned_to_user_id,
                'assigned_name' => $task->assignedToUser?->name,
                'due_at' => $this->dateTimeOrNull($task->due_at),
                'completed_at' => $this->dateTimeOrNull($task->completed_at),
                'completion_note' => $task->completion_note,
                'evidence' => $task->metadata['evidence'] ?? [],
                'completion_criterion' => $task->metadata['completion_criterion'] ?? null,
                'overdue' => $task->status === ReputationTaskStatus::OVERDUE,
                'needs_owner' => $task->assigned_to_user_id === null && in_array($task->status, $activeStatuses, true),
            ])->values()->all(),
            'needs_you' => $actions
                ->filter(fn (ReputationTask $task): bool => ($task->assigned_to_user_id === null || $task->status === ReputationTaskStatus::OVERDUE)
                    && in_array($task->status, $activeStatuses, true))
                ->map(fn (ReputationTask $task): int => (int) $task->id)
                ->values()
                ->all(),
            'monitoring_outcomes' => $issues
                ->filter(fn (BusinessIssue $issue): bool => in_array($issue->status, [BusinessIssue::STATUS_MONITORING, BusinessIssue::STATUS_IMPROVING], true))
                ->map(fn (BusinessIssue $issue): array => [
                    'issue_id' => (int) $issue->id,
                    'location_id' => (int) $issue->location_id,
                    'location_name' => $issue->location?->name,
                    'issue_type' => (string) $issue->issue_type,
                    'outcome_state' => (string) $issue->outcome_state,
                    'current_value' => (int) $issue->current_value,
                    'baseline_value' => (int) $issue->baseline_value,
                    'early_signal' => $issue->metadata['early_current_value'] ?? null,
                ])
                ->values()
                ->all(),
            'resolved_history' => $issues
                ->filter(fn (BusinessIssue $issue): bool => $issue->status === BusinessIssue::STATUS_RESOLVED || $issue->resolved_at !== null)
                ->map(fn (BusinessIssue $issue): array => [
                    'issue_id' => (int) $issue->id,
                    'location_id' => (int) $issue->location_id,
                    'location_name' => $issue->location?->name,
                    'issue_type' => (string) $issue->issue_type,
                    'resolved_at' => $this->dateTimeOrNull($issue->resolved_at),
                    'previous_resolved_at' => $issue->metadata['previous_resolved_at'] ?? null,
                    'reopened' => isset($issue->metadata['previous_resolved_at']),
                ])
                ->values()
                ->all(),
            'health' => app(GreplioOperationsActionService::class)->operationsHealth($tenant, $locationIds),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function issueRow(BusinessIssue $issue): array
    {
        /** @var Location|null $location */
        $location = $issue->location;
        $task = $issue->action_resource_id !== null
            ? ReputationTask::query()->find((int) $issue->action_resource_id)
            : null;

        return [
            'id' => (int) $issue->id,
            'location_id' => (int) $issue->location_id,
            'location_name' => $location?->name,
            'issue_type' => (string) $issue->issue_type,
            'title' => (string) $issue->title,
            'summary' => (string) $issue->summary,
            'severity' => (string) $issue->severity,
            'status' => (string) $issue->status,
            'current_period_count' => (int) $issue->current_period_count,
            'previous_period_count' => (int) $issue->previous_period_count,
            'first_observed_at' => $this->dateTimeOrNull($issue->first_observed_at),
            'last_observed_at' => $this->dateTimeOrNull($issue->last_observed_at),
            'trend' => $issue->previous_period_count > 0
                ? ($issue->current_period_count < (int) ($issue->previous_period_count * 0.5)
                    ? 'improving'
                    : ($issue->current_period_count > $issue->previous_period_count ? 'worsening' : 'stable'))
                : ($issue->current_period_count > 0 ? 'new' : 'stable'),
            'action' => $task === null ? null : [
                'id' => (int) $task->id,
                'title' => (string) $task->title,
                'status' => (string) $task->status,
                'completed_at' => $this->dateTimeOrNull($task->completed_at),
            ],
            'outcome_state' => (string) $issue->outcome_state,
            'baseline_value' => $issue->baseline_value,
            'current_value' => $issue->current_value,
            'outcome_observed_at' => $this->dateTimeOrNull($issue->outcome_observed_at),
        ];
    }

    private function dateTimeOrNull(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse($value)->toDateTimeString();
    }
}
