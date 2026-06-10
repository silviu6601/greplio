<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioAlertType;
use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\AlertNotificationDeliveryResource;
use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\Pages\ListAlertNotificationDeliveries;
use App\Models\AlertNotificationDelivery;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\Review;
use App\Services\Greplio\InAppNotificationService;
use Filament\Facades\Filament;
use Livewire\Livewire;

class GreplioNotificationInboxTest extends FeatureTest
{
    public function test_normal_user_sees_own_in_app_notifications_only(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser('inbox-user@example.test');
        $other = $this->createUser($tenant, attributes: ['email' => 'other-inbox@example.test']);
        $own = $this->delivery($tenant, $location, $user, AlertNotificationChannel::IN_APP);
        $otherDelivery = $this->delivery($tenant, $location, $other, AlertNotificationChannel::IN_APP);
        $this->delivery($tenant, $location, $user, AlertNotificationChannel::EMAIL);

        $this->actingAsDashboardUser($user, $tenant);

        $this->assertSame([$own->id], AlertNotificationDeliveryResource::getEloquentQuery()->pluck('id')->all());
        $this->assertNotContains($otherDelivery->id, AlertNotificationDeliveryResource::getEloquentQuery()->pluck('id')->all());
    }

    public function test_cross_tenant_delivery_records_are_blocked(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser('tenant-inbox@example.test');
        [$otherTenant, $otherLocation, $otherUser] = $this->tenantLocationUser('foreign-inbox@example.test');
        $this->delivery($otherTenant, $otherLocation, $otherUser, AlertNotificationChannel::IN_APP);

        $this->actingAsDashboardUser($user, $tenant);

        $this->assertTrue(AlertNotificationDeliveryResource::getEloquentQuery()->pluck('id')->isEmpty());
    }

    public function test_mark_as_read_and_mark_all_read_are_tenant_user_scoped(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser('read-inbox@example.test');
        $other = $this->createUser($tenant, attributes: ['email' => 'other-read-inbox@example.test']);
        $delivery = $this->delivery($tenant, $location, $user, AlertNotificationChannel::IN_APP);
        $second = $this->delivery($tenant, $location, $user, AlertNotificationChannel::IN_APP);
        $otherDelivery = $this->delivery($tenant, $location, $other, AlertNotificationChannel::IN_APP);

        app(InAppNotificationService::class)->markRead($tenant, $user, $delivery);
        app(InAppNotificationService::class)->markAllRead($tenant, $user);

        $this->assertNotNull($delivery->refresh()->read_at);
        $this->assertNotNull($second->refresh()->read_at);
        $this->assertNull($otherDelivery->refresh()->read_at);
    }

    public function test_inbox_page_shows_safe_notification_summary(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser('summary-inbox@example.test');
        $this->delivery($tenant, $location, $user, AlertNotificationChannel::IN_APP, [
            'title' => 'Reputation task reminder',
            'message' => 'Open Greplio to review.',
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListAlertNotificationDeliveries::class)
            ->assertSee('Reputation task reminder')
            ->assertSee('In App')
            ->assertSee('Sent');
    }

    public function test_deleted_related_record_shows_unavailable_and_no_open_action(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser('deleted-related-inbox@example.test');
        $review = Review::factory()->create(['location_id' => $location->id]);
        $delivery = $this->delivery($tenant, $location, $user, AlertNotificationChannel::IN_APP, [
            'metadata' => [
                'related_type' => 'review',
                'related_id' => $review->id,
            ],
        ]);
        $review->delete();

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListAlertNotificationDeliveries::class)
            ->assertSee('Unavailable')
            ->assertTableActionHidden('openRelated', $delivery);
    }

    private function tenantLocationUser(string $email): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->createUser($tenant, attributes: ['email' => $email]);

        return [$tenant, $location, $user];
    }

    private function delivery($tenant, Location $location, $user, string $channel, array $alertData = []): AlertNotificationDelivery
    {
        $alert = GreplioAlert::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'alert_type' => GreplioAlertType::TASK_OVERDUE,
            'title' => 'Task overdue',
        ], $alertData));

        return AlertNotificationDelivery::factory()->create([
            'tenant_id' => $tenant->id,
            'greplio_alert_id' => $alert->id,
            'user_id' => $user->id,
            'channel' => $channel,
            'status' => AlertNotificationDeliveryStatus::SENT,
        ]);
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
