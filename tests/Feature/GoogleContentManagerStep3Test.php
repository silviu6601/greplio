<?php

namespace Tests\Feature;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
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
use App\Services\Greplio\GoogleContentManagerService;
use App\Services\Greplio\GooglePostImageGenerator;
use App\Services\Greplio\GooglePostTextGenerator;
use App\Services\Greplio\GoogleProfileHealthService;
use App\Services\Greplio\GreplioManagerBriefService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;

class GoogleContentManagerStep3Test extends FeatureTest
{
    public function test_content_manager_renders_above_google_posts_workflow(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $this->locationWithStaleCadence($tenant);

        $this->get(GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk()
            ->assertSee('Greplio Content Manager')
            ->assertSee('AI Google Reputation & Growth Manager')
            ->assertSee('What I found')
            ->assertSee('What happens next');

        Http::assertNothingSent();
    }

    public function test_existing_google_posts_ui_remains_intact(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => BundleGooglePostPublisher::STATUS_DRAFT,
            'suggested_post_text' => 'A manual draft preview.',
        ]);

        $this->get(GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk()
            ->assertSee('Create Google post')
            ->assertSee('A manual draft preview.')
            ->assertSee('Location')
            ->assertSee('Status');

        $this->get(GooglePostResource::getUrl('edit', ['record' => $post], true, 'dashboard', tenant: $tenant))
            ->assertOk()
            ->assertSee('Post text')
            ->assertSee('Regenerate');

        Http::assertNothingSent();
    }

    public function test_manual_create_post_remains(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);

        $this->get(GooglePostResource::getUrl('create', [], true, 'dashboard', tenant: $tenant))
            ->assertOk()
            ->assertSee('Create Google post')
            ->assertSee('Post text')
            ->assertSee('Call to action');

