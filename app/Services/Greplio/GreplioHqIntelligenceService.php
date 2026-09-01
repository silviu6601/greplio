<?php

namespace App\Services\Greplio;

use App\Constants\CustomerDataSourceHealth;
use App\Constants\GreplioActionType;
use App\Constants\GreplioAutonomyMode;
use App\Constants\GreplioTrustEventType;
use App\Constants\HqInitiativeStatus;
use App\Constants\LocationStatus;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\SocialPlatform;
use App\Models\BusinessIssue;
use App\Models\BusinessProfileSnapshot;
use App\Models\GreplioPortfolioRun;
use App\Models\GreplioTrustRecord;
use App\Models\HqOperationsInitiative;
use App\Models\LocalVisibilityManagerAnalysis;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestRecipient;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\Autonomy\GreplioAutonomyPolicyService;
use App\Services\Greplio\Autonomy\GreplioTrustRecordService;
use App\Services\Greplio\BundleSocial\LocationSocialDestinationResolver;
use App\Services\Greplio\Competitive\CompetitiveGrowthIntelligenceService;
use App\Services\Greplio\DataHub\CustomerDataSourceHealthService;
use App\Services\Greplio\GoLive\GreplioGoLiveReadinessService;
use App\Services\Greplio\Operations\GreplioOperationsActionService;
use App\Services\Greplio\Operations\HqOperationsInitiativeService;
use App\Services\Greplio\Outcomes\GreplioManagementLearningService;
use App\Services\Greplio\Outcomes\GreplioOutcomeIntelligenceService;
use App\Services\Greplio\Portfolio\GreplioNeedsYouService;
use App\Services\Greplio\ReputationSources\GreplioMultiSourceReputationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 7A — deterministic multi-location HQ intelligence + proof of value.
 *
 * Aggregates canonical specialized-manager outputs ONLY. No provider calls,
 * no AI calls, no writes. Location health is exposed as explicit dimensions,
 * never a blended score. Priority locations reuse NBA semantics; peer
 * benchmarks compare only comparable metrics; proof counts/timeline come
 * from real persisted lifecycle evidence with no causal attribution.
 */
class GreplioHqIntelligenceService
{
    public const MAX_PRIORITY_LOCATIONS = 5;

    public const MAX_ORGANIZATION_ISSUES = 3;

