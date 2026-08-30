<?php

namespace Tests\Feature;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\LocationStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationSocialDestination;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\GoogleContentManagerDecisionService;
use App\Services\Greplio\GoogleProfileHealthService;
use App\Services\Greplio\GreplioManagerBriefService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use ReflectionClass;

/**
 * Step 3A.1 — CONTENT NEED vs PREPARATION READINESS vs PUBLISH READINESS.
 *
 * The decision layer separates three independent questions: whether the
 * business needs fresh content (content state only), whether Greplio can
 * prepare a local draft (content + candidate + active + cadence data), and
 * whether Greplio can publish right now (adds the verified Google
 * destination). A missing connection blocks publication, never local
 * preparation. All provider calls are mocked; no AI, no writes.
 */
class GoogleContentManagerStep3A1Test extends FeatureTest
{
    public function test_stale_candidate_without_connection_still_needs_content(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Stale Disconnected', withDestination: false);
        $this->candidateFor($location);

        $decision = $this->decisionService()->needsContent($location);

        $this->assertSame(GoogleContentManagerDecisionService::CONTENT_NEEDED_YES, $decision['content_needed']);
    }

    public function test_same_case_can_prepare_post_locally(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Preparable', withDestination: false);
        $this->candidateFor($location);

        $decision = $this->decisionService()->needsContent($location);

        $this->assertTrue($decision['can_prepare_post']);
        $this->assertNull($decision['preparation_blocker']);
    }

    public function test_same_case_cannot_publish_now(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Not Publishable', withDestination: false);
        $this->candidateFor($location);

        $decision = $this->decisionService()->needsContent($location);

        $this->assertFalse($decision['can_publish_now']);
        $this->assertSame(GoogleContentManagerDecisionService::STATE_NEEDS_CONNECTION, $decision['state']);
    }

    public function test_same_case_publish_blocker_is_google_connection_required(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Connection Blocker', withDestination: false);
        $this->candidateFor($location);

        $decision = $this->decisionService()->needsContent($location);

        $this->assertSame(GoogleContentManagerDecisionService::PUBLISH_BLOCKER_GOOGLE_CONNECTION_REQUIRED, $decision['publish_blocker']);
    }

