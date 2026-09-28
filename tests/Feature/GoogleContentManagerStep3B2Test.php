<?php

namespace Tests\Feature;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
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
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\GoogleContentManagerDecisionService;
use App\Services\Greplio\GoogleContentManagerPreparationService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Step 3B.2 — copy reliability, cost and review-state hardening.
 *
 * One eligible work item normally results in exactly ONE provider call.
 * Retries are bounded to transient transport failures only; valid-but-empty
 * and validation failures never regenerate. Manager "ready for review"
 * wording must match the persisted draft state, provenance must stay
 * readable, and idempotency must cost zero AI calls. All provider calls are
 * mocked with sanitized real DeepSeek response shapes.
 */
class GoogleContentManagerStep3B2Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.ai_manager.provider', 'deepseek');
        config()->set('services.greplio.ai_manager.tasks', [
            'google_post_copy' => ['max_output_tokens' => 2000],
        ]);
        config()->set('services.greplio.ai_manager.providers.deepseek', [
            'api_key' => 'test-deepseek-key',
            'base_url' => 'https://deepseek.test',
            'protocol' => 'responses',
            'model' => 'deepseek-v4-flash',
        ]);
    }

    public function test_normal_generation_uses_exactly_one_provider_call(): void
    {
        $this->fakeDeepSeekSuccess('One call only.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'One Call', withDestination: false);
        $this->candidateFor($location);

        $result = $this->preparation()->prepareForLocation($location);

        $this->assertSame('prepared', $result['status']);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/responses'));
    }

    public function test_no_runtime_response_shape_probes(): void
    {
        $this->fakeDeepSeekSuccess('No probes.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'No Probes', withDestination: false);
        $this->candidateFor($location);

        $this->preparation()->prepareForLocation($location);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/responses'));
    }

    public function test_permanent_provider_error_does_not_retry(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'error' => ['code' => 'invalid_request', 'message' => 'bad schema'],
            ], 400),
        ]);

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Permanent', withDestination: false);
        $this->candidateFor($location);

        $result = $this->preparation()->prepareForLocation($location);

        $this->assertSame('failed', $result['status']);
        $this->assertStringStartsWith('provider_bad_request', $result['reason']);
        Http::assertSentCount(1);
        $this->assertSame(0, $this->managerPreparedCount($tenant));
    }

    public function test_transient_5xx_gets_one_bounded_retry_then_fails_cleanly(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::sequence()
                ->push(['error' => ['message' => 'temporary']], 500)
                ->push(['error' => ['message' => 'still failing']], 500),
        ]);

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Transient', withDestination: false);
        $this->candidateFor($location);

        $result = $this->preparation()->prepareForLocation($location);

        $this->assertSame('failed', $result['status']);
        $this->assertStringStartsWith('provider_server_error', $result['reason']);
        Http::assertSentCount(2);
        $this->assertSame(0, $this->managerPreparedCount($tenant));
    }

    public function test_validation_failure_does_not_regenerate(): void
    {
        $this->fakeDeepSeekSuccess('');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'No Regenerate', withDestination: false);
        $this->candidateFor($location);

        $result = $this->preparation()->prepareForLocation($location);

        $this->assertSame('failed', $result['status']);
        $this->assertStringStartsWith('validation_', $result['reason']);
        Http::assertSentCount(1);
        $this->assertSame(0, $this->managerPreparedCount($tenant));
    }

    public function test_task_specific_token_budget_is_used(): void
    {
        config()->set('services.greplio.ai_manager.tasks.google_post_copy.max_output_tokens', 1500);
        $this->fakeDeepSeekSuccess('Budgeted copy.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Budget', withDestination: false);
        $this->candidateFor($location);

        $this->preparation()->prepareForLocation($location);

        Http::assertSent(function (Request $request): bool {
            return ($request->data()['max_output_tokens'] ?? null) === 1500;
        });
    }

    public function test_prompt_contains_no_obvious_duplicated_context(): void
    {
        $this->fakeDeepSeekSuccess('Compact prompt copy.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Compact Town', withDestination: false);
        $this->candidateFor($location, 'The one and only topic');

        $this->preparation()->prepareForLocation($location);

        Http::assertSent(function (Request $request): bool {
            $userMessage = (string) ($request->data()['input'][1]['content'] ?? '');
            $decoded = json_decode($userMessage, true);

            $this->assertIsArray($decoded);
            $this->assertArrayNotHasKey('verified_source', $decoded);
            $this->assertArrayNotHasKey('greplio_suggestion', $decoded);
            $this->assertArrayNotHasKey('customer_idea', $decoded);
            // Null values are legitimate prompt context ("no approved facts");
            // the point is that no section is duplicated.
            $this->assertSame(1, substr_count($userMessage, 'The one and only topic'));

            return true;
        });
    }

    public function test_existing_grounding_is_preserved_in_compact_prompt(): void
    {
        $this->fakeDeepSeekSuccess('Grounded compact copy.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Ground Town', withDestination: false);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'business_name' => 'Ground Town',
            'primary_category' => 'Restaurant',
            'description' => 'Fresh local fare in Ground Town.',
            'synced_at' => now(),
        ]);
        $this->candidateFor($location);

        $this->preparation()->prepareForLocation($location);

        Http::assertSent(function (Request $request): bool {
            $userMessage = (string) ($request->data()['input'][1]['content'] ?? '');

            return str_contains($userMessage, 'Ground Town')
                && str_contains($userMessage, 'business_profile')
                && str_contains($userMessage, 'approved_capabilities')
                && str_contains($userMessage, 'approved_business_facts');
        });
    }

    public function test_provenance_schema_is_readable_for_trust_record(): void
    {
        $this->fakeDeepSeekSuccess('Provenance hardened copy.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Provenance H', withDestination: false);
        $candidate = $this->candidateFor($location);

        $this->preparation()->prepareForLocation($location);

        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->first();

        $this->assertNotNull($post);
        $this->assertSame('deepseek', $post->ai_provider);
        $this->assertSame('deepseek-v4-flash', $post->ai_model);
        $this->assertSame(GoogleContentManagerPreparationService::PROMPT_VERSION, $post->prompt_version);

        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $manager = is_array($metadata['manager'] ?? null) ? $metadata['manager'] : [];
        $this->assertSame('greplio_content_manager', $manager['prepared_by'] ?? null);
        $this->assertSame('content', $manager['manager_step'] ?? null);
        $this->assertSame('content-manager-v1', $manager['prompt_version'] ?? null);
        $this->assertSame('cadence_stale', $manager['decision_reason'] ?? null);
        $this->assertSame('google_post_copy', $manager['task'] ?? null);
        $this->assertSame((int) $candidate->id, (int) ($manager['candidate_id'] ?? 0));
        $this->assertSame('ro', $manager['language'] ?? null);
        $this->assertNotNull($manager['prepared_at'] ?? null);
        $this->assertSame('responses', $manager['protocol'] ?? null);
        $this->assertSame(11, $manager['input_tokens'] ?? null);
        $this->assertSame(11, $manager['output_tokens'] ?? null);
        $this->assertSame(4, $manager['reasoning_tokens'] ?? null);
        $this->assertNotNull($manager['request_id'] ?? null);
    }

    public function test_manager_prepared_draft_is_recognized_as_covered(): void
    {
        $this->fakeDeepSeekSuccess('Covered copy.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Covered', withDestination: false);
        $this->candidateFor($location);

        $this->preparation()->prepareForLocation($location);

        $decision = app(GoogleContentManagerDecisionService::class)->needsContent($location);

        $this->assertSame(GoogleContentManagerDecisionService::CONTENT_NEEDED_NO, $decision['content_needed']);
        $this->assertSame('manager_draft_exists', $decision['reason']);
    }

    public function test_repeated_invocation_creates_zero_posts_and_zero_ai_calls(): void
    {
        $this->fakeDeepSeekSuccess('Idempotent hardened copy.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Idempotent H', withDestination: false);
        $this->candidateFor($location);
        $service = $this->preparation();

        $first = $service->prepareForLocation($location);
        $second = $service->prepareForLocation($location);

        $this->assertSame('prepared', $first['status']);
        $this->assertSame('skipped', $second['status']);
        $this->assertSame('already_prepared', $second['reason']);
        $this->assertSame(1, $this->managerPreparedCount($tenant));
        Http::assertSentCount(1);
    }

    public function test_ready_for_review_wording_matches_persisted_draft_state(): void
    {
        $this->fakeDeepSeekSuccess('Review state copy.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Review State', withDestination: false);
        $this->candidateFor($location);

        $this->preparation()->prepareForLocation($location);

        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->first();
        $this->assertSame(BundleGooglePostPublisher::STATUS_DRAFT, $post->publish_status);

        $brief = app(GoogleContentManagerDecisionService::class)
            ->briefFor($tenant, $this->adminFor($tenant), [(int) $location->id]);
        $foundText = json_encode(array_column($brief['found'], 'text'), JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('Google post is ready for review', $foundText);
        $this->assertStringNotContainsString('ready to publish', $foundText);
    }

    public function test_publication_blocker_stays_separate_from_preparation(): void
    {
        $this->fakeDeepSeekSuccess('Separate blocker copy.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Separate', withDestination: false);
        $this->candidateFor($location);

        $result = $this->preparation()->prepareForLocation($location);

        $this->assertSame('prepared', $result['status']);
        $this->assertFalse($result['can_publish_now']);
        $this->assertSame(GoogleContentManagerDecisionService::PUBLISH_BLOCKER_GOOGLE_CONNECTION_REQUIRED, $result['publish_blocker']);
    }

    public function test_no_image_calls_and_no_provider_writes(): void
    {
        $this->fakeDeepSeekSuccess('Write safe copy.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Write Safe H', withDestination: false);
        $this->candidateFor($location);

        $this->preparation()->prepareForLocation($location);

        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'images/generations'));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'bundle.social'));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'openai.test'));
    }

    public function test_no_ai_on_page_render(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $location = $this->locationWithStaleCadence($tenant, 'Render Safe H', withDestination: false);
        $this->candidateFor($location);

        $this->get(GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk();

        Http::assertNothingSent();
    }

    private function preparation(): GoogleContentManagerPreparationService
    {
        return app(GoogleContentManagerPreparationService::class);
    }

    private function managerPreparedCount(Tenant $tenant): int
    {
        return LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->count();
    }

    private function fakeDeepSeekSuccess(string $postText): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'id' => 'resp_hardened',
                'status' => 'completed',
                'output' => [
                    ['type' => 'reasoning', 'content' => [['type' => 'reasoning_text', 'text' => 'think']]],
                    ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['post_text' => $postText], JSON_UNESCAPED_UNICODE)]]],
                ],
                'usage' => [
                    'input_tokens' => 11,
                    'output_tokens' => 11,
                    'output_tokens_details' => ['reasoning_tokens' => 4],
                    'total_tokens' => 22,
                ],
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

    private function candidateFor(Location $location, ?string $title = null): LocationSeoSuggestion
    {
        return LocationSeoSuggestion::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'status' => 'suggested',
            'priority' => 'medium',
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
