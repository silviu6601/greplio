<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioAlertType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\AlertNotificationDeliveryResource;
use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\Pages\ListAlertNotificationDeliveries;
use App\Models\AlertNotificationDelivery;
use App\Models\AlertNotificationPreference;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\ReviewRequestSendingSetting;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

class GreplioNotificationDeliveryAuditTest extends FeatureTest
{
    public function test_admin_can_view_tenant_delivery_audit(): void
    {
        [$tenant, $location, $admin] = $this->tenantLocationUser('audit-admin@example.test');
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);
        $email = $this->delivery($tenant, $location, $admin, AlertNotificationChannel::EMAIL);
        $sms = $this->delivery($tenant, $location, $admin, AlertNotificationChannel::SMS);

        $this->actingAsDashboardUser($admin, $tenant);

        $this->assertEqualsCanonicalizing([$email->id, $sms->id], AlertNotificationDeliveryResource::getEloquentQuery()->pluck('id')->all());
    }

    public function test_restricted_manager_only_sees_accessible_location_delivery_records(): void
    {
        [$tenant, $location, $manager] = $this->tenantLocationUser('restricted-audit@example.test', [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $otherLocation = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $manager->id,
        ]);
        $visible = $this->delivery($tenant, $location, $manager, AlertNotificationChannel::EMAIL);
        $hidden = $this->delivery($tenant, $otherLocation, $manager, AlertNotificationChannel::EMAIL);

        $this->actingAsDashboardUser($manager, $tenant);

        $this->assertSame([$visible->id], AlertNotificationDeliveryResource::getEloquentQuery()->pluck('id')->all());
        $this->assertNotContains($hidden->id, AlertNotificationDeliveryResource::getEloquentQuery()->pluck('id')->all());
    }

    public function test_filters_work_for_event_type_channel_and_status(): void
    {
        [$tenant, $location, $admin] = $this->tenantLocationUser('filter-audit@example.test');
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);
        $match = $this->delivery($tenant, $location, $admin, AlertNotificationChannel::EMAIL, AlertNotificationDeliveryStatus::FAILED, GreplioAlertType::TASK_OVERDUE, [
            'alert_title' => 'Matching failed email',
        ]);
        $this->delivery($tenant, $location, $admin, AlertNotificationChannel::SMS, AlertNotificationDeliveryStatus::SENT, GreplioAlertType::RISKY_REVIEW_DETECTED, [
            'alert_title' => 'Hidden sms delivery',
        ]);

        $this->actingAsDashboardUser($admin, $tenant);

        Livewire::test(ListAlertNotificationDeliveries::class)
            ->filterTable('channel', AlertNotificationChannel::EMAIL)
            ->filterTable('status', AlertNotificationDeliveryStatus::FAILED)
            ->filterTable('alert_type', GreplioAlertType::TASK_OVERDUE)
            ->assertSee((string) $match->alert->title)
            ->assertDontSee('Hidden sms delivery');
    }

    public function test_skipped_and_failed_reasons_display_safely(): void
    {
        [$tenant, $location, $admin] = $this->tenantLocationUser('reason-audit@example.test');
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);
        $this->delivery($tenant, $location, $admin, AlertNotificationChannel::SMS, AlertNotificationDeliveryStatus::SKIPPED, GreplioAlertType::TASK_OVERDUE, [
            'metadata' => ['reason' => 'invalid_phone'],
        ]);
        $this->delivery($tenant, $location, $admin, AlertNotificationChannel::SMS, AlertNotificationDeliveryStatus::FAILED, GreplioAlertType::TASK_OVERDUE, [
            'error_message' => 'Twilio failed [redacted]',
        ]);

        $this->actingAsDashboardUser($admin, $tenant);

        Livewire::test(ListAlertNotificationDeliveries::class)
            ->assertSee('invalid_phone')
            ->assertSee('Twilio failed [redacted]');
    }

    public function test_retry_failed_delivery_is_admin_only_and_uses_fakes(): void
    {
        Mail::fake();
        Http::preventStrayRequests();

        [$tenant, $location, $admin] = $this->tenantLocationUser('retry-admin@example.test');
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);
        $failed = $this->delivery($tenant, $location, $admin, AlertNotificationChannel::EMAIL, AlertNotificationDeliveryStatus::FAILED, GreplioAlertType::TASK_OVERDUE);
        AlertNotificationPreference::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $admin->id,
            'channel' => AlertNotificationChannel::EMAIL,
            'alert_type' => GreplioAlertType::TASK_OVERDUE,
            'enabled' => true,
        ]);

        $this->actingAsDashboardUser($admin, $tenant);

        Livewire::test(ListAlertNotificationDeliveries::class)
            ->callTableAction('retry', $failed);

        Mail::assertSentCount(1);
        $this->assertSame(1, AlertNotificationDelivery::query()
            ->where('greplio_alert_id', $failed->greplio_alert_id)
            ->where('channel', AlertNotificationChannel::EMAIL)
            ->where('status', AlertNotificationDeliveryStatus::SENT)
            ->count());
    }

    public function test_retry_failed_slack_delivery_is_admin_only_and_uses_fakes(): void
    {
        Http::fake(['hooks.slack.com/*' => Http::response(['ok' => true])]);

        [$tenant, $location, $admin] = $this->tenantLocationUser('retry-slack-admin@example.test');
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);
        $failed = $this->delivery($tenant, $location, $admin, AlertNotificationChannel::SLACK, AlertNotificationDeliveryStatus::FAILED, GreplioAlertType::TASK_OVERDUE);
        ReviewRequestSendingSetting::query()->where('tenant_id', $tenant->id)->update([
            'slack_enabled' => true,
            'slack_webhook_url_encrypted' => encrypt('https://hooks.slack.com/services/T000/B000/secret'),
        ]);
        AlertNotificationPreference::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $admin->id,
            'channel' => AlertNotificationChannel::SLACK,
            'alert_type' => GreplioAlertType::TASK_OVERDUE,
            'enabled' => true,
        ]);

        $this->actingAsDashboardUser($admin, $tenant);

        Livewire::test(ListAlertNotificationDeliveries::class)
            ->callTableAction('retry', $failed);

        Http::assertSentCount(1);
        $this->assertSame(1, AlertNotificationDelivery::query()
            ->where('greplio_alert_id', $failed->greplio_alert_id)
            ->where('channel', AlertNotificationChannel::SLACK)
            ->where('status', AlertNotificationDeliveryStatus::SENT)
            ->count());
    }

    public function test_retry_failed_teams_delivery_is_admin_only_and_uses_fakes(): void
    {
        Http::fake(['example.webhook.office.com/*' => Http::response(['ok' => true])]);

        [$tenant, $location, $admin] = $this->tenantLocationUser('retry-teams-admin@example.test');
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);
        $failed = $this->delivery($tenant, $location, $admin, AlertNotificationChannel::TEAMS, AlertNotificationDeliveryStatus::FAILED, GreplioAlertType::TASK_OVERDUE);
        ReviewRequestSendingSetting::query()->where('tenant_id', $tenant->id)->update([
            'teams_enabled' => true,
            'teams_webhook_url_encrypted' => encrypt('https://example.webhook.office.com/webhookb2/secret'),
        ]);
        AlertNotificationPreference::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $admin->id,
            'channel' => AlertNotificationChannel::TEAMS,
            'alert_type' => GreplioAlertType::TASK_OVERDUE,
            'enabled' => true,
        ]);

        $this->actingAsDashboardUser($admin, $tenant);

        Livewire::test(ListAlertNotificationDeliveries::class)
            ->callTableAction('retry', $failed);

        Http::assertSentCount(1);
        $this->assertSame(1, AlertNotificationDelivery::query()
            ->where('greplio_alert_id', $failed->greplio_alert_id)
            ->where('channel', AlertNotificationChannel::TEAMS)
            ->where('status', AlertNotificationDeliveryStatus::SENT)
            ->count());
    }

    public function test_retry_failed_delivery_is_hidden_for_non_admin(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser('retry-user@example.test', [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
        ]);
        $failed = $this->delivery($tenant, $location, $user, AlertNotificationChannel::EMAIL, AlertNotificationDeliveryStatus::FAILED);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListAlertNotificationDeliveries::class)
            ->assertTableActionHidden('retry', $failed);
    }

    private function tenantLocationUser(string $email, array $permissions = []): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->createUser($tenant, $permissions, ['email' => $email]);

        ReviewRequestSendingSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'email_enabled' => true,
            'smtp_host' => 'smtp.example.test',
            'smtp_port' => 587,
            'smtp_username' => 'smtp-user',
            'smtp_password_encrypted' => 'smtp-password-secret',
            'from_email' => 'reviews@example.test',
        ]);

        return [$tenant, $location, $user];
    }

    private function delivery($tenant, Location $location, $user, string $channel, string $status = AlertNotificationDeliveryStatus::SENT, string $alertType = GreplioAlertType::TASK_OVERDUE, array $deliveryData = []): AlertNotificationDelivery
    {
        $alert = GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'alert_type' => $alertType,
            'title' => $deliveryData['alert_title'] ?? str($alertType)->headline()->toString(),
        ]);
        unset($deliveryData['alert_title']);

        return AlertNotificationDelivery::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'greplio_alert_id' => $alert->id,
            'user_id' => $user->id,
            'channel' => $channel,
            'status' => $status,
        ], $deliveryData));
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