    public function test_ready_draft_means_content_not_needed(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Ready Draft');
        $this->candidateFor($location);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => BundleGooglePostPublisher::STATUS_READY,
        ]);

        $decision = $this->decisionService()->needsContent($location);

        $this->assertSame(GoogleContentManagerDecisionService::CONTENT_NEEDED_NO, $decision['content_needed']);
        $this->assertFalse($decision['can_prepare_post']);
        $this->assertTrue($decision['ready_draft_exists']);
        $this->assertSame(GoogleContentManagerDecisionService::STATE_CURRENT, $decision['state']);
    }

    public function test_scheduled_post_means_content_not_needed(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Scheduled Post');
        $this->candidateFor($location);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => BundleGooglePostPublisher::STATUS_SCHEDULED,
        ]);

        $decision = $this->decisionService()->needsContent($location);

        $this->assertSame(GoogleContentManagerDecisionService::CONTENT_NEEDED_NO, $decision['content_needed']);
        $this->assertTrue($decision['scheduled_post_exists']);
        $this->assertSame(GoogleContentManagerDecisionService::STATE_CURRENT, $decision['state']);
    }

    public function test_submitted_publishing_waiting_suppress_new_work(): void
    {
        foreach ([
            BundleGooglePostPublisher::STATUS_SUBMITTED,
            BundleGooglePostPublisher::STATUS_PUBLISHING,
            BundleGooglePostPublisher::STATUS_WAITING_FOR_GOOGLE,
        ] as $status) {
            $tenant = $this->createTenant();
            $location = $this->locationWithStaleCadence($tenant, 'Queued '.$status);
            $this->candidateFor($location);
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'google_post',
                'publish_status' => $status,
            ]);

            $decision = $this->decisionService()->needsContent($location);

            $this->assertSame(GoogleContentManagerDecisionService::CONTENT_NEEDED_NO, $decision['content_needed']);
            $this->assertSame(GoogleContentManagerDecisionService::STATE_CURRENT, $decision['state']);
        }
    }

    public function test_recent_provider_confirmed_post_means_content_not_needed(): void
    {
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

        $decision = $this->decisionService()->needsContent($location);

        $this->assertSame(GoogleContentManagerDecisionService::CONTENT_NEEDED_NO, $decision['content_needed']);
        $this->assertSame(GoogleContentManagerDecisionService::STATE_CURRENT, $decision['state']);
        $this->assertNotNull($decision['latest_confirmed_post_at']);
        $this->assertSame(2, $decision['days_since_latest_confirmed_post']);
    }

    public function test_stale_without_safe_candidate_blocks_preparation(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'No Candidate');
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'local_event_content',
            'status' => 'needs_verification',
            'priority' => 'high',
            'title' => 'Unverified local event',
            'generated_at' => now(),
        ]);

        $decision = $this->decisionService()->needsContent($location);

        $this->assertSame(GoogleContentManagerDecisionService::CONTENT_NEEDED_YES, $decision['content_needed']);
        $this->assertFalse($decision['safe_candidate_available']);
        $this->assertFalse($decision['can_prepare_post']);
        $this->assertSame(GoogleContentManagerDecisionService::PREPARATION_BLOCKER_NO_SAFE_CANDIDATE, $decision['preparation_blocker']);
        $this->assertSame(GoogleContentManagerDecisionService::STATE_BLOCKED, $decision['state']);
    }

    public function test_missing_cadence_is_unknown_not_fabricated_stale(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'No Snapshot']);
        $this->verifiedDestination($location);
        $this->candidateFor($location);

        $decision = $this->decisionService()->needsContent($location);

        $this->assertSame(GoogleContentManagerDecisionService::CONTENT_NEEDED_UNKNOWN, $decision['content_needed']);
        $this->assertSame(GoogleContentManagerDecisionService::STATE_UNKNOWN, $decision['state']);
        $this->assertFalse($decision['can_prepare_post']);
        $this->assertSame(GoogleContentManagerDecisionService::PREPARATION_BLOCKER_NO_CADENCE_DATA, $decision['preparation_blocker']);
        $this->assertFalse($decision['can_publish_now']);
    }

    public function test_inactive_location_is_safe(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Inactive');
        $location->update(['status' => LocationStatus::INACTIVE]);
        $this->candidateFor($location);

        $decision = $this->decisionService()->needsContent($location);

        $this->assertSame(GoogleContentManagerDecisionService::STATE_BLOCKED, $decision['state']);
        $this->assertSame(GoogleContentManagerDecisionService::CONTENT_NEEDED_NO, $decision['content_needed']);
        $this->assertFalse($decision['can_prepare_post']);
        $this->assertSame(GoogleContentManagerDecisionService::PREPARATION_BLOCKER_LOCATION_NOT_ACTIVE, $decision['preparation_blocker']);
    }

    public function test_tenant_isolation(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationB = $this->locationWithStaleCadence($tenantB, 'Tenant B', withDestination: false);
        $this->candidateFor($locationB);

        $decision = $this->decisionService()->needsContent($locationB);
        $this->assertSame(GoogleContentManagerDecisionService::CONTENT_NEEDED_YES, $decision['content_needed']);

        $brief = $this->decisionService()->briefFor($tenantA, $this->adminFor($tenantA), []);
        $this->assertTrue($brief['empty']);
        $this->assertSame(0, $brief['metrics']['locations_total']);
    }

    public function test_user_location_isolation(): void
    {
        $tenant = $this->createTenant();
        $visible = $this->locationWithStaleCadence($tenant, 'Visible Only', withDestination: false);
        $hidden = $this->locationWithStaleCadence($tenant, 'Hidden', withDestination: false);
        $this->candidateFor($visible);
        $this->candidateFor($hidden);

        $brief = $this->decisionService()->briefFor($tenant, $this->adminFor($tenant), [(int) $visible->id]);

        $this->assertSame(1, $brief['metrics']['locations_total']);
        $this->assertSame(1, $brief['metrics']['locations_needing_content']);
        $this->assertCount(1, $brief['decisions']);
        $this->assertSame('Visible Only', $brief['decisions'][0]['location_name']);
    }

    public function test_inaccessible_location_is_excluded(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Hidden');
        $this->candidateFor($location);

        $brief = $this->decisionService()->briefFor($tenant, $this->adminFor($tenant), []);

        $this->assertSame(0, $brief['metrics']['locations_total']);
        $this->assertSame([], $brief['best_next_content']);
    }

    public function test_dashboard_uses_same_corrected_content_needed_semantics(): void
    {
        $tenant = $this->createTenant();
        $gap = $this->locationWithStaleCadence($tenant, 'Gap Location', withDestination: false);
        $this->candidateFor($gap);
        $covered = $this->locationWithStaleCadence($tenant, 'Covered Location');
        $this->candidateFor($covered);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $covered->id,
            'suggestion_type' => 'google_post',
            'publish_status' => BundleGooglePostPublisher::STATUS_READY,
        ]);

        $dashboard = app(GreplioManagerBriefService::class)->briefFor($tenant, $this->adminFor($tenant));
        $foundText = json_encode(array_column($dashboard['found'], 'text'), JSON_UNESCAPED_UNICODE);
        $needsYouKeys = array_column($dashboard['needs_you'], 'key');

        $this->assertStringContainsString('Gap Location needs fresh Google content', $foundText);
        $this->assertStringNotContainsString('Covered Location needs fresh Google content', $foundText);
        $this->assertStringContainsString('connect Google', (string) ($dashboard['next_opportunity']['text'] ?? ''));
        $this->assertContains('google_connection', $needsYouKeys);
    }

    public function test_briefing_cannot_claim_all_current_while_gaps_exist(): void
    {
        $tenant = $this->createTenant();
        $current = $this->locationWithStaleCadence($tenant, 'Current One');
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $current->id,
            'posts_count' => 3,
            'latest_post_at' => now()->subDays(1),
            'synced_at' => now()->addSecond(),
        ]);
        $gap = $this->locationWithStaleCadence($tenant, 'Gap One', withDestination: false);
        $this->candidateFor($gap);

        $brief = $this->decisionService()->briefFor($tenant, $this->adminFor($tenant), [(int) $current->id, (int) $gap->id]);
        $foundText = json_encode(array_column($brief['found'], 'text'), JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('1 location is current', $foundText);
        $this->assertStringContainsString('1 location needs fresh Google content', $foundText);
        $this->assertStringNotContainsString('All locations have current or queued Google content', $foundText);
    }

    public function test_no_openai_http_on_render(): void
    {
        Http::fake();

        [$tenant, $user] = $this->dashboardActor();
        $this->get(GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk();

        Http::assertNothingSent();
    }

    public function test_no_deepseek_http_on_render(): void
    {
        Http::fake();

        [$tenant, $user] = $this->dashboardActor();
        $this->get(GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk();

        Http::assertNothingSent();
    }

    public function test_greplio_ai_router_is_not_invoked_by_decision_layer(): void
    {
        $constructor = (new ReflectionClass(GoogleContentManagerDecisionService::class))->getConstructor();
        $params = array_map(
            fn (\ReflectionParameter $parameter): ?string => $parameter->getType() instanceof \ReflectionNamedType
                ? $parameter->getType()->getName()
                : null,
            $constructor?->getParameters() ?? [],
        );

        $this->assertNotContains(GreplioAiRouter::class, $params);

        Http::fake();
        [$tenant, $user] = $this->dashboardActor();
        $this->get(GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk();
        Http::assertNothingSent();
    }

    public function test_no_provider_http_on_render(): void
    {
        Http::fake();

        [$tenant, $user] = $this->dashboardActor();
        $this->get(GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk();

        Http::assertNothingSent();
    }

    public function test_no_db_write_during_ordinary_render(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $location = $this->locationWithStaleCadence($tenant, 'Read Only', withDestination: false);
        $this->candidateFor($location);

        $before = LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->count();

        $this->get(GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk();

        $after = LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->count();

        $this->assertSame($before, $after);
    }

    public function test_google_posts_ui_unchanged(): void
    {
        Http::fake();

        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => BundleGooglePostPublisher::STATUS_DRAFT,
            'suggested_post_text' => 'Manual draft preview.',
        ]);

        $this->get(GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk()
            ->assertSee('Create Google post')
            ->assertSee('Manual draft preview.')
            ->assertSee('Status');

        Http::assertNothingSent();
    }

    public function test_suggestions_ui_unchanged(): void
    {
        Http::fake();

        [$tenant, $user] = $this->dashboardActor();

        $this->get(LocationSeoSuggestionResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk();

        Http::assertNothingSent();
    }

    public function test_profile_health_semantics_unchanged(): void
    {
        $tenant = $this->createTenant();
        $location = $this->locationWithStaleCadence($tenant, 'Stale But Healthy');
        $this->candidateFor($location);

        $profile = app(GoogleProfileHealthService::class)
            ->issuesForTenant($tenant->id, $this->adminFor($tenant), $tenant);
        $significantCodes = $profile->pluck('code')->intersect(['missing-website', 'missing-phone', 'missing-hours', 'missing-address', 'profile_completeness']);

        $this->assertSame(0, $significantCodes->count());
        $this->assertSame(GoogleContentManagerDecisionService::STATE_NEEDS_CONTENT, $this->decisionService()->needsContent($location)['state']);
    }

    public function test_reviews_unchanged(): void
    {
        Http::fake();

        [$tenant, $user] = $this->dashboardActor();

        $this->get(ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk();

        Http::assertNothingSent();
    }

    public function test_existing_publish_flow_unchanged(): void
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

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function dashboardActor(): array
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);

        return [$tenant, $user];
    }

    private function actingAsDashboardUser(User $user, Tenant $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
