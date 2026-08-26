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
use App\Filament\Dashboard\Resources\Locations\Pages\ListLocations;
use App\Filament\Dashboard\Resources\Locations\Pages\ViewLocation;
use App\Filament\Dashboard\Resources\Locations\Tables\LocationsTable;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use ReflectionClass;

class BundleGbpConnectionUxTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('services.bundle_social.enabled', true);
        config()->set('services.bundle_social.base_url', 'https://api.bundle.social.test');
        config()->set('services.bundle_social.api_key', 'super-secret-test-key');
    }

    public function test_locations_table_has_google_business_column_badges_and_tooltips(): void
    {
        $tableSource = file_get_contents((new ReflectionClass(LocationsTable::class))->getFileName());

        $this->assertStringContainsString("TextColumn::make('google_business_connection')", $tableSource);
        $this->assertStringContainsString("->label(__('Google Business'))", $tableSource);
        $this->assertStringContainsString("__('Connected')", $tableSource);
        $this->assertStringContainsString("__('Setup required')", $tableSource);
        $this->assertStringContainsString("__('Needs verification')", $tableSource);
        $this->assertStringContainsString('This location is connected to Google Business through Bundle.social.', $tableSource);
        $this->assertStringContainsString('Connect this location’s Google Business Profile through Bundle.social before Greplio can post updates or publish review replies.', $tableSource);
        $this->assertStringContainsString('Greplio found a possible Bundle.social connection, but it could not verify this exact location.', $tableSource);
    }

    public function test_locations_table_shows_connected_and_setup_required_badges(): void
    {
        [$tenant, $user] = $this->tenantUser();
        $connected = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Connected Dental',
        ]);
        $unconnected = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Unconnected Cafe',
        ]);
        $this->createVerifiedBinding(
            $connected,
            'team_'.fake()->unique()->uuid(),
            'sa_'.fake()->unique()->uuid(),
            'accounts/113955601912219533478/locations/'.(5000000 + $connected->id),
        );
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListLocations::class)
            ->assertSee('Connected')
            ->assertSee('Setup required');
    }

    public function test_locations_table_does_not_show_connected_for_stale_fake_bundle_identifiers(): void
    {
        [$tenant, $user] = $this->tenantUser();
        $stale = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Stale Beraria',
        ]);
        $this->createVerifiedBinding($stale, 'team_0002', 'sa_0002', 'channel_'.fake()->unique()->numberBetween(100, 999999));
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListLocations::class)
            ->assertSee('Setup required')
            ->assertDontSee('Connected');
    }

    public function test_locations_table_row_actions_follow_connection_state(): void
    {
        [$tenant, $user] = $this->tenantUser();
        $connected = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Connected Dental',
        ]);
        $unconnected = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Unconnected Cafe',
        ]);
        $this->createVerifiedBinding(
            $connected,
            'team_'.fake()->unique()->uuid(),
            'sa_'.fake()->unique()->uuid(),
            'accounts/113955601912219533478/locations/'.(5000000 + $connected->id),
        );
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListLocations::class)
            ->assertTableActionVisible('manageGoogleBusinessConnection', $connected)
            ->assertTableActionHidden('connectGoogleBusiness', $connected)
            ->assertTableActionHidden('manageGoogleBusinessConnection', $unconnected)
            ->assertTableActionVisible('connectGoogleBusiness', $unconnected);
    }

    public function test_locations_row_actions_target_the_exact_location(): void
    {
        $tableSource = file_get_contents((new ReflectionClass(LocationsTable::class))->getFileName());

        $this->assertStringContainsString('LocationResource::getUrl(', $tableSource);
        $this->assertStringContainsString("'connect-google'", $tableSource);
        $this->assertStringContainsString("['record' => \$record]", $tableSource);
        $this->assertStringContainsString('tenant: Filament::getTenant()', $tableSource);
    }

    public function test_location_view_page_has_google_business_header_action_and_preserves_existing_actions(): void
    {
        $viewSource = file_get_contents((new ReflectionClass(ViewLocation::class))->getFileName());

        $this->assertStringContainsString("Action::make('googleBusinessConnection')", $viewSource);
        $this->assertStringContainsString("__('Manage Google Business connection')", $viewSource);
        $this->assertStringContainsString("__('Connect Google Business')", $viewSource);

        foreach (['providerConnection', 'readiness', 'initialSync', 'syncHistory', 'syncStatus'] as $action) {
            $this->assertStringContainsString("Action::make('{$action}')", $viewSource);
        }
    }

    public function test_connect_page_copy_is_dynamic_and_clear(): void
    {
        $pageSource = file_get_contents(resource_path('views/filament/dashboard/resources/locations/pages/connect-google-for-location.blade.php'));

        $this->assertStringContainsString('This location is connected through Bundle.social.', $pageSource);
        $this->assertStringContainsString('Each location must be connected separately.', $pageSource);
        $this->assertStringContainsString('$connected', $pageSource);
        $this->assertStringContainsString('Choose this location’s Business Profile.', $pageSource);
        $this->assertStringContainsString('Do not connect a different business profile.', $pageSource);
    }

    public function test_connect_page_renders_connected_and_setup_required_states(): void
    {
        [$tenant, $user] = $this->tenantUser();
        $connected = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Connected Dental',
        ]);
        $unconnected = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Unconnected Cafe',
        ]);
        $this->createVerifiedBinding(
            $connected,
            'team_'.fake()->unique()->uuid(),
            'sa_'.fake()->unique()->uuid(),
            'accounts/113955601912219533478/locations/'.(5000000 + $connected->id),
        );
        $this->createReadIdentity($connected);
        $this->actingAsDashboardUser($user, $tenant);

        $this->get(LocationResource::getUrl('connect-google', [
            'record' => $connected,
        ], true, 'dashboard', tenant: $tenant))
            ->assertSee('Connected')
            ->assertSee('This location is connected through Bundle.social.');

        $this->get(LocationResource::getUrl('connect-google', [
            'record' => $unconnected,
        ], true, 'dashboard', tenant: $tenant))
            ->assertSee('Setup required')
            ->assertSee('Each location must be connected separately.');
    }

    /**
     * @return array{Tenant, User}
     */
    private function tenantUser(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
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
