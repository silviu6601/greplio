<?php

namespace Tests\Feature;

use App\Constants\GoogleContentManagerWorkItemStatus;
use App\Constants\GreplioAiTask;
use App\Constants\LocationSocialDestinationStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\GoogleProfileHealth;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Jobs\Greplio\RunGoogleContentManagerForTenantJob;
use App\Models\GoogleContentManagerWorkItem;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationSocialDestination;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\Ai\Providers\DeepSeekTextProvider;
use App\Services\Greplio\Ai\Providers\OpenAiTextProvider;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\GoogleContentManagerDecisionService;
use App\Services\Greplio\GoogleContentManagerImagePreparationService;
use App\Services\Greplio\GoogleContentManagerOrchestrator;
use App\Services\Greplio\GoogleContentManagerPreparationService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use ReflectionClass;

/**
 * Step 3D.1 — background Content Manager orchestration + failure memory.
 *
 * Proves: automation gate, tenant-scoped daily flow, durable work items,
 * cooldowns, manual-work priority, rejection suppression, run budget,
 * page-render safety, and zero provider publication. All AI is mocked;
 * no real credits, no Bundle upload, no Google write.
 */
class GoogleContentManagerStep3D1Test extends FeatureTest
{
    private const PNG_1PX = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.ai_manager.provider', 'deepseek');
        config()->set('services.greplio.ai_manager.tasks', []);
        config()->set('services.greplio.ai_manager.providers.deepseek', [
            'api_key' => 'test-deepseek-key',
            'base_url' => 'https://deepseek.test',
            'protocol' => 'responses',
            'model' => 'deepseek-v4-flash',
        ]);
        config()->set('services.greplio.ai_manager.providers.openai', [
            'api_key' => 'test-openai-key',
            'base_url' => 'https://openai.test/v1',
            'protocol' => 'responses',
            'model' => 'gpt-test',
        ]);
        config()->set('services.greplio.openai_base_url', 'https://openai.test/v1');
        config()->set('services.greplio.openai_api_key', 'test-openai-key');
        config()->set('services.greplio.google_post_image_model', 'gpt-image-1');
        config()->set('services.greplio.google_post_image_size', '1024x1024');
        config()->set('services.greplio.google_post_image_quality', 'medium');
        config()->set('services.greplio.google_post_image_output_format', 'png');
        config()->set('services.greplio.google_post_ai_max_attempts', 2);
        config()->set('services.greplio.content_manager_automation_enabled', true);
        config()->set('services.greplio.content_manager_automation_tenants', '');
        config()->set('services.greplio.content_manager_max_new_posts_per_run', 5);
        config()->set('services.greplio.content_manager_cooldowns.transient_provider_hours', 24);
        config()->set('services.greplio.content_manager_cooldowns.permanent_days', 7);
    }

    public function test_automation_disabled_means_zero_work(): void
    {
        Http::fake();
        config()->set('services.greplio.content_manager_automation_enabled', false);

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Disabled', withDestination: false);
        $this->candidateFor($location);

        $result = $this->orchestrator()->runForTenant($tenant);

        $this->assertSame('configuration_gate', $result['status']);
        $this->assertSame(0, $result['posts_prepared']);
        $this->assertSame(0, $result['text_ai_calls']);
        $this->assertSame(0, $result['image_ai_calls']);
        $this->assertSame(0, $this->managerPreparedCount($tenant));
        $this->assertSame(0, $this->workItemCount($tenant));
        Http::assertNothingSent();
    }

    public function test_current_location_means_zero_ai_calls(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Current');
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'posts_count' => 5,
            'latest_post_at' => now()->subDays(2),
            'synced_at' => now()->addSecond(),
        ]);

        $result = $this->orchestrator()->runForTenant($tenant);

        $this->assertSame(0, $result['posts_prepared']);
        $this->assertSame(0, $result['text_ai_calls']);
        $this->assertSame(0, $result['image_ai_calls']);
        Http::assertNothingSent();
    }

    public function test_ready_manual_draft_means_zero_ai_calls(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Ready Manual');
        $this->candidateFor($location);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => BundleGooglePostPublisher::STATUS_READY,
        ]);

        $result = $this->orchestrator()->runForTenant($tenant);

        $this->assertSame(0, $result['posts_prepared']);
        $this->assertSame(0, $result['text_ai_calls']);
        $this->assertSame(0, $result['image_ai_calls']);
        Http::assertNothingSent();
    }

    public function test_scheduled_manual_post_means_zero_ai_calls(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Scheduled Manual');
        $this->candidateFor($location);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => BundleGooglePostPublisher::STATUS_SCHEDULED,
            'scheduled_for' => now()->addDay(),
        ]);

        $result = $this->orchestrator()->runForTenant($tenant);

        $this->assertSame(0, $result['posts_prepared']);
        Http::assertNothingSent();
    }

    public function test_recent_confirmed_post_means_zero_ai_calls(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Recently Published');
        $this->candidateFor($location);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => BundleGooglePostPublisher::STATUS_PUBLISHED,
            'provider_confirmed_at' => now()->subDays(2),
            'published_at' => now()->subDays(2),
        ]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'posts_count' => 5,
            'latest_post_at' => now()->subDays(2),
            'synced_at' => now()->addSecond(),
        ]);

        $result = $this->orchestrator()->runForTenant($tenant);

        $this->assertSame(0, $result['posts_prepared']);
        $this->assertSame(0, $result['text_ai_calls']);
        Http::assertNothingSent();
    }

    public function test_eligible_location_uses_canonical_step3a_decision(): void
    {
        $this->fakeDeepSeekSuccess('Grounded copy from the canonical decision.');
        $this->fakeOpenAiImage();

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Canonical Decision', withDestination: false);
        $candidate = $this->candidateFor($location);

        $result = $this->orchestrator()->runForTenant($tenant);

        $this->assertSame(1, $result['posts_prepared']);
        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->firstOrFail();
        $this->assertSame((int) $candidate->id, (int) $post->post_source_record_id);
        $this->assertSame('cadence_stale', data_get($post->metadata, 'manager.decision_reason'));
    }

    public function test_orchestrator_composes_proven_services_and_has_no_provider_transport(): void
    {
        $constructor = (new ReflectionClass(GoogleContentManagerOrchestrator::class))->getConstructor();
        $params = array_map(
            fn (\ReflectionParameter $parameter): ?string => $parameter->getType() instanceof \ReflectionNamedType
                ? $parameter->getType()->getName()
                : null,
            $constructor?->getParameters() ?? [],
        );

        $this->assertContains(GoogleContentManagerDecisionService::class, $params);
        $this->assertContains(GoogleContentManagerPreparationService::class, $params);
        $this->assertContains(GoogleContentManagerImagePreparationService::class, $params);
        $this->assertNotContains(DeepSeekTextProvider::class, $params);
        $this->assertNotContains(OpenAiTextProvider::class, $params);
        $this->assertNotContains(Http::class, $params);
    }

    public function test_successful_copy_and_image_create_completed_work(): void
    {
        $this->fakeDeepSeekSuccess('A complete grounded post.');
        $this->fakeOpenAiImage('hospitality concept');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Complete', withDestination: false);
        $this->candidateFor($location);

        $result = $this->orchestrator()->runForTenant($tenant);

        $this->assertSame(1, $result['posts_prepared']);
        $this->assertSame(1, $result['images_prepared']);
        $this->assertSame(1, $result['text_ai_calls']);
        $this->assertSame(1, $result['image_ai_calls']);

        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->firstOrFail();
        $this->assertNotNull($post->generated_image_path);
        $this->assertSame(BundleGooglePostPublisher::STATUS_DRAFT, $post->publish_status);

        $item = GoogleContentManagerWorkItem::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->firstOrFail();
        $this->assertSame(GoogleContentManagerWorkItemStatus::SUCCESS, $item->status);
        $this->assertNotNull($item->resolved_at);
        $this->assertSame((int) $post->id, (int) $item->post_id);
    }

    public function test_copy_failure_means_zero_image_calls(): void
    {
        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')
                ->once()
                ->andThrow(new GreplioAiException(GreplioAiException::CATEGORY_NETWORK_ERROR, 'boom'));
        });
        $imageSpy = $this->spy(GoogleContentManagerImagePreparationService::class);

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Copy Fail', withDestination: false);
        $this->candidateFor($location);

        $result = $this->orchestrator()->runForTenant($tenant);

        $this->assertSame(0, $result['posts_prepared']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame(1, $result['text_ai_calls']);
        $this->assertSame(0, $result['image_ai_calls']);
        $imageSpy->shouldNotHaveReceived('prepareImageForPost');

        $item = $this->latestWorkItem($tenant, $location);
        $this->assertSame(GoogleContentManagerWorkItemStatus::TRANSIENT_PROVIDER, $item->status);
        $this->assertNotNull($item->next_attempt_at);
    }

    public function test_copy_success_and_image_failure_keeps_copy_and_stores_partial(): void
    {
        $this->fakeDeepSeekSuccess('Copy that must survive an image failure.');
        $imageSpy = $this->spy(GoogleContentManagerImagePreparationService::class);
        $imageSpy->shouldReceive('prepareImageForPost')->andReturn([
            'status' => 'failed',
            'status_label' => 'failed',
            'reason' => 'image_provider',
            'post_id' => 1,
            'candidate_id' => 1,
        ]);

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Image Fail', withDestination: false);
        $this->candidateFor($location);

        $result = $this->orchestrator()->runForTenant($tenant);

        $this->assertSame(1, $result['posts_prepared']);
        $this->assertSame(0, $result['images_prepared']);
        $this->assertSame(1, $result['partial_success']);
        $this->assertSame(1, $result['image_ai_calls']);

        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->firstOrFail();
        $this->assertSame('Copy that must survive an image failure.', $post->suggested_post_text);
        $this->assertNull($post->generated_image_path);
        $this->assertSame(BundleGooglePostPublisher::STATUS_DRAFT, $post->publish_status);

        $item = $this->latestWorkItem($tenant, $location);
        $this->assertSame(GoogleContentManagerWorkItemStatus::PARTIAL_SUCCESS_COPY_ONLY, $item->status);
        $this->assertSame((int) $post->id, (int) $item->post_id);
    }

    public function test_validation_failure_stored(): void
    {
        $this->fakeDeepSeekSuccess('');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Validation', withDestination: false);
        $this->candidateFor($location);

        $result = $this->orchestrator()->runForTenant($tenant);

        $this->assertSame(1, $result['failed']);
        $item = $this->latestWorkItem($tenant, $location);
        $this->assertSame(GoogleContentManagerWorkItemStatus::VALIDATION_FAILED, $item->status);
        $this->assertStringStartsWith('validation_', (string) $item->failure_code);
    }

    public function test_insufficient_grounding_stored(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Thin', withDestination: false);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'status' => 'suggested',
            'title' => 'X',
            'summary' => '',
            'suggested_post_text' => '',
            'reason' => '',
            'evidence' => [],
            'generated_at' => now(),
        ]);

        $result = $this->orchestrator()->runForTenant($tenant);

        $this->assertSame(1, $result['blocked']);
        $this->assertSame(0, $result['text_ai_calls']);
        $item = $this->latestWorkItem($tenant, $location);
        $this->assertSame(GoogleContentManagerWorkItemStatus::INSUFFICIENT_GROUNDING, $item->status);
        Http::assertNothingSent();
    }

    public function test_cooldown_blocks_immediate_retry(): void
    {
        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')
                ->once()
                ->andThrow(new GreplioAiException(GreplioAiException::CATEGORY_NETWORK_ERROR, 'boom'));
        });

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Cooldown', withDestination: false);
        $this->candidateFor($location);

        $this->orchestrator()->runForTenant($tenant);
        $this->orchestrator()->runForTenant($tenant);

        $item = $this->latestWorkItem($tenant, $location);
        $this->assertSame(1, (int) $item->attempt_count);
        $this->assertSame(GoogleContentManagerWorkItemStatus::TRANSIENT_PROVIDER, $item->status);
    }

    public function test_expired_cooldown_may_retry(): void
    {
        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')
                ->twice()
                ->andThrow(new GreplioAiException(GreplioAiException::CATEGORY_NETWORK_ERROR, 'boom'));
        });

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Retry', withDestination: false);
        $this->candidateFor($location);

        $this->orchestrator()->runForTenant($tenant);
        $this->latestWorkItem($tenant, $location)
            ->forceFill(['next_attempt_at' => now()->subMinute()])
            ->save();
        $this->orchestrator()->runForTenant($tenant);

        $item = $this->latestWorkItem($tenant, $location);
        $this->assertSame(2, (int) $item->attempt_count);
    }

    public function test_permanent_config_failure_not_hammered(): void
    {
        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')
                ->once()
                ->andThrow(new GreplioAiException(GreplioAiException::CATEGORY_NOT_CONFIGURED, 'not configured'));
        });

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Config', withDestination: false);
        $this->candidateFor($location);

        $this->orchestrator()->runForTenant($tenant);
        $item = $this->latestWorkItem($tenant, $location);
        $this->assertSame(GoogleContentManagerWorkItemStatus::CONFIGURATION, $item->status);
        $this->assertTrue($item->next_attempt_at?->gt(now()->addDays(5)) ?? false);

        $this->orchestrator()->runForTenant($tenant);
        $item->refresh();
        $this->assertSame(1, (int) $item->attempt_count);
    }

    public function test_success_resolves_previous_failure(): void
    {
        $this->fakeDeepSeekSuccess('Recovered copy.');
        $this->fakeOpenAiImage('recovery image');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Recovery', withDestination: false);
        $candidate = $this->candidateFor($location);
        GoogleContentManagerWorkItem::create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'work_type' => GoogleContentManagerWorkItem::WORK_TYPE_CONTENT_PREPARATION,
            'stage' => GoogleContentManagerWorkItem::STAGE_COPY_PREPARATION,
            'status' => GoogleContentManagerWorkItemStatus::TRANSIENT_PROVIDER,
            'candidate_id' => (int) $candidate->id,
            'attempt_count' => 3,
            'next_attempt_at' => now()->subMinute(),
        ]);

        $this->orchestrator()->runForTenant($tenant);

        $item = $this->latestWorkItem($tenant, $location);
        $this->assertSame(GoogleContentManagerWorkItemStatus::SUCCESS, $item->status);
        $this->assertNotNull($item->resolved_at);
        $this->assertNull($item->next_attempt_at);
    }

    public function test_manual_work_suppresses_manager_generation(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Manual Wins');
        $this->candidateFor($location);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => BundleGooglePostPublisher::STATUS_READY,
        ]);

        $result = $this->orchestrator()->runForTenant($tenant);

        $this->assertSame(0, $result['posts_prepared']);
        $this->assertSame(0, $result['text_ai_calls']);
        Http::assertNothingSent();
    }

    public function test_cancellation_rejection_suppresses_immediate_recreation(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Rejected', withDestination: false);
        $candidate = $this->candidateFor($location);
        $this->managerDraft($tenant, $location, $candidate, BundleGooglePostPublisher::STATUS_ARCHIVED);

        $result = $this->orchestrator()->runForTenant($tenant);

        $this->assertSame(0, $result['posts_prepared']);
        $this->assertSame(0, $result['text_ai_calls']);
        $this->assertTrue(GoogleContentManagerWorkItem::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('status', GoogleContentManagerWorkItemStatus::SUPPRESSED)
            ->where('candidate_id', (int) $candidate->id)
            ->exists());
        Http::assertNothingSent();
    }

    public function test_one_time_candidate_cannot_duplicate(): void
    {
        $this->fakeDeepSeekSuccess('Only one draft for this candidate.');
        $this->fakeOpenAiImage('single image');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'No Duplicate', withDestination: false);
        $candidate = $this->candidateFor($location);

        $first = $this->orchestrator()->runForTenant($tenant);
        $second = $this->orchestrator()->runForTenant($tenant);

        $this->assertSame(1, $first['posts_prepared']);
        $this->assertSame(0, $second['posts_prepared']);
        $this->assertSame(1, $this->managerPreparedCount($tenant, $location));
        $this->assertSame(1, LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('post_source_record_id', (int) $candidate->id)
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->count());
    }

    public function test_concurrent_tenant_runs_protected(): void
    {
        $tenant = $this->createTenant();
        $job = new RunGoogleContentManagerForTenantJob((int) $tenant->id);

        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame('greplio:content-manager:tenant:'.$tenant->id, $job->uniqueId());
        $this->assertSame(3600, $job->uniqueFor);
    }

    public function test_tenant_isolation(): void
    {
        $this->fakeDeepSeekSuccess('Tenant A copy.');
        $this->fakeOpenAiImage('tenant a image');

        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = $this->locationWithStaleCadence($tenantA, 'A Eligible', withDestination: false);
        $this->candidateFor($locationA);
        $locationB = $this->locationWithStaleCadence($tenantB, 'B Eligible', withDestination: false);
        $this->candidateFor($locationB);

        $result = $this->orchestrator()->runForTenant($tenantA);

        $this->assertSame(1, $result['posts_prepared']);
        $this->assertSame(1, $this->managerPreparedCount($tenantA));
        $this->assertSame(0, $this->managerPreparedCount($tenantB));
        $this->assertSame(0, GoogleContentManagerWorkItem::query()->where('tenant_id', $tenantB->id)->count());
    }

    public function test_location_isolation(): void
    {
        $this->fakeDeepSeekSuccess('Location A copy.');
        $this->fakeOpenAiImage('location a image');

        $tenant = $this->createTenant();
        $stale = $this->locationWithStaleCadence($tenant, 'Stale One', withDestination: false);
        $this->candidateFor($stale);
        $current = $this->locationWithStaleCadence($tenant, 'Current Two');
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $current->id,
            'posts_count' => 5,
            'latest_post_at' => now()->subDays(2),
            'synced_at' => now()->addSecond(),
        ]);

        $result = $this->orchestrator()->runForTenant($tenant);

        $this->assertSame(1, $result['posts_prepared']);
        $this->assertSame(1, $this->managerPreparedCount($tenant, $stale));
        $this->assertSame(0, $this->managerPreparedCount($tenant, $current));
    }

    public function test_inactive_location_excluded(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Inactive', withDestination: false);
        $this->candidateFor($location);
        $location->update(['status' => 'inactive']);

        $result = $this->orchestrator()->runForTenant($tenant);

        $this->assertSame(0, $result['locations_checked']);
        $this->assertSame(0, $result['posts_prepared']);
        Http::assertNothingSent();
    }

    public function test_per_run_work_budget_enforced(): void
    {
        $this->fakeDeepSeekSuccess('Budgeted copy.');
        $this->fakeOpenAiImage('budgeted image');

        $tenant = $this->createTenant();
        $a = $this->locationWithStaleCadence($tenant, 'Budget A', withDestination: false);
        $b = $this->locationWithStaleCadence($tenant, 'Budget B', withDestination: false);
        $this->candidateFor($a);
        $this->candidateFor($b);

        $result = $this->orchestrator()->runForTenant($tenant, ['limit' => 1]);

        $this->assertSame(2, $result['eligible']);
        $this->assertSame(1, $result['posts_prepared']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame(1, $this->managerPreparedCount($tenant));
    }

    public function test_scheduler_registration_exists(): void
    {
        $source = file_get_contents(base_path('routes/console.php'));

        $this->assertStringContainsString("Schedule::command('greplio:content-manager:automate')", $source);
        $this->assertStringContainsString('content_manager_automation_enabled', $source);
        $this->assertStringContainsString('addMinutes(50)', $source);
        $this->assertStringContainsString('withoutOverlapping()', $source);
    }

    public function test_scheduler_respects_automation_gate(): void
    {
        Queue::fake();
        $tenant = $this->createTenant();
        $this->locationWithStaleCadence($tenant, 'Gated');

        config()->set('services.greplio.content_manager_automation_enabled', false);
        $this->artisan('greplio:content-manager:automate')->assertSuccessful();
        Queue::assertNothingPushed();

        config()->set('services.greplio.content_manager_automation_enabled', true);
        config()->set('services.greplio.content_manager_automation_tenants', (string) $tenant->uuid);
        $this->artisan('greplio:content-manager:automate')->assertSuccessful();
        Queue::assertPushed(RunGoogleContentManagerForTenantJob::class, fn (RunGoogleContentManagerForTenantJob $job): bool => $job->tenantId === (int) $tenant->id);
    }

    public function test_page_render_zero_ai(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);

        $this->get(Dashboard::getUrl(tenant: $tenant))->assertOk();
        $this->get(GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertOk();
        $this->get(ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertOk();
        $this->get(GoogleProfileHealth::getUrl([], true, 'dashboard', tenant: $tenant))->assertOk();

        Http::assertNothingSent();
    }

    public function test_no_bundle_upload_no_google_write_no_auto_publish(): void
    {
        $this->fakeDeepSeekSuccess('No provider writes.');
        $this->fakeOpenAiImage('no write image');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'No Writes', withDestination: false);
        $this->candidateFor($location);

        $result = $this->orchestrator()->runForTenant($tenant);

        $this->assertSame(1, $result['posts_prepared']);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/upload'));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/post'));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'googleapis.com'));

        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->firstOrFail();
        $this->assertSame(BundleGooglePostPublisher::STATUS_DRAFT, $post->publish_status);
        $this->assertNull($post->provider_post_id);
        $this->assertNull($post->bundle_upload_id);
    }

    public function test_google_disconnected_still_allows_preparation(): void
    {
        $this->fakeDeepSeekSuccess('Disconnected copy still prepared.');
        $this->fakeOpenAiImage('disconnected image');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Disconnected', withDestination: false);
        $this->candidateFor($location);

        $result = $this->orchestrator()->runForTenant($tenant);

        $this->assertSame(1, $result['posts_prepared']);
        $this->assertSame(1, $result['images_prepared']);
        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->firstOrFail();
        $this->assertSame(BundleGooglePostPublisher::STATUS_DRAFT, $post->publish_status);
    }

    public function test_connection_remains_publish_blocker(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Blocker', withDestination: false);
        $this->candidateFor($location);

        $decision = app(GoogleContentManagerDecisionService::class)->needsContent($location);

        $this->assertSame(GoogleContentManagerDecisionService::CONTENT_NEEDED_YES, $decision['content_needed']);
        $this->assertTrue($decision['can_prepare_post']);
        $this->assertFalse($decision['can_publish_now']);
        $this->assertSame(GoogleContentManagerDecisionService::PUBLISH_BLOCKER_GOOGLE_CONNECTION_REQUIRED, $decision['publish_blocker']);
    }

    public function test_content_manager_wording_only_when_automation_enabled(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $location = $this->locationWithStaleCadence($tenant, 'Wording', withDestination: false);
        $this->candidateFor($location);
        $locationIds = [(int) $location->id];

        config()->set('services.greplio.content_manager_automation_enabled', false);
        $disabledBrief = app(GoogleContentManagerDecisionService::class)->briefFor($tenant, $user, $locationIds);
        $this->assertNotContains(
            'Greplio checks your locations automatically and prepares the next grounded Google post when one is needed.',
            array_map(fn (string $sentence): string => __($sentence), $disabledBrief['next']),
        );

        config()->set('services.greplio.content_manager_automation_enabled', true);
        config()->set('services.greplio.content_manager_automation_tenants', (string) $tenant->uuid);
        $enabledBrief = app(GoogleContentManagerDecisionService::class)->briefFor($tenant, $user, $locationIds);
        $this->assertContains(
            'Greplio checks your locations automatically and prepares the next grounded Google post when one is needed.',
            array_map(fn (string $sentence): string => __($sentence), $enabledBrief['next']),
        );
    }

    public function test_dashboard_has_no_duplicate_technical_cards(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);

        $response = $this->get(Dashboard::getUrl(tenant: $tenant));
        $response->assertOk();
        $html = (string) $response->getContent();

        foreach (['scheduler', 'AI usage', 'Horizon', 'failure table', 'token budget'] as $technical) {
            $this->assertStringNotContainsString($technical, $html);
        }
        Http::assertNothingSent();
    }

    public function test_observability_counters_correct(): void
    {
        $this->fakeDeepSeekSuccess('Counter copy.');
        $this->fakeOpenAiImage('counter image');

        $tenant = $this->createTenant();
        $eligible = $this->locationWithStaleCadence($tenant, 'Counter Eligible', withDestination: false);
        $this->candidateFor($eligible);
        $blocked = $this->locationWithStaleCadence($tenant, 'Counter Blocked', withDestination: false);
        $current = $this->locationWithStaleCadence($tenant, 'Counter Current');
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $current->id,
            'posts_count' => 5,
            'latest_post_at' => now()->subDays(2),
            'synced_at' => now()->addSecond(),
        ]);

        $result = $this->orchestrator()->runForTenant($tenant);

        $this->assertSame(3, $result['locations_checked']);
        $this->assertSame(2, $result['content_needed']);
        $this->assertSame(1, $result['eligible']);
        $this->assertSame(1, $result['posts_prepared']);
        $this->assertSame(1, $result['images_prepared']);
        $this->assertSame(1, $result['blocked']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame(0, $result['failed']);
        $this->assertSame(1, $result['text_ai_calls']);
        $this->assertSame(1, $result['image_ai_calls']);
        $this->assertGreaterThanOrEqual(0, $result['duration_ms']);
    }

    public function test_irrelevant_failure_becomes_superseded(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Stale Failure', withDestination: false);
        $candidate = $this->candidateFor($location);
        $item = GoogleContentManagerWorkItem::create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'work_type' => GoogleContentManagerWorkItem::WORK_TYPE_CONTENT_PREPARATION,
            'stage' => GoogleContentManagerWorkItem::STAGE_COPY_PREPARATION,
            'status' => GoogleContentManagerWorkItemStatus::TRANSIENT_PROVIDER,
            'candidate_id' => (int) $candidate->id,
            'attempt_count' => 2,
            'next_attempt_at' => now()->addHours(1),
        ]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => BundleGooglePostPublisher::STATUS_READY,
        ]);

        $this->orchestrator()->runForTenant($tenant);

        $item->refresh();
        $this->assertSame(GoogleContentManagerWorkItemStatus::SUPERSEDED, $item->status);
        $this->assertNotNull($item->resolved_at);
        $this->assertNull($item->next_attempt_at);
        Http::assertNothingSent();
    }

    public function test_legacy_flows_unchanged(): void
    {
        $this->assertFileExists(app_path('Services/Greplio/GooglePostTextGenerator.php'));
        $this->assertStringContainsString('services.greplio.openai_base_url', file_get_contents(app_path('Services/Greplio/GooglePostTextGenerator.php')));
        $this->assertFileExists(app_path('Services/Greplio/GooglePostImageGenerator.php'));
        $this->assertStringContainsString('gpt-image-1', file_get_contents(config_path('services.php')));
        $this->assertFileExists(app_path('Filament/Dashboard/Resources/Subscriptions/SubscriptionResource.php'));
        $this->assertStringContainsString('greplio:reconcile-google-posts', file_get_contents(base_path('routes/console.php')));
        $this->assertFileExists(app_path('Services/Greplio/BundleGooglePostPublisher.php'));
    }

    private function orchestrator(): GoogleContentManagerOrchestrator
    {
        return app(GoogleContentManagerOrchestrator::class);
    }

    private function managerPreparedCount(Tenant $tenant, ?Location $location = null): int
    {
        $query = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY);
        if ($location !== null) {
            $query->where('location_id', $location->id);
        }

        return $query->count();
    }

    private function workItemCount(Tenant $tenant): int
    {
        return GoogleContentManagerWorkItem::query()->where('tenant_id', $tenant->id)->count();
    }

    private function latestWorkItem(Tenant $tenant, Location $location): GoogleContentManagerWorkItem
    {
        return GoogleContentManagerWorkItem::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->orderByDesc('id')
            ->firstOrFail();
    }

    private function fakeDeepSeekSuccess(string $postText): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'id' => 'resp_test',
                'status' => 'completed',
                'output' => [[
                    'type' => 'message',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode(['post_text' => $postText], JSON_UNESCAPED_UNICODE),
                    ]],
                ]],
                'usage' => ['input_tokens' => 11, 'output_tokens' => 7],
            ]),
        ]);
    }

    private function aiResult(string $postText): GreplioAiResult
    {
        return new GreplioAiResult(
            task: GreplioAiTask::GOOGLE_POST_COPY,
            provider: 'deepseek',
            model: 'deepseek-v4-flash',
            protocol: 'responses',
            content: json_encode(['post_text' => $postText], JSON_UNESCAPED_UNICODE),
            structured: ['post_text' => $postText],
            requestId: 'resp_test',
            inputTokens: 11,
            outputTokens: 7,
            latencyMs: 12.5,
            finishReason: 'completed',
        );
    }

    private function fakeOpenAiImage(): void
    {
        Http::fake([
            'https://openai.test/v1/images/generations' => Http::response([
                'data' => [['b64_json' => self::PNG_1PX]],
            ]),
        ]);
    }

    private function locationWithStaleCadence(Tenant $tenant, ?string $name = null, bool $withDestination = true): Location
    {
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name ?? 'Stale Location',
            'city' => 'Testville',
            'country' => 'RO',
        ]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'posts_count' => 0,
            'latest_post_at' => null,
            'synced_at' => now(),
        ]);
        if ($withDestination) {
            $this->verifiedDestination($location);
        }

        return $location;
    }

    private function candidateFor(Location $location, ?string $title = null, string $priority = 'medium'): LocationSeoSuggestion
    {
        return LocationSeoSuggestion::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'status' => 'suggested',
            'priority' => $priority,
            'title' => $title ?? 'Safe evergreen topic',
            'suggested_post_text' => 'Draft copy from the curated suggestion.',
            'generated_at' => now(),
            'evidence' => [
                ['source' => 'business_profile', 'detail' => 'The business is listed in Testville.'],
                ['source' => 'review_topics', 'detail' => 'Positive themes from reviews.'],
            ],
            'reason' => 'Grounded reason for the suggestion.',
        ]);
    }

    private function managerDraft(Tenant $tenant, Location $location, LocationSeoSuggestion $candidate, string $publishStatus = BundleGooglePostPublisher::STATUS_DRAFT): LocationSeoSuggestion
    {
        return LocationSeoSuggestion::create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'priority' => 'high',
            'status' => 'suggested',
            'title' => 'Manager prepared post',
            'summary' => 'Manager prepared post summary',
            'suggested_post_text' => 'A grounded manager draft.',
            'post_source' => 'profile_opportunity',
            'post_source_record_id' => (int) $candidate->id,
            'post_type' => 'update',
            'language_code' => 'en',
            'publish_status' => $publishStatus,
            'generated_at' => now(),
            'metadata' => [
                'manager' => [
                    'prepared_by' => 'greplio_content_manager',
                    'manager_step' => 'content',
                    'prompt_version' => 'content-manager-v1',
                    'decision_reason' => 'cadence_stale',
                    'candidate_type' => 'google_post',
                    'candidate_id' => (int) $candidate->id,
                    'language' => 'en',
                    'prepared_at' => now()->toDateTimeString(),
                ],
            ],
        ]);
    }

    private function verifiedDestination(Location $location): void
    {
        $workspace = SocialWorkspace::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => SocialWorkspaceStatus::ACTIVE,
        ]);
        $channelId = 'channel_'.Str::uuid();
        $connection = SocialConnection::factory()->create([
            'tenant_id' => $location->tenant_id,
            'social_workspace_id' => $workspace->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'status' => SocialConnectionStatus::CONNECTED,
            'selected_channel_id' => $channelId,
        ]);
        $destination = SocialDestination::factory()->create([
            'tenant_id' => $location->tenant_id,
            'social_connection_id' => $connection->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_channel_id' => $channelId,
        ]);
        LocationSocialDestination::factory()->create([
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
    }

    private function adminFor(Tenant $tenant): User
    {
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function actingAsDashboardUser(User $user, Tenant $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
