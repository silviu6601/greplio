<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\HttpException;

class LocationFoundationTest extends FeatureTest
{
    public function test_location_belongs_to_tenant(): void
    {
        $tenant = $this->createTenant();

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $this->assertTrue($location->tenant->is($tenant));
    }

    public function test_external_location_identity_belongs_to_tenant_and_location(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
        ]);

        $this->assertTrue($identity->tenant->is($tenant));
        $this->assertTrue($identity->location->is($location));
    }

    public function test_tenant_a_cannot_see_tenant_b_locations(): void
    {
        [$tenantA, $tenantB, $user] = $this->createTenantIsolationFixture([
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $tenantALocation = Location::factory()->create([
            'tenant_id' => $tenantA->id,
        ]);
        $tenantBLocation = Location::factory()->create([
            'tenant_id' => $tenantB->id,
        ]);

        $this->assertTrue(Gate::forUser($user)->allows('view', $tenantALocation));
        $this->assertFalse(Gate::forUser($user)->allows('view', $tenantBLocation));
    }

    public function test_tenant_a_cannot_edit_tenant_b_locations(): void
    {
        [$tenantA, $tenantB, $user] = $this->createTenantIsolationFixture([
            TenancyPermissionConstants::PERMISSION_UPDATE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $tenantALocation = Location::factory()->create([
            'tenant_id' => $tenantA->id,
        ]);
        $tenantBLocation = Location::factory()->create([
            'tenant_id' => $tenantB->id,
        ]);

        $this->assertTrue(Gate::forUser($user)->allows('update', $tenantALocation));
        $this->assertFalse(Gate::forUser($user)->allows('update', $tenantBLocation));
    }

    public function test_tenant_a_cannot_delete_tenant_b_locations(): void
    {
        [$tenantA, $tenantB, $user] = $this->createTenantIsolationFixture([
            TenancyPermissionConstants::PERMISSION_DELETE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $tenantALocation = Location::factory()->create([
            'tenant_id' => $tenantA->id,
        ]);
        $tenantBLocation = Location::factory()->create([
            'tenant_id' => $tenantB->id,
        ]);

        $this->assertTrue(Gate::forUser($user)->allows('delete', $tenantALocation));
        $this->assertFalse(Gate::forUser($user)->allows('delete', $tenantBLocation));
    }

    public function test_tenant_a_cannot_see_tenant_b_external_location_identities(): void
    {
        [$tenantA, $tenantB, $user] = $this->createTenantIsolationFixture([
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $tenantALocation = Location::factory()->create([
            'tenant_id' => $tenantA->id,
        ]);
        $tenantBLocation = Location::factory()->create([
            'tenant_id' => $tenantB->id,
        ]);

        $tenantAIdentity = ExternalLocationIdentity::factory()->create([
            'location_id' => $tenantALocation->id,
        ]);
        $tenantBIdentity = ExternalLocationIdentity::factory()->create([
            'location_id' => $tenantBLocation->id,
        ]);

        $this->assertTrue(Gate::forUser($user)->allows('view', $tenantAIdentity));
        $this->assertFalse(Gate::forUser($user)->allows('view', $tenantBIdentity));
    }

    public function test_location_resource_query_is_tenant_scoped(): void
    {
        [$tenantA, $tenantB, $user] = $this->createTenantIsolationFixture([
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $tenantALocation = Location::factory()->create([
            'tenant_id' => $tenantA->id,
        ]);
        $tenantBLocation = Location::factory()->create([
            'tenant_id' => $tenantB->id,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenantA);

        $locationIds = LocationResource::getEloquentQuery()->pluck('id');

        $this->assertTrue($locationIds->contains($tenantALocation->id));
        $this->assertFalse($locationIds->contains($tenantBLocation->id));
    }

    public function test_location_resource_access_requires_view_location_permission(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $this->actingAs($user);
        $this->expectException(HttpException::class);

        $this->get(LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant));
    }

    public function test_location_resource_access_is_allowed_with_view_location_permission(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
        ]);

        $this->actingAs($user);

        $this->get(LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful();
    }

    private function createTenantIsolationFixture(array $tenantPermissions): array
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $user = $this->createUser($tenantA, $tenantPermissions);

        return [$tenantA, $tenantB, $user];
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(
            Filament::getPanel('dashboard'),
        );

        Filament::setTenant($tenant);
    }
}
