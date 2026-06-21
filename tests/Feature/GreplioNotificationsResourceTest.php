<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\AlertNotificationDeliveryResource;
use App\Models\AlertNotificationDelivery;
use App\Models\GreplioAlert;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

class GreplioNotificationsResourceTest extends FeatureTest
{
    public function test_notifications_bulk_delete_is_restricted_to_manager_permissions(): void
    {
        Http::preventStrayRequests();

        [$tenant, $owner] = $this->tenantOwner();
        $alert = GreplioAlert::factory()->create(['tenant_id' => $tenant->id]);
        $delivery = AlertNotificationDelivery::factory()->create([
            'tenant_id' => $tenant->id,
            'greplio_alert_id' => $alert->id,
        ]);
        $this->actingAsDashboardUser($owner, $tenant);

        $this->assertTrue(AlertNotificationDeliveryResource::canDelete($delivery));
        $this->assertTrue(AlertNotificationDeliveryResource::canDeleteAny());

        $member = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS]);
        $this->actingAsDashboardUser($member, $tenant);

        $this->assertFalse(AlertNotificationDeliveryResource::canDelete($delivery));
        $this->assertFalse(AlertNotificationDeliveryResource::canDeleteAny());
        $this->assertStringContainsString('Delete selected notifications?', file_get_contents(app_path('Filament/Dashboard/Resources/AlertNotificationDeliveries/Tables/AlertNotificationDeliveriesTable.php')));
        Http::assertNothingSent();
    }

    private function tenantOwner(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return [$tenant, $user];
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