        Http::assertNothingSent();
    }

    public function test_no_openai_or_provider_calls_on_page_render(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $this->locationWithStaleCadence($tenant);

        $this->get(GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk();

        Http::assertNothingSent();
    }

    public function test_stale_location_becomes_eligible(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant);
        $this->candidateFor($location);

        $decision = $this->manager()->needsContent($location);

        $this->assertTrue($decision['needed']);
        $this->assertSame('cadence_stale', $decision['reason']);
    }

    public function test_recently_published_location_is_not_eligible(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant);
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
            'synced_at' => now(),
        ]);

        $decision = $this->manager()->needsContent($location);

        $this->assertFalse($decision['needed']);
        $this->assertSame('cadence_current', $decision['reason']);
    }

    public function test_existing_ready_draft_prevents_another(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => BundleGooglePostPublisher::STATUS_READY,
        ]);

        $decision = $this->manager()->needsContent($location);

        $this->assertFalse($decision['needed']);
        $this->assertSame('ready_draft_exists', $decision['reason']);
    }

    public function test_existing_scheduled_post_prevents_generation(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => BundleGooglePostPublisher::STATUS_SCHEDULED,
        ]);

        $decision = $this->manager()->needsContent($location);

        $this->assertFalse($decision['needed']);
        $this->assertSame('scheduled_post_exists', $decision['reason']);
    }

    public function test_only_one_active_manager_draft_per_location(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant);
        $this->candidateFor($location);

        $first = $this->manager()->prepareForLocation($location, allowAi: false);
        $second = $this->manager()->prepareForLocation($location, allowAi: false);

        $this->assertSame('created', $first['status']);
        $this->assertSame('skipped', $second['status']);
        $this->assertSame(1, LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('metadata->manager->prepared_by', GoogleContentManagerService::MANAGER_TAG)
            ->count());
    }

    public function test_scheduler_run_is_idempotent(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant);
        $this->candidateFor($location);

        $run = $this->manager()->prepareForTenant($tenant, [(int) $location->id], allowAi: false);
        $again = $this->manager()->prepareForTenant($tenant, [(int) $location->id], allowAi: false);

        $this->assertSame(1, $run['prepared']);
        $this->assertSame(0, $again['prepared']);
        $this->assertSame(1, count($run['post_ids']));
    }

    public function test_repeated_runs_do_not_duplicate_ai_work(): void
    {
        $text = $this->textMock();
        $image = $this->imageMock();
        $text->shouldReceive('generate')->once()->andReturn($this->textResult('Prepared copy.'));
        $image->shouldReceive('generate')->once()->andReturn($this->imageResult());

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant);
        $this->candidateFor($location);

        $this->manager()->prepareForLocation($location, allowAi: true);
        $this->manager()->prepareForLocation($location, allowAi: true);

        $text->shouldHaveReceived('generate')->once();
        $image->shouldHaveReceived('generate')->once();
    }

    public function test_location_scoping_in_brief(): void
    {
        $tenant = $this->createTenant();
        $visible = $this->locationWithStaleCadence($tenant, 'Visible');
        $this->candidateFor($visible);

        $brief = $this->manager()->briefFor($tenant, $this->adminFor($tenant), [(int) $visible->id]);

        $this->assertSame(1, $brief['metrics']['locations_needing_content']);
        $this->assertSame(1, $brief['metrics']['locations_total']);
    }

    public function test_tenant_scoping_in_preparation(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationB = $this->locationWithStaleCadence($tenantB, 'Tenant B');
        $this->candidateFor($locationB);

        $result = $this->manager()->prepareForTenant($tenantA, [(int) $locationB->id], allowAi: false);

        $this->assertSame(0, $result['prepared']);
        $this->assertSame(0, LocationSeoSuggestion::query()->where('tenant_id', $tenantA->id)->count());
    }

    public function test_inaccessible_location_never_processed(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $hidden = $this->locationWithStaleCadence($tenant, 'Hidden');
        $this->candidateFor($hidden);

        $brief = $this->manager()->briefFor($tenant, $user, []);

        $this->assertSame(0, $brief['metrics']['locations_total']);
        $this->assertSame(0, $brief['metrics']['locations_needing_content']);
    }

    public function test_best_suitable_suggestion_selected(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant);
        $this->candidateFor($location, 'Expected best topic', 'high');
        $this->candidateFor($location, 'Second topic', 'low');

        $candidate = $this->manager()->bestCandidate($location);

        $this->assertNotNull($candidate);
        $this->assertSame('Expected best topic', (string) $candidate->title);
    }

    public function test_unsuitable_suggestion_skipped(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant);
        // Verification-required local event with no date is not manager-safe.
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'local_event_content',
            'status' => 'needs_verification',
            'priority' => 'high',
            'title' => 'Upcoming local event',
            'generated_at' => now(),
        ]);

        $candidate = $this->manager()->bestCandidate($location);

        $this->assertNull($candidate);
        $this->assertFalse($this->manager()->needsContent($location)['needed']);
    }

    public function test_source_provenance_stored(): void
    {
        $this->successfulAiMocks();

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant);
        $candidate = $this->candidateFor($location, 'Provenance topic');

        $result = $this->manager()->prepareForLocation($location, allowAi: true);
        $manager = $result['post']->metadata['manager'];

        $this->assertSame((int) $candidate->id, (int) $manager['source_id']);
        $this->assertSame('google_post', $manager['source_type']);
        $this->assertSame('Provenance topic', $manager['source_title']);
        $this->assertSame((int) $candidate->id, (int) $result['post']->post_source_record_id);
        $this->assertSame('cadence_stale', $manager['why']);
    }

    public function test_no_invented_business_fact(): void
    {
        $this->successfulAiMocks('Only the approved context is used.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant);
        $this->candidateFor($location, 'Approved topic');

        $result = $this->manager()->prepareForLocation($location, allowAi: true);

        $this->assertSame('Only the approved context is used.', $result['post']->suggested_post_text);
        $this->assertNotEmpty($result['post']->reason);
        $this->assertNotEmpty($result['post']->evidence);
    }

    public function test_text_generation_uses_existing_service(): void
    {
        $text = $this->textMock();
        $this->imageMock()->shouldReceive('generate')->once()->andReturn($this->imageResult());
        $text->shouldReceive('generate')->once()->andReturn($this->textResult('Generated via existing text service.'));

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant);
        $this->candidateFor($location);

        $result = $this->manager()->prepareForLocation($location, allowAi: true);

        $text->shouldHaveReceived('generate')->once();
        $this->assertSame('Generated via existing text service.', $result['post']->suggested_post_text);
    }

    public function test_image_generation_uses_existing_service(): void
    {
        $image = $this->imageMock();
        $this->textMock()->shouldReceive('generate')->once()->andReturn($this->textResult('Copy ready.'));
        $image->shouldReceive('generate')->once()->andReturn($this->imageResult());

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant);
        $this->candidateFor($location);

        $result = $this->manager()->prepareForLocation($location, allowAi: true);

        $image->shouldHaveReceived('generate')->once();
        $this->assertNotNull($result['post']->generated_image_path);
        $this->assertSame('ready', $result['post']->metadata['manager']['image_state']);
    }

    public function test_text_failure_is_safe(): void
    {
        $text = $this->textMock();
        $text->shouldReceive('generate')->once()->andThrow(new RuntimeException('openai_500'));

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant);
        $this->candidateFor($location);

        $result = $this->manager()->prepareForLocation($location, allowAi: true);

        $this->assertSame('created', $result['status']);
        $this->assertSame(BundleGooglePostPublisher::STATUS_DRAFT, $result['post']->publish_status);
        $this->assertSame('failed', $result['post']->metadata['manager']['text_state']);
        $this->assertSame(1, $result['post']->metadata['manager']['attempts']['text']);
    }

    public function test_image_failure_is_safe(): void
    {
        $image = $this->imageMock();
        $this->textMock()->shouldReceive('generate')->once()->andReturn($this->textResult('Copy ready.'));
        $image->shouldReceive('generate')->once()->andThrow(new RuntimeException('openai_image_500'));

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant);
        $this->candidateFor($location);

        $result = $this->manager()->prepareForLocation($location, allowAi: true);

        $this->assertSame('created', $result['status']);
        $this->assertSame(BundleGooglePostPublisher::STATUS_DRAFT, $result['post']->publish_status);
        $this->assertSame('ready', $result['post']->metadata['manager']['text_state']);
        $this->assertSame('failed', $result['post']->metadata['manager']['image_state']);
        $this->assertSame(1, $result['post']->metadata['manager']['attempts']['image']);
    }

    public function test_no_provider_publication_during_preparation(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant);
        $this->candidateFor($location);

        $result = $this->manager()->prepareForLocation($location, allowAi: false);

        $this->assertSame('created', $result['status']);
        $this->assertNull($result['post']->provider_post_id);
        $this->assertSame(BundleGooglePostPublisher::STATUS_DRAFT, $result['post']->publish_status);
        $this->assertNotSame(BundleGooglePostPublisher::STATUS_SUBMITTED, $result['post']->publish_status);
    }

    public function test_manager_draft_uses_normal_existing_post_workflow(): void
    {
        $this->successfulAiMocks('Normal draft copy.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant);
        $this->candidateFor($location);

        $result = $this->manager()->prepareForLocation($location, allowAi: true);
        $post = $result['post'];

        $this->assertSame('google_post', $post->suggestion_type);
        $this->assertSame(BundleGooglePostPublisher::STATUS_READY, $post->publish_status);
        $this->assertNotNull($post->suggested_post_text);
        $this->assertNotNull($post->generated_image_path);
        $this->assertNotNull($post->post_image_alt);

        $this->actingAsDashboardUser($this->adminFor($tenant), $tenant);
        $this->get(GooglePostResource::getUrl('edit', ['record' => $post], true, 'dashboard', tenant: $tenant))
            ->assertOk()
            ->assertSee('Normal draft copy.');
    }

    public function test_needs_you_shows_current_approvals_not_backlog(): void
    {
        $this->successfulAiMocks('Ready copy.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant);
        $this->candidateFor($location);
        $result = $this->manager()->prepareForLocation($location, allowAi: true);

        // Consume the draft as published: no longer a current approval.
        $result['post']->forceFill([
            'publish_status' => BundleGooglePostPublisher::STATUS_PUBLISHED,
            'provider_confirmed_at' => now(),
            'published_at' => now(),
        ])->save();

        $brief = $this->manager()->briefFor($tenant, $this->adminFor($tenant), [(int) $location->id]);

        $this->assertSame(0, $brief['metrics']['manager_posts_ready']);
        $this->assertSame([], $brief['needs_you']);
    }

    public function test_dashboard_reuses_same_ready_post_state(): void
    {
        $this->successfulAiMocks('Ready copy.');

        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant);
        $this->candidateFor($location);
        $this->manager()->prepareForLocation($location, allowAi: true);

        $dashboard = app(GreplioManagerBriefService::class)->briefFor($tenant, $this->adminFor($tenant));

        $this->assertSame(1, $dashboard['metrics']['google_posts_draft_ready']);
        $this->assertSame(1, collect($dashboard['needs_you'])->firstWhere('key', 'posts_ready')['count']);
    }

    public function test_stale_post_signal_feeds_manager_without_breaking_profile(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant);
        $this->candidateFor($location);

        $profile = app(GoogleProfileHealthService::class)->issuesForTenant($tenant->id, $this->adminFor($tenant), $tenant);
        $significantCodes = $profile->pluck('code')->intersect(['missing-website', 'missing-phone', 'missing-hours', 'missing-address', 'profile_completeness']);

        $this->assertTrue($this->manager()->needsContent($location)['needed']);
        $this->assertSame(0, $significantCodes->count());
    }

    public function test_disconnected_location_fails_safely(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Disconnected', withDestination: false);
        $this->candidateFor($location);

        $decision = $this->manager()->needsContent($location);
        $result = $this->manager()->prepareForLocation($location, allowAi: false);

        $this->assertFalse($decision['needed']);
        $this->assertSame('no_verified_destination', $decision['reason']);
        $this->assertSame('skipped', $result['status']);
        $this->assertSame(0, LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('metadata->manager->prepared_by', GoogleContentManagerService::MANAGER_TAG)
            ->count());
    }

    public function test_empty_tenant_is_safe(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);

        $brief = $this->manager()->briefFor($tenant, $user, []);
        $result = $this->manager()->prepareForTenant($tenant, [], allowAi: false);

        $this->assertTrue($brief['empty']);
        $this->assertSame(0, $result['prepared']);
    }

    private function manager(): GoogleContentManagerService
    {
        return app(GoogleContentManagerService::class);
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

    private function successfulAiMocks(string $text = 'Prepared copy.'): void
    {
        $this->textMock()->shouldReceive('generate')->once()->andReturn($this->textResult($text));
        $this->imageMock()->shouldReceive('generate')->once()->andReturn($this->imageResult());
    }

    private function textMock(): Mockery\MockInterface
    {
        $mock = Mockery::mock(GooglePostTextGenerator::class);
        $this->app->instance(GooglePostTextGenerator::class, $mock);

        return $mock;
    }

    private function imageMock(): Mockery\MockInterface
    {
        $mock = Mockery::mock(GooglePostImageGenerator::class);
        $this->app->instance(GooglePostImageGenerator::class, $mock);

        return $mock;
    }

    /**
     * @return array{post_text: string, cta_type: ?string, cta_url: ?string, language_code: ?string}
     */
    private function textResult(string $text): array
    {
        return [
            'post_text' => $text,
            'cta_type' => null,
            'cta_url' => null,
            'language_code' => 'en',
        ];
    }

    /**
     * @return array{path: string, url: string, prompt: string}
     */
    private function imageResult(): array
    {
        return [
            'path' => 'google-posts/tests/'.Str::uuid().'.png',
            'url' => 'https://example.test/'.Str::uuid().'.png',
            'prompt' => 'Marketing visual for the location.',
        ];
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
