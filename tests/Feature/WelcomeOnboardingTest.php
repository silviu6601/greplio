<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Pages\Dashboard;
use App\Models\Location;

class WelcomeOnboardingTest extends FeatureTest
{
    public function test_tenant_without_locations_sees_add_first_location_welcome(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $this->actingAs($user);

        $this->get(Dashboard::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee(__('Add your first location'));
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

        $this->actingAs($user);

        $this->assertSame(0, $tenant->locations()->count());

        $this->get(Dashboard::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee(__('Add your first location'));
    }
}
