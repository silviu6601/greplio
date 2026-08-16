<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\SocialDestinations\SocialDestinationResource;
use App\Models\Location;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use Filament\Facades\Filament;

class SocialAccountsFilamentTest extends FeatureTest
{
    public function test_social_accounts_page_renders_for_permitted_user(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $workspace = SocialWorkspace::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);
        $connection = SocialConnection::factory()->create([
            'tenant_id' => $tenant->id,
            'social_workspace_id' => $workspace->id,
        ]);
        SocialDestination::factory()->create([
            'tenant_id' => $tenant->id,
            'social_connection_id' => $connection->id,
            'provider' => $connection->provider,
            'name' => 'Visible Provider Destination',
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $this->get(SocialDestinationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Social Accounts')
            ->assertSee('Visible Provider Destination');
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
