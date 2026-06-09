<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioAlertType;
use App\Models\AlertNotificationDelivery;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\AlertNotificationPreferenceService;
use App\Services\Greplio\Notifications\GreplioNotificationDeliveryService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

class GreplioNotificationSmsDeliveryTest extends FeatureTest
{
    public function test_sms_notification_sent_when_preference_allows_and_phone_is_e164(): void
    {
        Mail::fake();
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM123'], 201)]);

        [$tenant, $alert] = $this->alertFixture();
        $this->smsSetting($tenant);
        $user = $this->createUser($tenant, attributes: ['phone_number' => '+40712345678']);
        $preference = app(AlertNotificationPreferenceService::class)->updatePreference($tenant, $user, AlertNotificationChannel::SMS, GreplioAlertType::CUSTOM, true);

        app(GreplioNotificationDeliveryService::class)->deliverSms($tenant, $alert, $user, $preference);

        Http::assertSentCount(1);
        $this->assertDatabaseHas(AlertNotificationDelivery::class, [
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::SMS,
            'status' => AlertNotificationDeliveryStatus::SENT,
        ]);
    }

    public function test_sms_skipped_when_phone_missing_or_invalid(): void
    {
        Mail::fake();
        Http::preventStrayRequests();

        [$tenant, $alert] = $this->alertFixture();
        $this->smsSetting($tenant);
        $missing = $this->createUser($tenant, attributes: ['phone_number' => null]);
        $invalid = $this->createUser($tenant, attributes: ['phone_number' => '0712345678']);
        $service = app(GreplioNotificationDeliveryService::class);
        $preferences = app(AlertNotificationPreferenceService::class);

        $service->deliverSms($tenant, $alert, $missing, $preferences->updatePreference($tenant, $missing, AlertNotificationChannel::SMS, GreplioAlertType::CUSTOM, true));
        $service->deliverSms($tenant, $alert, $invalid, $preferences->updatePreference($tenant, $invalid, AlertNotificationChannel::SMS, GreplioAlertType::CUSTOM, true));

        $this->assertEqualsCanonicalizing(['missing_phone', 'invalid_phone'], AlertNotificationDelivery::query()
            ->where('greplio_alert_id', $alert->id)
            ->where('channel', AlertNotificationChannel::SMS)
            ->pluck('metadata')
            ->map(fn (array $metadata): string => $metadata['reason'])
            ->all());
    }

    public function test_sms_skipped_when_sender_not_configured(): void
    {
        Mail::fake();
        Http::preventStrayRequests();

        [$tenant, $alert] = $this->alertFixture();
        $user = $this->createUser($tenant, attributes: ['phone_number' => '+40712345678']);
        $preference = app(AlertNotificationPreferenceService::class)->updatePreference($tenant, $user, AlertNotificationChannel::SMS, GreplioAlertType::CUSTOM, true);

        app(GreplioNotificationDeliveryService::class)->deliverSms($tenant, $alert, $user, $preference);

        $delivery = AlertNotificationDelivery::query()
            ->where('greplio_alert_id', $alert->id)
            ->where('user_id', $user->id)
            ->where('channel', AlertNotificationChannel::SMS)
            ->firstOrFail();
        $this->assertSame(AlertNotificationDeliveryStatus::SKIPPED, $delivery->status);
        $this->assertSame('sender_not_configured', $delivery->metadata['reason']);
    }

    public function test_sms_failure_reason_redacts_secrets(): void
    {
        Mail::fake();
        Http::fake(['api.twilio.com/*' => Http::response('token secret-token failed', 500)]);

        [$tenant, $alert] = $this->alertFixture();
        $this->smsSetting($tenant, token: 'secret-token');
        $user = $this->createUser($tenant, attributes: ['phone_number' => '+40712345678']);
        $preference = app(AlertNotificationPreferenceService::class)->updatePreference($tenant, $user, AlertNotificationChannel::SMS, GreplioAlertType::CUSTOM, true);

        app(GreplioNotificationDeliveryService::class)->deliverSms($tenant, $alert, $user, $preference);

        $delivery = AlertNotificationDelivery::query()
            ->where('greplio_alert_id', $alert->id)
            ->where('user_id', $user->id)
            ->where('channel', AlertNotificationChannel::SMS)
            ->firstOrFail();
        $this->assertSame(AlertNotificationDeliveryStatus::FAILED, $delivery->status);
        $this->assertStringNotContainsString('secret-token', $delivery->error_message);
        $this->assertStringNotContainsString('secret-token', json_encode($delivery->metadata));
    }

    private function alertFixture(): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $alert = GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'alert_type' => GreplioAlertType::CUSTOM,
            'title' => 'Operational notice',
        ]);

        return [$tenant, $alert];
    }

    private function smsSetting($tenant, string $token = 'twilio-token'): void
    {
        ReviewRequestSendingSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'sms_enabled' => true,
            'twilio_account_sid_encrypted' => 'AC12345678901234567890123456789012',
            'twilio_auth_token_encrypted' => $token,
            'twilio_from_number' => '+12058469990',
        ]);
    }
}
