<?php

namespace Tests\Feature;

use App\Constants\GreplioAiTask;
use App\Constants\LocationSocialDestinationStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\GoogleProfileHealth;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationSocialDestination;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\Ai\Providers\DeepSeekTextProvider;
use App\Services\Greplio\Ai\Providers\OpenAiTextProvider;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\GoogleContentManagerDecisionService;
use App\Services\Greplio\GoogleContentManagerPreparationService;
use App\Services\Greplio\GooglePostTextGenerator;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use ReflectionClass;

/**
 * Step 3B.1 — controlled Google post copy preparation.
 *
 * Eligibility comes ONLY from GoogleContentManagerDecisionService; copy is
 * generated through GreplioAiRouter with task google_post_copy (DEV DeepSeek
 * Flash); output is deterministically validated; results persist as NORMAL
 * existing Google Post drafts. All provider calls are mocked (DeepSeek HTTP
 * fakes), no real AI credits are burned in tests, no images, no publish.
 */
class GoogleContentManagerStep3B1Test extends FeatureTest
{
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
    }

    public function test_can_prepare_false_means_no_ai_call(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'No Candidate');
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'local_event_content',
            'status' => 'needs_verification',
            'title' => 'Unverified event',
            'generated_at' => now(),
        ]);

        $result = $this->preparation()->prepareForLocation($location);

        $this->assertSame('blocked', $result['status']);
        $this->assertSame('no_safe_content_candidate', $result['reason']);
        Http::assertNothingSent();
    }

    public function test_content_not_needed_means_no_ai_call(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Ready Draft');
        $this->candidateFor($location);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => BundleGooglePostPublisher::STATUS_READY,
        ]);

        $result = $this->preparation()->prepareForLocation($location);

        $this->assertSame('blocked', $result['status']);
        $this->assertSame('content_not_needed', $result['reason']);
        Http::assertNothingSent();
    }

    public function test_valid_decision_invokes_router_and_persists_draft(): void
    {
        $this->fakeDeepSeekSuccess('A fresh, grounded update for Testville customers.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Eligible One', withDestination: false);
        $candidate = $this->candidateFor($location, 'Safe evergreen topic');

        $result = $this->preparation()->prepareForLocation($location);

        $this->assertSame('prepared', $result['status']);
        $this->assertSame((int) $candidate->id, $result['candidate_id']);
        $this->assertSame('ro', $result['language']);
        $this->assertFalse($result['can_publish_now']);

        $post = LocationSeoSuggestion::query()->find($result['post_id']);
        $this->assertNotNull($post);
        $this->assertSame('google_post', $post->suggestion_type);
        $this->assertSame(BundleGooglePostPublisher::STATUS_DRAFT, $post->publish_status);
        $this->assertSame('A fresh, grounded update for Testville customers.', $post->suggested_post_text);
        $this->assertSame((int) $candidate->id, (int) $post->post_source_record_id);

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/responses'));
    }

    public function test_router_task_is_google_post_copy(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Task Check', withDestination: false);
        $candidate = $this->candidateFor($location, 'Task topic');

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')
                ->withArgs(function (string $task, array $input, array $options): bool {
                    $this->assertSame(GreplioAiTask::GOOGLE_POST_COPY, $task);
                    $this->assertArrayHasKey('system', $input);
                    $this->assertArrayHasKey('messages', $input);
                    $this->assertTrue($options['structured']);
                    $this->assertSame('google_post_copy', $options['schema_name']);

                    return true;
                })
                ->andReturn($this->aiResult('Task copy.'));
        });

        $service = $this->preparation();
        $result = $service->prepareForLocation($location);

        $this->assertSame('prepared', $result['status']);
        $this->assertSame((int) $candidate->id, $result['candidate_id']);
    }

    public function test_dev_routing_resolves_through_deepseek_configuration(): void
    {
        $this->fakeDeepSeekSuccess('Routed copy for the reference location.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'DeepSeek Route', withDestination: false);
        $this->candidateFor($location, 'Route topic');

        $result = $this->preparation()->prepareForLocation($location);

        $this->assertSame('prepared', $result['status']);
        $this->assertSame('deepseek', $result['provider']);
        $this->assertSame('deepseek-v4-flash', $result['model']);
        $this->assertSame('responses', $result['protocol']);

        Http::assertSent(function (Request $request): bool {
            return str_ends_with($request->url(), '/responses')
                && $request->hasHeader('Authorization', 'Bearer test-deepseek-key')
                && ($request->data()['model'] ?? null) === 'deepseek-v4-flash';
        });
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'openai.test'));
    }

    public function test_manager_service_has_no_provider_specific_transport(): void
    {
        $constructor = (new ReflectionClass(GoogleContentManagerPreparationService::class))->getConstructor();
        $params = array_map(
            fn (\ReflectionParameter $parameter): ?string => $parameter->getType() instanceof \ReflectionNamedType
                ? $parameter->getType()->getName()
                : null,
            $constructor?->getParameters() ?? [],
        );

        $this->assertContains(GreplioAiRouter::class, $params);
        $this->assertNotContains(DeepSeekTextProvider::class, $params);
        $this->assertNotContains(OpenAiTextProvider::class, $params);
        $this->assertNotContains(Http::class, $params);
    }

    public function test_no_silent_openai_fallback(): void
    {
        Http::fake([
            'https://deepseek.test/*' => Http::response(['error' => ['message' => 'boom']], 500),
            'https://openai.test/*' => Http::response(['output_text' => 'should never be used']),
        ]);

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'No Fallback', withDestination: false);
        $this->candidateFor($location);

        $result = $this->preparation()->prepareForLocation($location);

        $this->assertSame('failed', $result['status']);
        $this->assertStringStartsWith('provider_', $result['reason']);
        $this->assertSame(0, $this->managerPreparedCount($tenant));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'openai.test'));
    }

    public function test_exact_selected_candidate_is_supplied(): void
    {
        $this->fakeDeepSeekSuccess('Copy for the exact candidate.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Exact Candidate', withDestination: false);
        $candidate = $this->candidateFor($location, 'The exact chosen topic');

        $this->preparation()->prepareForLocation($location);

        Http::assertSent(function (Request $request) use ($candidate): bool {
            $payload = $request->data();
            $userMessage = (string) ($payload['input'][1]['content'] ?? '');

            return str_contains($userMessage, 'The exact chosen topic')
                && str_contains($userMessage, (string) $candidate->id) === false;
        });

        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->first();
        $this->assertSame((int) $candidate->id, (int) $post->post_source_record_id);
    }

    public function test_trusted_business_and_location_context_is_supplied(): void
    {
        $this->fakeDeepSeekSuccess('Grounded copy.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Context Town', withDestination: false);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'business_name' => 'Context Town',
            'primary_category' => 'Restaurant',
            'description' => 'Local context facts.',
            'synced_at' => now(),
        ]);
        $this->candidateFor($location, 'Context topic');

        $this->preparation()->prepareForLocation($location);

        Http::assertSent(function (Request $request): bool {
            $userMessage = (string) ($request->data()['input'][1]['content'] ?? '');

            return str_contains($userMessage, 'Context Town')
                && str_contains($userMessage, 'business_profile')
                && str_contains($userMessage, 'approved_capabilities')
                && str_contains($userMessage, 'approved_business_facts');
        });
    }

    public function test_language_is_supplied_and_persisted(): void
    {
        $this->fakeDeepSeekSuccess('Postare actualizată pentru clienții din Iași.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'La Umbreluțe', withDestination: false);
        $location->update(['country' => 'RO']);
        $this->candidateFor($location, 'Postare despre experiență și feedback');

        $result = $this->preparation()->prepareForLocation($location);

        $this->assertSame('ro', $result['language']);
        $post = LocationSeoSuggestion::query()->find($result['post_id']);
        $this->assertSame('ro', $post->language_code);

        Http::assertSent(function (Request $request): bool {
            return str_contains((string) ($request->data()['input'][0]['content'] ?? ''), 'language code "ro"');
        });
    }

    public function test_unsupported_thin_source_is_not_promoted(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'X');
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

        $result = $this->preparation()->prepareForLocation($location);

        $this->assertSame('blocked', $result['status']);
        $this->assertSame('insufficient_grounding', $result['reason']);
        Http::assertNothingSent();
    }

    public function test_valid_normalized_output_is_accepted(): void
    {
        $this->fakeDeepSeekSuccess('Accepted normalized copy.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Accepted', withDestination: false);
        $this->candidateFor($location);

        $result = $this->preparation()->prepareForLocation($location);

        $this->assertSame('prepared', $result['status']);
        $post = LocationSeoSuggestion::query()->find($result['post_id']);
        $this->assertSame('Accepted normalized copy.', $post->suggested_post_text);
    }

    public function test_empty_output_is_rejected(): void
    {
        $this->fakeDeepSeekSuccess('');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Empty Output', withDestination: false);
        $this->candidateFor($location);

        $result = $this->preparation()->prepareForLocation($location);

        $this->assertSame('failed', $result['status']);
        $this->assertSame('validation_empty_output', $result['reason']);
        $this->assertSame(0, $this->managerPreparedCount($tenant));
    }

    public function test_malformed_output_is_rejected(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'id' => 'resp_malformed',
                'status' => 'completed',
                'output' => [[
                    'type' => 'message',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode(['unexpected' => 'field']),
                    ]],
                ]],
            ]),
        ]);

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Malformed', withDestination: false);
        $this->candidateFor($location);

        $result = $this->preparation()->prepareForLocation($location);

        $this->assertSame('failed', $result['status']);
        // The shared AI router rejects non-JSON structured output as an empty
        // provider response before local schema validation runs.
        $this->assertSame('provider_empty_response', $result['reason']);
        $this->assertSame(0, $this->managerPreparedCount($tenant));
    }

    public function test_unsupported_claims_are_stripped_or_rejected(): void
    {
        $this->fakeDeepSeekSuccess('Great local spot. Reserve your table now. Visit us anytime.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Claims Check', withDestination: false);
        $this->candidateFor($location);

        $result = $this->preparation()->prepareForLocation($location);

        $this->assertSame('prepared', $result['status']);
        $post = LocationSeoSuggestion::query()->find($result['post_id']);
        $this->assertStringNotContainsString('Reserve your table', (string) $post->suggested_post_text);
    }

    public function test_successful_result_persists_as_existing_google_post_model(): void
    {
        $this->fakeDeepSeekSuccess('Persisted as a normal Google post draft.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Persist', withDestination: false);
        $candidate = $this->candidateFor($location);

        $result = $this->preparation()->prepareForLocation($location);

        $post = LocationSeoSuggestion::query()->find($result['post_id']);
        $this->assertInstanceOf(LocationSeoSuggestion::class, $post);
        $this->assertSame((int) $location->id, (int) $post->location_id);
        $this->assertSame('google_post', $post->suggestion_type);
        $this->assertSame((int) $candidate->id, (int) $post->post_source_record_id);
        $this->assertSame('profile_opportunity', $post->post_source);
        $this->assertSame(BundleGooglePostPublisher::STATUS_DRAFT, $post->publish_status);
    }

    public function test_normal_google_posts_edit_flow_works_for_prepared_draft(): void
    {
        $this->fakeDeepSeekSuccess('Editable prepared copy.');

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $location = $this->locationWithStaleCadence($tenant, 'Editable', withDestination: false);
        $this->candidateFor($location);

        $result = $this->preparation()->prepareForLocation($location);

        $this->get(GooglePostResource::getUrl('edit', ['record' => $result['post_id']], true, 'dashboard', tenant: $tenant))
            ->assertOk()
            ->assertSee('Editable prepared copy.')
            ->assertSee('Publish to Google');
    }

    public function test_manager_prepared_provenance_is_identifiable(): void
    {
        $this->fakeDeepSeekSuccess('Provenance copy.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Provenance', withDestination: false);
        $candidate = $this->candidateFor($location);

        $this->preparation()->prepareForLocation($location);

        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->first();
        $this->assertNotNull($post);
        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $manager = is_array($metadata['manager'] ?? null) ? $metadata['manager'] : [];
        $this->assertSame('greplio_content_manager', $manager['prepared_by'] ?? null);
        $this->assertSame('content', $manager['manager_step'] ?? null);
        $this->assertSame('cadence_stale', $manager['decision_reason'] ?? null);
        $this->assertSame((int) $candidate->id, (int) ($manager['candidate_id'] ?? 0));
    }

    public function test_repeated_invocation_is_idempotent_and_does_not_call_ai_again(): void
    {
        $this->fakeDeepSeekSuccess('First copy.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Idempotent', withDestination: false);
        $this->candidateFor($location);
        $service = $this->preparation();

        $first = $service->prepareForLocation($location);
        $second = $service->prepareForLocation($location);

        $this->assertSame('prepared', $first['status']);
        $this->assertSame('skipped', $second['status']);
        $this->assertSame('already_prepared', $second['reason']);
        $this->assertSame(1, $this->managerPreparedCount($tenant));
        $this->assertSame(1, $this->deepSeekRequestCount());
    }

    public function test_existing_manual_ready_draft_suppresses_generation(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Manual Ready');
        $this->candidateFor($location);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => BundleGooglePostPublisher::STATUS_READY,
        ]);

        $result = $this->preparation()->prepareForLocation($location);

        $this->assertSame('blocked', $result['status']);
        $this->assertSame('content_not_needed', $result['reason']);
        Http::assertNothingSent();
    }

    public function test_existing_scheduled_post_suppresses_generation(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Scheduled');
        $this->candidateFor($location);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => BundleGooglePostPublisher::STATUS_SCHEDULED,
        ]);

        $result = $this->preparation()->prepareForLocation($location);

        $this->assertSame('blocked', $result['status']);
        Http::assertNothingSent();
    }

    public function test_race_draft_appearing_after_ai_skips_duplicate(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Race', withDestination: false);
        $this->candidateFor($location);

        Http::fake([
            'https://deepseek.test/responses' => function (Request $request) use ($location) {
                // Simulate a concurrent manager draft appearing while AI ran.
                LocationSeoSuggestion::create([
                    'tenant_id' => $location->tenant_id,
                    'location_id' => $location->id,
                    'suggestion_type' => 'google_post',
                    'priority' => 'medium',
                    'status' => 'suggested',
                    'title' => 'Concurrent draft',
                    'summary' => 'Concurrent draft summary',
                    'suggested_post_text' => 'Concurrent copy.',
                    'post_source' => 'profile_opportunity',
                    'publish_status' => BundleGooglePostPublisher::STATUS_DRAFT,
                    'metadata' => [
                        'manager' => [
                            'prepared_by' => GoogleContentManagerPreparationService::PREPARED_BY,
                            'manager_step' => 'content',
                        ],
                    ],
                ]);

                return Http::response([
                    'id' => 'resp_race',
                    'status' => 'completed',
                    'output' => [[
                        'type' => 'message',
                        'content' => [[
                            'type' => 'output_text',
                            'text' => json_encode(['post_text' => 'Race-safe copy.']),
                        ]],
                    ]],
                ]);
            },
        ]);

        $service = $this->preparation();
        $result = $service->prepareForLocation($location);

        $this->assertSame('skipped', $result['status']);
        $this->assertSame('already_covered', $result['reason']);
        $this->assertSame(1, $this->managerPreparedCount($tenant));
    }

    public function test_disconnected_location_can_prepare_locally_but_not_publish(): void
    {
        $this->fakeDeepSeekSuccess('Disconnected preparation copy.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Disconnected', withDestination: false);
        $this->candidateFor($location);

        $result = $this->preparation()->prepareForLocation($location);

        $this->assertSame('prepared', $result['status']);
        $this->assertFalse($result['can_publish_now']);
        $this->assertSame(GoogleContentManagerDecisionService::PUBLISH_BLOCKER_GOOGLE_CONNECTION_REQUIRED, $result['publish_blocker']);
    }

    public function test_no_bundle_or_google_write_and_no_image_call(): void
    {
        $this->fakeDeepSeekSuccess('Write-safe copy.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Write Safe', withDestination: false);
        $this->candidateFor($location);

        $this->preparation()->prepareForLocation($location);

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/responses'));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'bundle.social'));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'images/generations'));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'openai.test'));
    }

    public function test_no_ai_on_page_render(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $location = $this->locationWithStaleCadence($tenant, 'Render Safe', withDestination: false);
        $this->candidateFor($location);

        $this->get(GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk();

        Http::assertNothingSent();
    }

    public function test_tenant_isolation(): void
    {
        $this->fakeDeepSeekSuccess('Tenant B copy.');

        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationB = $this->locationWithStaleCadence($tenantB, 'Tenant B', withDestination: false);
        $this->candidateFor($locationB);

        $result = $this->preparation()->prepareForLocations($tenantA, []);

        $this->assertSame(0, $result['eligible']);
        $this->assertSame(0, $this->managerPreparedCount($tenantB));
        Http::assertNothingSent();
    }

    public function test_user_location_scope_limits_processing(): void
    {
        $this->fakeDeepSeekSuccess('Visible copy.');

        $tenant = $this->createTenant();
        $visible = $this->locationWithStaleCadence($tenant, 'Visible', withDestination: false);
        $hidden = $this->locationWithStaleCadence($tenant, 'Hidden', withDestination: false);
        $this->candidateFor($visible);
        $this->candidateFor($hidden);

        $result = $this->preparation()->prepareForLocations($tenant, [(int) $visible->id], 2);

        $this->assertSame(1, $result['eligible']);
        $this->assertSame(1, $result['counts']['prepared']);
        $this->assertSame(0, $this->managerPreparedCount($tenant, (int) $hidden->id));
    }

    public function test_command_requires_explicit_tenant_scope(): void
    {
        Http::fake();

        $this->artisan('greplio:content-manager:prepare')
            ->expectsOutputToContain('Refusing to run without explicit tenant scope')
            ->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function test_deepseek_provider_error_is_safe(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'error' => ['code' => 'rate_limit_exceeded', 'message' => 'slow down'],
            ], 429),
        ]);

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Provider Error', withDestination: false);
        $this->candidateFor($location);

        $result = $this->preparation()->prepareForLocation($location);

        $this->assertSame('failed', $result['status']);
        $this->assertSame('provider_rate_limit', $result['reason']);
        $this->assertSame(0, $this->managerPreparedCount($tenant));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'openai.test'));
    }

    public function test_legacy_manual_generator_unchanged_and_still_openai(): void
    {
        Http::fake([
            'https://openai.test/v1/responses' => Http::response([
                'output' => [[
                    'type' => 'message',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode(['post_text' => 'Legacy OpenAI copy.', 'cta_type' => null, 'cta_url' => null, 'language_code' => 'en']),
                    ]],
                ]],
            ]),
        ]);

        config()->set('services.greplio.openai_base_url', 'https://openai.test/v1');
        config()->set('services.greplio.openai_api_key', 'test-openai-key');
        config()->set('services.greplio.google_post_text_model', 'gpt-test');

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'country' => 'US']);
        $post = $this->candidateFor($location, 'Manual topic');

        $result = app(GooglePostTextGenerator::class)->generate($post);

        $this->assertSame('Legacy OpenAI copy.', $result['post_text']);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/responses')
            && $request->hasHeader('Authorization', 'Bearer test-openai-key'));
    }

    public function test_reviews_and_profile_health_pages_still_render_without_ai(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);

        $this->get(ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk();
        $this->get(GoogleProfileHealth::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertOk();

        Http::assertNothingSent();
    }

    private function preparation(): GoogleContentManagerPreparationService
    {
        return app(GoogleContentManagerPreparationService::class);
    }

    private function managerPreparedCount(Tenant|int $tenant, ?int $locationId = null): int
    {
        $query = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant instanceof Tenant ? $tenant->id : $tenant)
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY);

        if ($locationId !== null) {
            $query->where('location_id', $locationId);
        }

        return $query->count();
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

    private function deepSeekRequestCount(): int
    {
        $count = 0;
        Http::assertSent(function (Request $request) use (&$count): bool {
            if (str_ends_with($request->url(), '/responses')) {
                $count++;
            }

            return true;
        });

        return $count;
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
