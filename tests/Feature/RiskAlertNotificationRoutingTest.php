<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertType;
use App\Constants\TenancyPermissionConstants;
use App\Models\AlertNotificationDelivery;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Services\Greplio\GreplioAlertService;
use App\Services\TenantPermissionService;

class RiskAlertNotificationRoutingTest extends FeatureTest
{
    public function test_risk_alert_delivery_routes_to_assigned_location_user_not_unassigned_user(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $manager = $this->assignedUser($tenant, $location);
        $this->createUser($tenant);

        $alert = app(GreplioAlertService::class)->createAlert($tenant, $location, GreplioAlertType::RISKY_REVIEW_DETECTED, 'risk:routed', [
            'severity' => GreplioAlertSeverity::CRITICAL,
            'title' => 'Risk alert',
        ]);

        $this->assertSame([$manager->id], AlertNotificationDelivery::query()
            ->where('greplio_alert_id', $alert->id)
            ->where('channel', AlertNotificationChannel::IN_APP)
            ->pluck('user_id')
            ->all());
    }

    public function test_critical_risk_alert_delivery_includes_hq_admin(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $manager = $this->assignedUser($tenant, $location);
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $alert = app(GreplioAlertService::class)->createAlert($tenant, $location, GreplioAlertType::RISKY_REVIEW_DETECTED, 'risk:hq', [
            'severity' => GreplioAlertSeverity::CRITICAL,
            'title' => 'Critical risk alert',
        ]);

        $this->assertEqualsCanonicalizing([$manager->id, $admin->id], AlertNotificationDelivery::query()
            ->where('greplio_alert_id', $alert->id)
            ->where('channel', AlertNotificationChannel::IN_APP)
            ->pluck('user_id')
            ->all());
    }

    private function tenantLocation(): array
    {
        $tenant = $this->createTenant();

        return [$tenant, Location::factory()->create(['tenant_id' => $tenant->id])];
    }

    private function assignedUser($tenant, Location $location)
    {
        $user = $this->createUser($tenant);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
            'receives_alerts' => true,
        ]);

        return $user;
    }
}
