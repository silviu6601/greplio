<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\AlertNotificationDeliveryResource;
use App\Models\AlertNotificationDelivery;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\InAppNotificationService;
use Filament\Facades\Filament;

class InAppNotificationCenterTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        AlertNotificationDelivery::query()->delete();
        GreplioAlert::query()->delete();
        Location::query()->delete();
    }

    public function test_user_sees_own_tenant_in_app_deliveries(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $delivery = $this->createDelivery($tenant, $user);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $deliveryIds = AlertNotificationDeliveryResource::getEloquentQuery()->pluck('id');

        $this->assertTrue($deliveryIds->contains($delivery->id));
    }

    public function test_user_does_not_see_another_tenants_deliveries(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $user = $this->createUser($tenantA, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $tenantADelivery = $this->createDelivery($tenantA, $user);
        $tenantBDelivery = $this->createDelivery($tenantB);

        $this->actingAs($user);
        $this->setDashboardTenant($tenantA);

        $deliveryIds = AlertNotificationDeliveryResource::getEloquentQuery()->pluck('id');

        $this->assertTrue($deliveryIds->contains($tenantADelivery->id));
        $this->assertFalse($deliveryIds->contains($tenantBDelivery->id));
    }

    public function test_mark_read_sets_read_at(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $delivery = $this->createDelivery($tenant, $user);

        $updatedDelivery = app(InAppNotificationService::class)->markRead($tenant, $user, $delivery);

        $this->assertNotNull($updatedDelivery->read_at);
    }

    public function test_mark_unread_clears_read_at(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $delivery = $this->createDelivery($tenant, $user, [
            'read_at' => now(),
        ]);

        $updatedDelivery = app(InAppNotificationService::class)->markUnread($tenant, $user, $delivery);

        $this->assertNull($updatedDelivery->read_at);
    }

    public function test_dismiss_sets_dismissed_at(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $delivery = $this->createDelivery($tenant, $user);

        $updatedDelivery = app(InAppNotificationService::class)->dismiss($tenant, $user, $delivery);

        $this->assertNotNull($updatedDelivery->dismissed_at);
    }

    public function test_unread_count_only_includes_visible_unread_in_app_deliveries(): void
    {
        $tenant = $this->createTenant();
        $otherTenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $otherUser = $this->createUser($tenant);

        $this->createDelivery($tenant, $user);
        $this->createDelivery($tenant, $user, [
            'read_at' => now(),
        ]);
        $this->createDelivery($tenant, $user, [
            'dismissed_at' => now(),
        ]);
        $this->createDelivery($tenant, $otherUser);
        $this->createDelivery($otherTenant);
        $this->createDelivery($tenant, $user, [
            'channel' => AlertNotificationChannel::EMAIL,
        ]);

        $this->assertSame(1, app(InAppNotificationService::class)->unreadCount($tenant, $user));
    }

    public function test_tenant_wide_in_app_delivery_is_visible_to_permitted_tenant_users(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $delivery = $this->createDelivery($tenant);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $deliveryIds = AlertNotificationDeliveryResource::getEloquentQuery()->pluck('id');

        $this->assertTrue($deliveryIds->contains($delivery->id));
    }

    public function test_notification_center_page_is_accessible_to_permitted_user(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $this->createDelivery($tenant, $user);

        $this->actingAs($user);

        $this->get(AlertNotificationDeliveryResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee(__('Notifications'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createDelivery(Tenant $tenant, ?User $user = null, array $overrides = []): AlertNotificationDelivery
    {
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Demo Location',
        ]);
        $alert = GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'alert_type' => GreplioAlertType::CUSTOM,
            'severity' => GreplioAlertSeverity::WARNING,
            'title' => 'Demo notification',
            'message' => 'Notification body',
        ]);

        return AlertNotificationDelivery::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'user_id' => $user?->id,
            'greplio_alert_id' => $alert->id,
            'channel' => AlertNotificationChannel::IN_APP,
            'status' => AlertNotificationDeliveryStatus::SENT,
            'sent_at' => now(),
        ], $overrides));
    }

    private function setDashboardTenant(Tenant $tenant): void
    {
        Filament::setCurrentPanel(
            Filament::getPanel('dashboard'),
        );

        Filament::setTenant($tenant);
    }
}
