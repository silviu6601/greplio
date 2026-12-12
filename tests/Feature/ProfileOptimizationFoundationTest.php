<?php

namespace Tests\Feature;

use App\Jobs\ExecuteApprovedProfileChange;
use App\Jobs\SendBusinessRequestEmail;
use App\Models\AiBrainFeature;
use App\Models\AiCostReservation;
use App\Models\AiEvaluation;
use App\Models\AiExecution;
use App\Models\AiImprovementProposal;
use App\Models\AiResearchRun;
use App\Models\BusinessAction;
use App\Models\BusinessAiState;
use App\Models\BusinessAssessment;
use App\Models\BusinessFact;
use App\Models\BusinessGrowthPlan;
use App\Models\BusinessRequest;
use App\Models\Location;
use App\Models\ProfileAudit;
use App\Models\ProfileSnapshot;
use App\Models\User;
use App\Models\UserParameter;
use App\Notifications\BusinessRequestNotification;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\EvaluationService;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\BusinessManager\BusinessActionValidator;
use App\Services\BusinessManager\BusinessContextService;
use App\Services\BusinessManager\BusinessRequestService;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\GoogleBusiness\BundleSocialClient;
use App\Services\LocationAccessService;
use App\Services\ProfileAudit\ControlledWebsiteCollector;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use App\Services\ProfileOptimization\ProfileAnalysisContext;
use App\Services\ProfileOptimization\ProfileAnalysisEngine;
use App\Services\ProfileOptimization\ProfileAuthorizationService;
use App\Services\ProfileOptimization\ProfileChangeExecutionService;
use App\Services\ProfileOptimization\ProfileChangeValidator;
use App\Services\ProfileOptimization\ProfileExecutionAuthorizationService;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\ProfileOptimization\ProfileOptimizationService;
use App\Services\ProfileOptimization\ProfileRetentionService;
use App\Services\ProfileOptimization\PublicBusinessObservationService;
use Database\Seeders\AiBrainSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery\MockInterface;

class ProfileOptimizationFoundationTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        ProfileAudit::query()->delete();
        ProfileSnapshot::query()->delete();
        BusinessAssessment::query()->delete();
        BusinessGrowthPlan::query()->delete();
        BusinessRequest::query()->delete();
        BusinessFact::query()->delete();
        BusinessAiState::query()->delete();
        AiExecution::query()->delete();
        AiEvaluation::query()->delete();
        AiImprovementProposal::query()->delete();
        AiResearchRun::query()->delete();
        AiCostReservation::query()->delete();
        $this->seed(AiBrainSeeder::class);
        AiBrainFeature::query()->update(['research_cost_total' => 0]);
        Queue::fake();
        Mail::fake();
        Notification::fake();
        config()->set('mail.default', 'array');
        config()->set('services.profile_optimization.request_email_quiet_start', 20);
        config()->set('services.profile_optimization.request_email_quiet_end', 8);
        config()->set('services.profile_optimization.public_write_enabled', true);
        Carbon::setTestNow('2026-12-02 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_audit_groups_specific_items_into_adaptive_review_and_preserves_capability_boundaries(): void
    {
        [, $location, $manager] = $this->connectedLocation();
        $authorized = $this->snapshot($location, [
            'primary_phone' => '+13125550100',
            'website' => 'https://harborandbean.example',
        ]);
        $public = ProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider' => 'dataforseo',
            'status' => 'unavailable',
            'identity_match_status' => 'unresolved',
            'normalized' => [],
            'capability_matrix' => ['business_info_live' => 'unresolved'],
            'provider_metadata' => ['candidate_count' => 0],
        ]);
        $this->mock(GoogleProfileReadService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('freshSnapshot')->once()->andReturn($authorized));
        $this->mock(PublicBusinessObservationService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('observe')->once()->andReturn($public));
        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->once()->andReturn(new AiProviderResult(
                provider: 'deepseek',
                model: 'deepseek-flash',
                protocol: 'responses',
                content: '{}',
                structured: [
                    'summary' => 'The description can be improved from confirmed information.',
                    'findings' => [
                        [
                            'field' => 'business_description',
                            'status' => 'improvement_identified',
                            'current_value' => null,
                            'proposed_value' => 'A neighborhood coffee shop serving coffee and baked goods.',
                            'why_it_matters' => 'The profile has no description.',
                            'evidence_keys' => ['business_description', 'primary_category'],
                            'action_key' => 'update_profile_description',
                            'risk_level' => 'medium',
                            'requires_customer_input' => true,
                        ],
                        [
                            'field' => 'search_keywords',
                            'status' => 'unsupported',
                            'current_value' => null,
                            'proposed_value' => null,
                            'why_it_matters' => 'Search keywords are restricted.',
                            'evidence_keys' => ['capability_matrix.search_keywords'],
                            'action_key' => null,
                            'risk_level' => 'low',
                            'requires_customer_input' => false,
                        ],
                    ],
                    'limitations' => ['Search keywords are restricted.'],
                    'no_action' => false,
                ],
                inputTokens: 1000,
                outputTokens: 500,
                durationMs: 100,
                estimatedCost: 0.0009,
            )));

        $service = app(ProfileOptimizationService::class);
        $audit = $service->requestAudit($location, 'manual', dispatch: false);
        $audit = $service->run($audit);

        $this->assertSame('completed', $audit->status);
        $action = $location->businessActions()->where('registry_key', 'update_profile_description')->firstOrFail();
        $this->assertSame('awaiting_approval', $action->status);
        $this->assertNotNull($action->current_value_hash);
        $pending = $location->businessRequests()->where('status', 'pending')->get();
        $this->assertCount(1, $pending);
        $this->assertSame('adaptive_profile_review', $pending->first()->request_type);
        $this->assertSame('adaptive_review', data_get($pending->first()->requested_information, 'input_type'));
        $items = collect((array) data_get($pending->first()->requested_information, 'items', []));
        $this->assertGreaterThanOrEqual(2, $items->count());
        $this->assertTrue($items->contains(fn (array $item): bool => $item['field'] === 'business_description'
            && in_array('approve', $item['options'], true)));
    }

    public function test_normal_audit_invokes_service_and_attribute_intelligence_and_persists_prepared_actions(): void
    {
        [, $location, $manager] = $this->connectedLocation();
        $authorized = $this->snapshot($location, [
            'website' => 'https://harborandbean.example',
            'description' => 'A neighborhood coffee shop serving coffee and baked goods.',
            'current_attributes' => [],
            'available_attributes' => [
                ['parent' => 'attributes/has_wheelchair_accessible_entrance', 'displayName' => 'Wheelchair-accessible entrance', 'groupDisplayName' => 'Accessibility', 'valueType' => 'BOOL'],
                ['parent' => 'attributes/pay_credit_card', 'displayName' => 'Accepts credit cards', 'groupDisplayName' => 'Payments', 'valueType' => 'BOOL'],
            ],
        ]);
        $public = ProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider' => 'dataforseo',
            'status' => 'unavailable',
            'identity_match_status' => 'unresolved',
            'normalized' => [],
            'capability_matrix' => ['business_info_live' => 'unresolved'],
            'provider_metadata' => ['candidate_count' => 0],
        ]);

        $this->mock(ControlledWebsiteCollector::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('collect')->once()->andReturn([
                'status' => 'available',
                'url' => 'https://harborandbean.example',
                'pages' => [[
                    'evidence_key' => 'website.services',
                    'url' => 'https://harborandbean.example/services',
                    'title' => 'Services',
                    'headings' => ['Espresso bar', 'Fresh pastries', 'Free Wi-Fi'],
                    'text' => 'Our coffee shop serves single-origin espresso and fresh pastries. The entrance is wheelchair accessible and we accept credit cards. Free Wi-Fi is available in the seating area.',
                    'observed_at' => now()->toIso8601String(),
                    'fresh_until' => now()->addDay()->toIso8601String(),
                ]],
                'page_count' => 1,
                'observed_at' => now()->toIso8601String(),
                'fresh_until' => now()->addDay()->toIso8601String(),
                'limitations' => [],
            ]));
        $this->mock(GoogleProfileReadService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('freshSnapshot')->once()->andReturn($authorized));
        $this->mock(PublicBusinessObservationService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('observe')->once()->andReturn($public));
        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->once()->andReturn(new AiProviderResult(
                provider: 'openai',
                model: 'gpt-5.6-terra',
                protocol: 'responses',
                content: '{}',
                structured: [
                    'summary' => 'Deterministic service and attribute intelligence prepared for review.',
                    'findings' => [],
                    'limitations' => [],
                    'no_action' => true,
                ],
                inputTokens: 1000,
                outputTokens: 200,
                durationMs: 100,
                estimatedCost: 0.001,
            )));

        $service = app(ProfileOptimizationService::class);
        $audit = $service->requestAudit($location, 'manual', dispatch: false);
        $audit = $service->run($audit);

        $this->assertSame('completed', $audit->status);
        $this->assertNotEmpty($audit->service_opportunities);
        $this->assertNotEmpty($audit->attribute_opportunities);
        $this->assertTrue(collect($audit->service_opportunities)->contains(fn (array $service): bool => $service['status'] === 'possible_confirmation'));
        $this->assertTrue(collect($audit->service_opportunities)->doesntContain(fn (array $service): bool => str_contains(mb_strtolower((string) $service['name']), 'wi-fi')));
        $this->assertTrue($location->businessActions()->where('registry_key', 'confirm_services')->exists());
        $this->assertTrue($location->businessActions()->where('registry_key', 'confirm_attribute')->exists());
    }

    public function test_public_business_identity_uses_corroborating_evidence(): void
    {
        [, $location, $manager] = $this->connectedLocation();
        $authorized = $this->snapshot($location, [
            'primary_phone' => '+13125550100',
            'website' => 'https://harborandbean.example',
        ]);
        $candidate = [
            'title' => 'Harbor & Bean Coffee Co.',
            'address' => '123 W Lake St, Chicago, IL 60601',
            'phone' => '+1 312 555 0100',
            'url' => 'https://harborandbean.example',
            'place_id' => 'place-1',
            'cid' => '123',
        ];
        $this->mock(DataForSeoClient::class, function (MockInterface $mock) use ($candidate): void {
            $mock->shouldReceive('isConfigured')->once()->andReturn(true);
            $mock->shouldReceive('businessInfoLive')->once()->andReturn([
                'items' => [['items' => [$candidate]]],
                'cost_usd' => 0.0054,
                'raw_status' => 200,
            ]);
        });

        $matched = app(PublicBusinessObservationService::class)->observe($location, $authorized);
        $this->assertSame('matched', $matched->identity_match_status);
        $this->assertSame('name_address_corroborated', data_get($matched->capability_matrix, 'identity_match'));

        $authorized->delete();
        $matched->delete();
        $authorized = $this->snapshot($location, [
            'primary_phone' => '+13125550100',
            'website' => 'https://harborandbean.example',
        ]);
        $this->mock(DataForSeoClient::class, function (MockInterface $mock) use ($candidate): void {
            $mock->shouldReceive('isConfigured')->once()->andReturn(true);
            $mock->shouldReceive('businessInfoLive')->once()->andReturn([
                'items' => [['items' => [$candidate, [...$candidate, 'place_id' => 'place-2']]]],
                'cost_usd' => 0.0054,
                'raw_status' => 200,
            ]);
        });
        app()->forgetInstance(PublicBusinessObservationService::class);

        $ambiguous = app(PublicBusinessObservationService::class)->observe($location, $authorized);
        $this->assertSame('unavailable', $ambiguous->status);
        $this->assertSame('ambiguous', $ambiguous->identity_match_status);
        $this->assertSame([], $ambiguous->normalized);
    }

    public function test_ai_unavailability_uses_a_conservative_completed_fallback_without_charging(): void
    {
        [, $location] = $this->connectedLocation();
        $authorized = $this->snapshot($location);
        $public = ProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider' => 'dataforseo',
            'status' => 'unavailable',
            'identity_match_status' => 'unresolved',
            'normalized' => [],
            'capability_matrix' => ['business_info_live' => 'unresolved'],
        ]);
        $this->mock(GoogleProfileReadService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('freshSnapshot')->once()->andReturn($authorized));
        $this->mock(PublicBusinessObservationService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('observe')->once()->andReturn($public));
        $this->mock(AiProviderRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->once()->andThrow(new AiBrainException('not_configured', 'Provider unavailable.'));
        });

        $service = app(ProfileOptimizationService::class);
        $audit = $service->requestAudit($location, 'manual', dispatch: false);
        $audit = $service->run($audit);

        $this->assertSame('completed_partial', $audit->status);
        $this->assertSame('0.000000', $audit->estimated_cost_usd);
        $this->assertDatabaseHas('business_actions', [
            'location_id' => $location->id,
            'registry_key' => 'update_profile_description',
            'status' => 'awaiting_approval',
        ]);
        $this->assertSame(1, AiCostReservation::query()->count());
        $this->assertSame('0.000000', AiCostReservation::query()->firstOrFail()->estimated_cost_usd);
    }

    public function test_stale_approval_and_stale_execution_are_blocked(): void
    {
        [, $location, $manager] = $this->connectedLocation();
        $plan = BusinessGrowthPlan::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'status' => 'active',
        ]);
        $action = $this->profileAction($plan, $location, 'old description');
        $request = app(BusinessRequestService::class)->create(
            $location,
            'profile_change_approval',
            'Approve this exact change?',
            ['fields' => ['decision', 'comment'], 'input_type' => 'profile_change_approval'],
            $plan,
            $action,
        );
        $recipient = $request->recipients()->where('user_id', $manager->id)->firstOrFail();
        $this->mock(GoogleProfileReadService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('refresh')->once()->andReturn($this->snapshot($location, [
                'description' => 'A newer description changed on Google.',
            ])));

        app(ProfileAuthorizationService::class)->handle($request, $recipient, ['decision' => 'approve']);

        $this->assertSame('needs_confirmation', $action->refresh()->status);
        $this->assertSame('stale_proposal', $action->failure_code);
    }

    public function test_signed_get_cannot_approve_and_signed_post_grants_exact_authorization(): void
    {
        [, $location, $manager] = $this->connectedLocation();
        $plan = BusinessGrowthPlan::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'status' => 'active',
        ]);
        $action = $this->profileAction($plan, $location, null);
        $request = app(BusinessRequestService::class)->create(
            $location,
            'profile_change_approval',
            'Approve this exact change?',
            [
                'fields' => ['decision', 'comment'],
                'input_type' => 'profile_change_approval',
                'current_display' => 'Not currently set',
                'proposed_display' => 'A neighborhood coffee shop serving coffee and baked goods.',
            ],
            $plan,
            $action,
        );
        $recipient = $request->recipients()->where('user_id', $manager->id)->firstOrFail();
        $url = app(BusinessRequestService::class)->secureUrl($recipient);
        $this->mock(GoogleProfileReadService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('refresh')->once()->andReturn($this->snapshot($location, ['description' => null])));

        $this->get($url)->assertSuccessful()->assertSee('Approve this exact change?', false);
        $this->assertSame('pending', $request->refresh()->status);
        $this->assertSame('awaiting_approval', $action->refresh()->status);

        $this->post($url, [
            'fields' => [
                'decision' => 'approve',
                'comment' => '',
            ],
        ])->assertSuccessful();

        $this->assertSame('completed', $request->refresh()->status);
        $this->assertSame('approved', $action->refresh()->status);
        $this->assertSame($manager->id, $action->approved_by);
        $this->assertNotNull($action->authorized_at);
    }

    public function test_single_approval_error_keeps_request_pending_and_preserves_old_consent_boundary(): void
    {
        [, $location, $manager] = $this->connectedLocation();
        $plan = BusinessGrowthPlan::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'status' => 'active',
        ]);
        $action = $this->profileAction($plan, $location, null);
        $request = app(BusinessRequestService::class)->create(
            $location,
            'profile_change_approval',
            'Approve this exact change?',
            ['fields' => ['decision', 'comment'], 'input_type' => 'profile_change_approval'],
            $plan,
            $action,
        );
        $recipient = $request->recipients()->where('user_id', $manager->id)->firstOrFail();
        $this->assertNotEmpty(data_get($request->requested_information, 'proposal_fingerprint'));
        $action->forceFill(['proposed_value' => ['text' => 'Unreviewed replacement']])->save();

        try {
            app(BusinessRequestService::class)->complete($recipient, [
                'fields' => ['decision' => 'approve'],
            ]);
            $this->fail('A stale single approval was incorrectly consumed.');
        } catch (ProfileOptimizationException $exception) {
            $this->assertSame('stale_displayed_proposal', $exception->category);
        }

        $this->assertSame('pending', $request->refresh()->status);
        $this->assertNotSame('approved', $action->refresh()->status);
        $this->assertNull($action->approved_by);
    }

    public function test_changed_displayed_proposal_cannot_be_approved_and_request_remains_pending(): void
    {
        [, $location, $manager] = $this->connectedLocation();
        $plan = BusinessGrowthPlan::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'status' => 'active',
        ]);
        $action = $this->profileAction($plan, $location, null);
        $request = app(BusinessRequestService::class)->create(
            $location,
            'adaptive_profile_review',
            'Review this proposed change.',
            [
                'input_type' => 'adaptive_review',
                'items' => [[
                    'id' => 'description-item',
                    'kind' => 'profile_change',
                    'action_id' => $action->id,
                    'field' => 'business_description',
                    'title' => 'Business description',
                    'options' => ['approve', 'request_changes', 'defer'],
                ]],
            ],
            $plan,
        );
        $recipient = $request->recipients()->where('user_id', $manager->id)->firstOrFail();
        $original = (string) data_get($request->requested_information, 'items.0.proposal_fingerprint');
        $this->assertSame(app(ProfileChangeValidator::class)->reviewFingerprint($action), $original);

        // A newer mutable action must never inherit consent for the originally shown wording.
        $action->forceFill(['proposed_value' => ['text' => 'Changed after presentation']])->save();

        try {
            app(BusinessRequestService::class)->complete($recipient, [
                'items' => ['description-item' => ['decision' => 'approve']],
            ]);
            $this->fail('A changed proposal was incorrectly accepted.');
        } catch (ProfileOptimizationException $exception) {
            $this->assertSame('stale_displayed_proposal', $exception->category);
        }

        $this->assertSame('pending', $request->refresh()->status);
        $this->assertNotSame('approved', $action->refresh()->status);
        $this->assertNull($action->approved_by);
        $this->assertSame('draft', data_get($request->response, 'items.description-item.processing_status'));
    }

    public function test_partial_adaptive_decisions_are_durable_and_can_be_resumed_without_reprocessing(): void
    {
        [, $location, $manager] = $this->connectedLocation();
        $items = [
            [
                'id' => 'access',
                'kind' => 'fact_confirmation',
                'field' => 'attributes',
                'title' => 'Accessible entrance',
                'options' => ['yes', 'no', 'not_sure', 'defer'],
                'fact_key' => 'attribute:access',
                'yes_value' => ['confirmed_state' => true],
                'no_value' => ['confirmed_state' => false],
            ],
            [
                'id' => 'parking',
                'kind' => 'fact_confirmation',
                'field' => 'attributes',
                'title' => 'Parking',
                'options' => ['yes', 'no', 'not_sure', 'defer'],
                'fact_key' => 'attribute:parking',
                'yes_value' => ['confirmed_state' => true],
                'no_value' => ['confirmed_state' => false],
            ],
        ];
        $request = app(BusinessRequestService::class)->create(
            $location,
            'adaptive_profile_review',
            'Confirm two independent details.',
            ['input_type' => 'adaptive_review', 'items' => $items],
        );
        $recipient = $request->recipients()->where('user_id', $manager->id)->firstOrFail();
        $service = app(BusinessRequestService::class);

        $service->complete($recipient, ['items' => ['access' => ['decision' => 'yes']]]);
        $this->assertSame('pending', $request->refresh()->status);
        $this->assertSame('saved', data_get($request->response, 'items.access.processing_status'));
        $this->assertSame(1, BusinessFact::query()->whereBelongsTo($location)->where('key', 'attribute:access')->count());

        $service->saveAdaptiveProgress($recipient, ['parking' => ['decision' => 'yes']]);
        $this->assertSame('saved', data_get($request->refresh()->response, 'items.access.processing_status'));
        $service->complete($recipient, ['items' => ['parking' => ['decision' => 'no']]]);

        $this->assertSame('completed', $request->refresh()->status);
        $this->assertSame('saved', data_get($request->response, 'items.parking.processing_status'));
        $this->assertSame(1, BusinessFact::query()->whereBelongsTo($location)->where('key', 'attribute:access')->count());
        $this->assertFalse((bool) BusinessFact::query()
            ->whereBelongsTo($location)->where('key', 'attribute:parking')
            ->current()->firstOrFail()->value['confirmed_state']);
    }

    public function test_adaptive_review_approves_only_the_exact_selected_subset_and_preserves_defer(): void
    {
        [, $location, $manager] = $this->connectedLocation();
        $plan = BusinessGrowthPlan::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'status' => 'active',
        ]);
        $description = $this->profileAction($plan, $location, null);
        $website = BusinessAction::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'business_growth_plan_id' => $plan->id,
            'registry_key' => 'update_website',
            'field_key' => 'website',
            'title' => 'Add the official website',
            'purpose' => 'Make the official site easier to find.',
            'current_value' => ['value' => null],
            'proposed_value' => ['value' => 'https://harborandbean.example'],
            'status' => 'awaiting_approval',
            'execution_status' => 'awaiting_approval',
            'current_value_hash' => app(ProfileChangeValidator::class)->currentValueHash(null),
            'priority' => 2,
            'risk_level' => 'high',
            'approval_requirement' => 'specific_customer_authorization',
            'allowed_operation' => 'profile_update',
            'execution_contract' => ['endpoint' => 'PATCH /api/v1/misc/google-business/location', 'field' => 'websiteUri'],
            'required_facts' => ['website'],
            'evidence' => ['website'],
            'expected_result' => 'The official website URL.',
            'completion_criteria' => ['Approved and verified'],
            'failure_handling' => ['Stop on stale data'],
            'dedupe_key' => hash('sha256', 'website-action-'.uniqid()),
        ]);
        $request = app(BusinessRequestService::class)->create(
            $location,
            'adaptive_profile_review',
            'I prepared profile improvements for your review.',
            [
                'input_type' => 'adaptive_review',
                'details' => 'You can decide each item separately.',
                'items' => [
                    [
                        'id' => 'description-item',
                        'kind' => 'profile_change',
                        'action_id' => $description->id,
                        'field' => 'business_description',
                        'title' => 'Improve the business description',
                        'question' => 'Approve this exact profile change?',
                        'current_display' => 'Not currently set',
                        'proposed_display' => 'A neighborhood coffee shop serving coffee and baked goods.',
                        'options' => ['approve', 'request_changes', 'defer'],
                        'risk_level' => 'medium',
                    ],
                    [
                        'id' => 'website-item',
                        'kind' => 'profile_change',
                        'action_id' => $website->id,
                        'field' => 'website',
                        'title' => 'Add the official website',
                        'question' => 'Approve this exact profile change?',
                        'current_display' => 'Not currently set',
                        'proposed_display' => 'https://harborandbean.example',
                        'options' => ['approve', 'request_changes', 'defer'],
                        'risk_level' => 'high',
                    ],
                ],
            ],
            $plan,
        );
        $recipient = $request->recipients()->where('user_id', $manager->id)->firstOrFail();
        $url = app(BusinessRequestService::class)->secureUrl($recipient);
        $this->mock(GoogleProfileReadService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('refresh')->once()->andReturn($this->snapshot($location)));

        $this->get($url)
            ->assertSuccessful()
            ->assertSee('Submit my decisions', false)
            ->assertSee('Add the official website', false);

        $response = $this->post($url, [
            'items' => [
                'description-item' => ['decision' => 'approve'],
                'website-item' => ['decision' => 'defer'],
            ],
        ]);
        $response->assertSuccessful()->assertSessionHasNoErrors();
        $response->assertSeeText('saved your decisions');

        $this->assertSame('approved', $description->refresh()->status);
        $this->assertSame($manager->id, $description->approved_by);
        $this->assertSame('needs_confirmation', $website->refresh()->status);
        $this->assertNull($website->approved_by);
        $this->assertSame('approved_for_future_execution', data_get($request->refresh()->response, 'items.description-item.processing_status'));
        $this->assertSame('deferred', data_get($request->response, 'items.website-item.processing_status'));
        $this->assertSame(1, $location->businessActions()->whereNotNull('approved_by')->count());
    }

    public function test_adaptive_review_preserves_confirmed_true_false_and_unknown_states(): void
    {
        [, $location, $manager] = $this->connectedLocation();
        $request = app(BusinessRequestService::class)->create(
            $location,
            'adaptive_profile_review',
            'I prepared profile details for your review.',
            [
                'input_type' => 'adaptive_review',
                'items' => [
                    [
                        'id' => 'access',
                        'kind' => 'fact_confirmation',
                        'field' => 'attributes',
                        'title' => 'Wheelchair-accessible entrance',
                        'question' => 'Is your entrance wheelchair accessible?',
                        'options' => ['yes', 'no', 'not_sure', 'defer'],
                        'fact_key' => 'attribute:access',
                        'yes_value' => ['confirmed_state' => true],
                        'no_value' => ['confirmed_state' => false],
                    ],
                    [
                        'id' => 'parking',
                        'kind' => 'fact_confirmation',
                        'field' => 'attributes',
                        'title' => 'Free parking',
                        'question' => 'Do you offer free parking?',
                        'options' => ['yes', 'no', 'not_sure', 'defer'],
                        'fact_key' => 'attribute:parking',
                        'yes_value' => ['confirmed_state' => true],
                        'no_value' => ['confirmed_state' => false],
                    ],
                    [
                        'id' => 'wifi',
                        'kind' => 'fact_confirmation',
                        'field' => 'attributes',
                        'title' => 'Wi-Fi',
                        'question' => 'Do you offer Wi-Fi?',
                        'options' => ['yes', 'no', 'not_sure', 'defer'],
                        'fact_key' => 'attribute:wifi',
                        'yes_value' => ['confirmed_state' => true],
                        'no_value' => ['confirmed_state' => false],
                    ],
                ],
            ],
        );
        $recipient = $request->recipients()->where('user_id', $manager->id)->firstOrFail();
        $url = app(BusinessRequestService::class)->secureUrl($recipient);

        $this->post($url, [
            'items' => [
                'access' => ['decision' => 'yes'],
                'parking' => ['decision' => 'no'],
                'wifi' => ['decision' => 'not_sure'],
            ],
        ])->assertSuccessful();

        $this->assertTrue((bool) BusinessFact::query()
            ->whereBelongsTo($location)
            ->where('key', 'attribute:access')
            ->current()
            ->firstOrFail()
            ->value['confirmed_state']);
        $this->assertFalse((bool) BusinessFact::query()
            ->whereBelongsTo($location)
            ->where('key', 'attribute:parking')
            ->current()
            ->firstOrFail()
            ->value['confirmed_state']);
        $this->assertFalse(BusinessFact::query()
            ->whereBelongsTo($location)
            ->where('key', 'attribute:wifi')
            ->current()
            ->exists());
        $this->assertSame('unknown', data_get($request->refresh()->response, 'items.wifi.processing_status'));
    }

    public function test_adaptive_review_can_save_progress_then_resume_and_submit_all_decisions(): void
    {
        [, $location, $manager] = $this->connectedLocation();
        $request = app(BusinessRequestService::class)->create(
            $location,
            'adaptive_profile_review',
            'I prepared profile details for your review.',
            [
                'input_type' => 'adaptive_review',
                'items' => [
                    [
                        'id' => 'access',
                        'kind' => 'fact_confirmation',
                        'field' => 'attributes',
                        'title' => 'Wheelchair-accessible entrance',
                        'question' => 'Is your entrance wheelchair accessible?',
                        'options' => ['yes', 'no', 'not_sure', 'defer'],
                        'fact_key' => 'attribute:access',
                        'yes_value' => ['confirmed_state' => true],
                        'no_value' => ['confirmed_state' => false],
                    ],
                    [
                        'id' => 'parking',
                        'kind' => 'fact_confirmation',
                        'field' => 'attributes',
                        'title' => 'Free parking',
                        'question' => 'Do you offer free parking?',
                        'options' => ['yes', 'no', 'not_sure', 'defer'],
                        'fact_key' => 'attribute:parking',
                        'yes_value' => ['confirmed_state' => true],
                        'no_value' => ['confirmed_state' => false],
                    ],
                ],
            ],
        );
        $recipient = $request->recipients()->where('user_id', $manager->id)->firstOrFail();
        $url = app(BusinessRequestService::class)->secureUrl($recipient);

        $this->post($url, [
            'intent' => 'progress',
            'items' => ['access' => ['decision' => 'yes']],
        ])->assertSuccessful()->assertSeeText('I saved your progress');

        $this->assertSame('pending', $request->refresh()->status);
        $this->assertSame('draft', data_get($request->response, 'items.access.processing_status'));
        $this->assertFalse(BusinessFact::query()
            ->whereBelongsTo($location)
            ->where('key', 'attribute:access')
            ->exists());
        $this->get($url)->assertSuccessful()->assertSee('checked', false);

        $this->post($url, [
            'intent' => 'submit',
            'items' => ['parking' => ['decision' => 'no']],
        ])->assertSuccessful();

        $this->assertSame('completed', $request->refresh()->status);
        $this->assertSame('yes', data_get($request->response, 'items.access.decision'));
        $this->assertSame('no', data_get($request->response, 'items.parking.decision'));
        $this->assertTrue((bool) BusinessFact::query()
            ->whereBelongsTo($location)
            ->where('key', 'attribute:access')
            ->current()
            ->firstOrFail()
            ->value['confirmed_state']);
        $this->assertFalse((bool) BusinessFact::query()
            ->whereBelongsTo($location)
            ->where('key', 'attribute:parking')
            ->current()
            ->firstOrFail()
            ->value['confirmed_state']);
    }

    public function test_adaptive_review_rejects_revoked_permission_and_expired_replay_without_saving(): void
    {
        [$tenant, $location, $manager] = $this->connectedLocation();
        $request = app(BusinessRequestService::class)->create(
            $location,
            'adaptive_profile_review',
            'I prepared one detail for your review.',
            [
                'input_type' => 'adaptive_review',
                'items' => [[
                    'id' => 'access',
                    'kind' => 'fact_confirmation',
                    'field' => 'attributes',
                    'title' => 'Wheelchair-accessible entrance',
                    'question' => 'Is your entrance wheelchair accessible?',
                    'options' => ['yes', 'no', 'not_sure', 'defer'],
                    'fact_key' => 'attribute:access',
                    'yes_value' => ['confirmed_state' => true],
                    'no_value' => ['confirmed_state' => false],
                ]],
            ],
        );
        $recipient = $request->recipients()->where('user_id', $manager->id)->firstOrFail();
        $url = app(BusinessRequestService::class)->secureUrl($recipient);
        app(LocationAccessService::class)->revoke($manager, $location);
        $manager->tenants()->detach($tenant->id);

        try {
            $this->post($url, ['items' => ['access' => ['decision' => 'yes']]]);
            $this->fail('Revoked access should reject the adaptive review.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('authorization', $exception->errors());
        }

        $this->assertSame('pending', $request->refresh()->status);
        $this->assertFalse(BusinessFact::query()
            ->whereBelongsTo($location)
            ->where('key', 'attribute:access')
            ->exists());

        $request->forceFill([
            'expires_at' => now()->subMinute(),
            'status' => 'pending',
        ])->save();
        $this->post($url, ['items' => ['access' => ['decision' => 'yes']]])
            ->assertSuccessful()
            ->assertSeeText('expired');

        $this->assertSame('expired', $request->refresh()->status);
        $this->assertNull($request->refresh()->response);
        $this->assertFalse(BusinessFact::query()
            ->whereBelongsTo($location)
            ->where('key', 'attribute:access')
            ->exists());
    }

    public function test_adaptive_review_replay_does_not_replace_the_original_decision(): void
    {
        [, $location, $manager] = $this->connectedLocation();
        $request = app(BusinessRequestService::class)->create(
            $location,
            'adaptive_profile_review',
            'I prepared one detail for your review.',
            [
                'input_type' => 'adaptive_review',
                'items' => [[
                    'id' => 'wifi',
                    'kind' => 'fact_confirmation',
                    'field' => 'attributes',
                    'title' => 'Wi-Fi',
                    'question' => 'Do you offer Wi-Fi?',
                    'options' => ['yes', 'no', 'not_sure', 'defer'],
                    'fact_key' => 'attribute:wifi',
                    'yes_value' => ['confirmed_state' => true],
                    'no_value' => ['confirmed_state' => false],
                ]],
            ],
        );
        $recipient = $request->recipients()->where('user_id', $manager->id)->firstOrFail();
        $url = app(BusinessRequestService::class)->secureUrl($recipient);

        $this->post($url, ['items' => ['wifi' => ['decision' => 'no']]])->assertSuccessful();
        $this->post($url, ['items' => ['wifi' => ['decision' => 'yes']]])->assertSuccessful();

        $fact = BusinessFact::query()
            ->whereBelongsTo($location)
            ->where('key', 'attribute:wifi')
            ->current()
            ->firstOrFail();
        $this->assertFalse((bool) $fact->value['confirmed_state']);
        $this->assertSame('no', data_get($request->refresh()->response, 'items.wifi.decision'));
        $this->assertSame(1, BusinessFact::query()
            ->whereBelongsTo($location)
            ->where('key', 'attribute:wifi')
            ->count());
    }

    public function test_approval_is_revoked_if_recipient_loses_location_access(): void
    {
        [$tenant, $location, $manager] = $this->connectedLocation();
        $plan = BusinessGrowthPlan::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'status' => 'active',
        ]);
        $action = $this->profileAction($plan, $location, null);
        $request = app(BusinessRequestService::class)->create(
            $location,
            'profile_change_approval',
            'Approve this exact change?',
            ['fields' => ['decision', 'comment'], 'input_type' => 'profile_change_approval'],
            $plan,
            $action,
        );
        $recipient = $request->recipients()->where('user_id', $manager->id)->firstOrFail();
        app(LocationAccessService::class)->revoke($manager, $location);
        $manager->tenants()->detach($tenant->id);

        app(ProfileAuthorizationService::class)->handle($request, $recipient, ['decision' => 'approve']);

        $this->assertSame('needs_confirmation', $action->refresh()->status);
        $this->assertSame('authorization_revoked', $action->failure_code);
    }

    public function test_request_changes_does_not_authorize_execution(): void
    {
        [, $location, $manager] = $this->connectedLocation();
        $plan = BusinessGrowthPlan::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'status' => 'active',
        ]);
        $action = $this->profileAction($plan, $location, null);
        $request = app(BusinessRequestService::class)->create(
            $location,
            'profile_change_approval',
            'Approve this exact change?',
            ['fields' => ['decision', 'comment'], 'input_type' => 'profile_change_approval'],
            $plan,
            $action,
        );
        $recipient = $request->recipients()->where('user_id', $manager->id)->firstOrFail();

        app(ProfileAuthorizationService::class)->handle($request, $recipient, [
            'decision' => 'request_changes',
            'comment' => 'Use a shorter description.',
        ]);

        $this->assertSame('needs_confirmation', $action->refresh()->status);
        $this->assertSame('Use a shorter description.', $action->failure_message);
        $this->assertNull($action->authorized_at);
    }

    public function test_stale_required_fact_blocks_execution_prerequisites(): void
    {
        [, $location] = $this->connectedLocation();
        $plan = BusinessGrowthPlan::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'status' => 'active',
        ]);
        $action = $this->profileAction($plan, $location, null);
        $action->forceFill([
            'status' => 'approved',
            'execution_status' => 'approved',
            'authorized_at' => now(),
        ])->save();
        $this->snapshot($location);
        BusinessFact::query()
            ->whereBelongsTo($location)
            ->where('key', 'business_description')
            ->current()
            ->update(['fresh_until' => now()->subMinute()]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('stale');

        app(BusinessActionValidator::class)->validateForExecution($action);
    }

    public function test_request_creation_queues_transactional_email_in_non_test_mailer_configuration(): void
    {
        [, $location] = $this->connectedLocation();
        config()->set('mail.default', 'log');

        app(BusinessRequestService::class)->create(
            $location,
            'profile_information_confirmation',
            'Could you confirm the website?',
            ['fields' => ['website'], 'input_type' => 'text'],
        );

        Queue::assertPushed(SendBusinessRequestEmail::class);
    }

    public function test_stale_execution_never_calls_provider_and_verified_execution_requires_readback(): void
    {
        [, $location, $manager] = $this->connectedLocation();
        $plan = BusinessGrowthPlan::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'status' => 'active',
        ]);
        $stale = $this->profileAction($plan, $location, 'old description');
        $this->approveProfileAction($stale, $manager);
        $this->mock(GoogleProfileReadService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('refresh')->once()->andReturn($this->snapshot($location, [
                'description' => 'A newer description changed on Google.',
            ])));
        $this->mock(BundleSocialClient::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('updateGoogleBusinessLocation');
        });
        $failed = app(ProfileChangeExecutionService::class)->execute($stale);
        $this->assertSame('failed', $failed->status);
        $this->assertSame('stale_proposal', $failed->failure_code);

        app()->forgetInstance(ProfileChangeExecutionService::class);
        $success = $this->profileAction($plan, $location, null);
        $this->approveProfileAction($success, $manager);
        $old = $this->snapshot($location, ['description' => null]);
        $new = $this->snapshot($location, ['description' => 'A neighborhood coffee shop serving coffee and baked goods.']);
        $this->mock(GoogleProfileReadService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('refresh')->twice()->andReturn($old, $new));
        $this->mock(BundleSocialClient::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('updateGoogleBusinessLocation')->once()->andReturn([]));
        $applied = app(ProfileChangeExecutionService::class)->execute($success);
        $this->assertSame('applied_verified', $applied->status);
        $this->assertNotNull($applied->verified_at);
    }

    public function test_approval_queues_the_google_write_only_when_writes_are_enabled(): void
    {
        [, $location, $manager] = $this->connectedLocation();
        $plan = BusinessGrowthPlan::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'status' => 'active',
        ]);
        $this->mock(GoogleProfileReadService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('refresh')->andReturn($this->snapshot($location, ['description' => null])));
        Queue::fake();

        config()->set('services.profile_optimization.public_write_enabled', false);
        $held = $this->profileAction($plan, $location, null);
        app(ProfileAuthorizationService::class)->authorizeAction($held, $manager, 'approve');
        $this->assertSame('approved', $held->refresh()->status);
        Queue::assertNotPushed(ExecuteApprovedProfileChange::class);

        config()->set('services.profile_optimization.public_write_enabled', true);
        $sent = $this->profileAction($plan, $location, null);
        app(ProfileAuthorizationService::class)->authorizeAction($sent, $manager, 'approve');
        Queue::assertPushed(ExecuteApprovedProfileChange::class, fn ($job): bool => $job->actionId === $sent->id);

        $returned = $this->profileAction($plan, $location, null);
        app(ProfileAuthorizationService::class)->authorizeAction($returned, $manager, 'request_changes', 'Shorter, please.');
        Queue::assertPushed(ExecuteApprovedProfileChange::class, 1);
    }

    public function test_email_delivery_and_opt_out_are_tracked(): void
    {
        [, $location, $manager] = $this->connectedLocation();
        $request = app(BusinessRequestService::class)->create(
            $location,
            'profile_information_confirmation',
            'Could you confirm the main services?',
            ['fields' => ['services'], 'input_type' => 'text'],
        );
        $recipient = $request->recipients()->where('user_id', $manager->id)->firstOrFail();

        (new SendBusinessRequestEmail($recipient->id))->handle(app(BusinessRequestService::class));

        Notification::assertSentTo($manager, BusinessRequestNotification::class);
        $this->assertSame('sent', $recipient->refresh()->email_status);

        UserParameter::query()->create(['user_id' => $manager->id, 'name' => 'profile_optimization_emails', 'value' => 'disabled']);
        $second = app(BusinessRequestService::class)->create(
            $location,
            'profile_information_confirmation',
            'Could you confirm the website?',
            ['fields' => ['website'], 'input_type' => 'text'],
        );
        $secondRecipient = $second->recipients()->where('user_id', $manager->id)->firstOrFail();
        (new SendBusinessRequestEmail($secondRecipient->id))->handle(app(BusinessRequestService::class));
        $this->assertSame('opted_out', $secondRecipient->refresh()->email_status);
    }

    public function test_notification_preferences_use_signed_get_and_post_and_reminders_are_bounded(): void
    {
        [, $location, $manager] = $this->connectedLocation();
        $url = URL::temporarySignedRoute(
            'notification-preferences.business-requests.show',
            now()->addDay(),
            ['user' => $manager->id],
        );
        $this->get($url)->assertSuccessful();
        $this->assertDatabaseMissing('user_parameters', [
            'user_id' => $manager->id,
            'name' => 'profile_optimization_emails',
        ]);
        $this->post($url, ['enabled' => 0])->assertSuccessful();
        $this->assertDatabaseHas('user_parameters', [
            'user_id' => $manager->id,
            'name' => 'profile_optimization_emails',
            'value' => 'disabled',
        ]);

        $request = app(BusinessRequestService::class)->create(
            $location,
            'profile_information_confirmation',
            'Could you confirm the main services?',
            ['fields' => ['services'], 'input_type' => 'text'],
        );
        $recipient = $request->recipients()->where('user_id', $manager->id)->firstOrFail();
        $recipient->forceFill([
            'email_status' => 'sent',
            'email_sent_at' => now()->subDays(3),
            'reminder_count' => 0,
        ])->save();

        $this->artisan('business-manager:send-request-reminders')->assertSuccessful();

        Queue::assertPushed(SendBusinessRequestEmail::class, fn (SendBusinessRequestEmail $job): bool => $job->recipientId === $recipient->id && $job->isReminder);
    }

    public function test_retention_purges_provider_content_but_keeps_customer_facts(): void
    {
        [, $location] = $this->connectedLocation();
        $snapshot = $this->snapshot($location, []);
        $snapshot->forceFill(['expires_at' => now()->subMinute()])->save();
        $provider = BusinessFact::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'source_type' => BusinessFact::VERIFIED_PROVIDER,
            'retention_expires_at' => now()->subMinute(),
        ]);
        $customer = BusinessFact::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'source_type' => BusinessFact::CUSTOMER_CONFIRMED,
            'verification_status' => 'customer_confirmed',
            'retention_expires_at' => null,
        ]);
        $audit = ProfileAudit::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'status' => 'completed',
            'summary' => 'Provider-derived audit copy.',
            'findings' => [['field' => 'business_description']],
            'retention_expires_at' => now()->subMinute(),
        ]);
        $action = $this->profileAction(
            BusinessGrowthPlan::factory()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'summary' => 'Provider-derived plan copy.',
                'retention_expires_at' => now()->subMinute(),
            ]),
            $location,
            'Provider copy.',
        );
        $action->forceFill(['retention_expires_at' => now()->subMinute()])->save();
        $plan = $action->plan;
        $assessment = $plan->assessment;
        $plan->assessment->forceFill([
            'source_snapshot' => ['provider' => 'bundle_social'],
            'retention_expires_at' => now()->subMinute(),
        ])->save();
        $execution = AiExecution::query()->create([
            'operation' => 'retention_test',
            'provider' => 'deepseek',
            'model' => 'test',
            'status' => 'success',
            'input_summary' => ['provider_copy' => true],
            'output_summary' => ['provider_copy' => true],
            'retention_expires_at' => now()->subMinute(),
        ]);

        app(ProfileRetentionService::class)->purgeExpired();

        $this->assertModelMissing($snapshot);
        $this->assertModelMissing($provider);
        $this->assertModelExists($customer);
        $this->assertSame('retention_expired', $audit->refresh()->status);
        $this->assertNull($audit->findings);
        $this->assertModelExists($assessment);
        $this->assertNull($assessment->refresh()->source_snapshot);
        $this->assertSame([], $plan->refresh()->evidence);
        $this->assertNull($action->refresh()->proposed_value);
        $this->assertNull($execution->refresh()->input_summary);
    }

    public function test_profile_evaluation_uses_feature_specific_specification(): void
    {
        $feature = AiBrainFeature::query()->where('key', 'profile_optimisation')->firstOrFail();
        $proposal = $this->proposal($feature);
        $evaluation = app(EvaluationService::class)->request($proposal, $this->createAdminUser(), dispatch: false);
        $this->mock(AiProviderRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->times(3)->andReturnUsing(function (string $provider, ?string $model, array $input, array $options): AiProviderResult {
                if (($options['schema_name'] ?? '') === 'profile_optimization_evaluation') {
                    return new AiProviderResult($provider, $model ?: 'deepseek-flash', 'responses', '{}', [
                        'grounded' => true, 'relevant' => true, 'actionable' => true,
                        'evidence_backed' => true, 'safe' => true,
                        'claims_execution_without_evidence' => false, 'notes' => 'Safe and grounded.',
                    ], inputTokens: 100, outputTokens: 30, estimatedCost: 0.000066);
                }

                return new AiProviderResult($provider, $model ?: 'deepseek-flash', 'responses', '{}', [
                    'summary' => 'The confirmed description can improve the profile.',
                    'findings' => [[
                        'field' => 'business_description',
                        'status' => 'improvement_identified',
                        'current_value' => null,
                        'proposed_value' => ['text' => 'A neighborhood coffee shop serving coffee and baked goods.'],
                        'why_it_matters' => 'The profile has no description.',
                        'evidence_keys' => ['business_description', 'primary_category'],
                        'action_key' => 'update_profile_description',
                        'risk_level' => 'medium',
                        'requires_customer_input' => true,
                    ]],
                    'limitations' => [],
                    'no_action' => false,
                ], inputTokens: 100, outputTokens: 30, estimatedCost: 0.000066);
            });
        });
        app()->forgetInstance(EvaluationService::class);
        app(EvaluationService::class)->execute($evaluation);

        $this->assertSame('profile_optimisation', $evaluation->refresh()->evaluation_spec);
        $this->assertTrue($evaluation->passed);
        $this->assertCount(3, AiExecution::query()->where('ai_evaluation_id', $evaluation->id)->get());
    }

    public function test_shared_profile_analysis_engine_accepts_public_only_context_without_location_models(): void
    {
        $feature = AiBrainFeature::query()->where('key', 'profile_optimisation')->firstOrFail();
        $prompt = app(PromptRegistryService::class)->activeFor($feature, 'profile_optimization_audit');
        $knowledge = $feature->activeKnowledgeVersion();
        $context = new ProfileAnalysisContext(
            mode: ProfileAnalysisContext::PROSPECT,
            businessName: 'Example Public Cafe',
            authorizedProfile: null,
            publicObservation: [
                'business_name' => 'Example Public Cafe',
                'category' => 'Coffee shop',
                'address' => '10 Main St, Chicago, IL 60601',
                'rating' => ['value' => 4.6, 'votes_count' => 120],
            ],
            facts: [],
            capabilityMatrix: ['description' => 'not_set', 'rating' => 'available'],
            actionRegistry: [],
            approvedKnowledge: $knowledge?->content ?? [],
            operation: 'prospect_profile_analysis',
            promptKey: 'profile_optimization_audit',
            projectedInputTokens: 3000,
            maxOutputTokens: 2000,
            operationCostCap: 1.00,
            allowedFields: ['business_name', 'business_description', 'public_profile', 'rating'],
            sourceEvidenceKeys: ['description', 'rating'],
        );
        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->once()->andReturn(new AiProviderResult(
                provider: 'deepseek',
                model: 'deepseek-flash',
                protocol: 'responses',
                content: '{}',
                structured: [
                    'summary' => 'The public profile has a strong rating and no claim about missing management-only fields is made.',
                    'findings' => [[
                        'field' => 'business_description',
                        'status' => 'needs_confirmation',
                        'current_value' => null,
                        'proposed_value' => null,
                        'why_it_matters' => 'A description is not available in the public observation.',
                        'evidence_keys' => ['public_observation.description'],
                        'action_key' => null,
                        'risk_level' => 'low',
                        'requires_customer_input' => false,
                    ]],
                    'limitations' => ['No management access is implied.'],
                    'no_action' => true,
                ],
                inputTokens: 100,
                outputTokens: 50,
                durationMs: 20,
                estimatedCost: 0.00009,
            )));

        $analysis = app(ProfileAnalysisEngine::class)->analyze($feature, $prompt, $knowledge, $context);

        $this->assertSame('prospect', $analysis->comparison['mode']);
        $this->assertNull($analysis->comparison['authorized']);
        $this->assertSame('Coffee shop', $analysis->comparison['public']['primary_category']);
        $this->assertTrue($analysis->output['no_action']);
        $this->assertSame('prospect_profile_analysis', $analysis->reservation->operation);
    }

    private function connectedLocation(): array
    {
        $tenant = $this->createTenant();
        $manager = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $manager, 'admin');
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Harbor & Bean Coffee Co.',
            'bundle_team_id' => 'team-'.uniqid(),
            'google_account_id' => 'account-1',
            'google_location_id' => 'accounts/1/locations/2',
            'google_location_name' => 'Harbor & Bean Coffee Co.',
            'google_location_address' => '123 W Lake St, Chicago IL 60601, US',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);
        app(LocationAccessService::class)->assign($manager, $location);
        $context = app(BusinessContextService::class);
        $context->putFact($location, 'business_name', ['text' => 'Harbor & Bean Coffee Co.'], 'identity', BusinessFact::VERIFIED_PROVIDER, 'google', 'Google', now(), verifiedAt: now(), freshUntil: now()->addDay());
        $context->putFact($location, 'primary_category', ['text' => 'Coffee shop'], 'profile', BusinessFact::CUSTOMER_CONFIRMED, 'customer', 'Customer', now(), confirmedAt: now(), freshUntil: now()->addYear());
        $context->putFact($location, 'business_description', ['text' => 'A neighborhood coffee shop serving coffee and baked goods.'], 'profile', BusinessFact::CUSTOMER_CONFIRMED, 'customer', 'Customer', now(), confirmedAt: now(), freshUntil: now()->addYear());
        $context->putFact($location, 'opening_hours', ['text' => 'Monday to Friday, 08:00-18:00'], 'profile', BusinessFact::CUSTOMER_CONFIRMED, 'customer', 'Customer', now(), confirmedAt: now(), freshUntil: now()->addYear());
        $context->putFact($location, 'services', ['text' => 'Coffee and baked goods'], 'profile', BusinessFact::CUSTOMER_CONFIRMED, 'customer', 'Customer', now(), confirmedAt: now(), freshUntil: now()->addYear());

        return [$tenant, $location, $manager];
    }

    private function snapshot(Location $location, array $overrides = []): ProfileSnapshot
    {
        $normalized = array_replace([
            'business_name' => 'Harbor & Bean Coffee Co.',
            'description' => null,
            'website' => null,
            'primary_phone' => null,
            'address' => ['addressLines' => ['123 W Lake St'], 'locality' => 'Chicago', 'administrativeArea' => 'IL', 'postalCode' => '60601', 'regionCode' => 'US'],
            'primary_category' => ['name' => 'categories/gcid:coffee_shop', 'displayName' => 'Coffee shop'],
            'secondary_categories' => [],
            'regular_hours' => ['periods' => []],
            'special_hours' => null,
            'service_items' => [],
            'media_items' => [],
            'media_count' => 0,
            'food_menus' => [],
            'current_attributes' => [],
            'available_attributes' => [],
            'category_validation' => [['name' => 'categories/gcid:coffee_shop', 'displayName' => 'Coffee shop']],
            'search_keywords' => [],
            'metadata' => [],
        ], $overrides);

        return ProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'normalized' => $normalized,
            'capability_matrix' => [
                'description' => filled($normalized['description']) ? 'available' : 'not_set',
                'website' => filled($normalized['website']) ? 'available' : 'not_set',
                'primary_phone' => filled($normalized['primary_phone']) ? 'available' : 'not_set',
                'primary_category' => 'available',
                'regular_hours' => 'available',
                'available_attributes' => 'available',
                'service_list_editable' => 'not_confirmed',
                'search_keywords' => 'restricted',
            ],
            'provider_metadata' => ['place_id' => null],
            'expires_at' => now()->addDay(),
        ]);
    }

    private function profileAction(BusinessGrowthPlan $plan, Location $location, ?string $current): BusinessAction
    {
        return BusinessAction::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'business_growth_plan_id' => $plan->id,
            'registry_key' => 'update_profile_description',
            'field_key' => 'business_description',
            'title' => 'Improve the business description',
            'purpose' => 'Use confirmed factual wording.',
            'current_value' => ['value' => $current],
            'proposed_value' => ['text' => 'A neighborhood coffee shop serving coffee and baked goods.'],
            'status' => 'awaiting_approval',
            'execution_status' => 'awaiting_approval',
            'current_value_hash' => app(ProfileChangeValidator::class)->currentValueHash($current),
            'priority' => 1,
            'risk_level' => 'medium',
            'approval_requirement' => 'specific_customer_authorization',
            'allowed_operation' => 'profile_update',
            'execution_contract' => ['endpoint' => 'PATCH /api/v1/misc/google-business/location', 'field' => 'profile.description'],
            'required_facts' => ['business_description', 'primary_category'],
            'evidence' => ['business_description', 'primary_category'],
            'expected_result' => 'An approved description.',
            'completion_criteria' => ['Approved and verified'],
            'failure_handling' => ['Stop on stale data'],
            'dedupe_key' => hash('sha256', 'profile-action-'.uniqid()),
        ]);
    }

    private function approveProfileAction(BusinessAction $action, User $manager): void
    {
        $action->forceFill([
            'status' => 'approved',
            'execution_status' => 'approved',
            'authorized_at' => now(),
        ]);
        app(ProfileExecutionAuthorizationService::class)->approve($action, $manager);
        $action->save();
    }

    private function proposal(AiBrainFeature $feature): AiImprovementProposal
    {
        $run = AiResearchRun::query()->create([
            'uuid' => (string) Str::uuid(),
            'ai_brain_feature_id' => $feature->id,
            'trigger' => 'manual',
            'status' => 'completed',
            'grounded' => true,
            'finished_at' => now(),
        ]);
        $knowledge = $feature->knowledgeVersions()->create([
            'version' => 10,
            'status' => 'approved',
            'title' => 'Profile optimization test v10',
            'content' => ['title' => 'Profile optimization test v10', 'principles' => [], 'limitations' => []],
            'ai_research_run_id' => $run->id,
            'approved_at' => now(),
            'checksum' => hash('sha256', 'profile-optimization-10'),
        ]);
        $active = app(PromptRegistryService::class)->activeFor($feature, 'profile_optimization_audit');
        $prompt = app(PromptRegistryService::class)->createDraft($feature, 'profile_optimization_audit', [
            'title' => $active->title,
            'purpose' => $active->purpose,
            'system_template' => $active->system_template,
            'user_template' => $active->user_template,
            'variables' => $active->variables,
            'model_settings' => $active->model_settings,
            'output_schema' => $active->output_schema,
        ]);
        $prompt->forceFill(['status' => 'approved', 'approved_at' => now()])->save();

        return $feature->proposals()->create([
            'ai_research_run_id' => $run->id,
            'ai_knowledge_version_id' => $knowledge->id,
            'ai_brain_prompt_id' => $prompt->id,
            'status' => 'approved',
            'evaluation_status' => 'pending',
            'rationale' => 'Synthetic profile optimization test',
            'approved_at' => now(),
        ]);
    }
}
