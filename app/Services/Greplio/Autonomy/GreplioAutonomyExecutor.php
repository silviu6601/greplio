<?php

namespace App\Services\Greplio\Autonomy;

use App\Constants\GreplioActionType;
use App\Constants\GreplioAutonomyMode;
use App\Constants\GreplioExecutionDecision;
use App\Constants\GreplioTrustActorType;
use App\Constants\GreplioTrustEventType;
use App\Constants\ReviewRequestCampaignStatus;
use App\Models\GreplioAutonomyPolicy;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\ReputationTask;
use App\Models\ReviewRequestCampaign;
use App\Models\Tenant;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\BundleSocial\BundleGoogleBusinessConnectionService;
use App\Services\Greplio\ReviewGrowthCampaignPreparationService;
use App\Services\Greplio\ReviewRequestCampaignService;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Step 10A — narrow autonomy orchestration.
 *
 * The executor NEVER implements provider transport itself. It resolves the
 * decision contract, re-checks state immediately before execution, and
 * delegates to the canonical domain workflows (ReviewRequestCampaignService,
 * BundleGooglePostPublisher, staff task workflow). Every meaningful stage is
 * appended to the Trust Record. No AI, no parallel providers.
 */
class GreplioAutonomyExecutor
{
    public function __construct(
        private readonly GreplioAutonomyPolicyService $policies,
        private readonly GreplioTrustRecordService $trust,
        private readonly ReviewRequestCampaignService $campaigns,
        private readonly BundleGooglePostPublisher $publisher,
    ) {}

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array<string, mixed>>
     */
    public function candidatesFor(Tenant $tenant, array $locationIds): array
    {
        $candidates = [];

        $campaigns = ReviewRequestCampaign::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('metadata->created_by', ReviewGrowthCampaignPreparationService::PREPARED_BY)
            ->whereIn('status', [ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaignStatus::READY, ReviewRequestCampaignStatus::FAILED])
            ->with('location')
            ->get();

        foreach ($campaigns as $campaign) {
            $pendingCount = $campaign->campaignRecipients()
                ->where('status', 'pending')
                ->where('is_selected', true)
                ->count();

            if ($pendingCount > 0 && $campaign->location !== null) {
                $candidates[] = [
                    'source_manager' => 'review_growth',
                    'action_type' => GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
                    'resource_type' => 'review_request_campaign',
                    'resource_id' => (int) $campaign->id,
                    'location_id' => (int) $campaign->location_id,
                    'location_name' => (string) $campaign->location->name,
                    'planned_count' => $pendingCount,
                    'campaign_status' => (string) $campaign->status,
                    'resource' => $campaign,
                ];
            }
        }

        $posts = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereIn('suggestion_type', ['event_post_draft', 'google_post', 'review_driven_content', 'seasonal_content', 'local_event_content', 'offer', 'event', 'product_service'])
            ->where('publish_status', 'ready')
            ->with('location')
            ->get();

        foreach ($posts as $post) {
            if ($post->location === null) {
                continue;
            }

            $candidates[] = [
                'source_manager' => 'google_content_manager',
                'action_type' => GreplioActionType::GOOGLE_POST_PUBLICATION,
                'resource_type' => 'google_post',
                'resource_id' => (int) $post->id,
                'location_id' => (int) $post->location_id,
                'location_name' => (string) $post->location->name,
                'planned_count' => 1,
                'post_status' => (string) $post->publish_status,
                'google_connected' => $this->googleConnected($post),
                'resource' => $post,
            ];
        }

        $tasks = ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('source', 'business_issue')
            ->whereIn('status', ['open', 'in_progress', 'overdue'])
            ->with('location')
            ->get();

        foreach ($tasks as $task) {
            if ($task->location === null) {
                continue;
            }

            $candidates[] = [
                'source_manager' => 'business_issues',
                'action_type' => GreplioActionType::INTERNAL_OPERATIONAL_TASK_CREATION,
                'resource_type' => 'reputation_task',
                'resource_id' => (int) $task->id,
                'location_id' => (int) $task->location_id,
                'location_name' => (string) $task->location->name,
                'planned_count' => 1,
                'resource' => $task,
            ];
        }

        return $candidates;
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function run(Tenant $tenant, array $locationIds, bool $dryRun = false, ?int $maxActions = null, ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $maxActions = $maxActions ?? max(1, (int) config('services.greplio.autonomy.max_external_actions_per_run', 20));
        $summary = [
            'candidates' => 0,
            'allowed' => 0,
            'approval_required' => 0,
            'blocked' => 0,
            'unsupported' => 0,
            'executed' => 0,
            'failed' => 0,
            'deferred' => 0,
            'dry_run' => $dryRun,
            'rows' => [],
        ];

        $candidates = $this->candidatesFor($tenant, $locationIds);

        foreach ($candidates as $candidate) {
            $summary['candidates']++;
            $location = Location::query()->find((int) $candidate['location_id']);
            $context = $this->decisionContext($candidate);

            $decision = $this->policies->decide($tenant, $location, (string) $candidate['action_type'], $context, $now);

            $row = [
                'action_type' => $decision['action_type'],
                'location_id' => $decision['location_id'],
                'resource_type' => $decision['resource_type'],
                'resource_id' => $decision['resource_id'],
                'risk_class' => $decision['risk_class'],
                'effective_policy' => $decision['effective_policy'],
                'policy_source' => $decision['policy_source'],
                'execution_decision' => $decision['execution_decision'],
                'decision_reason' => $decision['decision_reason'],
                'limit_state' => $decision['limit_state'],
                'requires_human' => $decision['requires_human'],
                'can_execute_now' => $decision['can_execute_now'],
            ];

            match ($decision['execution_decision']) {
                GreplioExecutionDecision::ALLOWED_AUTO_EXECUTION => $summary['allowed']++,
                GreplioExecutionDecision::APPROVAL_REQUIRED => $summary['approval_required']++,
                GreplioExecutionDecision::BLOCKED => $summary['blocked']++,
                default => $summary['unsupported']++,
            };

            if ($decision['execution_decision'] === GreplioExecutionDecision::BLOCKED
                && in_array($decision['limit_state'], ['daily_limit_reached', 'weekly_limit_reached', 'quiet_hours'], true)) {
                $summary['blocked']--;
                $summary['deferred']++;
                $this->trust->record(
                    $tenant,
                    (string) $decision['action_type'],
                    GreplioTrustEventType::LIMIT_DEFERRED,
                    $decision['location_id'],
                    $candidate['source_manager'],
                    $candidate['resource_type'],
                    $candidate['resource_id'],
                    $decision['trust_correlation_id'],
                    null,
                    GreplioTrustActorType::SYSTEM,
                    null,
                    $decision['decision_reason'],
                    null,
                    null,
                    $decision['limit_state'],
                );
                $row['execution_decision'] = 'deferred';
                $summary['rows'][] = $row;

                continue;
            }

            if ($decision['execution_decision'] !== GreplioExecutionDecision::ALLOWED_AUTO_EXECUTION) {
                $summary['rows'][] = $row;

                continue;
            }

            if ($summary['executed'] >= $maxActions) {
                $row['execution_decision'] = GreplioExecutionDecision::BLOCKED;
                $row['decision_reason'] = 'Per-run autonomous action budget reached.';
                $row['limit_state'] = 'per_run_budget';
                $summary['blocked']++;
                $summary['rows'][] = $row;

                continue;
            }

            if ($dryRun) {
                $summary['rows'][] = $row;

                continue;
            }

            $result = $this->executeCandidate($tenant, $location, $candidate, $decision);
            $summary['executed'] += $result['executed'];
            $summary['failed'] += $result['failed'];
            $summary['deferred'] += $result['deferred'];
            $summary['rows'][] = [
                ...$row,
                'execution_result' => $result['status'],
                'correlation_id' => $result['correlation_id'],
            ];
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $decision
     * @return array{status: string, executed: int, failed: int, deferred: int, correlation_id: string}
     */
    public function executeCandidate(Tenant $tenant, ?Location $location, array $candidate, array $decision): array
    {
        $correlationId = (string) $decision['trust_correlation_id'];
        $actionType = (string) $candidate['action_type'];

        // Immediate pre-execution re-check: manual work always wins.
        $recheck = $this->recheckState($tenant, $candidate);
        if ($recheck !== null) {
            $this->trust->record($tenant, $actionType, GreplioTrustEventType::CANCELLED, $location?->id, $candidate['source_manager'], $candidate['resource_type'], $candidate['resource_id'], $correlationId, null, GreplioTrustActorType::SYSTEM, null, $recheck['reason'], null, null, 'state_changed');

            return ['status' => 'blocked', 'executed' => 0, 'failed' => 0, 'deferred' => 0, 'correlation_id' => $correlationId];
        }

        $policy = $this->policies->effectivePolicy($tenant, $location, $actionType);
        $this->trust->record(
            $tenant,
            $actionType,
            GreplioTrustEventType::POLICY_AUTHORIZED,
            $location?->id,
            $candidate['source_manager'],
            $candidate['resource_type'],
            $candidate['resource_id'],
            $correlationId,
            null,
            GreplioTrustActorType::SYSTEM,
            GreplioAutonomyPolicy::query()->find($policy['policy_id']),
            'Standing customer policy authorized automatic execution.',
            null,
            null,
            null,
            ['policy_source' => $policy['source'], 'policy_mode' => $policy['mode']],
        );

        $this->trust->record($tenant, $actionType, GreplioTrustEventType::EXECUTION_STARTED, $location?->id, $candidate['source_manager'], $candidate['resource_type'], $candidate['resource_id'], $correlationId);

        try {
            $result = $this->delegate($tenant, $candidate);

            if ($result['deferred']) {
                $this->trust->record($tenant, $actionType, GreplioTrustEventType::LIMIT_DEFERRED, $location?->id, $candidate['source_manager'], $candidate['resource_type'], $candidate['resource_id'], $correlationId, null, GreplioTrustActorType::SYSTEM, null, $result['reason'], null, null, $result['limit_state']);

                return ['status' => 'deferred', 'executed' => 0, 'failed' => 0, 'deferred' => 1, 'correlation_id' => $correlationId];
            }

            $this->trust->record($tenant, $actionType, GreplioTrustEventType::EXECUTED, $location?->id, $candidate['source_manager'], $candidate['resource_type'], $candidate['resource_id'], $correlationId, null, GreplioTrustActorType::GREPLIO, null, null, $result['verification_state'] ?? null, null, null, $result['metadata'] ?? []);

            if (($result['verified'] ?? false) === true) {
                $this->trust->record($tenant, $actionType, GreplioTrustEventType::VERIFIED, $location?->id, $candidate['source_manager'], $candidate['resource_type'], $candidate['resource_id'], $correlationId, null, GreplioTrustActorType::PROVIDER, null, 'Provider confirmation received.', 'verified', null, null);
            }

            return ['status' => 'executed', 'executed' => 1, 'failed' => 0, 'deferred' => 0, 'correlation_id' => $correlationId];
        } catch (Throwable $exception) {
            $this->trust->record($tenant, $actionType, GreplioTrustEventType::FAILED, $location?->id, $candidate['source_manager'], $candidate['resource_type'], $candidate['resource_id'], $correlationId, null, GreplioTrustActorType::GREPLIO, null, str($exception->getMessage())->limit(240)->toString(), 'failed', null, null);
            $this->maybeTripCircuitBreaker($tenant, $location, $actionType, $candidate['source_manager']);

            return ['status' => 'failed', 'executed' => 0, 'failed' => 1, 'deferred' => 0, 'correlation_id' => $correlationId];
        }
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    private function delegate(Tenant $tenant, array $candidate): array
    {
        return match ($candidate['action_type']) {
            GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND => $this->sendCampaign($tenant, $candidate),
            GreplioActionType::GOOGLE_POST_PUBLICATION => $this->publishPost($tenant, $candidate),
            GreplioActionType::INTERNAL_OPERATIONAL_TASK_CREATION => $this->handleInternalTask($tenant, $candidate),
            default => throw new \RuntimeException('Unsupported autonomous action type.'),
        };
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array<string, mixed>
     */
    private function sendCampaign(Tenant $tenant, array $candidate): array
    {
        $campaign = ReviewRequestCampaign::query()->find((int) $candidate['resource_id']);

        if ($campaign === null) {
            throw new \RuntimeException('Campaign no longer exists.');
        }

        $policyDecision = $this->policies->decide($tenant, $campaign->location, GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND, $this->decisionContext($candidate));
        if ($policyDecision['limit_state'] !== null) {
            return ['deferred' => true, 'reason' => 'Autonomous send limit reached; deferred.', 'limit_state' => $policyDecision['limit_state']];
        }

        if (! (bool) config('services.greplio.review_request_sending.enabled', false)) {
            throw new \RuntimeException('Review request send gate is disabled.');
        }

        if (! $this->withinQuietHours($campaign)) {
            return ['deferred' => true, 'reason' => 'Outside configured quiet hours; deferred to the next allowed window.', 'limit_state' => 'quiet_hours'];
        }

        if (! $campaign->isApproved()) {
            $campaign->update([
                'status' => ReviewRequestCampaignStatus::READY,
                'approved_at' => now(),
                'audience_frozen_at' => now(),
                'metadata' => [
                    ...($campaign->metadata ?? []),
                    'authorized_by' => 'autonomy_policy',
                ],
            ]);
        }

        $this->campaigns->sendCampaign($campaign->refresh());
        $delivered = $campaign->refresh()->campaignRecipients()
            ->where('delivery_state', 'delivered')
            ->count();

        return [
            'deferred' => false,
            'verified' => $delivered > 0,
            'verification_state' => $delivered > 0 ? 'delivered' : 'provider_accepted',
            'metadata' => ['sent_count' => (int) $campaign->sent_count],
        ];
    }

    private function withinQuietHours(ReviewRequestCampaign $campaign): bool
    {
        $timezone = $campaign->location?->timezone ?: config('app.timezone', 'UTC');
        $start = (string) config('services.greplio.review_request_sending.quiet_hours_start', '09:00');
        $end = (string) config('services.greplio.review_request_sending.quiet_hours_end', '19:00');

        try {
            $local = Carbon::now($timezone);
            $current = (int) $local->format('Hi');
            $from = (int) str_replace(':', '', $start);
            $to = (int) str_replace(':', '', $end);

            return $current >= $from && $current <= $to;
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array<string, mixed>
     */
    private function publishPost(Tenant $tenant, array $candidate): array
    {
        $post = LocationSeoSuggestion::query()->find((int) $candidate['resource_id']);

        if ($post === null) {
            throw new \RuntimeException('Post no longer exists.');
        }

        $post = $this->publisher->publish($post->refresh(), 'now');

        return [
            'deferred' => false,
            'verified' => $post->publish_status === BundleGooglePostPublisher::STATUS_PUBLISHED && filled($post->provider_post_id),
            'verification_state' => $post->publish_status === BundleGooglePostPublisher::STATUS_PUBLISHED ? 'published' : 'provider_accepted',
            'metadata' => [
                'publish_status' => (string) $post->publish_status,
                'provider_post_id_present' => filled($post->provider_post_id),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array<string, mixed>
     */
    private function handleInternalTask(Tenant $tenant, array $candidate): array
    {
        // Internal operational tasks are created by the issue manager; the
        // autonomy layer records the fact that Greplio handled them
        // automatically without any provider transport.
        return [
            'deferred' => false,
            'verified' => true,
            'verification_state' => 'task_handled',
            'metadata' => ['task_id' => (int) $candidate['resource_id']],
        ];
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array<string, mixed>|null
     */
    private function recheckState(Tenant $tenant, array $candidate): ?array
    {
        return match ($candidate['action_type']) {
            GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND => $this->recheckCampaign($candidate),
            GreplioActionType::GOOGLE_POST_PUBLICATION => $this->recheckPost($candidate),
            GreplioActionType::INTERNAL_OPERATIONAL_TASK_CREATION => $this->recheckTask($candidate),
            default => ['reason' => 'Unsupported action.', 'event' => GreplioTrustEventType::CANCELLED],
        };
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    private function recheckCampaign(array $candidate): ?array
    {
        $campaign = ReviewRequestCampaign::query()->find((int) $candidate['resource_id']);

        if ($campaign === null) {
            return ['reason' => 'Campaign no longer exists.', 'event' => GreplioTrustEventType::CANCELLED];
        }

        if ($campaign->status === ReviewRequestCampaignStatus::COMPLETED || $campaign->status === ReviewRequestCampaignStatus::CANCELLED) {
            return ['reason' => 'Campaign was completed or cancelled by a human.', 'event' => GreplioTrustEventType::CANCELLED];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    private function recheckPost(array $candidate): ?array
    {
        $post = LocationSeoSuggestion::query()->find((int) $candidate['resource_id']);

        if ($post === null) {
            return ['reason' => 'Post no longer exists.', 'event' => GreplioTrustEventType::CANCELLED];
        }

        if (! $this->googleConnected($post)) {
            return ['reason' => 'Google is not connected for this location.', 'event' => GreplioTrustEventType::CANCELLED];
        }

        if (in_array($post->publish_status, [BundleGooglePostPublisher::STATUS_PUBLISHED, BundleGooglePostPublisher::STATUS_SUBMITTED, BundleGooglePostPublisher::STATUS_SCHEDULED], true)) {
            return ['reason' => 'Post was already published, submitted, or scheduled.', 'event' => GreplioTrustEventType::CANCELLED];
        }

        if (in_array($post->publish_status, [BundleGooglePostPublisher::STATUS_REJECTED, BundleGooglePostPublisher::STATUS_ARCHIVED], true)) {
            return ['reason' => 'Post was rejected or archived by a human.', 'event' => GreplioTrustEventType::CANCELLED];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    private function recheckTask(array $candidate): ?array
    {
        $task = ReputationTask::query()->find((int) $candidate['resource_id']);

        if ($task === null) {
            return ['reason' => 'Task no longer exists.', 'event' => GreplioTrustEventType::CANCELLED];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array<string, mixed>
     */
    private function decisionContext(array $candidate): array
    {
        return [
            'action_owner' => $candidate['source_manager'],
            'resource_type' => $candidate['resource_type'],
            'resource_id' => $candidate['resource_id'],
            'planned_count' => $candidate['planned_count'] ?? 1,
            'campaign_status' => $candidate['campaign_status'] ?? null,
            'post_status' => $candidate['post_status'] ?? null,
            'google_connected' => (bool) ($candidate['google_connected'] ?? false),
        ];
    }

    private function googleConnected(LocationSeoSuggestion $post): bool
    {
        if ($post->location === null) {
            return false;
        }

        $connection = app(BundleGoogleBusinessConnectionService::class)->forLocation($post->location);

        return (bool) ($connection['connected'] ?? false);
    }

    private function maybeTripCircuitBreaker(Tenant $tenant, ?Location $location, string $actionType, string $sourceManager): void
    {
        $threshold = max(1, (int) config('services.greplio.autonomy.circuit_breaker_failures', 3));
        $failures = $this->trust->consecutiveFailures($tenant, $actionType, $location?->id);

        if ($failures < $threshold) {
            return;
        }

        $pause = GreplioAutonomyPolicy::query()->firstOrNew([
            'tenant_id' => $tenant->id,
            'location_id' => $location?->id,
            'action_type' => $actionType,
        ]);
        $pause->fill([
            'mode' => GreplioAutonomyMode::PAUSED,
            'enabled' => true,
        ]);
        $pause->save();

        $this->trust->record(
            $tenant,
            $actionType,
            GreplioTrustEventType::PAUSED,
            $location?->id,
            $sourceManager,
            'autonomy_policy',
            (int) $pause->id,
            null,
            null,
            GreplioTrustActorType::SYSTEM,
            $pause,
            sprintf('Circuit breaker paused autonomous %s after %d consecutive failures.', $actionType, $failures),
            null,
            null,
            'circuit_breaker',
            ['failures' => $failures],
        );
    }
}
