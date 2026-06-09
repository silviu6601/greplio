<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioAlertType;
use App\Models\AlertNotificationDelivery;
use App\Models\AlertNotificationPreference;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Services\Greplio\AlertNotificationDispatcherService;
use App\Services\Greplio\AlertNotificationPreferenceService;
use App\Services\Greplio\GreplioAlertService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

class AlertNotificationPreferenceServiceTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        AlertNotificationDelivery::query()->delete();
        AlertNotificationPreference::query()->delete();
        GreplioAlert::query()->delete();
        Location::query()->delete();

        Http::preventStrayRequests();
        Mail::fake();
    }

    public function test_in_app_is_enabled_by_default(): void
    {
        $tenant = $this->createTenant();
        $alert = GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'alert_type' => GreplioAlertType::NEW_REVIEW_DETECTED,
        ]);

        $this->assertTrue(app(AlertNotificationPreferenceService::class)->shouldNotify(
            $tenant,
            null,
            $alert,
            AlertNotificationChannel::IN_APP,
        ));
    }

    public function test_external_channels_are_disabled_by_default(): void
    {
        $tenant = $this->createTenant();
        $alert = GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'alert_type' => GreplioAlertType::NEW_REVIEW_DETECTED,
        ]);
        $service = app(AlertNotificationPreferenceService::class);

        foreach ([
            AlertNotificationChannel::EMAIL,
            AlertNotificationChannel::TELEGRAM,
            AlertNotificationChannel::WHATSAPP,
            AlertNotificationChannel::SMS,
            AlertNotificationChannel::SLACK,
            AlertNotificationChannel::WEB_PUSH,
        ] as $channel) {
            $this->assertFalse($service->shouldNotify($tenant, null, $alert, $channel), $channel.' should be disabled by default.');
        }
    }

    public function test_user_specific_preference_overrides_tenant_default(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $alert = GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'alert_type' => GreplioAlertType::RISKY_REVIEW_DETECTED,
        ]);
        $service = app(AlertNotificationPreferenceService::class);

        $service->updatePreference($tenant, null, AlertNotificationChannel::EMAIL, $alert->alert_type, false);
        $service->updatePreference($tenant, $user, AlertNotificationChannel::EMAIL, $alert->alert_type, true, 'ops@example.test');

        $this->assertFalse($service->shouldNotify($tenant, null, $alert, AlertNotificationChannel::EMAIL));
        $this->assertTrue($service->shouldNotify($tenant, $user, $alert, AlertNotificationChannel::EMAIL));
    }

    public function test_disabled_alert_type_does_not_create_external_delivery(): void
    {
        $tenant = $this->createTenant();
        $alert = GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'alert_type' => GreplioAlertType::REVIEW_SYNC_FAILED,
        ]);

        $delivery = app(AlertNotificationDispatcherService::class)->dispatchAlertToChannel(
            $tenant,
            $alert,
            AlertNotificationChannel::EMAIL,
        );

        $this->assertNotNull($delivery);
        $this->assertSame(AlertNotificationDeliveryStatus::SKIPPED, $delivery->status);
        $this->assertSame('preference_disabled', $delivery->metadata['reason']);
    }

    public function test_enabled_in_app_creates_delivery_record(): void
    {
        $tenant = $this->createTenant();
        $alert = GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'alert_type' => GreplioAlertType::NEW_REVIEW_DETECTED,
        ]);

        $delivery = app(AlertNotificationDispatcherService::class)->dispatchAlertToChannel(
            $tenant,
            $alert,
            AlertNotificationChannel::IN_APP,
        );

        $this->assertNotNull($delivery);
        $this->assertSame(AlertNotificationDeliveryStatus::SENT, $delivery->status);
        $this->assertSame(AlertNotificationChannel::IN_APP, $delivery->channel);
        $this->assertNotNull($delivery->sent_at);
    }

    public function test_new_alert_creates_in_app_delivery(): void
    {
        $location = $this->location();

        $alert = app(GreplioAlertService::class)->createCustomAlert(
            $location->tenant,
            $location,
            'new-alert-delivery',
            'New alert delivery',
            'A delivery should be recorded.',
        );

        $delivery = AlertNotificationDelivery::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('greplio_alert_id', $alert->id)
            ->where('channel', AlertNotificationChannel::IN_APP)
            ->first();

        $this->assertNotNull($delivery);
        $this->assertSame(AlertNotificationDeliveryStatus::SENT, $delivery->status);
        $this->assertSame($alert->alert_type, $delivery->metadata['alert_type']);
        $this->assertSame($alert->title, $delivery->metadata['alert_title']);
        $this->assertSame($alert->message, $delivery->metadata['alert_message']);
        $this->assertSame($location->id, $delivery->metadata['location_id']);
    }

    public function test_duplicate_alert_does_not_create_duplicate_delivery(): void
    {
        $location = $this->location();
        $service = app(GreplioAlertService::class);

        $alert = $service->createCustomAlert($location->tenant, $location, 'duplicate-delivery', 'Duplicate');
        $service->createCustomAlert($location->tenant, $location, 'duplicate-delivery', 'Duplicate again');

        $this->assertSame(1, GreplioAlert::query()->where('alert_key', 'custom:duplicate-delivery')->count());
        $this->assertSame(1, AlertNotificationDelivery::query()
            ->where('greplio_alert_id', $alert->id)
            ->where('channel', AlertNotificationChannel::IN_APP)
            ->count());
    }

    public function test_disabled_in_app_preference_prevents_delivery(): void
    {
        $location = $this->location();

        app(AlertNotificationPreferenceService::class)->updatePreference(
            $location->tenant,
            null,
            AlertNotificationChannel::IN_APP,
            GreplioAlertType::CUSTOM,
            false,
        );

        app(GreplioAlertService::class)->createCustomAlert($location->tenant, $location, 'disabled-in-app', 'Disabled in-app');

        $this->assertSame(0, AlertNotificationDelivery::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('channel', AlertNotificationChannel::IN_APP)
            ->count());
    }

    public function test_enabled_email_preference_creates_pending_fake_delivery_without_sending(): void
    {
        $location = $this->location();

        app(AlertNotificationPreferenceService::class)->updatePreference(
            $location->tenant,
            null,
            AlertNotificationChannel::EMAIL,
            GreplioAlertType::CUSTOM,
            true,
            'ops@example.test',
        );

        $alert = app(GreplioAlertService::class)->createCustomAlert($location->tenant, $location, 'enabled-email', 'Email alert');
        $delivery = AlertNotificationDelivery::query()
            ->where('greplio_alert_id', $alert->id)
            ->where('channel', AlertNotificationChannel::EMAIL)
            ->first();

        $this->assertNotNull($delivery);
        $this->assertSame(AlertNotificationDeliveryStatus::SENT, $delivery->status);
        $this->assertSame('mail', $delivery->metadata['driver']);
        Http::assertNothingSent();
    }

    public function test_user_specific_override_is_respected_when_dispatching_for_user(): void
    {
        $location = $this->location();
        $user = $this->createUser($location->tenant);
        $alert = app(GreplioAlertService::class)->createCustomAlert($location->tenant, $location, 'user-override', 'User override');

        app(AlertNotificationPreferenceService::class)->updatePreference(
            $location->tenant,
            null,
            AlertNotificationChannel::EMAIL,
            GreplioAlertType::CUSTOM,
            false,
        );
        app(AlertNotificationPreferenceService::class)->updatePreference(
            $location->tenant,
            $user,
            AlertNotificationChannel::EMAIL,
            GreplioAlertType::CUSTOM,
            true,
            'user@example.test',
        );

        app(AlertNotificationDispatcherService::class)->dispatchAlertToChannel(
            $location->tenant,
            $alert,
            AlertNotificationChannel::EMAIL,
            $user,
        );

        $this->assertSame(1, AlertNotificationDelivery::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('user_id', $user->id)
            ->where('channel', AlertNotificationChannel::EMAIL)
            ->where('status', AlertNotificationDeliveryStatus::SENT)
            ->count());
    }

    public function test_custom_webhook_preference_can_be_stored_without_leaking_destination(): void
    {
        $tenant = $this->createTenant();
        $destination = 'https://hooks.example.test/services/secret-token-123';

        $preference = app(AlertNotificationPreferenceService::class)->updatePreference(
            $tenant,
            null,
            AlertNotificationChannel::CUSTOM_WEBHOOK,
            GreplioAlertType::CUSTOM,
            true,
            $destination,
            [
                'webhook_token' => 'secret-token-123',
            ],
        );

        $safePayload = app(AlertNotificationPreferenceService::class)->safePreferencePayload($preference);

        $this->assertSame($destination, $preference->destination);
        $this->assertStringNotContainsString('secret-token-123', $safePayload['destination']);
        $this->assertSame('[redacted]', $safePayload['metadata']['webhook_token']);
    }

    public function test_tenant_isolation(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $alertA = GreplioAlert::factory()->create([
            'tenant_id' => $tenantA->id,
            'alert_type' => GreplioAlertType::CUSTOM,
        ]);
        $alertB = GreplioAlert::factory()->create([
            'tenant_id' => $tenantB->id,
            'alert_type' => GreplioAlertType::CUSTOM,
        ]);

        app(AlertNotificationDispatcherService::class)->dispatchAlertToChannel($tenantA, $alertA, AlertNotificationChannel::IN_APP);
        app(AlertNotificationDispatcherService::class)->dispatchAlertToChannel($tenantB, $alertB, AlertNotificationChannel::IN_APP);

        $this->assertSame(1, AlertNotificationDelivery::query()->where('tenant_id', $tenantA->id)->count());
        $this->assertSame(1, AlertNotificationDelivery::query()->where('tenant_id', $tenantB->id)->count());
    }

    public function test_destinations_and_secrets_are_not_leaked_in_errors(): void
    {
        config()->set('services.fake_notifications.webhook_token', 'service-secret-token');

        $tenant = $this->createTenant();
        $alert = GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'alert_type' => GreplioAlertType::CUSTOM,
        ]);
        $destination = 'https://hooks.example.test/services/private-token';

        $delivery = app(AlertNotificationDispatcherService::class)->failedDelivery(
            $alert,
            null,
            AlertNotificationChannel::CUSTOM_WEBHOOK,
            'Failed sending to '.$destination.' with service-secret-token',
            $destination,
        );

        $this->assertSame(AlertNotificationDeliveryStatus::FAILED, $delivery->status);
        $this->assertStringNotContainsString('private-token', $delivery->destination_snapshot);
        $this->assertStringNotContainsString($destination, $delivery->error_message);
        $this->assertStringNotContainsString('service-secret-token', $delivery->error_message);
        $this->assertStringContainsString('[redacted]', $delivery->error_message);
    }

    public function test_create_default_in_app_preferences_creates_rows_for_all_alert_types(): void
    {
        $tenant = $this->createTenant();

        app(AlertNotificationPreferenceService::class)->createDefaultInAppPreferences($tenant);

        $this->assertSame(count(GreplioAlertType::TYPES), AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->where('channel', AlertNotificationChannel::IN_APP)
            ->where('enabled', true)
            ->count());
    }

    private function location(): Location
    {
        return Location::factory()->create([
            'tenant_id' => $this->createTenant()->id,
        ]);
    }
}