    public function __construct(
        private readonly LocationAccessService $locationAccess,
        private readonly GreplioNextBestActionService $nba,
        private readonly ReviewGrowthManagerDecisionService $reviewGrowth,
        private readonly BusinessIssueManagerService $issueManager,
        private readonly GreplioProofOfValueService $proof,
        private readonly GreplioTrustSummaryService $trust,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function intelligenceFor(Tenant $tenant, User $user, string $period = '30d'): array
    {
        $locationIds = $this->locationAccess->accessibleLocationIds($user, $tenant)
            ->map(fn (int|string $id): int => (int) $id)
            ->values()
            ->all();
        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->where('status', LocationStatus::ACTIVE)
            ->orderBy('name')
            ->get();

        $nba = $this->nba->determineFor($tenant, $user);
        $rows = $locations->map(fn (Location $location): array => $this->portfolioRow($location, $nba, $period))->values();
        $priorityLocations = $this->priorityLocations($rows);
        $organizationIssues = $this->organizationIssues($tenant, $locationIds);
        $benchmarks = $this->peerBenchmarks($rows);
        $growthPortfolio = $this->reviewGrowthPortfolio($tenant, $rows);
        $proof = $this->proof->summaryFor($tenant);
        $proofCounts = $this->proofCountsByPeriod($tenant, $locationIds);
        $autonomy = $this->autonomyFacts($tenant, $rows);
        $operations = $this->operationsFacts($tenant, $locationIds);
        $goLive = app(GreplioGoLiveReadinessService::class)->tenantReadiness($tenant, $locationIds);
        $needsYou = app(GreplioNeedsYouService::class)->summaryFor($tenant, $user);
        $operatingCycle = $this->operatingCycleFacts($tenant);
        $multiSource = app(GreplioMultiSourceReputationService::class)->portfolioReputation($tenant, $locationIds);
        $competitive = app(CompetitiveGrowthIntelligenceService::class)->portfolioOpportunities($tenant, $locationIds);
        $outcomeIntelligence = app(GreplioOutcomeIntelligenceService::class)->portfolioOutcomes($tenant, $locationIds, '90d');
        $managementLearning = app(GreplioManagementLearningService::class)->patterns($tenant, $locationIds, '90d');

        return [
            'period' => $period,
            'total_locations' => $rows->count(),
            'locations_needing_attention' => $rows
                ->filter(fn (array $row): bool => in_array($row['attention_state'], ['needs_attention', 'attention'], true))
                ->count(),
            'executive_summary' => $this->executiveSummary($rows, $organizationIssues, $proof),
            'canonical_nba' => $nba['winner'],
            'priority_locations' => $priorityLocations,
            'locations' => $rows->all(),
            'organization_issues' => $organizationIssues,
            'peer_benchmarks' => $benchmarks,
            'review_growth' => $growthPortfolio,
            'proof' => $proof,
            'proof_counts' => $proofCounts,
            'proof_timeline' => $this->proofTimeline($tenant, $locationIds, $period),
            'recipient_source_available' => $this->recipientSourceAvailable($tenant, $locationIds),
            'autonomy' => $autonomy,
            'operations' => $operations,
            'go_live' => [
                'portfolio_state' => $goLive['portfolio_state'],
                'total_locations' => $goLive['total_locations'],
                'ready_locations' => $goLive['ready_locations'],
                'action_required_locations' => $goLive['action_required_locations'],
                'blocked_locations' => $goLive['blocked_locations'],
                'top_blockers' => array_slice($goLive['blockers'], 0, 5),
                'go_live_at' => $tenant->go_live_at?->toDateTimeString(),
                'no_opaque_score' => true,
            ],
            'needs_you' => $needsYou,
            'operating_cycle' => $operatingCycle,
            'multi_source' => $multiSource,
            'competitive_growth' => $competitive,
            'outcomes_and_learning' => [
                'period_summary' => $outcomeIntelligence['period_summary'],
                'sustained_improvements' => array_slice($outcomeIntelligence['sustained_improvements'], 0, 5),
                'worsening_signals' => array_slice($outcomeIntelligence['worsening_signals'], 0, 5),
                'reopened_issues' => array_slice($outcomeIntelligence['reopened_issues'], 0, 5),
                'persistent_issues' => array_slice($outcomeIntelligence['persistent_issues'], 0, 5),
                'execution_bottlenecks' => array_slice($outcomeIntelligence['execution_bottlenecks'], 0, 5),
                'management_patterns' => $managementLearning['patterns'],
                'data_maturity' => $outcomeIntelligence['data_maturity'],
                'no_opaque_score' => true,
                'causality' => 'not_claimed',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function operatingCycleFacts(Tenant $tenant): array
    {
        $lastRun = GreplioPortfolioRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', '!=', 'dry_run')
            ->latest('started_at')
            ->first();

        return [
            'last_successful_cycle' => $lastRun?->completed_at?->toDateTimeString(),
            'locations_processed' => $lastRun?->locations_considered ?? 0,
            'automatic_actions' => $lastRun?->actions_auto_executed ?? 0,
            'human_exceptions' => $lastRun?->actions_waiting_human ?? 0,
            'failed_locations' => $lastRun?->failures ?? 0,
            'next_executive_report' => WeeklyReport::query()
                ->where('tenant_id', $tenant->id)
                ->latest('created_at')
                ->first()?->created_at?->toDateTimeString(),
            'no_technical_job_names' => true,
        ];
    }

    /**
     * Step 11A — bounded operations facts for HQ. No fake score.
     *
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function operationsFacts(Tenant $tenant, array $locationIds): array
    {
        $health = app(GreplioOperationsActionService::class)->operationsHealth($tenant, $locationIds);
        $initiatives = HqOperationsInitiative::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', HqInitiativeStatus::ACTIVE)
            ->get();

        $exceptions = collect();
        $unassigned = ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('source', 'business_issue')
            ->whereNull('assigned_to_user_id')
            ->whereIn('status', ['open', 'in_progress', 'overdue'])
            ->with('location')
            ->limit(3)
            ->get();
        foreach ($unassigned as $task) {
            $exceptions->push(sprintf('Action "%s" at %s needs an owner.', $task->title, $task->location?->name ?? __('this location')));
        }

        $overdue = ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('source', 'business_issue')
            ->where('status', 'overdue')
            ->with('location')
            ->limit(3)
            ->get();
        foreach ($overdue as $task) {
            $exceptions->push(sprintf('Action "%s" at %s is overdue.', $task->title, $task->location?->name ?? __('this location')));
        }

        $worsening = BusinessIssue::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('status', BusinessIssue::STATUS_MONITORING)
            ->where('outcome_state', BusinessIssue::OUTCOME_WORSENING)
            ->with('location')
            ->limit(3)
            ->get();
        foreach ($worsening as $issue) {
            $exceptions->push(sprintf('Issue signal worsening at %s despite completed action.', $issue->location?->name ?? __('this location')));
        }

        $reopened = BusinessIssue::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereNotNull('metadata->previous_resolved_at')
            ->whereIn('status', [
                BusinessIssue::STATUS_OPEN,
                BusinessIssue::STATUS_ACTION_PREPARED,
                BusinessIssue::STATUS_ACTION_IN_PROGRESS,
                BusinessIssue::STATUS_MONITORING,
            ])
            ->with('location')
            ->limit(3)
            ->get();
        foreach ($reopened as $issue) {
            $exceptions->push(sprintf('Resolved issue recurred at %s.', $issue->location?->name ?? __('this location')));
        }

        foreach ($initiatives as $initiative) {
            $exceptions->push(sprintf('Cross-location initiative "%s" is active.', $initiative->title));
        }

        return [
            'health' => $health,
            'exceptions' => $exceptions->take(8)->values()->all(),
            'exceptions_count' => $exceptions->count(),
            'initiatives' => $initiatives->map(fn (HqOperationsInitiative $initiative): array => [
                'id' => (int) $initiative->id,
                'title' => (string) $initiative->title,
                'issue_type' => (string) $initiative->issue_type,
                'status' => (string) $initiative->status,
                ...app(HqOperationsInitiativeService::class)->outcomeSummary($tenant, $initiative),
            ])->values()->all(),
            'no_operations_score' => true,
        ];
    }

    /**
     * Step 10A — concise autonomy / trust facts for HQ. No autonomy score.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function autonomyFacts(Tenant $tenant, Collection $rows): array
    {
        $policy = app(GreplioAutonomyPolicyService::class);
        $trust = app(GreplioTrustRecordService::class);
        $locations = Location::query()->where('tenant_id', $tenant->id)->where('status', LocationStatus::ACTIVE)->get();

        $autopilot = [];
        $paused = [];
        foreach ($locations as $location) {
            $sendPolicy = $policy->effectivePolicy($tenant, $location, GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND);
            $postPolicy = $policy->effectivePolicy($tenant, $location, GreplioActionType::GOOGLE_POST_PUBLICATION);

            if ($sendPolicy['mode'] === GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS
                || $postPolicy['mode'] === GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS) {
                $autopilot[] = (string) $location->name;
            }

            if ($sendPolicy['mode'] === GreplioAutonomyMode::PAUSED
                || $postPolicy['mode'] === GreplioAutonomyMode::PAUSED) {
                $paused[] = (string) $location->name;
            }
        }

        $exceptions = collect();
        $failed = GreplioTrustRecord::query()
            ->where('tenant_id', $tenant->id)
            ->where('event_type', GreplioTrustEventType::FAILED)
            ->where('occurred_at', '>=', now()->subDays(7))
            ->with('location')
            ->orderByDesc('id')
            ->limit(5)
            ->get();
        foreach ($failed as $record) {
            $exceptions->push(sprintf('Automatic %s failed for %s.', str_replace('_', ' ', (string) $record->action_type), $record->location?->name ?? __('this location')));
        }

        $exceptions = $exceptions->merge($paused !== [] ? [__('Automation is paused for: ').implode(', ', $paused)] : []);
        $pendingApproval = ReviewRequestCampaign::query()
            ->where('tenant_id', $tenant->id)
            ->where('metadata->created_by', ReviewGrowthCampaignPreparationService::PREPARED_BY)
            ->whereIn('status', ['draft', 'ready'])
            ->whereNull('approved_at')
            ->count();
        $readyPosts = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('publish_status', 'ready')
            ->count();

        return [
            'locations_in_autopilot' => $autopilot,
            'locations_paused' => $paused,
            'auto_actions_7d' => $trust->executedCount($tenant, '%', null, now()->subDays(7)),
            'auto_actions_30d' => $trust->executedCount($tenant, '%', null, now()->subDays(30)),
            'failed_auto_actions_7d' => $failed->count(),
            'verified_auto_actions_30d' => GreplioTrustRecord::query()
                ->where('tenant_id', $tenant->id)
                ->where('event_type', GreplioTrustEventType::VERIFIED)
                ->where('occurred_at', '>=', now()->subDays(30))
                ->count(),
            'actions_requiring_approval' => $pendingApproval + $readyPosts,
            'exceptions' => $exceptions->values()->all(),
            'no_autonomy_score' => true,
        ];
    }

    /**
     * Factual proof-of-value counts per supported period. No causal claims.
     *
     * @param  array<int, int>  $locationIds
     * @return array<string, array<string, int>>
     */
    private function proofCountsByPeriod(Tenant $tenant, array $locationIds): array
    {
        $periods = ['7d' => now()->subDays(7), '30d' => now()->subDays(30)];

        $counts = [];
        foreach ($periods as $key => $since) {
            $counts[$key] = $this->proofCounts($tenant, $locationIds, $since);
        }
        $counts['all_time'] = $this->proofCounts($tenant, $locationIds, null);

        return $counts;
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, int>
     */
    private function proofCounts(Tenant $tenant, array $locationIds, ?Carbon $since): array
    {
        $scope = fn ($query) => $query
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->when($since !== null, fn ($query) => $query->where('created_at', '>=', $since));

        $issues = $scope(BusinessIssue::query())->count();
        $actionsPrepared = $scope(ReputationTask::query()->where('source', 'business_issue'))->count();
        $actionsCompleted = $scope(ReputationTask::query()->where('source', 'business_issue')->where('status', ReputationTaskStatus::COMPLETED))
            ->when($since !== null, fn ($query) => $query->where('completed_at', '>=', $since))
            ->count();
        $campaigns = $scope(ReviewRequestCampaign::query()->where('metadata->created_by', ReviewGrowthCampaignPreparationService::PREPARED_BY))->count();
        $campaignsApproved = ReviewRequestCampaign::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('metadata->created_by', ReviewGrowthCampaignPreparationService::PREPARED_BY)
            ->when($since !== null, fn ($query) => $query->where('approved_at', '>=', $since))
            ->whereNotNull('approved_at')
            ->count();
        $requestsSent = ReviewRequestCampaign::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('metadata->created_by', ReviewGrowthCampaignPreparationService::PREPARED_BY)
            ->when($since !== null, fn ($query) => $query->where('last_sent_at', '>=', $since))
            ->sum('sent_count');
        $linkClicks = ReviewRequestCampaignRecipient::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->when($since !== null, fn ($query) => $query->where('clicked_at', '>=', $since))
            ->whereHas('campaign', fn ($query) => $query->where('metadata->created_by', ReviewGrowthCampaignPreparationService::PREPARED_BY))
            ->sum('click_count');
        $reviewActivityObserved = app(ReviewRequestCampaignOutcomeService::class)->portfolioOutcome($tenant, $locationIds)['campaigns_with_observation'];

        $verifiedPosts = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('publish_status', BundleGooglePostPublisher::STATUS_PUBLISHED)
            ->whereNotNull('provider_confirmed_at')
            ->when($since !== null, fn ($query) => $query->where('provider_confirmed_at', '>=', $since))
            ->count();

        $publishedReplies = ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('publish_status', ReviewReplyPublishStatus::PUBLISHED)
            ->whereNotNull('published_at')
            ->when($since !== null, fn ($query) => $query->where('published_at', '>=', $since))
            ->count();

        $visibilityAnalyses = LocalVisibilityManagerAnalysis::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', LocalVisibilityManagerAnalysis::STATUS_ACCEPTED)
            ->when($since !== null, fn ($query) => $query->where('generated_at', '>=', $since))
            ->count();

        return [
            'issues_detected' => $issues,
            'actions_prepared' => $actionsPrepared,
            'actions_completed' => $actionsCompleted,
            'campaigns_prepared' => $campaigns,
            'campaigns_approved' => $campaignsApproved,
            'requests_sent' => $requestsSent,
            'request_link_clicks' => $linkClicks,
            'review_activity_observed_after_campaign' => $reviewActivityObserved,
            'posts_published_verified' => $verifiedPosts,
            'replies_published' => $publishedReplies,
            'visibility_analyses_accepted' => $visibilityAnalyses,
        ];
    }

    /**
     * @param  array<string, mixed>  $nba
     * @return array<string, mixed>
     */
    private function portfolioRow(Location $location, array $nba, string $period): array
    {
        $growth = $this->reviewGrowth->decisionFor($location);
        /** @var Tenant|null $tenant */
        $tenant = Tenant::query()->find($location->tenant_id);
        $issues = $tenant === null
            ? collect()
            : $this->issueManager->issuesFor($tenant, [$location->id]);
        $openIssues = $issues
            ->filter(fn (BusinessIssue $issue): bool => in_array($issue->status, [
                BusinessIssue::STATUS_OPEN,
                BusinessIssue::STATUS_ACTION_PREPARED,
                BusinessIssue::STATUS_ACTION_IN_PROGRESS,
                BusinessIssue::STATUS_MONITORING,
                BusinessIssue::STATUS_IMPROVING,
            ], true));
        $preparedActions = ReputationTask::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('source', 'business_issue')
            ->count();
        $completedActions = ReputationTask::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('source', 'business_issue')
            ->where('status', ReputationTaskStatus::COMPLETED)
            ->count();
        $snapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();
        $reviews30d = Review::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('reviewed_at', '>=', now()->subDays(30))
            ->count();
        $preparedPosts = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->count();
        $verifiedPosts = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('publish_status', BundleGooglePostPublisher::STATUS_PUBLISHED)
            ->whereNotNull('provider_confirmed_at')
            ->count();
        $connection = $this->googleConnected($location);
        $locationCandidates = collect($nba['candidates_considered'])
            ->filter(fn (array $candidate): bool => (int) ($candidate['target_location_id'] ?? 0) === (int) $location->id)
            ->sortBy(fn (array $candidate): int => $this->nbaPriorityOrder($candidate['priority_class'] ?? ''))
            ->values();
        $best = $locationCandidates->first();

        $attentionState = $this->attentionState($best, $openIssues->count(), $growth['state'], $connection);

        return [
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'rating' => $snapshot?->rating,
            'total_reviews' => $snapshot?->review_count,
            'reviews_last_30d' => $reviews30d,
            'review_growth_state' => $growth['state'],
            'open_reputation_risk' => $openIssues
                ->filter(fn (BusinessIssue $issue): bool => $issue->severity === 'high')
                ->count(),
            'open_issues' => $openIssues->count(),
            'issues_trend' => $openIssues
                ->filter(fn (BusinessIssue $issue): bool => $issue->current_period_count > $issue->previous_period_count)
                ->count(),
            'prepared_actions' => $preparedActions,
            'completed_actions' => $completedActions,
            'content_state' => $preparedPosts > 0 ? 'prepared_work_exists' : 'no_prepared_work',
            'prepared_posts' => $preparedPosts,
            'google_connection' => $connection ? 'verified' : 'not_verified',
            'visibility_priority' => $best !== null && $best['source_manager'] === 'local_visibility' ? $best['action_type'] : null,
            'profile_state' => $this->profileState($location),
            'next_action' => $best,
            'attention_state' => $attentionState,
            'proof_events_30d' => $this->proofEventsForLocation($location)->count(),
            'last_meaningful_activity' => $this->lastActivity($location),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function priorityLocations(Collection $rows): array
    {
        return $rows
            ->filter(fn (array $row): bool => $row['next_action'] !== null)
            ->sort(function (array $a, array $b): int {
                $byClass = $this->nbaPriorityOrder($a['next_action']['priority_class'] ?? '')
                    <=> $this->nbaPriorityOrder($b['next_action']['priority_class'] ?? '');
                if ($byClass !== 0) {
                    return $byClass;
                }

                $aBurden = (int) $a['open_issues'] + (int) $a['open_reputation_risk'];
                $bBurden = (int) $b['open_issues'] + (int) $b['open_reputation_risk'];
                if ($aBurden !== $bBurden) {
                    return $bBurden <=> $aBurden;
                }

                return (int) $a['location_id'] <=> (int) $b['location_id'];
            })
            ->take(self::MAX_PRIORITY_LOCATIONS)
            ->values()
            ->map(fn (array $row): array => [
                'location_id' => $row['location_id'],
                'location_name' => $row['location_name'],
                'primary_reason' => $row['next_action']['title'] ?? '',
                'source_manager' => $row['next_action']['source_manager'] ?? '',
                'action_type' => $row['next_action']['action_type'] ?? '',
                'priority_class' => $row['next_action']['priority_class'] ?? '',
                'why_now' => $row['next_action']['why_now'] ?? '',
                'needs_human' => (bool) ($row['next_action']['needs_human'] ?? false),
                'prepared_work_exists' => (bool) ($row['next_action']['prepared_work_exists'] ?? false),
                'deep_link' => $row['next_action']['deep_link'] ?? '',
                'secondary_signals' => [
                    'open_issues' => $row['open_issues'],
                    'open_reputation_risk' => $row['open_reputation_risk'],
                    'google_connection' => $row['google_connection'],
                    'review_growth_state' => $row['review_growth_state'],
                ],
            ])
            ->all();
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array<string, mixed>>
     */
    private function organizationIssues(Tenant $tenant, array $locationIds): array
    {
        $issues = $this->issueManager->issuesFor($tenant, $locationIds);
        $byType = $issues->groupBy('issue_type');
        $rows = [];

        foreach ($byType as $type => $group) {
            if (count($group) < 2) {
                continue;
            }

            $openStatuses = [
                BusinessIssue::STATUS_OPEN,
                BusinessIssue::STATUS_ACTION_PREPARED,
                BusinessIssue::STATUS_ACTION_IN_PROGRESS,
                BusinessIssue::STATUS_MONITORING,
                BusinessIssue::STATUS_IMPROVING,
            ];
            $open = $group->filter(fn (BusinessIssue $issue): bool => in_array($issue->status, $openStatuses, true));
            $rows[] = [
                'issue_type' => (string) $type,
                'locations_affected' => $group->pluck('location_id')->unique()->count(),
                'current_evidence_count' => $group->sum('current_period_count'),
                'previous_comparable_count' => $group->sum('previous_period_count'),
                'trend' => $group->sum('current_period_count') > $group->sum('previous_period_count') ? 'worsening' : ($group->sum('current_period_count') < $group->sum('previous_period_count') ? 'improving' : 'stable'),
                'open_actions' => $open->filter(fn (BusinessIssue $issue): bool => $issue->action_resource_id !== null)->count(),
                'completed_actions' => $open->filter(fn (BusinessIssue $issue): bool => $issue->action_status === BusinessIssue::ACTION_COMPLETED)->count(),
                'outcome_state' => $open->pluck('outcome_state')->unique()->values()->all(),
            ];
        }

        return collect($rows)
            ->sortByDesc(fn (array $row): int => $row['locations_affected'] * 100 + $row['current_evidence_count'])
            ->take(self::MAX_ORGANIZATION_ISSUES)
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function peerBenchmarks(Collection $rows): array
    {
        $velocityMedian = $this->median($rows->pluck('reviews_last_30d')->all());
        $ratingMedian = $this->median(array_values(array_filter($rows->pluck('rating')->all(), fn (mixed $v): bool => $v !== null)));
        $issuesMedian = $this->median($rows->pluck('open_issues')->all());

        return [
            'review_velocity_median' => $velocityMedian,
            'rating_median' => $ratingMedian,
            'open_issues_median' => $issuesMedian,
            'comparables' => [
                'review_velocity' => $rows->map(fn (array $row): array => [
                    'location_name' => $row['location_name'],
                    'value' => $row['reviews_last_30d'],
                    'vs_median' => $this->vsMedian($row['reviews_last_30d'], $velocityMedian),
                ])->values()->all(),
                'open_issues' => $rows->map(fn (array $row): array => [
                    'location_name' => $row['location_name'],
                    'value' => $row['open_issues'],
                    'vs_median' => $this->vsMedian($row['open_issues'], $issuesMedian),
                ])->values()->all(),
                'rating' => $rows->map(fn (array $row): array => [
                    'location_name' => $row['location_name'],
                    'value' => $row['rating'],
                    'vs_median' => $row['rating'] !== null && $ratingMedian !== null
                        ? ($row['rating'] > $ratingMedian ? 'above' : ($row['rating'] < $ratingMedian ? 'below' : 'at'))
                        : null,
                ])->filter(fn (array $row): bool => $row['value'] !== null)->values()->all(),
            ],
            'note' => 'Only comparable metrics are benchmarked; visibility positions are never compared across different markets/origins.',
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function reviewGrowthPortfolio(Tenant $tenant, Collection $rows): array
    {
        $campaigns = ReviewRequestCampaign::query()
            ->where('tenant_id', $tenant->id)
            ->where('metadata->created_by', ReviewGrowthCampaignPreparationService::PREPARED_BY)
            ->get();
        $audience = app(ReviewRequestAudienceService::class)->portfolioCounts(
            $tenant,
            Location::query()->where('tenant_id', $tenant->id)->where('status', LocationStatus::ACTIVE)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
        );
        $outcome = app(ReviewRequestCampaignOutcomeService::class)->portfolioOutcome(
            $tenant,
            Location::query()->where('tenant_id', $tenant->id)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
        );
        $clicks30d = ReviewRequestCampaignRecipient::query()
            ->where('tenant_id', $tenant->id)
            ->where('clicked_at', '>=', now()->subDays(30))
            ->whereHas('campaign', fn ($query) => $query->where('metadata->created_by', ReviewGrowthCampaignPreparationService::PREPARED_BY))
            ->sum('click_count');
        $sourceHealth = app(CustomerDataSourceHealthService::class)
            ->healthForLocations(
                $tenant,
                Location::query()->where('tenant_id', $tenant->id)->where('status', LocationStatus::ACTIVE)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
            );
        $minEligible = max(1, (int) config('services.greplio.review_growth.min_eligible_recipients', 3));
        $eligibleByLocation = collect($sourceHealth->all())->mapWithKeys(function (array $row): array {
            $location = Location::query()->find((int) $row['location_id']);
            $counts = $location === null ? [] : app(ReviewRequestAudienceService::class)->countsForLocation($location);

            return [(int) $row['location_id'] => max($counts['eligible_email'] ?? 0, $counts['eligible_sms'] ?? 0)];
        })->all();
        $sent30d = ReviewRequestCampaign::query()
            ->where('tenant_id', $tenant->id)
            ->where('metadata->created_by', ReviewGrowthCampaignPreparationService::PREPARED_BY)
            ->where('last_sent_at', '>=', now()->subDays(30))
            ->sum('sent_count');

        return [
            'healthy' => $rows->filter(fn (array $row): bool => $row['review_growth_state'] === ReviewGrowthManagerDecisionService::STATE_CONSISTENT)->count(),
            'low_velocity' => $rows->filter(fn (array $row): bool => in_array($row['review_growth_state'], [
                ReviewGrowthManagerDecisionService::STATE_LOW_REVIEW_VELOCITY,
                ReviewGrowthManagerDecisionService::STATE_LONG_TIME_SINCE_LAST_REVIEW,
            ], true))->pluck('location_name')->values()->all(),
            'campaigns_prepared' => $campaigns->count(),
            'campaigns_awaiting_approval' => $campaigns->filter(fn (ReviewRequestCampaign $c): bool => in_array($c->status, ['draft', 'ready'], true))->count(),
            'campaigns_sent' => $campaigns->filter(fn (ReviewRequestCampaign $c): bool => (int) $c->sent_count > 0)->count(),
            'requests_sent_total' => $campaigns->sum('sent_count'),
            'requests_sent_30d' => (int) $sent30d,
            'link_clicks_30d' => (int) $clicks30d,
            'recipients_available' => $campaigns->sum('total_recipients'),
            'recipient_source_count' => ReviewRequestRecipient::query()
                ->where('tenant_id', $tenant->id)
                ->count(),
            'eligible_review_request_recipients' => (int) $audience['eligible_any'],
            'eligible_by_email' => (int) $audience['eligible_email'],
            'eligible_by_sms' => (int) $audience['eligible_sms'],
            'locations_with_enough_audience' => $rows->filter(fn (array $row): bool => in_array($row['review_growth_state'], [
                ReviewGrowthManagerDecisionService::STATE_LOW_REVIEW_VELOCITY,
                ReviewGrowthManagerDecisionService::STATE_LONG_TIME_SINCE_LAST_REVIEW,
                ReviewGrowthManagerDecisionService::STATE_CONSISTENT,
            ], true))->filter(fn (array $row): bool => (int) ($eligibleByLocation[(int) $row['location_id']] ?? 0) >= $minEligible)->pluck('location_name')->values()->all(),
            'locations_without_source' => $sourceHealth->filter(fn (array $row): bool => $row['state'] === CustomerDataSourceHealth::NOT_CONFIGURED)->pluck('location_name')->values()->all(),
            'locations_with_stale_source' => $sourceHealth->filter(fn (array $row): bool => in_array($row['state'], [
                CustomerDataSourceHealth::STALE,
                CustomerDataSourceHealth::ERROR,
            ], true))->pluck('location_name')->values()->all(),
            'locations_actively_sending' => $campaigns->filter(fn (ReviewRequestCampaign $c): bool => in_array($c->status, [
                ReviewRequestCampaignStatus::SENDING,
                ReviewRequestCampaignStatus::SCHEDULED,
            ], true))->pluck('location.name')->filter()->values()->all(),
            'source_health' => $sourceHealth->map(fn (array $row): array => [
                'location_id' => $row['location_id'],
                'location_name' => $row['location_name'],
                'state' => $row['state'],
            ])->values()->all(),
            'locations_with_low_review_velocity' => $rows->filter(fn (array $row): bool => in_array($row['review_growth_state'], [
                ReviewGrowthManagerDecisionService::STATE_LOW_REVIEW_VELOCITY,
                ReviewGrowthManagerDecisionService::STATE_LONG_TIME_SINCE_LAST_REVIEW,
            ], true))->pluck('location_name')->values()->all(),
            'post_campaign_review_activity' => [
                'campaigns_with_observation' => $outcome['campaigns_with_observation'],
                'campaigns_awaiting_review_data' => $outcome['campaigns_awaiting_review_data'],
                'reviews_observed_after_campaign' => $outcome['reviews_observed_after_campaign'],
                'attribution_available' => false,
            ],
            'reviews_after_campaign' => null,
            'attribution_available' => false,
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array<string, mixed>>
     */
    private function proofTimeline(Tenant $tenant, array $locationIds, string $period): array
    {
        $since = $this->periodStart($period);
        $events = [];
        $locationNames = Location::query()
            ->whereIn('id', $locationIds)
            ->pluck('name', 'id')
            ->map(fn (mixed $name): string => (string) $name)
            ->all();

        foreach (BusinessIssue::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('created_at', '>=', $since)
            ->get() as $issue) {
            $events[] = $this->event($issue->created_at, $locationNames[$issue->location_id] ?? null, 'Issues', 'issue_detected', $issue->title, $issue->summary, 'business_issue', (int) $issue->id, $issue->status, null, 'growth_and_issues');
        }

        foreach (ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('source', 'business_issue')
            ->get() as $task) {
            if ($task->created_at >= $since) {
                $events[] = $this->event($task->created_at, $locationNames[$task->location_id] ?? null, 'Issues', 'action_prepared', $task->title, 'Operational action prepared from a recurring issue.', 'reputation_task', (int) $task->id, $task->status, null, 'growth_and_issues');
            }
            if ($task->completed_at !== null && $task->completed_at >= $since) {
                $events[] = $this->event($task->completed_at, $locationNames[$task->location_id] ?? null, 'Issues', 'action_completed', $task->title, 'Operational action marked completed.', 'reputation_task', (int) $task->id, 'completed', null, 'growth_and_issues');
            }
        }

        foreach (ReviewRequestCampaign::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('metadata->created_by', ReviewGrowthCampaignPreparationService::PREPARED_BY)
            ->get() as $campaign) {
            if ($campaign->created_at >= $since) {
                $events[] = $this->event($campaign->created_at, $locationNames[$campaign->location_id] ?? null, 'Reviews', 'review_campaign_prepared', $campaign->name, 'Neutral review request campaign prepared (nothing sent).', 'review_request_campaign', (int) $campaign->id, $campaign->status, null, 'growth_and_issues');
            }
            if ($campaign->approved_at !== null && $campaign->approved_at >= $since) {
                $events[] = $this->event($campaign->approved_at, $locationNames[$campaign->location_id] ?? null, 'Reviews', 'campaign_approved', $campaign->name, 'Campaign approved by a human; audience frozen.', 'review_request_campaign', (int) $campaign->id, 'approved', null, 'growth_and_issues');
            }
            if ($campaign->last_sent_at !== null && $campaign->last_sent_at >= $since && (int) $campaign->sent_count > 0) {
                $events[] = $this->event($campaign->last_sent_at, $locationNames[$campaign->location_id] ?? null, 'Reviews', 'requests_sent', $campaign->name, sprintf('%d review request(s) sent.', (int) $campaign->sent_count), 'review_request_campaign', (int) $campaign->id, $campaign->status, null, 'growth_and_issues');
            }
        }

        foreach (ReviewRequestCampaignRecipient::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('clicked_at', '>=', $since)
            ->with('campaign')
            ->get() as $campaignRecipient) {
            $campaign = $campaignRecipient->campaign;
            if ($campaign === null || ($campaign->metadata['created_by'] ?? null) !== ReviewGrowthCampaignPreparationService::PREPARED_BY) {
                continue;
            }
            $events[] = $this->event(
                $campaignRecipient->clicked_at,
                $locationNames[$campaignRecipient->location_id] ?? null,
                'Reviews',
                'request_link_clicked',
                $campaign->name,
                'A recipient clicked the review link (a click, not a submitted review).',
                'review_request_campaign_recipient',
                (int) $campaignRecipient->id,
                'clicked',
                null,
                'growth_and_issues',
            );
        }

        foreach (LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->get() as $post) {
            if ($post->created_at >= $since) {
                $events[] = $this->event($post->created_at, $locationNames[$post->location_id] ?? null, 'Content', 'post_prepared', $post->title, 'Google post prepared by Content Manager.', 'location_seo_suggestion', (int) $post->id, $post->publish_status, null, 'google_posts');
            }
            if ($post->provider_confirmed_at !== null && $post->provider_confirmed_at >= $since) {
                $events[] = $this->event($post->provider_confirmed_at, $locationNames[$post->location_id] ?? null, 'Content', 'post_published_verified', $post->title, 'Google post provider-confirmed as published.', 'location_seo_suggestion', (int) $post->id, 'published', null, 'google_posts');
            }
        }

        foreach (ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('publish_status', ReviewReplyPublishStatus::PUBLISHED)
            ->whereNotNull('published_at')
            ->get() as $draft) {
            if ($draft->published_at >= $since) {
                $events[] = $this->event($draft->published_at, $locationNames[$draft->location_id] ?? null, 'Reviews', 'reply_published', 'Review reply published', 'Prepared review reply published.', 'review_reply_draft', (int) $draft->id, 'published', null, 'reviews');
            }
        }

        foreach (LocalVisibilityManagerAnalysis::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', LocalVisibilityManagerAnalysis::STATUS_ACCEPTED)
            ->where('generated_at', '>=', $since)
            ->get() as $analysis) {
            $events[] = $this->event($analysis->generated_at, $locationNames[$analysis->location_id] ?? null, 'Visibility', 'visibility_analysis_prepared', 'Local visibility analysis', 'Accepted visibility manager analysis prepared.', 'local_visibility_manager_analysis', (int) $analysis->id, 'accepted', null, 'local_visibility');
        }

        return collect($events)
            ->sortByDesc(fn (array $event): string => (string) $event['event_date'])
            ->take(50)
            ->values()
            ->all();
    }

    private function event(
        mixed $date,
        ?string $location,
        string $category,
        string $type,
        string $title,
        string $detail,
        string $resourceType,
        int $resourceId,
        ?string $verification,
        ?string $outcome,
        string $deepLink,
    ): array {
        return [
            'event_date' => $date instanceof Carbon ? $date->toDateTimeString() : ($date !== null ? Carbon::parse($date)->toDateTimeString() : null),
            'location' => $location,
            'category' => $category,
            'event_type' => $type,
            'title' => $title,
            'factual_detail' => $detail,
            'source_resource_type' => $resourceType,
            'source_resource_id' => $resourceId,
            'verification_state' => $verification,
            'outcome_state' => $outcome,
            'deep_link' => $deepLink,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<int, array<string, mixed>>  $organizationIssues
     * @param  array<string, mixed>  $proof
     */
    private function executiveSummary(Collection $rows, array $organizationIssues, array $proof): string
    {
        $needingAttention = $rows->filter(fn (array $row): bool => in_array($row['attention_state'], ['needs_attention', 'attention'], true))->count();
        $issues = count($organizationIssues);

        return sprintf(
            '%d location%s · %d need%s attention · %d recurring issue pattern%s · %d piece%s of work prepared · %d completed · %d verified.',
            $rows->count(),
            $rows->count() === 1 ? '' : 's',
            $needingAttention,
            $needingAttention === 1 ? 's' : '',
            $issues,
            $issues === 1 ? '' : 's',
            (int) ($proof['actions_prepared'] ?? 0) + (int) ($proof['campaigns_prepared'] ?? 0),
            (int) ($proof['actions_prepared'] ?? 0) + (int) ($proof['campaigns_prepared'] ?? 0) === 1 ? '' : 's',
            (int) ($proof['actions_completed'] ?? 0),
            (int) ($proof['posts_published_verified'] ?? 0) + (int) ($proof['replies_published'] ?? 0),
        );
    }

    private function attentionState(?array $best, int $openIssues, string $growthState, bool $connected): string
    {
        if ($best !== null && in_array($best['priority_class'] ?? '', [
            GreplioNextBestActionService::PRIORITY_PROTECT_CUSTOMER_REPUTATION,
            GreplioNextBestActionService::PRIORITY_UNBLOCK_PREPARED_VALUE,
            GreplioNextBestActionService::PRIORITY_RESPOND_TO_ACTIVE_CUSTOMER_NEED,
        ], true)) {
            return 'needs_attention';
        }

        if ($openIssues > 0 || $growthState === ReviewGrowthManagerDecisionService::STATE_LOW_REVIEW_VELOCITY) {
            return 'attention';
        }

        return 'healthy';
    }

    private function nbaPriorityOrder(string $priorityClass): int
    {
        return match ($priorityClass) {
            GreplioNextBestActionService::PRIORITY_PROTECT_CUSTOMER_REPUTATION => 1,
            GreplioNextBestActionService::PRIORITY_UNBLOCK_PREPARED_VALUE => 2,
            GreplioNextBestActionService::PRIORITY_RESPOND_TO_ACTIVE_CUSTOMER_NEED => 3,
            GreplioNextBestActionService::PRIORITY_REVIEW_PREPARED_WORK => 4,
            GreplioNextBestActionService::PRIORITY_FIX_FOUNDATIONAL_PROFILE_GAP => 5,
            GreplioNextBestActionService::PRIORITY_PURSUE_GROWTH_OPPORTUNITY => 6,
            default => 99,
        };
    }

    private function googleConnected(Location $location): bool
    {
        try {
            app(LocationSocialDestinationResolver::class)
                ->resolvePrimaryDestination($location, SocialPlatform::GOOGLE_BUSINESS);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function profileState(Location $location): string
    {
        $significant = app(GoogleProfileHealthService::class)
            ->issuesForTenant((int) $location->tenant_id)
            ->filter(fn (array $issue): bool => in_array($issue['code'] ?? null, [
                'missing-website',
                'missing-phone',
                'missing-hours',
                'missing-address',
                'profile_completeness',
            ], true))
            ->filter(fn (array $issue): bool => (int) ($issue['location_id'] ?? 0) === (int) $location->id)
            ->count();

        return $significant > 0 ? 'needs_attention' : 'healthy';
    }

    private function lastActivity(Location $location): ?string
    {
        $review = Review::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->latest('reviewed_at')->value('reviewed_at');
        $task = ReputationTask::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->latest('updated_at')->value('updated_at');
        $campaign = ReviewRequestCampaign::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->latest('updated_at')->value('updated_at');

        $candidates = array_filter([$review, $task, $campaign], fn (mixed $v): bool => $v !== null);

        return $candidates === [] ? null : Carbon::parse(max($candidates))->toDateTimeString();
    }

    private function proofEventsForLocation(Location $location): Collection
    {
        $events = [];
        foreach (BusinessIssue::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->where('created_at', '>=', now()->subDays(30))->get() as $issue) {
            $events[] = $issue->created_at;
        }
        foreach (ReputationTask::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->where('source', 'business_issue')->where('created_at', '>=', now()->subDays(30))->get() as $task) {
            $events[] = $task->created_at;
        }
        foreach (ReviewRequestCampaign::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->where('metadata->created_by', ReviewGrowthCampaignPreparationService::PREPARED_BY)->where('created_at', '>=', now()->subDays(30))->get() as $campaign) {
            $events[] = $campaign->created_at;
        }

        return collect($events);
    }

    private function periodStart(string $period): Carbon
    {
        return match ($period) {
            '7d' => now()->subDays(7),
            '90d' => now()->subDays(90),
            default => now()->subDays(30),
        };
    }

    /**
     * @param  array<int, mixed>  $values
     */
    private function median(array $values): ?float
    {
        if ($values === []) {
            return null;
        }

        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);

        return $count % 2 === 0
            ? ($values[$middle - 1] + $values[$middle]) / 2
            : $values[$middle];
    }

    private function vsMedian(mixed $value, ?float $median): ?string
    {
        if ($median === null || $value === null) {
            return null;
        }

        return $value > $median ? 'above' : ($value < $median ? 'below' : 'at');
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function recipientSourceAvailable(Tenant $tenant, array $locationIds): bool
    {
        return ReviewRequestRecipient::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->exists();
    }
}
