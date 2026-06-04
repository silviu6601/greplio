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
use Illuminate\Support\Facades\Http;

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

        $this->assertNull($delivery);
        $this->assertSame(0, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->count());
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
}
