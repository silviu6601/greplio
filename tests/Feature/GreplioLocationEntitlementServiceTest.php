<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\SubscriptionStatus;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Subscription;
use App\Services\Greplio\Billing\LocationEntitlementService;

class GreplioLocationEntitlementServiceTest extends FeatureTest
{
    public function test_resolves_max_locations_from_product_metadata(): void
    {
        $tenant = $this->createTenant();
        $this->subscribeTenant($tenant, 5);

        $summary = $this->service()->summary($tenant);

        $this->assertSame(5, $summary['max_locations']);
        $this->assertSame(0, $summary['current_location_count']);
        $this->assertSame(5, $summary['remaining_locations']);
        $this->assertTrue($summary['can_add_location']);
    }

    public function test_counts_tenant_active_locations_only(): void
    {
        $tenant = $this->createTenant();
        $this->subscribeTenant($tenant, 2);
        Location::factory()->create(['tenant_id' => $tenant->id, 'status' => LocationStatus::ACTIVE]);
        Location::factory()->create(['tenant_id' => $tenant->id, 'status' => LocationStatus::INACTIVE]);
        Location::factory()->create(['status' => LocationStatus::ACTIVE]);

        $summary = $this->service()->summary($tenant);

        $this->assertSame(1, $summary['current_location_count']);
        $this->assertSame(1, $summary['remaining_locations']);
        $this->assertTrue($summary['can_add_location']);
    }

    public function test_ignores_tenant_user_count_for_location_limit(): void
    {
        $tenant = $this->createTenant();
        $this->subscribeTenant($tenant, 2);
        $this->createUser($tenant);
        $this->createUser($tenant);
        $this->createUser($tenant);

        $summary = $this->service()->summary($tenant);

        $this->assertSame(0, $summary['current_location_count']);
        $this->assertSame(2, $summary['remaining_locations']);
        $this->assertTrue($summary['can_add_location']);
    }

    public function test_at_limit_cannot_add_location_but_existing_locations_remain_viewable(): void
    {
        $tenant = $this->createTenant();
        $this->subscribeTenant($tenant, 1);
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'status' => LocationStatus::ACTIVE]);

        $summary = $this->service()->summary($tenant);

        $this->assertFalse($summary['can_add_location']);
        $this->assertSame(0, $summary['remaining_locations']);
        $this->assertTrue(Location::query()->whereKey($location->id)->exists());
    }

    public function test_no_subscription_uses_configured_default_limit(): void
    {
        config()->set('services.greplio.location_billing_default_max_locations', 0);
        $tenant = $this->createTenant();

        $summary = $this->service()->summary($tenant);

        $this->assertSame(0, $summary['max_locations']);
        $this->assertFalse($summary['can_add_location']);
        $this->assertSame('no_active_subscription', $summary['reason']);
    }

    public function test_trialing_subscription_can_add_locations_until_limit(): void
    {
        $tenant = $this->createTenant();
        $this->subscribeTenant($tenant, 1, [
            'status' => SubscriptionStatus::PENDING_USER_VERIFICATION->value,
            'trial_ends_at' => now()->addDays(7),
            'ends_at' => now()->addDays(7),
        ]);

        $this->assertTrue($this->service()->summary($tenant)['can_add_location']);
    }

    public function test_canceled_or_expired_subscription_does_not_grant_locations(): void
    {
        config()->set('services.greplio.location_billing_default_max_locations', 0);
        $tenant = $this->createTenant();
        $this->subscribeTenant($tenant, 30, [
            'status' => SubscriptionStatus::CANCELED->value,
            'ends_at' => now()->subDay(),
        ]);

        $summary = $this->service()->summary($tenant);

        $this->assertSame(0, $summary['max_locations']);
        $this->assertFalse($summary['can_add_location']);
    }

    public function test_enterprise_metadata_is_unlimited(): void
    {
        $tenant = $this->createTenant();
        $this->subscribeTenant($tenant, 'unlimited');
        Location::factory()->count(31)->create(['tenant_id' => $tenant->id, 'status' => LocationStatus::ACTIVE]);

        $summary = $this->service()->summary($tenant);

        $this->assertNull($summary['max_locations']);
        $this->assertNull($summary['remaining_locations']);
        $this->assertTrue($summary['is_unlimited_or_enterprise']);
        $this->assertTrue($summary['can_add_location']);
    }

    private function service(): LocationEntitlementService
    {
        return app(LocationEntitlementService::class);
    }

    private function subscribeTenant($tenant, int|string $maxLocations, array $subscriptionOverrides = []): Subscription
    {
        $product = Product::factory()->create([
            'metadata' => ['max_locations' => $maxLocations],
        ]);
        $plan = Plan::factory()->create(['product_id' => $product->id]);

        return Subscription::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::ACTIVE->value,
            'ends_at' => now()->addMonth(),
        ], $subscriptionOverrides));
    }
}
