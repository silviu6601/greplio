<?php

namespace Tests\Feature;

use App\Constants\GreplioActionRiskClass;
use App\Constants\GreplioActionType;
use App\Constants\GreplioAutonomyMode;
use App\Constants\GreplioExecutionDecision;
use App\Constants\GreplioTrustActorType;
use App\Constants\GreplioTrustEventType;
use App\Constants\LocationSocialDestinationStatus;
use App\Constants\LocationStatus;
use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Constants\ReviewRequestRecipientStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\AutonomySettings;
use App\Filament\Dashboard\Pages\HqIntelligence;
use App\Filament\Dashboard\Pages\TrustActivity;
use App\Mail\Greplio\ReviewRequestMail;
use App\Models\ExternalLocationIdentity;
use App\Models\GreplioAutonomyPolicy;
use App\Models\GreplioTrustRecord;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationSocialDestination;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Autonomy\GreplioAutonomyExecutor;
use App\Services\Greplio\Autonomy\GreplioAutonomyPolicyService;
use App\Services\Greplio\Autonomy\GreplioTrustRecordService;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\BusinessIssueManagerService;
use App\Services\Greplio\GreplioHqIntelligenceService;
use App\Services\Greplio\GreplioNextBestActionService;
use App\Services\Greplio\GreplioTrustSummaryService;
use App\Services\Greplio\ReviewGrowthCampaignPreparationService;
use App\Services\Greplio\ReviewRequestCampaignService;
use App\Services\TenantPermissionService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

/**
 * Step 10A — Autonomy Controls + Trust Record V1.
 *
 * Conservative policy defaults, tenant/location inheritance, deterministic
 * risk/support matrix, limits + kill switch + pause, safe executor delegation,
 * append-only Trust Record, NBA/HQ/Trust-Summary integration, render safety,
 * and regression. All external sends/writes are mocked; no live provider
 * calls.
 */
