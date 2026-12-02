<?php

namespace Tests\Feature;

use App\Constants\LocationAccessLevel;
use App\Filament\Admin\Pages\BusinessManagers;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Jobs\RunBusinessAssessmentJob;
use App\Models\AiBrainFeature;
use App\Models\BusinessAiState;
use App\Models\BusinessAssessment;
use App\Models\BusinessFact;
use App\Models\BusinessGrowthPlan;
use App\Models\BusinessRequest;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\BusinessManager\BusinessAssessmentService;
use App\Services\BusinessManager\BusinessContextService;
use App\Services\BusinessManager\BusinessRequestService;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use App\Services\LocationAccessService;
use Database\Seeders\AiBrainSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery\MockInterface;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class BusinessAiManagerFoundationTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        BusinessAssessment::query()->delete();
        BusinessGrowthPlan::query()->delete();
        BusinessRequest::query()->delete();
        BusinessFact::query()->delete();
        BusinessAiState::query()->delete();
        $this->seed(AiBrainSeeder::class);
        AiBrainFeature::query()->update(['research_cost_total' => 0]);
        Queue::fake();
        config()->set('queue.default', 'redis');
    }

    public function test_google_connection_queues_an_initial_assessment(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'bundle_team_id' => 'team-'.uniqid(),
        ]);

        app(GoogleBusinessConnectionService::class)->assignChannel($location, [
            'id' => 'google-'.uniqid(),
            'name' => 'Example Dental',
            'address' => '1 High Street, London, UK',
            'avatar_url' => 'https://example.test/avatar.jpg',
        ], 'account-1');

        Queue::assertPushed(RunBusinessAssessmentJob::class);
        $this->assertSame('queued', $location->businessAiState()->firstOrFail()->assessment_status);
    }

    public function test_assessment_builds_provenance_plan_action_and_customer_request(): void
    {
        [$tenant, $location, $manager] = $this->connectedLocation();
        $this->mockGoogleSelection($location);
        $this->mockProvider();

        $assessment = app(BusinessAssessmentService::class)->request($location, 'initial', dispatch: false);
        $result = app(BusinessAssessmentService::class)->run($location, 'initial');

        $this->assertSame($assessment->id, $result?->id);
        $this->assertSame('completed', $result?->status);
        $this->assertSame('deepseek', $result?->provider);
        $this->assertSame(1, $result?->prompt_version);
        $this->assertSame(1, $result?->knowledge_version);
        $this->assertDatabaseHas('business_facts', [
            'location_id' => $location->id,
            'key' => 'business_name',
            'source_type' => BusinessFact::VERIFIED_PROVIDER,
            'verification_status' => 'verified',
        ]);
        $this->assertDatabaseHas('business_facts', [
            'location_id' => $location->id,
            'key' => 'primary_category',
            'source_type' => BusinessFact::UNKNOWN,
        ]);
        $plan = $location->businessGrowthPlans()->where('status', 'active')->firstOrFail();
        $this->assertSame(1, $plan->version);
        $this->assertSame('Confirm the profile category', $plan->summary);
        $this->assertSame('awaiting_customer', $plan->actions()->firstOrFail()->status);
        $request = $location->businessRequests()->where('status', 'pending')->firstOrFail();
        $this->assertSame($manager->id, $request->recipients()->value('user_id'));
        $this->assertStringStartsWith('I need your help', $request->reason);
        $this->assertStringStartsWith("I've reviewed your Google Business Profile", app(Dashboard::class)->customerManagerMessage($plan));
        $this->assertSame('completed', $location->businessAiState()->firstOrFail()->assessment_status);
    }

    public function test_customer_request_is_deduplicated_and_one_completion_resolves_all_recipients(): void
    {
        [$tenant, $location, $manager] = $this->connectedLocation();
        $secondManager = $this->createUser($tenant);
        app(LocationAccessService::class)->assign($secondManager, $location, LocationAccessLevel::MANAGER);
        $service = app(BusinessRequestService::class);
        $first = $service->create($location, 'confirm_primary_category', 'Could you confirm the main category?', ['fields' => ['primary_category']]);
        $second = $service->create($location, 'confirm_primary_category', 'Could you confirm the main category?', ['fields' => ['primary_category']]);

        $this->assertSame($first->id, $second->id);
        $recipient = $first->recipients()->where('user_id', $manager->id)->firstOrFail();
        $url = $service->secureUrl($recipient);

        $this->get($url)->assertSuccessful();
        $this->assertSame('pending', $first->refresh()->status);
        $this->post($url, ['fields' => ['primary_category' => 'Dental clinic']]);
        $this->assertSame('completed', $first->refresh()->status);
        $this->assertDatabaseHas('business_request_recipients', [
            'business_request_id' => $first->id,
            'user_id' => $manager->id,
            'delivery_status' => 'completed',
        ]);
        $this->assertDatabaseHas('business_request_recipients', [
            'business_request_id' => $first->id,
            'user_id' => $secondManager->id,
            'delivery_status' => 'cancelled',
        ]);
        $this->assertDatabaseHas('business_facts', [
            'location_id' => $location->id,
            'key' => 'primary_category',
            'source_type' => BusinessFact::CUSTOMER_CONFIRMED,
            'verification_status' => 'customer_confirmed',
        ]);
        $this->assertDatabaseHas('business_requests', [
            'id' => $first->id,
            'completed_by' => $manager->id,
        ]);
    }

    public function test_signed_request_get_does_not_mutate_an_expired_request(): void
    {
        [, $location, $manager] = $this->connectedLocation();
        $service = app(BusinessRequestService::class);
        $request = $service->create(
            $location,
            'confirm_primary_category',
            'Could you confirm the main category?',
            ['fields' => ['primary_category']],
        );
        $recipient = $request->recipients()->where('user_id', $manager->id)->firstOrFail();
        $url = $service->secureUrl($recipient);
        $request->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->get($url)
            ->assertSuccessful()
            ->assertSee(__('This request is :status.', ['status' => 'expired']));

        $this->assertDatabaseHas('business_requests', [
            'id' => $request->id,
            'status' => 'pending',
        ]);
    }

    public function test_customer_request_cannot_write_unrequested_identity_facts(): void
    {
        [, $location, $manager] = $this->connectedLocation();
        $service = app(BusinessRequestService::class);
        $request = $service->create(
            $location,
            'confirm_primary_category',
            'Could you confirm the main category?',
            ['fields' => ['primary_category']],
        );
        $recipient = $request->recipients()->where('user_id', $manager->id)->firstOrFail();
        $url = $service->secureUrl($recipient);

        $this->from($url)->post($url, [
            'fields' => [
                'primary_category' => 'Coffee shop',
                'business_name' => 'Injected Business Name',
            ],
        ])->assertSuccessful();

        $this->assertDatabaseHas('business_facts', [
            'location_id' => $location->id,
            'key' => 'primary_category',
            'source_type' => BusinessFact::CUSTOMER_CONFIRMED,
        ]);
        $this->assertDatabaseMissing('business_facts', [
            'location_id' => $location->id,
            'key' => 'business_name',
            'source_type' => BusinessFact::CUSTOMER_CONFIRMED,
        ]);
    }

    public function test_customer_request_rejects_a_response_with_no_requested_fields(): void
    {
        [, $location, $manager] = $this->connectedLocation();
        $service = app(BusinessRequestService::class);
        $request = $service->create(
            $location,
            'confirm_primary_category',
            'Could you confirm the main category?',
            ['fields' => ['primary_category']],
        );
        $recipient = $request->recipients()->where('user_id', $manager->id)->firstOrFail();

        try {
            $this->from($service->secureUrl($recipient))->post($service->secureUrl($recipient), [
                'fields' => ['business_name' => 'Injected Business Name'],
            ]);
            $this->fail('Expected an invalid response to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('fields', $exception->errors());
        }

        $this->assertSame('pending', $request->refresh()->status);
    }

    public function test_a_photo_commitment_does_not_mark_the_upload_action_complete(): void
    {
        [, $location, $manager] = $this->connectedLocation();
        $plan = BusinessGrowthPlan::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'status' => 'active',
        ]);
        $action = $plan->actions()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'registry_key' => 'upload_business_photo',
            'title' => 'Add a representative photograph',
            'purpose' => 'Request an authorized photograph.',
            'status' => 'awaiting_customer',
            'priority' => 1,
            'risk_level' => 'low',
            'approval_requirement' => 'customer_upload',
            'allowed_operation' => 'request_information',
            'required_facts' => ['business_name'],
            'evidence' => ['media'],
            'expected_result' => 'An authorized photograph.',
            'completion_criteria' => ['Customer supplies a photograph they are authorized to use'],
            'failure_handling' => ['Never substitute an AI-generated image'],
            'dedupe_key' => hash('sha256', 'photo-'.uniqid()),
        ]);
        $service = app(BusinessRequestService::class);
        $request = $service->create(
            $location,
            'photo_upload',
            'Could you send me a real photo of your business?',
            ['fields' => ['media']],
            $plan,
            $action,
        );
        $recipient = $request->recipients()->where('user_id', $manager->id)->firstOrFail();

        $service->complete($recipient, [
            'fields' => ['media' => 'I will provide this separately.'],
        ]);

        $this->assertSame('awaiting_customer', $action->refresh()->status);
    }

    public function test_customer_confirmation_cannot_replace_verified_identity(): void
    {
        [, $location] = $this->connectedLocation();
        $service = app(BusinessContextService::class);
        $service->putFact(
            $location,
            'business_name',
            ['text' => 'Verified Name'],
            'identity',
            BusinessFact::VERIFIED_PROVIDER,
            'google',
            'Google',
            now(),
            verifiedAt: now(),
            freshUntil: now()->addDay(),
        );

        $this->expectException(\LogicException::class);
        $service->putFact(
            $location,
            'business_name',
            ['text' => 'Customer-supplied Name'],
            'identity',
            BusinessFact::CUSTOMER_CONFIRMED,
            'business_request:test',
            'Customer confirmation',
            now(),
            confirmedAt: now(),
        );
    }

    public function test_paused_location_does_not_dispatch_or_run(): void
    {
        [, $location] = $this->connectedLocation();
        $state = app(BusinessContextService::class)->state($location);
        $state->forceFill(['status' => 'paused'])->save();

        $this->expectException(AiBrainException::class);
        app(BusinessAssessmentService::class)->request($location, 'manual');
    }

    public function test_disconnect_pauses_the_business_manager_state(): void
    {
        [, $location] = $this->connectedLocation();
        $location->forceFill(['bundle_team_id' => null])->save();
        app(BusinessContextService::class)->state($location);

        app(GoogleBusinessConnectionService::class)->disconnect($location);

        $this->assertSame('disconnected', $location->businessAiState()->firstOrFail()->status);
    }

    public function test_repeated_assessment_requests_reuse_one_queued_record(): void
    {
        [, $location] = $this->connectedLocation();
        $service = app(BusinessAssessmentService::class);

        $first = $service->request($location, 'manual');
        $second = $service->request($location, 'manual');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, $location->businessAssessments()->whereIn('status', ['queued', 'running'])->count());
    }

    public function test_ai_hypothesis_never_overwrites_a_verified_business_fact(): void
    {
        [, $location] = $this->connectedLocation();
        $service = app(BusinessContextService::class);
        $service->putFact(
            $location,
            'business_name',
            ['text' => 'Verified Name'],
            'identity',
            BusinessFact::VERIFIED_PROVIDER,
            'google',
            'Google',
            now(),
            verifiedAt: now(),
            freshUntil: now()->addDay(),
        );

        $this->expectException(\LogicException::class);
        $service->putFact(
            $location,
            'business_name',
            ['text' => 'Guessed Name'],
            'identity',
            BusinessFact::AI_HYPOTHESIS,
            'model',
            'AI hypothesis',
            now(),
        );
    }

    public function test_scheduler_dispatches_only_due_active_states(): void
    {
        [, $location] = $this->connectedLocation();
        $state = app(BusinessContextService::class)->state($location);
        $state->forceFill(['next_assessment_at' => now()->subMinute(), 'assessment_status' => 'idle'])->save();

        $this->artisan('business-manager:dispatch-assessments')->assertSuccessful();

        Queue::assertPushed(RunBusinessAssessmentJob::class, 1);
        $this->assertSame('queued', $state->refresh()->assessment_status);
    }

    public function test_scheduler_recovers_a_stale_queued_assessment(): void
    {
        [, $location] = $this->connectedLocation();
        $state = app(BusinessContextService::class)->state($location);
        $state->forceFill([
            'assessment_status' => 'queued',
            'last_job_dispatched_at' => now()->subHours(3),
            'next_assessment_at' => now()->addDay(),
        ])->save();

        $this->artisan('business-manager:dispatch-assessments')->assertSuccessful();

        Queue::assertPushed(RunBusinessAssessmentJob::class, 1);
        $this->assertSame('queued', $state->refresh()->assessment_status);
        $this->assertSame('stale_job_recovered', $state->last_error_category);
    }

    public function test_platform_admin_operational_view_and_non_admin_denial(): void
    {
        [$tenant, $location] = $this->connectedLocation();
        $admin = $this->createAdminUser();
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(BusinessManagers::class)
            ->assertSee($location->name)
            ->assertSee(__('Retry assessment'))
            ->call('togglePause', $location->id);

        $this->assertSame('paused', $location->businessAiState()->firstOrFail()->status);
        Livewire::test(BusinessManagers::class)->call('togglePause', $location->id);
        $this->assertSame('active', $location->businessAiState()->firstOrFail()->status);

        $normal = $this->createUser($tenant);
        $this->actingAs($normal);

        try {
            $this->get(BusinessManagers::getUrl([], true, 'admin'))->assertForbidden();
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    /**
     * @return array{0: Tenant, 1: Location, 2: User}
     */
    private function connectedLocation(): array
    {
        $tenant = $this->createTenant();
        $manager = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $manager, 'admin');
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Harbor Dental',
            'bundle_team_id' => 'team-'.uniqid(),
            'google_account_id' => 'account-1',
            'google_location_id' => 'google-'.uniqid(),
            'google_location_name' => 'Harbor Dental',
            'google_location_address' => '1 High Street, London, UK',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);
        app(LocationAccessService::class)->assign($manager, $location);

        return [$tenant, $location, $manager];
    }

    private function mockGoogleSelection(Location $location): void
    {
        $id = (string) $location->google_location_id;
        $this->mock(GoogleBusinessConnectionService::class, function (MockInterface $mock) use ($id): void {
            $mock->shouldReceive('locationChannelSelection')->andReturn([
                'external_id' => $id,
                'channels' => [[
                    'id' => $id,
                    'name' => 'Harbor Dental',
                    'address' => '1 High Street, London, UK',
                    'avatar_url' => 'https://example.test/business.jpg',
                ]],
                'selected_channel' => [
                    'id' => $id,
                    'name' => 'Harbor Dental',
                    'address' => '1 High Street, London, UK',
                    'avatar_url' => 'https://example.test/business.jpg',
                ],
            ]);
        });
    }

    private function mockProvider(): void
    {
        $this->mock(AiProviderRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->once()->andReturn(new AiProviderResult(
                provider: 'deepseek',
                model: 'deepseek-flash',
                protocol: 'responses',
                content: '{}',
                structured: [
                    'summary' => 'Confirm the profile category',
                    'business_understanding' => 'The verified Google identity is available, but the category is unknown.',
                    'working_signals' => ['The verified business identity matches Google.'],
                    'attention_items' => [[
                        'title' => 'Primary category is unknown',
                        'reason' => 'The current integration does not supply it.',
                        'evidence_keys' => ['primary_category', 'business_name'],
                    ]],
                    'opportunities' => [[
                        'title' => 'Confirm the category',
                        'why_it_matters' => 'The category affects how customers understand the business.',
                        'evidence_keys' => ['primary_category'],
                        'customer_involvement' => 'confirmation',
                    ]],
                    'prioritized_actions' => [[
                        'action_key' => 'confirm_primary_category',
                        'purpose' => 'Confirm the primary category.',
                        'priority' => 10,
                        'evidence_keys' => ['primary_category', 'business_name'],
                    ]],
                    'needs_customer_input' => true,
                    'customer_request' => [
                        'needed' => true,
                        'type' => 'confirm_primary_category',
                        'reason' => 'Could you confirm the main category?',
                        'requested_fields' => ['primary_category'],
                    ],
                    'no_action' => false,
                ],
                inputTokens: 1000,
                outputTokens: 300,
                durationMs: 100,
                estimatedCost: 0.00066,
            ));
        });
    }
}
