<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioAlertType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages\CreateAlertNotificationPreference;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages\ListAlertNotificationPreferences;
use App\Models\AlertNotificationDelivery;
use App\Models\AlertNotificationPreference;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\AlertNotificationPreferenceService;
use App\Services\Greplio\Notifications\GreplioNotificationDeliveryService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

class GreplioNotificationPreferencesUxTest extends FeatureTest
{
    public function test_user_can_view_and_update_own_preferences(): void
    {
        [$tenant, $user] = $this->tenantUser('own-preferences@example.test');

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListAlertNotificationPreferences::class)
            ->assertSee('Notifications');

        Livewire::test(CreateAlertNotificationPreference::class)
            ->fillForm([
                'channel' => AlertNotificationChannel::EMAIL,
                'alert_type' => GreplioAlertType::TASK_OVERDUE,
                'enabled' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas(AlertNotificationPreference::class, [
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::EMAIL,
            'alert_type' => GreplioAlertType::TASK_OVERDUE,
            'enabled' => true,
        ]);
    }

    public function test_user_cannot_edit_another_tenant_user_preferences(): void
    {
        [$tenant, $user] = $this->tenantUser('scoped-user@example.test');
        [$foreignTenant, $foreignUser] = $this->tenantUser('foreign-pref@example.test');
        AlertNotificationPreference::factory()->create([
            'tenant_id' => $foreignTenant->id,
            'user_id' => $foreignUser->id,
            'channel' => AlertNotificationChannel::SMS,
            'alert_type' => GreplioAlertType::TASK_OVERDUE,
            'enabled' => true,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $this->assertTrue(AlertNotificationPreferenceResource::getEloquentQuery()->pluck('id')->isEmpty());
    }

    public function test_admin_can_edit_tenant_member_preferences(): void
    {
        [$tenant, $admin] = $this->tenantUser('admin-pref@example.test');
        $member = $this->createUser($tenant, attributes: ['email' => 'member-pref@example.test']);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $this->actingAsDashboardUser($admin, $tenant);

        Livewire::test(CreateAlertNotificationPreference::class)
            ->fillForm([
                'user_id' => $member->id,
                'channel' => AlertNotificationChannel::SMS,
                'alert_type' => GreplioAlertType::TASK_ASSIGNED,
                'enabled' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas(AlertNotificationPreference::class, [
            'tenant_id' => $tenant->id,
            'user_id' => $member->id,
            'channel' => AlertNotificationChannel::SMS,
            'alert_type' => GreplioAlertType::TASK_ASSIGNED,
            'enabled' => true,
        ]);
    }

    public function test_missing_preference_displays_default_and_reset_removes_override(): void
    {
        [$tenant, $user] = $this->tenantUser('defaults-pref@example.test');
        $preference = app(AlertNotificationPreferenceService::class)->updatePreference(
            $tenant,
            $user,
            AlertNotificationChannel::IN_APP,
            GreplioAlertType::TASK_OVERDUE,
            false,
        );

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(CreateAlertNotificationPreference::class)
            ->fillForm([
                'channel' => AlertNotificationChannel::IN_APP,
                'alert_type' => GreplioAlertType::TASK_ASSIGNED,
            ])
            /* Step 37B — the raw default/readiness plumbing is gone from the customer form. */
            ->assertSee('Notification')
            ->assertDontSee('Enabled by default')
            ->assertDontSee('Metadata')
            ->assertDontSee('Key')
            ->assertDontSee('Optional destination override')
            ->assertDontSee('receives_alerts');

        Livewire::test(ListAlertNotificationPreferences::class)
            ->callTableAction('reset', $preference);

        $this->assertModelMissing($preference);
    }

    public function test_channel_list_is_plain_language_and_never_exposes_secrets(): void
    {
        [$tenant, $user] = $this->tenantUser('readiness-pref@example.test', '+40712345678');
        ReviewRequestSendingSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'email_enabled' => true,
            'sms_enabled' => true,
            'slack_enabled' => true,
            'slack_webhook_url_encrypted' => 'https://hooks.slack.com/services/T000/B000/secret',
            'teams_enabled' => true,
            'teams_webhook_url_encrypted' => 'https://example.webhook.office.com/webhookb2/secret',
            'smtp_host' => 'smtp.example.test',
            'smtp_port' => 587,
            'smtp_username' => 'smtp-user-secret',
            'smtp_password_encrypted' => 'smtp-password-secret',
            'from_email' => 'reviews@example.test',
            'twilio_account_sid_encrypted' => 'ACsecretsecretsecretsecretsecretsecr',
            'twilio_auth_token_encrypted' => 'twilio-token-secret',
            'twilio_from_number' => '+12058469990',
        ]);
        AlertNotificationPreference::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::SMS,
            'alert_type' => GreplioAlertType::TASK_OVERDUE,
            'enabled' => true,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(CreateAlertNotificationPreference::class)
            /* No delivery-readiness plumbing and no raw routing flags in the customer form. */
            ->assertDontSee('SMS configured')
            ->assertDontSee('User phone')
            ->assertDontSee('Location routing')
            ->assertDontSee('smtp-password-secret')
            ->assertDontSee('twilio-token-secret')
            ->assertDontSee('hooks.slack.com')
            ->assertDontSee('webhook.office.com');

        Livewire::test(ListAlertNotificationPreferences::class)
            ->assertSee('Delivery channels')
            ->assertSee('In-app')
            ->assertSee('Email')
            ->assertSee('Slack')
            ->assertSee('Teams')
            ->assertSee('Connected')
            ->assertDontSee('hooks.slack.com')
            ->assertDontSee('smtp-password-secret');
    }

    public function test_normal_user_cannot_select_disabled_webhook_channels(): void
    {
        [$tenant, $user] = $this->tenantUser('disabled-webhook-pref@example.test');

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(CreateAlertNotificationPreference::class)
            ->fillForm([
                'channel' => AlertNotificationChannel::SLACK,
                'alert_type' => GreplioAlertType::TASK_OVERDUE,
                'enabled' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['channel']);
    }

    public function test_invalid_phone_number_is_never_rendered(): void
    {
        [$tenant, $user] = $this->tenantUser('invalid-phone-pref@example.test', '0712345678');
        AlertNotificationPreference::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::SMS,
            'alert_type' => GreplioAlertType::TASK_OVERDUE,
            'enabled' => true,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        /* Step 37B — the numeric plumbing is gone; the number is never rendered either. */
        Livewire::test(ListAlertNotificationPreferences::class)
            ->assertSee('Notifications')
            ->assertDontSee('User phone invalid')
            ->assertDontSee('0712345678');
    }

    public function test_delivery_service_respects_updated_preference(): void
    {
        Mail::fake();
        Http::preventStrayRequests();

        [$tenant, $user] = $this->tenantUser('delivery-pref@example.test');
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $alert = GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'alert_type' => GreplioAlertType::TASK_OVERDUE,
        ]);
        $preference = app(AlertNotificationPreferenceService::class)->updatePreference(
            $tenant,
            $user,
            AlertNotificationChannel::EMAIL,
            GreplioAlertType::TASK_OVERDUE,
            false,
        );

        app(GreplioNotificationDeliveryService::class)->deliverEmail($tenant, $alert, $user, $preference);

        Mail::assertNothingSent();
        $this->assertDatabaseHas(AlertNotificationDelivery::class, [
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::EMAIL,
            'status' => AlertNotificationDeliveryStatus::SKIPPED,
        ]);
    }

    private function tenantUser(string $email, ?string $phone = null): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, attributes: array_filter([
            'email' => $email,
            'phone_number' => $phone,
        ]));

        return [$tenant, $user];
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
