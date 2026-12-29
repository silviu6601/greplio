<?php

namespace Tests\Feature;

use App\Constants\LocationAccessLevel;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\Onboarding\AddLocation;
use App\Models\Location;
use App\Services\LocationAccessService;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class WelcomeOnboardingTest extends FeatureTest
{
    public function test_tenant_without_locations_sees_add_first_location_welcome(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        $this->actingAs($user);

        $this->get(Dashboard::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee(__('Connect Google Business Profile'))
            ->assertSee(__('Welcome to Greplio!'))
            ->assertSee(__("Let's grow your business."))
            ->assertSee(__('Connect your Google Business Profile so Greplio can discover opportunities to help you attract more customers.'))
            ->assertSee(__("You'll securely authorize access through our connection partner, bundle.social."))
            ->assertDontSee(__('Add business'))
            ->assertDontSee(__('Keyword Research'))
            ->assertDontSee(__('Business Twin'))
            ->assertDontSee(__('Add your first location'))
            ->assertDontSee(__('Manage your Google reputation and local growth from one simple place.'));
    }

    public function test_tenant_with_locations_sees_a_simple_location_list(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, TenancyPermissionConstants::ROLE_LOCATION_MANAGER);
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Main Street']);
        app(LocationAccessService::class)->assign($user, $location, LocationAccessLevel::MANAGER);

        $this->actingAs($user);

        $this->get(Dashboard::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee(__('Businesses & Locations'))
            ->assertSee('Main Street')
            ->assertSee(__('Connect Google'))
            ->assertDontSee(__('Locations I manage'))
            ->assertDontSee(__('Manage location'))
            ->assertDontSee(__('Add your first location'));
    }

    public function test_workspace_admin_gets_a_contextual_location_actions_menu(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Main Street',
            'google_location_id' => 'google_main',
            'google_connection_status' => 'connected',
        ]);

        $this->actingAs($user);

        $this->get(Dashboard::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee(__('Manage location :location', ['location' => 'Main Street']))
            ->assertSee(__('Manage access'))
            ->assertSee(__('Disconnect Google'))
            ->assertSee(__('Remove location'))
            ->assertDontSee(__('Reconnect Google'));
    }

    public function test_reconnect_is_only_shown_for_an_existing_incomplete_connection(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Incomplete Street',
            'bundle_team_id' => 'team_incomplete',
            'google_connection_status' => 'not_connected',
        ]);

        $this->actingAs($user);

        $this->get(Dashboard::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee(__('Reconnect Google'))
            ->assertDontSee(__('Disconnect Google'));
    }

    public function test_connect_google_business_action_starts_direct_oauth(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAs($user);

        config()->set('services.bundle_social.enabled', true);
        config()->set('services.bundle_social.api_key', 'test-bundle-key');
        config()->set('services.bundle_social.base_url', 'https://bundle.test');
        Http::fake([
            'https://bundle.test/api/v1/team/' => Http::response(['id' => 'team_direct_dashboard']),
            'https://bundle.test/api/v1/social-account/connect' => Http::response([
                'url' => 'https://accounts.google.com/o/oauth2/v2/auth?client_id=greplio',
            ]),
        ]);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(Dashboard::class)
            ->call('connectGoogleBusiness')
            ->assertRedirect('https://accounts.google.com/o/oauth2/v2/auth?client_id=greplio');

        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/social-account/connect')
            && $request['type'] === 'GOOGLE_BUSINESS'
            && $request['teamId'] === 'team_direct_dashboard'
            && str_contains((string) $request['redirectUrl'], '/google-callback'));
        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/social-account/create-portal-link'));
    }

    public function test_locations_are_isolated_between_tenants(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();

        $locationA = Location::factory()->create(['tenant_id' => $tenantA->id]);
        $locationB = Location::factory()->create(['tenant_id' => $tenantB->id]);

        $this->assertSame(1, $tenantA->locations()->count());
        $this->assertSame(1, $tenantB->locations()->count());
        $this->assertTrue($tenantA->locations->contains($locationA));
        $this->assertFalse($tenantA->locations->contains($locationB));
    }

    public function test_preserved_test_user_identity_starts_with_a_clean_tenant(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [], [
            'email' => 'tomtoe6600@gmail.com',
            'email_verified_at' => now(),
        ]);
        $this->giveTenantRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        $this->actingAs($user);

        $this->assertSame(0, $tenant->locations()->count());

        $this->get(Dashboard::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee(__('Connect Google Business Profile'));
    }

    public function test_user_without_create_permission_sees_no_location_assigned_state(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $this->actingAs($user);

        $this->get(Dashboard::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee(__("Let's grow your business."))
            ->assertSee(__('No locations have been assigned to you yet.'))
            ->assertDontSee(__('Connect Google Business Profile'));
    }

    public function test_dashboard_action_rejects_location_creation_without_permission(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $this->expectException(HttpExceptionInterface::class);

        Livewire::test(Dashboard::class)->call('connectGoogleBusiness');
    }

    public function test_add_location_page_rejects_user_without_create_permission(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $this->expectException(HttpExceptionInterface::class);

        Livewire::test(AddLocation::class);
    }

    public function test_viewer_sees_assigned_location_without_management_actions(): void
    {
        $tenant = $this->createTenant();
        $viewer = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $viewer, TenancyPermissionConstants::ROLE_STAFF_USER);

        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Assigned']);
        app(LocationAccessService::class)->assign(
            $viewer,
            $location,
            LocationAccessLevel::VIEWER,
        );

        $this->actingAs($viewer);

        $this->get(Dashboard::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Assigned')
            ->assertDontSee(__('Manage access'))
            ->assertDontSee(__('Remove location'))
            ->assertDontSee(__('Connect Google Business Profile'));
    }
}
