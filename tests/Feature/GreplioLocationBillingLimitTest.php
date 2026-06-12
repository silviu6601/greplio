<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\SubscriptionStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\Locations\Pages\CreateLocation;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Subscription;
use App\Services\Greplio\LocationOnboardingService;
use App\Services\Greplio\Onboarding\GreplioOnboardingChecklistService;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

class GreplioLocationBillingLimitTest extends FeatureTest
{
    public function test_tenant_below_limit_can_add_location(): void
    {
        [$tenant, $user] = $this->tenantUserWithSubscription(2);
        Location::factory()->create(['tenant_id' => $tenant->id, 'status' => LocationStatus::ACTIVE]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(CreateLocation::class)
            ->fillForm([
                'name' => 'Second Location',
                'slug' => 'second-location',
                'status' => LocationStatus::ACTIVE,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('locations', [
            'tenant_id' => $tenant->id,
            'slug' => 'second-location',
        ]);
    }

    public function test_onboarding_shows_plan_location_limit(): void
    {
        [$tenant, $user] = $this->tenantUserWithSubscription(2);
        Location::factory()->create(['tenant_id' => $tenant->id, 'status' => LocationStatus::ACTIVE]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $items = collect(app(GreplioOnboardingChecklistService::class)->checklistForTenant($tenant, $user))->keyBy('key');

        $this->assertSame('Your plan includes 2 monitored locations. You have used 1.', $items['first_location']['meta']['plan_limit']);
    }

    public function test_tenant_at_limit_cannot_add_monitored_location(): void
    {
        [$tenant, $user] = $this->tenantUserWithSubscription(1);
        Location::factory()->create(['tenant_id' => $tenant->id, 'status' => LocationStatus::ACTIVE]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(CreateLocation::class)
            ->fillForm([
                'name' => 'Blocked Location',
                'slug' => 'blocked-location',
                'status' => LocationStatus::ACTIVE,
            ])
            ->call('create')
            ->assertHasErrors();

        $this->assertDatabaseMissing('locations', [
            'tenant_id' => $tenant->id,
            'slug' => 'blocked-location',
        ]);
    }

    public function test_over_limit_tenant_can_still_view_existing_locations(): void
    {
        [$tenant, $user] = $this->tenantUserWithSubscription(1);
        Location::factory()->count(2)->create(['tenant_id' => $tenant->id, 'status' => LocationStatus::ACTIVE]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $response = $this->get(LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant));

        $response->assertSuccessful();
    }

    public function test_admin_can_override_location_limit(): void
    {
        [$tenant, $user] = $this->tenantUserWithSubscription(1, ['is_admin' => true]);
        Location::factory()->create(['tenant_id' => $tenant->id, 'status' => LocationStatus::ACTIVE]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(CreateLocation::class)
            ->fillForm([
                'name' => 'Admin Override',
                'slug' => 'admin-override',
                'status' => LocationStatus::ACTIVE,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('locations', [
            'tenant_id' => $tenant->id,
            'slug' => 'admin-override',
        ]);
    }

    public function test_google_onboarding_respects_location_limit(): void
    {
        [$tenant] = $this->tenantUserWithSubscription(1);
        Location::factory()->create(['tenant_id' => $tenant->id, 'status' => LocationStatus::ACTIVE]);

        $this->expectException(ValidationException::class);

        app(LocationOnboardingService::class)->createOrUpdateFromGooglePlace($tenant, [
            'place_id' => 'ChIJBlockedPlace',
            'name' => 'Blocked Google Location',
            'url' => 'https://maps.google.com/?cid=1234567890',
        ]);
    }

    private function tenantUserWithSubscription(int $maxLocations, array $userAttributes = []): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
        ], $userAttributes);
        $product = Product::factory()->create(['metadata' => ['max_locations' => $maxLocations]]);
        $plan = Plan::factory()->create(['product_id' => $product->id]);
        Subscription::factory()->create([
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::ACTIVE->value,
            'ends_at' => now()->addMonth(),
        ]);

        return [$tenant, $user];
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