class GreplioAutonomyTrustStep10ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.autonomy.enabled', true);
        config()->set('services.greplio.autonomy.max_external_actions_per_run', 20);
        config()->set('services.greplio.autonomy.circuit_breaker_failures', 3);
        config()->set('services.greplio.autonomy.default_limits.daily_review_requests', 200);
        config()->set('services.greplio.autonomy.default_limits.weekly_review_requests', 1000);
        config()->set('services.greplio.autonomy.default_limits.weekly_google_posts', 7);
        config()->set('services.greplio.review_growth.ai_copy_enabled', false);
        config()->set('services.greplio.review_growth.low_velocity_threshold', 5);
        config()->set('services.greplio.review_growth.min_eligible_recipients', 1);
        config()->set('services.greplio.review_request_sending.enabled', true);
        config()->set('services.greplio.review_request_sending.recipient_cooldown_days', 90);
        config()->set('services.greplio.review_request_sending.quiet_hours_start', '00:00');
        config()->set('services.greplio.review_request_sending.quiet_hours_end', '23:59');
        config()->set('services.bundle_social.enabled', true);
        config()->set('services.bundle_social.base_url', 'https://api.bundle.social.test');
        config()->set('services.bundle_social.api_key', 'test-key');
        config()->set('greplio.auto_setup_sync_enabled', false);

        Http::preventStrayRequests();
        Mail::fake();
    }

    // ── POLICY ──────────────────────────────────────────────

    public function test_conservative_default(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $policies = app(GreplioAutonomyPolicyService::class);

        $this->assertSame(GreplioAutonomyMode::APPROVAL_REQUIRED, $policies->effectivePolicy($tenant, $location, GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND)['mode']);
        $this->assertSame(GreplioAutonomyMode::APPROVAL_REQUIRED, $policies->effectivePolicy($tenant, $location, GreplioActionType::GOOGLE_POST_PUBLICATION)['mode']);
        $this->assertSame(GreplioAutonomyMode::APPROVAL_REQUIRED, $policies->effectivePolicy($tenant, $location, GreplioActionType::REVIEW_REPLY_PUBLICATION)['mode']);
        $this->assertSame(GreplioAutonomyMode::MANUAL_ONLY, $policies->effectivePolicy($tenant, $location, GreplioActionType::GBP_PROFILE_MUTATION)['mode']);
        $this->assertSame(GreplioAutonomyMode::AUTO_PREPARE, $policies->effectivePolicy($tenant, $location, GreplioActionType::CONTENT_PREPARATION)['mode']);
    }

    public function test_tenant_policy_resolves(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        $policies = app(GreplioAutonomyPolicyService::class);

        $policies->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
        ]);

        $policy = $policies->effectivePolicy($tenant, $location, GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND);

        $this->assertSame(GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS, $policy['mode']);
        $this->assertSame(GreplioAutonomyPolicyService::POLICY_SOURCE_TENANT, $policy['source']);
    }

    public function test_location_override_wins(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        $policies = app(GreplioAutonomyPolicyService::class);

        $policies->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
        ]);
        $policies->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
            'location_id' => $location->id,
            'mode' => GreplioAutonomyMode::APPROVAL_REQUIRED,
        ]);

        $policy = $policies->effectivePolicy($tenant, $location, GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND);

        $this->assertSame(GreplioAutonomyMode::APPROVAL_REQUIRED, $policy['mode']);
        $this->assertSame(GreplioAutonomyPolicyService::POLICY_SOURCE_LOCATION_OVERRIDE, $policy['source']);
    }

    public function test_paused_tenant_blocks(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        $policies = app(GreplioAutonomyPolicyService::class);
        $policies->setPolicy($tenant, $user, [
            'action_type' => '*',
            'mode' => GreplioAutonomyMode::PAUSED,
        ]);

        $decision = $policies->decide($tenant, $location, GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND);

        $this->assertSame(GreplioExecutionDecision::BLOCKED, $decision['execution_decision']);
        $this->assertSame('paused', $decision['limit_state']);
    }

    public function test_unsupported_action(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        $policies = app(GreplioAutonomyPolicyService::class);
        $policies->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::REVIEW_REPLY_PUBLICATION,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
        ]);

        $decision = $policies->decide($tenant, $location, GreplioActionType::REVIEW_REPLY_PUBLICATION, ['resource_type' => 'review_reply', 'resource_id' => 1]);

        $this->assertSame(GreplioExecutionDecision::UNSUPPORTED, $decision['execution_decision']);
        $this->assertSame(GreplioActionRiskClass::SENSITIVE_PUBLIC_RESPONSE, $decision['risk_class']);
    }

    public function test_deterministic_resolution(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $policies = app(GreplioAutonomyPolicyService::class);

        $first = $policies->decide($tenant, $location, GreplioActionType::GOOGLE_POST_PUBLICATION);
        $second = $policies->decide($tenant, $location, GreplioActionType::GOOGLE_POST_PUBLICATION);

        $this->assertSame($first['execution_decision'], $second['execution_decision']);
        $this->assertSame($first['decision_reason'], $second['decision_reason']);
        $this->assertNotSame($first['trust_correlation_id'], $second['trust_correlation_id']);
    }

    public function test_authorized_role_can_change_policy(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);

        $policy = app(GreplioAutonomyPolicyService::class)->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
        ]);

        $this->assertSame(GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS, $policy->mode);
        $this->assertDatabaseHas('greplio_trust_records', [
            'tenant_id' => $tenant->id,
            'event_type' => GreplioTrustEventType::POLICY_CHANGED,
            'actor_type' => GreplioTrustActorType::USER,
        ]);
    }

    public function test_unauthorized_role_cannot_change_policy(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $this->assertFalse(AutonomySettings::canAccess());
    }

    public function test_policy_change_trust_event_records_actor(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);

        app(GreplioAutonomyPolicyService::class)->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::GOOGLE_POST_PUBLICATION,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
            'limits' => ['weekly_limit' => 3],
        ]);

        $record = GreplioTrustRecord::query()->where('tenant_id', $tenant->id)->where('event_type', GreplioTrustEventType::POLICY_CHANGED)->firstOrFail();
        $this->assertSame((int) $user->id, (int) $record->actor_id);
        $this->assertNotNull($record->policy_id);
        $this->assertSame('created', $record->metadata['change'] ?? 'updated');
    }

    public function test_external_autonomy_explicit_confirmation(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $page = Livewire::test(AutonomySettings::class);
        $page->set('reviewGrowthMode', GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS)
            ->call('save');

        $this->assertDatabaseMissing('greplio_autonomy_policies', [
            'tenant_id' => $tenant->id,
            'action_type' => GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
        ]);

        $page->set('confirmedExternalAutonomy', true)
            ->call('save');

        $this->assertDatabaseHas('greplio_autonomy_policies', [
            'tenant_id' => $tenant->id,
            'action_type' => GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
        ]);
    }

    // ── RISK / SUPPORT ──────────────────────────────────────

    public function test_safe_internal_actions_auto_prepare(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $policies = app(GreplioAutonomyPolicyService::class);

        foreach ([
            GreplioActionType::INTERNAL_ANALYSIS,
            GreplioActionType::INTERNAL_OPERATIONAL_TASK_CREATION,
        ] as $actionType) {
            $this->assertSame(GreplioActionRiskClass::SAFE_INTERNAL, GreplioAutonomyPolicyService::riskClass($actionType));
            $this->assertSame(GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS, $policies->effectivePolicy($tenant, $location, $actionType)['mode']);
        }

        foreach ([
            GreplioActionType::CONTENT_PREPARATION,
            GreplioActionType::REVIEW_REPLY_PREPARATION,
            GreplioActionType::REVIEW_GROWTH_CAMPAIGN_PREPARATION,
            GreplioActionType::PROFILE_SUGGESTION_PREPARATION,
        ] as $actionType) {
            $this->assertSame(GreplioActionRiskClass::SAFE_INTERNAL, GreplioAutonomyPolicyService::riskClass($actionType));
            $this->assertSame(GreplioAutonomyMode::AUTO_PREPARE, $policies->effectivePolicy($tenant, $location, $actionType)['mode']);
        }
    }

    public function test_operational_task_auto_executes(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $task = ReputationTask::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'source' => 'business_issue',
            'status' => 'pending',
        ]);

        $summary = app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $this->assertSame(1, $summary['executed']);
        $this->assertDatabaseHas('greplio_trust_records', [
            'tenant_id' => $tenant->id,
            'resource_type' => 'reputation_task',
            'resource_id' => $task->id,
            'event_type' => GreplioTrustEventType::EXECUTED,
        ]);
    }

    public function test_campaign_preparation_auto_allowed(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);

        $decision = app(GreplioAutonomyPolicyService::class)->decide($tenant, $location, GreplioActionType::REVIEW_GROWTH_CAMPAIGN_PREPARATION);

        $this->assertSame(GreplioExecutionDecision::PREPARE_ONLY, $decision['execution_decision']);
    }

    public function test_campaign_send_configurable(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        $policies = app(GreplioAutonomyPolicyService::class);

        $policies->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
            'limits' => ['daily_limit' => 100, 'weekly_limit' => 500],
        ]);

        $decision = $policies->decide($tenant, $location, GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND, ['planned_count' => 1]);

        $this->assertSame(GreplioExecutionDecision::ALLOWED_AUTO_EXECUTION, $decision['execution_decision']);
        $this->assertFalse($decision['requires_human']);
        $this->assertTrue($decision['can_execute_now']);
    }

    public function test_google_post_publish_configurable(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        $policies = app(GreplioAutonomyPolicyService::class);
        $policies->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::GOOGLE_POST_PUBLICATION,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
        ]);

        $decision = $policies->decide($tenant, $location, GreplioActionType::GOOGLE_POST_PUBLICATION, [
            'resource_type' => 'google_post',
            'resource_id' => 1,
            'google_connected' => true,
            'post_status' => 'ready',
        ]);

        $this->assertSame(GreplioExecutionDecision::ALLOWED_AUTO_EXECUTION, $decision['execution_decision']);
    }

    public function test_review_reply_publish_cannot_auto_in_v1(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        $policies = app(GreplioAutonomyPolicyService::class);
        $policies->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::REVIEW_REPLY_PUBLICATION,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
        ]);

        $decision = $policies->decide($tenant, $location, GreplioActionType::REVIEW_REPLY_PUBLICATION);

        $this->assertSame(GreplioExecutionDecision::UNSUPPORTED, $decision['execution_decision']);
    }

    public function test_profile_mutation_cannot_auto_in_v1(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        $policies = app(GreplioAutonomyPolicyService::class);
        $policies->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::GBP_PROFILE_MUTATION,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
        ]);

        $decision = $policies->decide($tenant, $location, GreplioActionType::GBP_PROFILE_MUTATION);

        $this->assertSame(GreplioExecutionDecision::UNSUPPORTED, $decision['execution_decision']);
    }

    // ── LIMITS ──────────────────────────────────────────────

    public function test_daily_recipient_limit(): void
    {
        [$tenant, $location] = $this->autoSendSetup(1);
        $this->recordExecuted($tenant, $location, GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND, 1);

        $decision = app(GreplioAutonomyPolicyService::class)->decide($tenant, $location, GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND, ['planned_count' => 1]);

        $this->assertSame(GreplioExecutionDecision::BLOCKED, $decision['execution_decision']);
        $this->assertSame('daily_limit_reached', $decision['limit_state']);
    }

    public function test_weekly_recipient_limit(): void
    {
        [$tenant, $location] = $this->autoSendSetup(100);
        $user = $this->adminFor($tenant);
        app(GreplioAutonomyPolicyService::class)->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
            'limits' => ['daily_limit' => 100, 'weekly_limit' => 2],
        ]);
        $this->recordExecuted($tenant, $location, GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND, 2);

        $decision = app(GreplioAutonomyPolicyService::class)->decide($tenant, $location, GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND, ['planned_count' => 1]);

        $this->assertSame('weekly_limit_reached', $decision['limit_state']);
    }

    public function test_post_weekly_limit(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        $policies = app(GreplioAutonomyPolicyService::class);
        $policies->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::GOOGLE_POST_PUBLICATION,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
            'limits' => ['weekly_limit' => 2],
        ]);
        $this->recordExecuted($tenant, $location, GreplioActionType::GOOGLE_POST_PUBLICATION, 2);

        $decision = $policies->decide($tenant, $location, GreplioActionType::GOOGLE_POST_PUBLICATION, ['planned_count' => 1]);

        $this->assertSame('weekly_limit_reached', $decision['limit_state']);
    }

    public function test_global_max_per_run(): void
    {
        $tenant = $this->createTenant();
        $locationA = $this->location($tenant, 'A');
        $locationB = $this->location($tenant, 'B');
        $this->task($tenant, $locationA);
        $this->task($tenant, $locationB);
        config()->set('services.greplio.autonomy.max_external_actions_per_run', 1);

        $summary = app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $locationA->id, (int) $locationB->id]);

        $this->assertSame(1, $summary['executed']);
        $this->assertSame(1, $summary['blocked']);
        $this->assertSame('per_run_budget', collect($summary['rows'])->last()['limit_state']);
    }

    public function test_limit_exhaustion_defers(): void
    {
        [$tenant, $location] = $this->autoSendSetup(1);
        $this->recordExecuted($tenant, $location, GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND, 1);
        $campaign = $this->preparedCampaign($tenant, $location);
        $this->attachEligible($campaign, $location);

        $summary = app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $this->assertSame(1, $summary['deferred']);
        $this->assertDatabaseHas('greplio_trust_records', [
            'tenant_id' => $tenant->id,
            'event_type' => GreplioTrustEventType::LIMIT_DEFERRED,
        ]);
        Mail::assertNothingSent();
    }

    public function test_concurrent_runs_cannot_bypass_limit(): void
    {
        [$tenant, $location] = $this->autoSendSetup(1);
        $this->recordExecuted($tenant, $location, GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND, 1);
        $campaign = $this->preparedCampaign($tenant, $location);
        $this->attachEligible($campaign, $location);
        $executor = app(GreplioAutonomyExecutor::class);

        $executor->run($tenant, [(int) $location->id]);
        $executor->run($tenant, [(int) $location->id]);

        $this->assertSame(0, ReviewRequestCampaign::query()->find($campaign->id)->sent_count);
        $this->assertGreaterThanOrEqual(1, GreplioTrustRecord::query()->where('tenant_id', $tenant->id)->where('event_type', GreplioTrustEventType::LIMIT_DEFERRED)->count());
    }

    // ── REVIEW GROWTH AUTONOMY ──────────────────────────────

    public function test_policy_enabled_valid_campaign_sends(): void
    {
        [$tenant, $location] = $this->autoSendSetup(1);
        $campaign = $this->preparedCampaign($tenant, $location);
        $this->attachEligible($campaign, $location);
        $this->emailSettings($tenant);

        $summary = app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $this->assertSame(1, $summary['executed']);
        $this->assertSame(1, $campaign->refresh()->sent_count);
        Mail::assertSent(ReviewRequestMail::class, 1);
        $this->assertDatabaseHas('greplio_trust_records', [
            'tenant_id' => $tenant->id,
            'resource_type' => 'review_request_campaign',
            'event_type' => GreplioTrustEventType::POLICY_AUTHORIZED,
        ]);
        $this->assertDatabaseHas('greplio_trust_records', [
            'tenant_id' => $tenant->id,
            'event_type' => GreplioTrustEventType::EXECUTED,
        ]);
    }

    public function test_disabled_policy_no_send(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $campaign = $this->preparedCampaign($tenant, $location);
        $this->attachEligible($campaign, $location);
        $this->emailSettings($tenant);
        config()->set('services.greplio.autonomy.enabled', false);

        $summary = app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $this->assertSame(0, $summary['executed']);
        $this->assertSame(0, $campaign->refresh()->sent_count);
        Mail::assertNothingSent();
    }

    public function test_consent_still_required(): void
    {
        [$tenant, $location] = $this->autoSendSetup(1);
        $campaign = $this->preparedCampaign($tenant, $location);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => false]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);
        $this->emailSettings($tenant);

        $summary = app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $this->assertSame(1, $summary['failed']);
        $this->assertSame(0, $campaign->refresh()->sent_count);
        Mail::assertNothingSent();
        $this->assertSame(ReviewRequestRecipientStatus::PENDING, $campaign->campaignRecipients()->first()->status);
    }

    public function test_suppressed_still_excluded(): void
    {
        [$tenant, $location] = $this->autoSendSetup(1);
        $campaign = $this->preparedCampaign($tenant, $location);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true, 'opted_out_at' => now()]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);
        $this->emailSettings($tenant);

        $summary = app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $this->assertSame(1, $summary['failed']);
        $this->assertSame(0, $campaign->refresh()->sent_count);
        Mail::assertNothingSent();
        $this->assertSame(ReviewRequestRecipientStatus::PENDING, $campaign->campaignRecipients()->first()->status);
    }

    public function test_cooldown_still_excluded(): void
    {
        [$tenant, $location] = $this->autoSendSetup(1);
        $campaign = $this->preparedCampaign($tenant, $location);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true, 'last_sent_at' => now()->subDays(10)]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);
        $this->emailSettings($tenant);

        app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $this->assertSame(0, $campaign->refresh()->sent_count);
        Mail::assertNothingSent();
    }

    public function test_review_gating_copy_rejected(): void
    {
        [$tenant, $location] = $this->autoSendSetup(1);
        $campaign = $this->preparedCampaign($tenant, $location);
        $campaign->update(['message_body' => 'Please leave us a 5 star review!']);
        $this->attachEligible($campaign, $location);
        $this->emailSettings($tenant);

        $summary = app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $this->assertSame(1, $summary['failed']);
        $this->assertDatabaseHas('greplio_trust_records', [
            'tenant_id' => $tenant->id,
            'event_type' => GreplioTrustEventType::FAILED,
        ]);
        Mail::assertNothingSent();
    }

    public function test_quiet_hours_respected(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-01 12:00:00', 'UTC'));
        [$tenant, $location] = $this->autoSendSetup(1);
        $location->update(['timezone' => 'UTC']);
        $campaign = $this->preparedCampaign($tenant, $location);
        $this->attachEligible($campaign, $location);
        $this->emailSettings($tenant);
        config()->set('services.greplio.review_request_sending.quiet_hours_start', '23:00');
        config()->set('services.greplio.review_request_sending.quiet_hours_end', '23:59');

        $summary = app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $this->assertSame(1, $summary['deferred']);
        $this->assertDatabaseHas('greplio_trust_records', [
            'tenant_id' => $tenant->id,
            'event_type' => GreplioTrustEventType::LIMIT_DEFERRED,
            'limit_state' => 'quiet_hours',
        ]);
        Mail::assertNothingSent();
    }

    public function test_send_gate_respected(): void
    {
        [$tenant, $location] = $this->autoSendSetup(1);
        $campaign = $this->preparedCampaign($tenant, $location);
        $this->attachEligible($campaign, $location);
        $this->emailSettings($tenant);
        config()->set('services.greplio.review_request_sending.enabled', false);

        $summary = app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $this->assertSame(1, $summary['blocked']);
        Mail::assertNothingSent();
    }

    public function test_no_duplicate_send(): void
    {
        [$tenant, $location] = $this->autoSendSetup(1);
        $campaign = $this->preparedCampaign($tenant, $location);
        $this->attachEligible($campaign, $location);
        $this->emailSettings($tenant);
        $executor = app(GreplioAutonomyExecutor::class);

        $executor->run($tenant, [(int) $location->id]);
        $executor->run($tenant, [(int) $location->id]);

        $this->assertSame(1, $campaign->refresh()->sent_count);
        Mail::assertSent(ReviewRequestMail::class, 1);
    }

    // ── GOOGLE POST AUTONOMY ────────────────────────────────

    public function test_post_policy_disabled_no_publish(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $post = $this->readyPost($tenant, $location);
        $this->verifiedBinding($location);
        $this->fakeBundle();

        $summary = app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $this->assertSame(0, $summary['executed']);
        $this->assertSame('ready', $post->refresh()->publish_status);
        Http::assertNothingSent();
    }

    public function test_post_policy_enabled_valid_post_publishes_via_canonical_publisher(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        app(GreplioAutonomyPolicyService::class)->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::GOOGLE_POST_PUBLICATION,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
            'limits' => ['weekly_limit' => 7],
        ]);
        $post = $this->readyPost($tenant, $location);
        $this->verifiedBinding($location);
        $this->fakeBundle();

        $summary = app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $this->assertSame(1, $summary['executed']);
        $post->refresh();
        $this->assertNotNull($post->provider_post_id);
        $this->assertDatabaseHas('greplio_trust_records', [
            'tenant_id' => $tenant->id,
            'resource_type' => 'google_post',
            'resource_id' => $post->id,
            'event_type' => GreplioTrustEventType::EXECUTED,
        ]);
    }

    public function test_post_disconnected_google_blocks(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        app(GreplioAutonomyPolicyService::class)->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::GOOGLE_POST_PUBLICATION,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
        ]);
        $this->readyPost($tenant, $location);
        $this->fakeBundle();

        $summary = app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $this->assertSame(0, $summary['executed']);
        $this->assertSame(1, $summary['blocked']);
        Http::assertNothingSent();
    }

    public function test_post_cancelled_or_rejected_blocks(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        $policies = app(GreplioAutonomyPolicyService::class);
        $policies->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::GOOGLE_POST_PUBLICATION,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
        ]);
        $post = $this->readyPost($tenant, $location);
        $this->verifiedBinding($location);
        $this->fakeBundle();

        $candidate = [
            'source_manager' => 'google_content_manager',
            'action_type' => GreplioActionType::GOOGLE_POST_PUBLICATION,
            'resource_type' => 'google_post',
            'resource_id' => (int) $post->id,
            'location_id' => (int) $location->id,
            'planned_count' => 1,
            'post_status' => 'ready',
            'google_connected' => true,
            'resource' => $post,
        ];
        $decision = $policies->decide($tenant, $location, GreplioActionType::GOOGLE_POST_PUBLICATION, [
            'resource_type' => 'google_post',
            'resource_id' => (int) $post->id,
            'planned_count' => 1,
            'post_status' => 'ready',
            'google_connected' => true,
        ]);
        $post->update(['publish_status' => BundleGooglePostPublisher::STATUS_REJECTED]);

        $result = app(GreplioAutonomyExecutor::class)->executeCandidate($tenant, $location, $candidate, $decision);

        $this->assertSame('blocked', $result['status']);
        $this->assertDatabaseHas('greplio_trust_records', [
            'tenant_id' => $tenant->id,
            'event_type' => GreplioTrustEventType::CANCELLED,
        ]);
        Http::assertNothingSent();
    }

    public function test_post_stale_state_rechecked(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        app(GreplioAutonomyPolicyService::class)->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::GOOGLE_POST_PUBLICATION,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
        ]);
        $post = $this->readyPost($tenant, $location);
        $this->verifiedBinding($location);
        $this->fakeBundle();
        $post->update(['publish_status' => BundleGooglePostPublisher::STATUS_PUBLISHED, 'provider_post_id' => 'post_already']);

        $summary = app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $this->assertSame(0, $summary['executed']);
        Http::assertNothingSent();
    }

    public function test_post_weekly_cap_enforced(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        app(GreplioAutonomyPolicyService::class)->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::GOOGLE_POST_PUBLICATION,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
            'limits' => ['weekly_limit' => 1],
        ]);
        $post = $this->readyPost($tenant, $location);
        $this->verifiedBinding($location);
        $this->fakeBundle();

        app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $second = $this->readyPost($tenant, $location, ['title' => 'Second post']);
        $summary = app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $this->assertSame(1, $summary['deferred']);
        $this->assertSame('ready', $second->refresh()->publish_status);
        $this->assertDatabaseHas('greplio_trust_records', [
            'tenant_id' => $tenant->id,
            'event_type' => GreplioTrustEventType::LIMIT_DEFERRED,
        ]);
    }

    // ── TRUST RECORD ────────────────────────────────────────

    public function test_trust_lifecycle_events_distinct(): void
    {
        [$tenant, $location] = $this->autoSendSetup(1);
        $campaign = $this->preparedCampaign($tenant, $location);
        $this->attachEligible($campaign, $location);
        $this->emailSettings($tenant);

        app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        foreach ([
            GreplioTrustEventType::POLICY_AUTHORIZED,
            GreplioTrustEventType::EXECUTION_STARTED,
            GreplioTrustEventType::EXECUTED,
        ] as $eventType) {
            $this->assertDatabaseHas('greplio_trust_records', [
                'tenant_id' => $tenant->id,
                'resource_type' => 'review_request_campaign',
                'event_type' => $eventType,
            ]);
        }

        // Verified is separate from executed: no fabricated delivery evidence.
        $this->assertSame(0, GreplioTrustRecord::query()->where('tenant_id', $tenant->id)->where('event_type', GreplioTrustEventType::VERIFIED)->count());
    }

    public function test_trust_policy_snapshot_linked(): void
    {
        [$tenant, $location, $policy] = $this->autoSendSetup(1);
        $campaign = $this->preparedCampaign($tenant, $location);
        $this->attachEligible($campaign, $location);
        $this->emailSettings($tenant);

        app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $record = GreplioTrustRecord::query()->where('tenant_id', $tenant->id)->where('event_type', GreplioTrustEventType::POLICY_AUTHORIZED)->firstOrFail();
        $this->assertSame((int) $policy->id, (int) $record->policy_id);
        $this->assertSame('tenant_policy', $record->metadata['policy_source'] ?? 'tenant_policy');
    }

    public function test_trust_correlation_chain(): void
    {
        [$tenant, $location] = $this->autoSendSetup(1);
        $campaign = $this->preparedCampaign($tenant, $location);
        $this->attachEligible($campaign, $location);
        $this->emailSettings($tenant);

        app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $correlations = GreplioTrustRecord::query()
            ->where('tenant_id', $tenant->id)
            ->where('resource_type', 'review_request_campaign')
            ->pluck('correlation_id')
            ->unique();

        $this->assertCount(1, $correlations);
        $this->assertSame(3, GreplioTrustRecord::query()->where('tenant_id', $tenant->id)->where('correlation_id', $correlations->first())->count());
    }

    public function test_trust_actor_correct(): void
    {
        [$tenant, $location] = $this->autoSendSetup(1);
        $campaign = $this->preparedCampaign($tenant, $location);
        $this->attachEligible($campaign, $location);
        $this->emailSettings($tenant);

        app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $executed = GreplioTrustRecord::query()->where('tenant_id', $tenant->id)->where('event_type', GreplioTrustEventType::EXECUTED)->first();
        $this->assertSame(GreplioTrustActorType::GREPLIO, $executed->actor_type);
        $authorized = GreplioTrustRecord::query()->where('tenant_id', $tenant->id)->where('event_type', GreplioTrustEventType::POLICY_AUTHORIZED)->first();
        $this->assertSame(GreplioTrustActorType::SYSTEM, $authorized->actor_type);
    }

    public function test_trust_no_pii_or_secrets(): void
    {
        [$tenant, $location] = $this->autoSendSetup(1);
        $campaign = $this->preparedCampaign($tenant, $location);
        $this->attachEligible($campaign, $location);
        $this->emailSettings($tenant);

        app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $json = GreplioTrustRecord::query()->where('tenant_id', $tenant->id)->get()->toJson();
        $this->assertStringNotContainsString('x@example.com', $json);
        $this->assertStringNotContainsString('+40', $json);
        $this->assertStringNotContainsString('token', strtolower($json));
    }

    public function test_trust_append_only_semantics(): void
    {
        $tenant = $this->createTenant();
        app(GreplioTrustRecordService::class)->record($tenant, GreplioActionType::INTERNAL_ANALYSIS, GreplioTrustEventType::OBSERVED);
        app(GreplioTrustRecordService::class)->record($tenant, GreplioActionType::INTERNAL_ANALYSIS, GreplioTrustEventType::DECIDED, correlationId: 'abc');

        $this->assertSame(2, GreplioTrustRecord::query()->where('tenant_id', $tenant->id)->count());
        $this->assertDatabaseHas('greplio_trust_records', ['tenant_id' => $tenant->id, 'event_type' => GreplioTrustEventType::OBSERVED]);
        $this->assertDatabaseHas('greplio_trust_records', ['tenant_id' => $tenant->id, 'event_type' => GreplioTrustEventType::DECIDED]);
    }

    public function test_failed_event_and_circuit_breaker(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        $policies = app(GreplioAutonomyPolicyService::class);
        $policies->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
        ]);
        config()->set('services.greplio.autonomy.circuit_breaker_failures', 3);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        $this->emailSettings($tenant);

        for ($i = 0; $i < 3; $i++) {
            $campaign = $this->preparedCampaign($tenant, $location);
            $campaign->update(['message_body' => 'Please leave us a 5 star review!']);
            app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);
            app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);
        }

        $this->assertDatabaseHas('greplio_autonomy_policies', [
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'action_type' => GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
            'mode' => GreplioAutonomyMode::PAUSED,
        ]);
        $this->assertDatabaseHas('greplio_trust_records', [
            'tenant_id' => $tenant->id,
            'event_type' => GreplioTrustEventType::PAUSED,
            'limit_state' => 'circuit_breaker',
        ]);
    }

    // ── NBA ─────────────────────────────────────────────────

    public function test_auto_handled_candidate_not_human_nba(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        app(GreplioAutonomyPolicyService::class)->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
        ]);
        ReviewRequestCampaign::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::DRAFT,
            'metadata' => ['created_by' => ReviewGrowthCampaignPreparationService::PREPARED_BY],
        ]);

        $nba = app(GreplioNextBestActionService::class)->determineFor($tenant, $user);

        $this->assertNotSame('review_growth_approval', $nba['winner']['action_type'] ?? null);
        $this->assertSame(1, $nba['greplio_handling_count']);
    }

    public function test_approval_required_candidate_can_be_nba(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        ReviewRequestCampaign::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::DRAFT,
            'metadata' => ['created_by' => ReviewGrowthCampaignPreparationService::PREPARED_BY],
        ]);

        $nba = app(GreplioNextBestActionService::class)->determineFor($tenant, $this->adminFor($tenant));

        $this->assertSame('review_growth_approval', $nba['winner']['action_type']);
        $this->assertSame(0, $nba['greplio_handling_count']);
    }

    public function test_failed_auto_action_becomes_human_exception(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        app(GreplioTrustRecordService::class)->record(
            $tenant,
            GreplioActionType::GOOGLE_POST_PUBLICATION,
            GreplioTrustEventType::FAILED,
            (int) $location->id,
            'google_content_manager',
            'google_post',
            1,
        );

        $nba = app(GreplioNextBestActionService::class)->determineFor($tenant, $this->adminFor($tenant));

        $this->assertSame('autonomy_exception', $nba['winner']['action_type']);
        $this->assertTrue($nba['winner']['needs_human']);
    }

    public function test_reputation_risk_still_outranks(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedNegativeReviews($location, 6);
        app(BusinessIssueManagerService::class)->refresh($tenant);
        app(GreplioTrustRecordService::class)->record($tenant, GreplioActionType::GOOGLE_POST_PUBLICATION, GreplioTrustEventType::FAILED, (int) $location->id, 'google_content_manager', 'google_post', 1);

        $nba = app(GreplioNextBestActionService::class)->determineFor($tenant, $this->adminFor($tenant));

        $this->assertNotSame('autonomy_exception', $nba['winner']['action_type']);
        $this->assertNotSame('pursue_growth_opportunity', $nba['winner']['priority_class']);
    }

    // ── HQ / TRUST SUMMARY ──────────────────────────────────

    public function test_hq_autonomy_facts(): void
    {
        [$tenant, $location] = $this->autoSendSetup(1);
        $campaign = $this->preparedCampaign($tenant, $location);
        $this->attachEligible($campaign, $location);
        $this->emailSettings($tenant);
        app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $hq = app(GreplioHqIntelligenceService::class)->intelligenceFor($tenant, $this->adminFor($tenant));

        $this->assertContains($location->name, $hq['autonomy']['locations_in_autopilot']);
        $this->assertGreaterThanOrEqual(1, $hq['autonomy']['auto_actions_7d']);
        $this->assertTrue($hq['autonomy']['no_autonomy_score']);
    }

    public function test_hq_paused_count(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        app(GreplioAutonomyPolicyService::class)->setPolicy($tenant, $user, [
            'action_type' => '*',
            'mode' => GreplioAutonomyMode::PAUSED,
        ]);

        $hq = app(GreplioHqIntelligenceService::class)->intelligenceFor($tenant, $user);

        $this->assertContains($location->name, $hq['autonomy']['locations_paused']);
    }

    public function test_trust_summary_factual(): void
    {
        [$tenant, $location] = $this->autoSendSetup(1);
        $campaign = $this->preparedCampaign($tenant, $location);
        $this->attachEligible($campaign, $location);
        $this->emailSettings($tenant);
        app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $summary = app(GreplioTrustSummaryService::class)->summaryFor($tenant);

        $this->assertGreaterThanOrEqual(1, $summary['autonomy']['policy_authorized']);
        $this->assertGreaterThanOrEqual(1, $summary['autonomy']['auto_executed']);
        $this->assertTrue($summary['autonomy']['no_accuracy_score']);
    }

    public function test_trust_timeline_scoped_and_isolated(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = $this->location($tenantA);
        $locationB = $this->location($tenantB);
        app(GreplioTrustRecordService::class)->record($tenantA, GreplioActionType::INTERNAL_ANALYSIS, GreplioTrustEventType::OBSERVED, (int) $locationA->id);
        app(GreplioTrustRecordService::class)->record($tenantB, GreplioActionType::INTERNAL_ANALYSIS, GreplioTrustEventType::OBSERVED, (int) $locationB->id);

        $timeline = app(GreplioTrustRecordService::class)->timeline($tenantA, [(int) $locationA->id]);

        $this->assertSame(1, $timeline->count());
        $this->assertSame((int) $locationA->id, (int) $timeline->first()->location_id);
    }

    // ── RENDER SAFETY ───────────────────────────────────────

    public function test_pages_render_zero_calls_zero_writes(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $trustBefore = GreplioTrustRecord::query()->count();

        $autonomyHtml = (string) $this->get(AutonomySettings::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();
        $trustHtml = (string) $this->get(TrustActivity::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();
        $hqHtml = (string) $this->get(HqIntelligence::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();

        $this->assertStringContainsString('Review growth', $autonomyHtml);
        $this->assertStringContainsString('Greplio activity', $trustHtml);
        $this->assertStringContainsString('Locations in autopilot', $hqHtml);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        $this->assertSame($trustBefore, GreplioTrustRecord::query()->count());
    }

    // ── HELPERS ─────────────────────────────────────────────

    /**
     * @return array{0: Tenant, 1: Location, 2: GreplioAutonomyPolicy}
     */
    private function autoSendSetup(int $dailyLimit = 200): array
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        $policy = app(GreplioAutonomyPolicyService::class)->setPolicy($tenant, $user, [
            'action_type' => GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
            'limits' => ['daily_limit' => $dailyLimit, 'weekly_limit' => max(1, $dailyLimit * 5)],
        ]);

        return [$tenant, $location, $policy];
    }

    private function recordExecuted(Tenant $tenant, Location $location, string $actionType, int $count): void
    {
        $service = app(GreplioTrustRecordService::class);
        for ($i = 0; $i < $count; $i++) {
            $service->record($tenant, $actionType, GreplioTrustEventType::EXECUTED, (int) $location->id, null, null, null);
        }
    }

    private function preparedCampaign(Tenant $tenant, Location $location): ReviewRequestCampaign
    {
        return ReviewRequestCampaign::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
            'status' => ReviewRequestCampaignStatus::DRAFT,
            'review_url' => 'https://search.google.com/local/writereview?placeid=ChIJTEST',
            'metadata' => ['created_by' => ReviewGrowthCampaignPreparationService::PREPARED_BY],
        ]);
    }

    private function attachEligible(ReviewRequestCampaign $campaign, Location $location): void
    {
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);
    }

    private function emailSettings(Tenant $tenant): ReviewRequestSendingSetting
    {
        return ReviewRequestSendingSetting::factory()->readyForEmail()->create([
            'tenant_id' => $tenant->id,
            'from_email' => 'reviews@example.com',
        ]);
    }

    private function task(Tenant $tenant, Location $location): ReputationTask
    {
        return ReputationTask::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'source' => 'business_issue',
            'status' => 'pending',
        ]);
    }

    private function readyPost(Tenant $tenant, Location $location, array $attributes = []): LocationSeoSuggestion
    {
        return LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Local post',
            'suggested_post_text' => 'Local post text.',
            'publish_status' => 'ready',
            'post_image_url' => 'https://example.test/post.jpg',
            ...$attributes,
        ]);
    }

    private function verifiedBinding(Location $location): void
    {
        $channelId = 'accounts/1/locations/'.$location->id;

        $workspace = SocialWorkspace::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => SocialProvider::BUNDLE_SOCIAL,
            'external_team_id' => 'team_'.fake()->uuid(),
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => SocialWorkspaceStatus::ACTIVE,
            'name' => 'Greplio '.$location->name,
        ]);

        $connection = SocialConnection::query()->create([
            'tenant_id' => $location->tenant_id,
            'social_workspace_id' => $workspace->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_social_account_id' => 'sa_'.fake()->uuid(),
            'selected_channel_id' => $channelId,
            'status' => SocialConnectionStatus::CONNECTED,
            'last_reconciled_at' => now(),
        ]);

        $destination = SocialDestination::query()->create([
            'tenant_id' => $location->tenant_id,
            'social_connection_id' => $connection->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_channel_id' => $channelId,
            'external_destination_id' => $channelId,
            'name' => $location->name,
            'address' => 'Test address',
            'destination_identity_hash' => hash('sha256', $channelId),
            'status' => 'discovered',
            'last_seen_at' => now(),
        ]);

        LocationSocialDestination::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'social_workspace_id' => $workspace->id,
            'social_connection_id' => $connection->id,
            'social_destination_id' => $destination->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'provider_channel_id' => $channelId,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => LocationSocialDestinationStatus::VERIFIED,
            'verified_at' => now(),
        ]);

        ExternalLocationIdentity::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'provider_location_id' => 'ChIJ'.$location->id.'ReadIdentity',
            'place_id' => 'ChIJ'.$location->id.'ReadIdentity',
        ]);
    }

    private function fakeBundle(string $postId = 'post_123'): void
    {
        Http::fake(function ($request) use ($postId) {
            if (str_contains($request->url(), '/api/v1/upload')) {
                return Http::response(['id' => 'upload_abc', 'type' => 'image']);
            }

            if (str_contains($request->url(), '/api/v1/post')) {
                return Http::response(['id' => $postId, 'status' => 'SCHEDULED']);
            }

            return Http::response([], 404);
        });
    }

    private function adminFor(Tenant $tenant): User
    {
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function location(Tenant $tenant, ?string $name = null): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name ?? 'Test Venue',
            'city' => 'Testville',
            'country' => 'US',
            'status' => LocationStatus::ACTIVE,
            'latitude' => 40.7,
            'longitude' => -74.0,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function recipient(Location $location, array $attributes = []): ReviewRequestRecipient
    {
        return ReviewRequestRecipient::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $location->tenant_id,
            ...$attributes,
        ]);
    }

    private function themedNegativeReviews(Location $location, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $review = Review::factory()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'rating' => 1,
                'reviewed_at' => now()->subDays(5)->addMinutes($i),
            ]);
            ReviewAnalysisResult::factory()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'review_id' => $review->id,
                'sentiment' => 'negative',
                'complaint_categories' => ['service'],
                'analyzed_at' => now(),
            ]);
        }
    }
}
