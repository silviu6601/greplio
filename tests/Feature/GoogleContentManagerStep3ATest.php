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
use App\Services\Greplio\GoogleContentManagerDecisionService;
use App\Services\Greplio\GoogleProfileHealthService;
use App\Services\Greplio\GreplioManagerBriefService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class GoogleContentManagerStep3ATest extends FeatureTest
{
    public function test_content_manager_block_is_gone_from_google_posts_workflow(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $location = $this->locationWithStaleCadence($tenant, 'Needs Content');
        $this->candidateFor($location);

        /*
         * Step 29D — Google Posts is a clean execution workspace. The manager
         * block no longer renders there, while the services behind it stay
         * intact for the intelligence surfaces that still use them.
         */
        $this->get(GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk()
            ->assertDontSee('Greplio Content Manager')
            ->assertDontSee('What I found')
            ->assertDontSee('What Greplio prepared')
            ->assertDontSee('What happens next')
            ->assertSee('Create Google post');

        $brief = $this->decisionService()->briefFor($tenant, $user, [(int) $location->id]);

        $this->assertSame(1, $brief['metrics']['locations_needing_content']);
        $this->assertNotEmpty($brief['best_next_content']);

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

    public function test_existing_publish_flow_untouched(): void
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
            'suggested_post_text' => 'Ready to review copy.',
        ]);

        $this->get(GooglePostResource::getUrl('edit', ['record' => $post], true, 'dashboard', tenant: $tenant))
            ->assertOk()
            ->assertSee('Publish to Google')
            ->assertSee('Schedule');

        Http::assertNothingSent();
    }

    public function test_recently_published_location_is_current(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Fresh');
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

        $decision = $this->decisionService()->needsContent($location);

        $this->assertSame(GoogleContentManagerDecisionService::STATE_CURRENT, $decision['state']);
        $this->assertSame(GoogleContentManagerDecisionService::CONTENT_NEEDED_NO, $decision['content_needed']);
    }

    public function test_stale_location_needs_content_when_valid_candidate_exists(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Stale');
        $this->candidateFor($location, 'Safe evergreen topic');

        $decision = $this->decisionService()->needsContent($location);

        $this->assertSame(GoogleContentManagerDecisionService::STATE_NEEDS_CONTENT, $decision['state']);
        $this->assertSame(GoogleContentManagerDecisionService::CONTENT_NEEDED_YES, $decision['content_needed']);
        $this->assertTrue($decision['can_prepare_post']);
        $this->assertTrue($decision['can_publish_now']);
        $this->assertSame('cadence_stale', $decision['reason']);
        $this->assertNotNull($decision['best_candidate']);
    }

    public function test_stale_location_without_safe_candidate_is_blocked(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'No Candidate');
        // Only an unsafe verify-first local event exists.
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'local_event_content',
            'status' => 'needs_verification',
            'priority' => 'high',
            'title' => 'Upcoming local event',
            'generated_at' => now(),
        ]);

        $decision = $this->decisionService()->needsContent($location);

        $this->assertSame(GoogleContentManagerDecisionService::STATE_BLOCKED, $decision['state']);
        $this->assertSame(GoogleContentManagerDecisionService::CONTENT_NEEDED_YES, $decision['content_needed']);
        $this->assertFalse($decision['can_prepare_post']);
        $this->assertSame(GoogleContentManagerDecisionService::PREPARATION_BLOCKER_NO_SAFE_CANDIDATE, $decision['preparation_blocker']);
        $this->assertNull($decision['best_candidate']);
    }

    public function test_ready_draft_suppresses_new_content_action(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Queued');
        $this->candidateFor($location);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => BundleGooglePostPublisher::STATUS_READY,
        ]);

        $decision = $this->decisionService()->needsContent($location);

        $this->assertSame(GoogleContentManagerDecisionService::STATE_CURRENT, $decision['state']);
        $this->assertSame(GoogleContentManagerDecisionService::CONTENT_NEEDED_NO, $decision['content_needed']);
        $this->assertSame('ready_draft_exists', $decision['reason']);
    }

    public function test_scheduled_post_suppresses_new_content_action(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Scheduled');
        $this->candidateFor($location);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => BundleGooglePostPublisher::STATUS_SCHEDULED,
        ]);

        $decision = $this->decisionService()->needsContent($location);

        $this->assertSame(GoogleContentManagerDecisionService::STATE_CURRENT, $decision['state']);
        $this->assertSame(GoogleContentManagerDecisionService::CONTENT_NEEDED_NO, $decision['content_needed']);
        $this->assertSame('scheduled_post_exists', $decision['reason']);
    }

    public function test_provider_confirmed_publication_is_used_not_creation_time(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Confirmed');
        $this->candidateFor($location);
        // Row created today, but provider-confirmed publication was fresh.
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => BundleGooglePostPublisher::STATUS_PUBLISHED,
            'provider_confirmed_at' => now()->subDays(1),
            'published_at' => now()->subDays(1),
            'created_at' => now(),
        ]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'posts_count' => 5,
            'latest_post_at' => now()->subDays(1),
            'synced_at' => now()->addSecond(),
        ]);

        $decision = $this->decisionService()->needsContent($location);

        $this->assertSame(GoogleContentManagerDecisionService::STATE_CURRENT, $decision['state']);
    }

    public function test_candidate_is_location_compatible(): void
    {
        $tenant = $this->createTenant();
        $locationA = $this->locationWithStaleCadence($tenant, 'Location A');
        $locationB = $this->locationWithStaleCadence($tenant, 'Location B');
        $candidateA = $this->candidateFor($locationA, 'Topic for A');
        $this->candidateFor($locationB, 'Topic for B');

        $candidate = $this->decisionService()->bestCandidate($locationA);
        $decision = $this->decisionService()->needsContent($locationA);

        $this->assertSame((int) $candidateA->id, (int) $candidate->id);
        $this->assertSame((int) $locationA->id, (int) $candidate->location_id);
        $this->assertSame((int) $candidateA->id, (int) $decision['best_candidate']['id']);
    }

    public function test_inactive_candidate_skipped(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Inactive Candidate');
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'status' => 'dismissed',
            'priority' => 'critical',
            'title' => 'Dismissed topic',
            'generated_at' => now(),
        ]);

        $decision = $this->decisionService()->needsContent($location);

        $this->assertSame(GoogleContentManagerDecisionService::STATE_BLOCKED, $decision['state']);
        $this->assertSame(GoogleContentManagerDecisionService::PREPARATION_BLOCKER_NO_SAFE_CANDIDATE, $decision['preparation_blocker']);
    }

    public function test_expired_candidate_skipped(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Expired Candidate');
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'local_event_content',
            'status' => 'suggested',
            'priority' => 'high',
            'title' => 'Past event',
            'source_event_date' => now()->subDays(10),
            'generated_at' => now(),
        ]);

        $candidate = $this->decisionService()->bestCandidate($location);

        $this->assertNull($candidate);
    }

    public function test_consumed_candidate_skipped(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Consumed Candidate');
        $candidate = $this->candidateFor($location, 'Already used topic');
        // The same source was already converted into a ready post.
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => BundleGooglePostPublisher::STATUS_READY,
            'post_source' => 'profile_opportunity',
            'post_source_record_id' => $candidate->id,
        ]);

        $best = $this->decisionService()->bestCandidate($location);
        $decision = $this->decisionService()->needsContent($location);

        // The ready post suppresses the need entirely; the used source is not re-recommended.
        $this->assertNotSame((int) $candidate->id, (int) ($best?->id ?? 0));
        $this->assertSame(GoogleContentManagerDecisionService::STATE_CURRENT, $decision['state']);
    }

    public function test_best_candidate_is_deterministic(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Deterministic');
        $this->candidateFor($location, 'High priority topic', 'high');
        $this->candidateFor($location, 'Low priority topic', 'low');

        $first = $this->decisionService()->bestCandidate($location);
        $second = $this->decisionService()->bestCandidate($location);

        $this->assertSame((int) $first->id, (int) $second->id);
        $this->assertSame('High priority topic', (string) $first->title);
    }

    public function test_user_location_scoping(): void
    {
        $tenant = $this->createTenant();
        $visible = $this->locationWithStaleCadence($tenant, 'Visible');
        $this->candidateFor($visible);

        $brief = $this->decisionService()->briefFor($tenant, $this->adminFor($tenant), [(int) $visible->id]);

        $this->assertSame(1, $brief['metrics']['locations_total']);
        $this->assertSame(1, $brief['metrics']['locations_needing_content']);
    }

    public function test_tenant_scoping(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationB = $this->locationWithStaleCadence($tenantB, 'Tenant B');
        $this->candidateFor($locationB);

        $decision = $this->decisionService()->needsContent($locationB);
        $this->assertSame(GoogleContentManagerDecisionService::STATE_NEEDS_CONTENT, $decision['state']);

        // No location rows for tenant A exist; decisions only consider passed ids.
        $brief = $this->decisionService()->briefFor($tenantA, $this->adminFor($tenantA), []);
        $this->assertTrue($brief['empty']);
    }

    public function test_inaccessible_location_never_appears(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $hidden = $this->locationWithStaleCadence($tenant, 'Hidden');
        $this->candidateFor($hidden);

        $brief = $this->decisionService()->briefFor($tenant, $user, []);

        $this->assertSame(0, $brief['metrics']['locations_total']);
        $this->assertSame([], $brief['best_next_content']);
    }

    public function test_dashboard_uses_same_content_needed_semantics(): void
    {
        $tenant = $this->createTenant();
        $needy = $this->locationWithStaleCadence($tenant, 'Needy Location');
        $this->candidateFor($needy);
        $blocked = $this->locationWithStaleCadence($tenant, 'Blocked Location', withDestination: false);
        $this->candidateFor($blocked);

        $dashboard = app(GreplioManagerBriefService::class)->briefFor($tenant, $this->adminFor($tenant));
        $foundText = json_encode(array_column($dashboard['found'], 'text'), JSON_UNESCAPED_UNICODE);
        $opportunity = $dashboard['next_opportunity'];
        $needsYouKeys = array_column($dashboard['needs_you'], 'key');

        // The Dashboard surfaces the top content-gap location (deterministic
        // ordering); both locations share the corrected content-needed
        // semantics and the connection blocker is exposed in NEEDS YOU.
        $this->assertStringContainsString('Blocked Location needs fresh Google content', $foundText);
        $this->assertNotNull($opportunity);
        $this->assertStringContainsString('content idea is available', $opportunity['text']);
        $this->assertStringContainsString('connect Google', $opportunity['text']);
        $this->assertContains('google_connection', $needsYouKeys);
    }

    public function test_manager_does_not_expose_raw_suggestion_backlog(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'No Backlog');
        foreach (range(1, 8) as $i) {
            $this->candidateFor($location, 'Topic '.$i);
        }

        $brief = $this->decisionService()->briefFor($tenant, $this->adminFor($tenant), [(int) $location->id]);

        $this->assertSame(1, $brief['metrics']['locations_needing_content']);
        $this->assertCount(1, $brief['best_next_content']);
        $this->assertStringNotContainsString('8', json_encode($brief['found'], JSON_UNESCAPED_UNICODE));
    }

    public function test_no_openai_image_or_provider_calls_on_render(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $location = $this->locationWithStaleCadence($tenant, 'Render Safe');
        $this->candidateFor($location);

        $this->get(GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk();

        Http::assertNothingSent();
    }

    public function test_no_db_write_on_page_render(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $location = $this->locationWithStaleCadence($tenant, 'Read Only');
        $this->candidateFor($location);

        $before = LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->count();

        $this->get(GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk();

        $after = LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->count();

        $this->assertSame($before, $after);
    }

    public function test_empty_tenant_is_safe(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);

        $brief = $this->decisionService()->briefFor($tenant, $user, []);

        $this->assertTrue($brief['empty']);
        $this->assertSame(0, $brief['metrics']['locations_total']);
    }

    public function test_disconnected_location_can_be_prepared_but_not_published(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Disconnected', withDestination: false);
        $this->candidateFor($location);

        $decision = $this->decisionService()->needsContent($location);

        $this->assertSame(GoogleContentManagerDecisionService::STATE_NEEDS_CONNECTION, $decision['state']);
        $this->assertSame(GoogleContentManagerDecisionService::CONTENT_NEEDED_YES, $decision['content_needed']);
        $this->assertTrue($decision['can_prepare_post']);
        $this->assertFalse($decision['can_publish_now']);
        $this->assertSame(GoogleContentManagerDecisionService::PUBLISH_BLOCKER_GOOGLE_CONNECTION_REQUIRED, $decision['publish_blocker']);
    }

    public function test_no_cadence_data_is_blocked_safely(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'No Snapshot']);
        $this->verifiedDestination($location);
        $this->candidateFor($location);

        $decision = $this->decisionService()->needsContent($location);

        $this->assertSame(GoogleContentManagerDecisionService::STATE_UNKNOWN, $decision['state']);
        $this->assertSame(GoogleContentManagerDecisionService::CONTENT_NEEDED_UNKNOWN, $decision['content_needed']);
        $this->assertFalse($decision['can_prepare_post']);
        $this->assertSame(GoogleContentManagerDecisionService::PREPARATION_BLOCKER_NO_CADENCE_DATA, $decision['preparation_blocker']);
    }

    public function test_stale_cadence_does_not_mark_profile_broken(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Stale But Not Broken');
        $this->candidateFor($location);

        $profile = app(GoogleProfileHealthService::class)->issuesForTenant($tenant->id, $this->adminFor($tenant), $tenant);
        $significantCodes = $profile->pluck('code')->intersect(['missing-website', 'missing-phone', 'missing-hours', 'missing-address', 'profile_completeness']);

        $this->assertSame(GoogleContentManagerDecisionService::STATE_NEEDS_CONTENT, $this->decisionService()->needsContent($location)['state']);
        $this->assertSame(0, $significantCodes->count());
    }

    private function decisionService(): GoogleContentManagerDecisionService
    {
        return app(GoogleContentManagerDecisionService::class);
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
            'synced_at' => now()->subMinute(),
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
