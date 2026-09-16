<?php

namespace Tests\Feature;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\ReviewReplyApprovals\ReviewReplyApprovalResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Resources\SocialDestinations\SocialDestinationResource;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;

class ConnectGoogleBusinessUxSimplificationTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('services.bundle_social.enabled', true);
        config()->set('services.bundle_social.base_url', 'https://api.bundle.social.test');
        config()->set('services.bundle_social.api_key', 'super-secret-test-key');
    }

    public function test_review_reply_approvals_and_social_accounts_are_hidden_from_main_sidebar(): void
    {
        $this->assertFalse(ReviewReplyApprovalResource::shouldRegisterNavigation());
        $this->assertFalse(SocialDestinationResource::shouldRegisterNavigation());
    }

    public function test_hidden_approval_and_social_routes_still_work(): void
    {
        [$tenant, $user] = $this->tenantUser();
        $this->actingAsDashboardUser($user, $tenant);

        $this->get(ReviewReplyApprovalResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful();
        $this->get(SocialDestinationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful();
    }

    /**
     * Step 25C.1.1 — the Reviews header promotes only the reply queue. The
     * approval list is a distinct automation-approval surface with no in-app
     * creation path, so it is no longer promoted here; its hidden route and
     * the approval e-mail magic links keep working (see the test above).
     */
    public function test_reviews_page_does_not_promote_the_hidden_approvals_route(): void
    {
        [$tenant, $user] = $this->tenantUser();
        $this->actingAsDashboardUser($user, $tenant);

        $this->get(ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertSee('Needs attention')
            ->assertSee('Reply ready')
            ->assertDontSee('Review reply approvals')
            ->assertDontSee('View pending Google review reply approvals.');
    }

    public function test_location_view_unconnected_shows_visible_google_business_setup_card(): void
    {
        [$tenant, $user] = $this->tenantUser();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Unconnected Cafe',
        ]);
        $this->actingAsDashboardUser($user, $tenant);

        $this->get(LocationResource::getUrl('view', ['record' => $location], true, 'dashboard', tenant: $tenant))
            ->assertSee('Google Business setup required')
            ->assertSee('Connect Google Business')
            ->assertSee('Setup required')
            ->assertSee('Not ready')
            ->assertSee('Each location must be connected separately.');
    }

    public function test_location_view_connected_shows_visible_google_business_connected_card(): void
    {
        [$tenant, $user] = $this->tenantUser();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Connected Dental',
        ]);
        $this->createVerifiedBinding(
            $location,
            'team_'.fake()->unique()->uuid(),
            'sa_'.fake()->unique()->uuid(),
            'accounts/113955601912219533478/locations/'.(5000000 + $location->id),
        );
        $this->createReadIdentity($location);
        $this->actingAsDashboardUser($user, $tenant);

        $this->get(LocationResource::getUrl('view', ['record' => $location], true, 'dashboard', tenant: $tenant))
            ->assertSee('Google Business connected')
            ->assertSee('Manage Google Business connection')
            ->assertSee('Connected')
            ->assertSee('Ready');
    }

    public function test_location_view_cta_targets_exact_location(): void
    {
        [$tenant, $user] = $this->tenantUser();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Exact Location',
        ]);
        $this->actingAsDashboardUser($user, $tenant);

        $connectUrl = LocationResource::getUrl('connect-google', ['record' => $location], true, 'dashboard', tenant: $tenant);

        $this->get(LocationResource::getUrl('view', ['record' => $location], true, 'dashboard', tenant: $tenant))
            ->assertSee($connectUrl);
    }

    public function test_connect_page_has_simple_steps_and_warning_copy(): void
    {
        [$tenant, $user] = $this->tenantUser();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Unconnected Cafe',
        ]);
        $this->actingAsDashboardUser($user, $tenant);

        $this->get(LocationResource::getUrl('connect-google', ['record' => $location], true, 'dashboard', tenant: $tenant))
            ->assertSee('Connect the Google account that manages this exact Business Profile.')
            ->assertSee('Choose this location’s Business Profile.')
            ->assertSee('Connect through Bundle.social.')
            ->assertSee('Return to Greplio and refresh connection.')
            ->assertSee('Do not connect a different business profile.');
    }

    public function test_connect_page_connected_state_is_obvious(): void
    {
        [$tenant, $user] = $this->tenantUser();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Connected Dental',
        ]);
        $this->createVerifiedBinding(
            $location,
            'team_'.fake()->unique()->uuid(),
            'sa_'.fake()->unique()->uuid(),
            'accounts/113955601912219533478/locations/'.(5000000 + $location->id),
        );
        $this->createReadIdentity($location);
        $this->actingAsDashboardUser($user, $tenant);

        $this->get(LocationResource::getUrl('connect-google', ['record' => $location], true, 'dashboard', tenant: $tenant))
            ->assertSee('Connected through Bundle.social')
            ->assertSee('Manage Google Business connection')
            ->assertSee('Ready');
    }

    public function test_connect_page_automation_copy_is_clear_and_not_five_star_only(): void
    {
        $source = file_get_contents(resource_path('views/filament/dashboard/resources/locations/pages/connect-google-for-location.blade.php'));

        $this->assertStringContainsString('Review reply automation', $source);
        $this->assertStringContainsString('Automatic publish', $source);
        $this->assertStringContainsString('Approval required', $source);
        $this->assertStringContainsString('Greplio can automatically publish suggested replies through Bundle.social for the selected star ratings. Use lower-star automatic replies carefully.', $source);
        $this->assertStringContainsString('Greplio creates approval requests before publishing replies.', $source);
        $this->assertStringNotContainsString('5-star only', $source);
        $this->assertStringNotContainsString('safe 5-star suggested replies', $source);
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function tenantUser(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);

        return [$tenant, $user];
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }

    private function createVerifiedBinding(
        Location $location,
        string $teamId,
        string $accountId,
        string $channelId,
    ): void {
        $workspace = SocialWorkspace::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => SocialProvider::BUNDLE_SOCIAL,
            'external_team_id' => $teamId,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => SocialWorkspaceStatus::ACTIVE,
            'name' => 'Greplio - '.$location->name,
        ]);
        $connection = SocialConnection::query()->create([
            'tenant_id' => $location->tenant_id,
            'social_workspace_id' => $workspace->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_social_account_id' => $accountId,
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
    }

    private function createReadIdentity(Location $location): void
    {
        ExternalLocationIdentity::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'provider_location_id' => 'ChIJ'.$location->id.'ReadIdentity',
            'place_id' => 'ChIJ'.$location->id.'ReadIdentity',
            'cid' => '9132139443784924161',
            'last_verified_at' => now(),
        ]);
    }
}
