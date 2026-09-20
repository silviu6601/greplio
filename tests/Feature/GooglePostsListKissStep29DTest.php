<?php

namespace Tests\Feature;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Widgets\GoogleContentManagerWidget;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationSocialDestination;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\GoogleContentManagerDecisionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Step 29D — Google Posts list page is a KISS execution workspace.
 *
 * The manager block is gone, the posts table is the first thing after the
 * header, and the only extra is a compact notice when a location genuinely
 * cannot publish because Google is not connected.
 */
class GooglePostsListKissStep29DTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
    }

    public function test_the_page_shows_the_posts_table_without_any_manager_block(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC');
        $this->verifiedDestination($location);
        $this->draftPost($location, 'A draft the customer should see');

        $html = $this->page($tenant, $user);

        $this->assertStringNotContainsString('data-google-content-manager', $html);
        $this->assertStringNotContainsString('Greplio Content Manager', $html);
        $this->assertStringNotContainsString('What I found', $html);
        $this->assertStringNotContainsString('What Greplio prepared', $html);
        $this->assertStringNotContainsString('What happens next', $html);
        $this->assertStringContainsString('Draft, review, schedule, and publish your Google Business Profile posts.', $html);
        $this->assertStringContainsString('Create Google post', $html);
        /* the table renders the post preview column */
        $this->assertStringContainsString('Draft copy for the workspace.', $html);
        $this->assertStringContainsString('Rooftop Bars NYC', $html);
    }

    public function test_no_connection_notice_when_every_location_can_publish(): void
    {
        [$tenant, $user] = $this->actor();
        $first = $this->location($tenant, 'Connected One');
        $second = $this->location($tenant, 'Connected Two');
        $this->verifiedDestination($first);
        $this->verifiedDestination($second);

        $html = $this->page($tenant, $user);

        $this->assertStringNotContainsString('data-google-post-connection-notice', $html);
        $this->assertStringNotContainsString('needs a Google connection before posts can be published', $html);
        $this->assertStringNotContainsString('Connect Google', $html);
    }

    public function test_a_compact_notice_names_the_number_of_locations_that_cannot_publish(): void
    {
        [$tenant, $user] = $this->actor();
        $connected = $this->location($tenant, 'Connected Location');
        $this->verifiedDestination($connected);
        $this->location($tenant, 'Disconnected One');
        $this->location($tenant, 'Disconnected Two');

        $html = $this->page($tenant, $user);

        $this->assertStringContainsString('data-google-post-connection-notice', $html);
        $this->assertStringContainsString('2 locations need a Google connection before posts can be published.', $html);
        $this->assertStringContainsString('Connect Google', $html);
        /* Compact notice, not a dashboard card. */
        $this->assertStringNotContainsString('Greplio Content Manager', $html);
    }

    public function test_the_notice_is_singular_and_links_to_the_location_connection_flow(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Disconnected Only');

        $html = $this->page($tenant, $user);

        $this->assertStringContainsString('1 location needs a Google connection before posts can be published.', $html);
        /* exactly one location: the action deep-links into its connection flow */
        $this->assertStringContainsString('/connect-google', $html);
    }

    public function test_sources_stay_secondary_and_the_intelligence_services_remain_intact(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Quiet Location');
        $this->verifiedDestination($location);

        $html = $this->page($tenant, $user);

        $this->assertStringContainsString('Content sources', $html);
        $this->assertStringContainsString('More', $html);

        /* The block is gone from the page; the service that powered it is not. */
        $this->assertTrue(class_exists(GoogleContentManagerWidget::class));
        $brief = app(GoogleContentManagerDecisionService::class)->briefFor($tenant, $user, [(int) $location->id]);
        $this->assertArrayHasKey('metrics', $brief);
    }

    public function test_rendering_the_page_makes_no_provider_call(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'No Calls Location');
        $this->draftPost($location, 'Rendered post');

        $this->page($tenant, $user);

        Http::assertNothingSent();
    }

    // ── helpers ──────────────────────────────────────────────

    private function page(Tenant $tenant, User $user): string
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $this->get(GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertOk();

        return (string) $this->get(GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->getContent();
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function actor(): array
    {
        $tenant = $this->createTenant();

        return [$tenant, $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ])];
    }

    private function location(Tenant $tenant, string $name): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
        ]);
    }

    private function draftPost(Location $location, string $title): LocationSeoSuggestion
    {
        return LocationSeoSuggestion::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'post_type' => 'update',
            'publish_status' => 'draft',
            'title' => $title,
            'suggested_post_text' => 'Draft copy for the workspace.',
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
}
