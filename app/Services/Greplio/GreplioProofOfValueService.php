<?php

namespace App\Services\Greplio;

use App\Constants\ReputationTaskStatus;
use App\Models\BusinessIssue;
use App\Models\CustomerVisitEvent;
use App\Models\Location;
use App\Models\ReputationSourceLocation;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\Tenant;
use App\Services\Greplio\Autonomy\GreplioTrustRecordService;
use App\Services\Greplio\Competitive\CompetitiveGrowthIntelligenceService;
use App\Services\Greplio\Outcomes\GreplioOutcomeIntelligenceService;

/**
 * Step 6A — deterministic Proof of Value summary.
 *
 * Factual lifecycle counts only. Never claims revenue, ROI, or causation;
 * "reviews after action" is only reported as observed, never attributed.
 */
class GreplioProofOfValueService
{
    /**
     * @return array<string, mixed>
     */
    public function summaryFor(Tenant $tenant): array
    {
        $issues = BusinessIssue::query()->where('tenant_id', $tenant->id);
        $openStatuses = [
            BusinessIssue::STATUS_OPEN,
            BusinessIssue::STATUS_ACTION_PREPARED,
            BusinessIssue::STATUS_ACTION_IN_PROGRESS,
            BusinessIssue::STATUS_MONITORING,
            BusinessIssue::STATUS_IMPROVING,
        ];

        $actionsPrepared = ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->where('source', 'business_issue')
            ->count();
        $actionsCompleted = ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->where('source', 'business_issue')
            ->where('status', ReputationTaskStatus::COMPLETED)
            ->count();
        $campaignsPrepared = ReviewRequestCampaign::query()
            ->where('tenant_id', $tenant->id)
            ->where('metadata->created_by', ReviewGrowthCampaignPreparationService::PREPARED_BY)
            ->count();
        $campaignsApproved = ReviewRequestCampaign::query()
            ->where('tenant_id', $tenant->id)
            ->where('metadata->created_by', ReviewGrowthCampaignPreparationService::PREPARED_BY)
            ->whereNotNull('approved_at')
            ->count();
        $requestsSent = (int) ReviewRequestCampaign::query()
            ->where('tenant_id', $tenant->id)
            ->where('metadata->created_by', ReviewGrowthCampaignPreparationService::PREPARED_BY)
            ->sum('sent_count');
        $requestsQueued = ReviewRequestCampaignRecipient::query()
            ->where('tenant_id', $tenant->id)
            ->where('is_selected', true)
            ->where('status', 'pending')
            ->whereHas('campaign', fn ($query) => $query->where('metadata->created_by', ReviewGrowthCampaignPreparationService::PREPARED_BY))
            ->count();
        $linkClicks = (int) ReviewRequestCampaignRecipient::query()
            ->where('tenant_id', $tenant->id)
            ->whereHas('campaign', fn ($query) => $query->where('metadata->created_by', ReviewGrowthCampaignPreparationService::PREPARED_BY))
            ->sum('click_count');
        $customerEventsIngested = CustomerVisitEvent::query()
            ->where('tenant_id', $tenant->id)
            ->where('test_data', false)
            ->count();
        $eligibleRecipients = app(ReviewRequestAudienceService::class)->portfolioCounts(
            $tenant,
            Location::query()->where('tenant_id', $tenant->id)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
        );
        $outcome = app(ReviewRequestCampaignOutcomeService::class)->portfolioOutcome(
            $tenant,
            Location::query()->where('tenant_id', $tenant->id)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
        );

        $trust = app(GreplioTrustSummaryService::class)->summaryFor($tenant);
        $trustCounts = app(GreplioTrustRecordService::class)->lifecycleCounts($tenant);
        $autoExecuted = (int) $trustCounts['executed'];
        $operations = $this->operationsSummary($tenant);
        $multiSource = $this->multiSourceSummary($tenant);
        $locationIds = Location::query()->where('tenant_id', $tenant->id)->where('status', 'active')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $competitive = app(CompetitiveGrowthIntelligenceService::class)
            ->portfolioOpportunities($tenant, $locationIds);
        $outcomes = app(GreplioOutcomeIntelligenceService::class)->portfolioOutcomes($tenant, $locationIds, '90d');

        return [
            'issues_detected' => (clone $issues)->count(),
            'issues_open' => (clone $issues)->whereIn('status', $openStatuses)->count(),
            'issues_resolved' => (clone $issues)->where('status', BusinessIssue::STATUS_RESOLVED)->count(),
            'issues_improving' => (clone $issues)->where('status', BusinessIssue::STATUS_IMPROVING)->count(),
            'actions_prepared' => $actionsPrepared,
            'actions_completed' => $actionsCompleted,
            'campaigns_prepared' => $campaignsPrepared,
            'campaigns_approved' => $campaignsApproved,
            'campaigns_sent' => ReviewRequestCampaign::query()
                ->where('tenant_id', $tenant->id)
                ->where('metadata->created_by', ReviewGrowthCampaignPreparationService::PREPARED_BY)
                ->where('sent_count', '>', 0)
                ->count(),
            'requests_queued' => $requestsQueued,
            'requests_sent' => $requestsSent,
            'customer_events_ingested' => $customerEventsIngested,
            'eligible_recipients_identified' => (int) ($eligibleRecipients['eligible_any'] ?? 0),
            'requests_delivered' => 0,
            'requests_delivered_provable' => false,
            'request_link_clicks' => $linkClicks,
            'campaigns_with_review_activity' => $outcome['campaigns_with_observation'],
            'reviews_observed_after_campaign' => $outcome['reviews_observed_after_campaign'],
            'posts_published_verified' => $trust['content']['published_verified'],
            'replies_published' => $trust['reviews']['published'],
            'reviews_after_action' => null,
            'attributable_reviews' => null,
            'no_attribution_available' => true,
            'policy_authorized_actions' => (int) $trustCounts['policy_authorized'],
            'auto_executed_actions' => $autoExecuted,
            'verified_auto_actions' => (int) $trustCounts['verified'],
            'automation_line' => $autoExecuted > 0
                ? sprintf('Greplio automatically executed %d action%s under your approved policies.', $autoExecuted, $autoExecuted === 1 ? '' : 's')
                : null,
            'operations' => $operations,
            'external_sources_monitored' => $multiSource['sources_monitored'],
            'external_reviews_observed' => $multiSource['external_reviews_observed'],
            'multi_source_issues_identified' => $multiSource['multi_source_issues'],
            'no_external_causation_claim' => true,
            'market_opportunities_identified' => $competitive['actionable_markets'],
            'opportunities_already_handled' => collect($competitive['top_opportunities'])->filter(fn (array $row): bool => (bool) $row['already_handled'])->count(),
            'visibility_improvements_observed_afterward' => 0,
            'visibility_declines_observed_afterward' => 0,
            'no_competitive_causation_claim' => true,
            'issues_resolved_stable' => $outcomes['period_summary']['issues_resolved_stable'],
            'issues_reopened' => $outcomes['period_summary']['issues_reopened'],
            'actions_with_outcome_data' => $outcomes['period_summary']['actions_with_outcome_data'],
            'sustained_improvements' => $outcomes['period_summary']['actions_followed_by_improving'],
            'sustained_worsening' => $outcomes['period_summary']['actions_followed_by_worsening'],
            'review_growth_improvement_observed' => 0,
            'visibility_improvement_observed' => 0,
            'persistent_issues' => count($outcomes['persistent_issues']),
            'no_outcome_causation_claim' => true,
            'dashboard_line' => $this->dashboardLine((clone $issues)->whereIn('status', $openStatuses)->count(), $actionsPrepared, $actionsCompleted),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function multiSourceSummary(Tenant $tenant): array
    {
        return [
            'sources_monitored' => ReputationSourceLocation::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('status', ['matched', 'active'])
                ->distinct('source')
                ->count('source'),
            'external_reviews_observed' => Review::query()
                ->where('tenant_id', $tenant->id)
                ->where('source', '!=', 'google')
                ->whereNull('source_removed_at')
                ->count(),
            'multi_source_issues' => BusinessIssue::query()
                ->where('tenant_id', $tenant->id)
                ->whereNotNull('evidence_sources')
                ->get()
                ->filter(fn (BusinessIssue $issue): bool => count($issue->evidence_sources ?? []) >= 2)
                ->count(),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function operationsSummary(Tenant $tenant): array
    {
        $issues = BusinessIssue::query()->where('tenant_id', $tenant->id);
        $activeStatuses = [
            BusinessIssue::STATUS_OPEN,
            BusinessIssue::STATUS_ACTION_PREPARED,
            BusinessIssue::STATUS_ACTION_IN_PROGRESS,
            BusinessIssue::STATUS_MONITORING,
            BusinessIssue::STATUS_IMPROVING,
        ];
        $tasks = ReputationTask::query()->where('tenant_id', $tenant->id)->where('source', 'business_issue');

        return [
            'issues_detected' => (clone $issues)->count(),
            'issues_active' => (clone $issues)->whereIn('status', $activeStatuses)->count(),
            'issues_monitoring' => (clone $issues)->whereIn('status', [BusinessIssue::STATUS_MONITORING, BusinessIssue::STATUS_IMPROVING])->count(),
            'issues_improving' => (clone $issues)->where('status', BusinessIssue::STATUS_IMPROVING)->count(),
            'issues_worsening' => (clone $issues)->where('status', BusinessIssue::STATUS_MONITORING)->where('outcome_state', BusinessIssue::OUTCOME_WORSENING)->count(),
            'issues_resolved' => (clone $issues)->where('status', BusinessIssue::STATUS_RESOLVED)->count(),
            'issues_reopened' => (clone $issues)->whereNotNull('metadata->previous_resolved_at')->count(),
            'actions_prepared' => (clone $tasks)->count(),
            'actions_assigned' => (clone $tasks)->whereNotNull('assigned_to_user_id')->count(),
            'actions_completed' => (clone $tasks)->where('status', ReputationTaskStatus::COMPLETED)->count(),
            'actions_overdue' => (clone $tasks)->where('status', ReputationTaskStatus::OVERDUE)->count(),
        ];
    }

    private function dashboardLine(int $openIssues, int $actionsPrepared, int $actionsCompleted): ?string
    {
        if ($openIssues === 0) {
            return null;
        }

        return sprintf(
            'Greplio is tracking %d recurring customer issue%s%s.',
            $openIssues,
            $openIssues === 1 ? '' : 's',
            $actionsPrepared > 0 ? '; '.$actionsCompleted.' of '.$actionsPrepared.' operational action(s) completed' : '',
        );
    }
}
