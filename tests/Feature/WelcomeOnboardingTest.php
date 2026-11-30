<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Pages\Dashboard;
use App\Models\Location;
use Filament\Facades\Filament;
use Livewire\Livewire;

class WelcomeOnboardingTest extends FeatureTest
{
    public function test_tenant_without_locations_sees_add_first_location_welcome(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $this->actingAs($user);

        $this->get(Dashboard::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee(__('Add your first location'))
            ->assertSee(__('Manage your Google reputation and local growth from one simple place.'));
    }

    public function test_tenant_with_locations_sees_a_simple_location_list(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Main Street']);

        $this->actingAs($user);

        $this->get(Dashboard::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee(__('Your locations'))
            ->assertSee('Main Street')
            ->assertDontSee(__('Start by adding your first business location.'));
    }

    public function test_add_first_location_action_provides_feedback(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->actingAs($user);

        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(Dashboard::class)
            ->call('addFirstLocation')
            ->assertOk();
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
