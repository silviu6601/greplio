<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard as DashboardPage;
use App\Filament\Dashboard\Widgets\GreplioActivationStatusWidget;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\Review;
use App\Models\ReviewRequestAsset;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

/**
 * Step 24H.4 (5) — the two Dashboard surfaces must stay clearly different:
 * workspace onboarding vs activating a specific location. Customers must never
 * see two competing "finish setup" experiences.
 */
class GreplioDashboardOnboardingSeparationStep24H4Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        Http::preventStrayRequests();
    }

    public function test_dashboard_owns_exactly_one_activation_surface(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $this->location($tenant);
        $this->act($tenant, $admin);

        $response = $this->get(DashboardPage::getUrl(tenant: $tenant))->assertSuccessful();

        $response->assertSee('data-greplio-activation-home', false);
        $response->assertSee('Setup progress');

        // Step 41 — the compact activation card owns BOTH the workspace setup
        // story and the per-location monitoring story (it lists the real
        // monitoring state of each location), so no second "finish setup"
        // surface is mounted next to it.
        $response->assertSee('Monitoring status');

        $html = $response->getContent();

        $this->assertSame(1, substr_count($html, 'data-greplio-activation-home'));
        $this->assertSame(0, substr_count($html, 'data-greplio-getting-started-card'));
        $this->assertSame(0, substr_count($html, 'data-greplio-activation-card'));
        $this->assertStringNotContainsString('Finish setting up Greplio', $html);
    }

    public function test_established_tenant_sees_no_first_time_activation_card(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $location = $this->location($tenant);
        $tenant->update(['go_live_state' => 'live']);

        // Make the location activation-ready so nothing is pending.
        ExternalLocationIdentity::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'provider_location_id' => 'places/'.$location->id,
            'external_id_type' => 'place_id',
            'external_id_value' => 'places/'.$location->id,
            'place_id' => 'places/'.$location->id,
        ]);
        Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        ReviewRequestAsset::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        $this->googleConnect($location);

        $this->act($tenant, $admin);

        $widget = new GreplioActivationStatusWidget;

        $this->assertNull(
            $widget->activation(),
            'A fully activated tenant must not see first-time activation.',
        );
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function tenantWithAdmin(): array
    {
        $tenant = $this->createTenant();
        $admin = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        return [$tenant, $admin];
    }

    private function location(Tenant $tenant): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }

    private function googleConnect(Location $location): void
    {
        $workspace = SocialWorkspace::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'bundle_social',
            'external_team_id' => 'team_'.fake()->uuid(),
            'role' => 'primary',
            'status' => 'active',
            'name' => 'WS',
        ]);
        $connection = SocialConnection::query()->create([
            'tenant_id' => $location->tenant_id,
            'social_workspace_id' => $workspace->id,
            'provider' => 'GOOGLE_BUSINESS',
            'external_social_account_id' => 'sa_'.fake()->uuid(),
            'selected_channel_id' => 'accounts/1/locations/'.$location->id,
            'status' => 'connected',
            'last_reconciled_at' => now(),
        ]);
        $destination = SocialDestination::query()->create([
            'tenant_id' => $location->tenant_id,
            'social_connection_id' => $connection->id,
            'provider' => 'GOOGLE_BUSINESS',
            'external_channel_id' => 'accounts/1/locations/'.$location->id,
            'external_destination_id' => 'accounts/1/locations/'.$location->id,
            'name' => $location->name,
            'address' => 'Test address',
            'destination_identity_hash' => hash('sha256', (string) $location->id),
            'status' => 'discovered',
            'last_seen_at' => now(),
        ]);
        LocationSocialDestination::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'social_workspace_id' => $workspace->id,
            'social_connection_id' => $connection->id,
            'social_destination_id' => $destination->id,
            'provider' => 'GOOGLE_BUSINESS',
            'provider_channel_id' => 'accounts/1/locations/'.$location->id,
            'role' => 'primary',
            'status' => 'verified',
            'verified_at' => now(),
        ]);
    }
}
