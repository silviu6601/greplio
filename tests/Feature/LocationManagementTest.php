<?php

namespace Tests\Feature;

use App\Constants\LocationAccessLevel;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\ManageLocationAccess;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LocationAccessService;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class LocationManagementTest extends FeatureTest
{
    /**
     * @return array{0: Tenant, 1: User}
     */
    private function adminContext(): array
    {
        $tenant = $this->createTenant();
        $admin = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        return [$tenant, $admin];
    }

    public function test_admin_can_remove_a_local_location_through_the_dashboard_action(): void
    {
        [$tenant, $admin] = $this->adminContext();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        app(LocationAccessService::class)->assign($admin, $location, LocationAccessLevel::MANAGER);

        Livewire::test(Dashboard::class)
            ->assertActionExists('removeLocation')
            ->assertActionHasIcon('removeLocation', 'heroicon-o-trash')
            ->assertActionHasColor('removeLocation', 'danger')
            ->mountAction('removeLocation', ['locationId' => $location->id])
            ->assertActionMounted('removeLocation');

        $this->assertModelExists($location);

        Livewire::test(Dashboard::class)
            ->mountAction('removeLocation', ['locationId' => $location->id])
            ->callMountedAction()
            ->assertOk();

        $this->assertModelMissing($location);
    }

    public function test_removing_location_also_removes_its_remote_bundle_team(): void
    {
        [$tenant, $admin] = $this->adminContext();
        config()->set('services.bundle_social.enabled', true);
        config()->set('services.bundle_social.api_key', 'test-bundle-key');
        config()->set('services.bundle_social.base_url', 'https://bundle.test');
        Http::fake([
            'https://bundle.test/api/v1/team/team_remove' => Http::response(['id' => 'team_remove']),
        ]);

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'bundle_team_id' => 'team_remove',
            'google_account_id' => 'account_remove',
            'google_location_id' => 'google_remove',
            'google_location_name' => 'Remote location',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);
        app(LocationAccessService::class)->assign($admin, $location, LocationAccessLevel::MANAGER);

        Livewire::test(Dashboard::class)->call('removeLocation', $location->id);

        $this->assertModelMissing($location);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/api/v1/team/team_remove'));
    }

    public function test_remove_location_preserves_local_data_when_provider_cleanup_fails(): void
    {
        [$tenant, $admin] = $this->adminContext();
        config()->set('services.bundle_social.enabled', true);
        config()->set('services.bundle_social.api_key', 'test-bundle-key');
        config()->set('services.bundle_social.base_url', 'https://bundle.test');
        Http::fake([
            'https://bundle.test/api/v1/team/team_remove_failure' => Http::response([], 503),
        ]);

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'bundle_team_id' => 'team_remove_failure',
        ]);
        app(LocationAccessService::class)->assign($admin, $location, LocationAccessLevel::MANAGER);

        Livewire::test(Dashboard::class)
            ->mountAction('removeLocation', ['locationId' => $location->id])
            ->callMountedAction();

        $this->assertModelExists($location);
    }

    public function test_repeated_remove_request_is_idempotent_and_preserves_other_locations(): void
    {
        [$tenant, $admin] = $this->adminContext();
        $first = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'First']);
        $second = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Second']);
        app(LocationAccessService::class)->assign($admin, $first, LocationAccessLevel::MANAGER);
        app(LocationAccessService::class)->assign($admin, $second, LocationAccessLevel::MANAGER);

        $component = Livewire::test(Dashboard::class)
            ->mountAction('removeLocation', ['locationId' => $first->id])
            ->callMountedAction();

        $component->call('removeLocation', $first->id)->assertOk();

        $this->assertModelMissing($first);
        $this->assertModelExists($second);
    }

    public function test_removing_final_location_returns_to_authorized_welcome_state(): void
    {
        [$tenant, $admin] = $this->adminContext();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        app(LocationAccessService::class)->assign($admin, $location, LocationAccessLevel::MANAGER);

        Livewire::test(Dashboard::class)
            ->mountAction('removeLocation', ['locationId' => $location->id])
            ->callMountedAction();

        $this->assertModelMissing($location);

        $this->get(Dashboard::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee(__('Connect Google Business Profile'));
    }

    public function test_viewer_cannot_remove_location_or_manage_its_access(): void
    {
        $tenant = $this->createTenant();
        $viewer = $this->createUser($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        app(LocationAccessService::class)->assign($viewer, $location, LocationAccessLevel::VIEWER);

        $this->actingAs($viewer);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $this->expectException(HttpExceptionInterface::class);

        Livewire::test(Dashboard::class)->call('removeLocation', $location->id);
    }

    public function test_location_manager_cannot_remove_location_without_delete_permission(): void
    {
        $tenant = $this->createTenant();
        $manager = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $manager, TenancyPermissionConstants::ROLE_LOCATION_MANAGER);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        app(LocationAccessService::class)->assign($manager, $location, LocationAccessLevel::MANAGER);

        $this->actingAs($manager);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $this->expectException(HttpExceptionInterface::class);

        Livewire::test(Dashboard::class)->call('removeLocation', $location->id);
    }

    public function test_admin_can_assign_and_update_manager_and_viewer_access(): void
    {
        [$tenant] = $this->adminContext();
        $manager = $this->createUser($tenant);
        $viewer = $this->createUser($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Main Street']);

        $this->get(ManageLocationAccess::getUrl(
            ['location' => $location->id],
            true,
            'dashboard',
            $tenant,
        ))->assertSuccessful()
            ->assertSee('Manage location access')
            ->assertSee('Main Street');

        Livewire::test(ManageLocationAccess::class, ['location' => $location->id])
            ->set('userId', $manager->id)
            ->set('accessLevel', LocationAccessLevel::MANAGER->value)
            ->call('assignUser')
            ->assertHasNoErrors();

        Livewire::test(ManageLocationAccess::class, ['location' => $location->id])
            ->set('userId', $viewer->id)
            ->set('accessLevel', LocationAccessLevel::VIEWER->value)
            ->call('assignUser')
            ->assertHasNoErrors()
            ->set('userId', $viewer->id)
            ->set('accessLevel', LocationAccessLevel::MANAGER->value)
            ->call('assignUser')
            ->assertHasNoErrors();

        $this->assertSame(
            LocationAccessLevel::MANAGER->value,
            $location->users()->whereKey($manager->id)->firstOrFail()->pivot->access_level,
        );
        $this->assertSame(
            LocationAccessLevel::MANAGER->value,
            $location->users()->whereKey($viewer->id)->firstOrFail()->pivot->access_level,
        );
    }

    public function test_admin_can_remove_direct_location_access(): void
    {
        [$tenant] = $this->adminContext();
        $member = $this->createUser($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        app(LocationAccessService::class)->assign($member, $location, LocationAccessLevel::MANAGER);

        Livewire::test(ManageLocationAccess::class, ['location' => $location->id])
            ->call('removeAssignment', $member->id)
            ->assertOk();

        $this->assertFalse($location->users()->whereKey($member->id)->exists());
    }

    public function test_non_admin_cannot_open_location_access_management(): void
    {
        $tenant = $this->createTenant();
        $manager = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $manager, TenancyPermissionConstants::ROLE_LOCATION_MANAGER);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        app(LocationAccessService::class)->assign($manager, $location, LocationAccessLevel::MANAGER);

        $this->actingAs($manager);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        try {
            $this->get(ManageLocationAccess::getUrl(
                ['location' => $location->id],
                true,
                'dashboard',
                $tenant,
            ));
            $this->fail('Expected location access management to be forbidden.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }
}
