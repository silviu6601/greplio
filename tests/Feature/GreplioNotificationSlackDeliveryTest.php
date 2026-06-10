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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

class GreplioNotificationSlackDeliveryTest extends FeatureTest
{
    public function test_slack_sends_webhook_when_enabled_configured_and_preference_allows(): void
    {
        Mail::fake();
        Http::fake(['hooks.slack.com/*' => Http::response(['ok' => true])]);

        [$tenant, $alert] = $this->alertFixture(message: 'Raw customer text should stay private.');
        $this->slackSetting($tenant);
        $user = $this->createUser($tenant, attributes: ['email' => 'slack@example.test']);
        $preference = app(AlertNotificationPreferenceService::class)->updatePreference($tenant, $user, AlertNotificationChannel::SLACK, GreplioAlertType::CUSTOM, true);

        app(GreplioNotificationDeliveryService::class)->deliverSlack($tenant, $alert, $user, $preference);

        Http::assertSent(function ($request): bool {
            $payload = $request->data();

            $this->assertStringNotContainsString('Raw customer text', json_encode($payload));

            return $request->url() === 'https://hooks.slack.com/services/T000/B000/secret'
                && str_contains($payload['text'], 'Operational notice');
        });
        $this->assertDatabaseHas(AlertNotificationDelivery::class, [
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::SLACK,
            'status' => AlertNotificationDeliveryStatus::SENT,
        ]);
    }

    public function test_slack_skips_when_disabled(): void
    {
        Http::preventStrayRequests();

        [$tenant, $alert] = $this->alertFixture();
        $this->slackSetting($tenant, enabled: false);
        $user = $this->createUser($tenant);
        $preference = app(AlertNotificationPreferenceService::class)->updatePreference($tenant, $user, AlertNotificationChannel::SLACK, GreplioAlertType::CUSTOM, true);

        app(GreplioNotificationDeliveryService::class)->deliverSlack($tenant, $alert, $user, $preference);

        $this->assertDeliveryReason($alert->id, AlertNotificationChannel::SLACK, 'sender_disabled');
    }

    public function test_slack_skips_when_webhook_missing(): void
    {
        Http::preventStrayRequests();

        [$tenant, $alert] = $this->alertFixture();
        $this->slackSetting($tenant, webhook: null);
        $user = $this->createUser($tenant);
        $preference = app(AlertNotificationPreferenceService::class)->updatePreference($tenant, $user, AlertNotificationChannel::SLACK, GreplioAlertType::CUSTOM, true);

        app(GreplioNotificationDeliveryService::class)->deliverSlack($tenant, $alert, $user, $preference);

        $this->assertDeliveryReason($alert->id, AlertNotificationChannel::SLACK, 'slack_not_configured');
    }

    public function test_slack_skips_when_preference_disabled(): void
    {
        Http::preventStrayRequests();

        [$tenant, $alert] = $this->alertFixture();
        $this->slackSetting($tenant);
        $user = $this->createUser($tenant);
        $preference = app(AlertNotificationPreferenceService::class)->updatePreference($tenant, $user, AlertNotificationChannel::SLACK, GreplioAlertType::CUSTOM, false);

        app(GreplioNotificationDeliveryService::class)->deliverSlack($tenant, $alert, $user, $preference);

        $this->assertDeliveryReason($alert->id, AlertNotificationChannel::SLACK, 'preference_disabled');
    }

    public function test_slack_webhook_is_encrypted_and_hidden_from_delivery_records(): void
    {
        Http::fake(['hooks.slack.com/*' => Http::response(['ok' => true])]);

        [$tenant, $alert] = $this->alertFixture();
        $setting = $this->slackSetting($tenant);
        $user = $this->createUser($tenant);
        $preference = app(AlertNotificationPreferenceService::class)->updatePreference($tenant, $user, AlertNotificationChannel::SLACK, GreplioAlertType::CUSTOM, true);

        app(GreplioNotificationDeliveryService::class)->deliverSlack($tenant, $alert, $user, $preference);

        $stored = DB::table('review_request_sending_settings')->where('id', $setting->id)->value('slack_webhook_url_encrypted');
        $delivery = AlertNotificationDelivery::query()->where('channel', AlertNotificationChannel::SLACK)->firstOrFail();

        $this->assertNotSame('https://hooks.slack.com/services/T000/B000/secret', $stored);
        $this->assertStringNotContainsString('secret', (string) $delivery->destination_snapshot);
        $this->assertStringNotContainsString('secret', json_encode($delivery->metadata));
    }

    private function alertFixture(?string $message = null): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $alert = GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'alert_type' => GreplioAlertType::CUSTOM,
            'title' => 'Operational notice',
            'message' => $message,
        ]);

        return [$tenant, $alert];
    }

    private function slackSetting($tenant, bool $enabled = true, ?string $webhook = 'https://hooks.slack.com/services/T000/B000/secret'): ReviewRequestSendingSetting
    {
        return ReviewRequestSendingSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'slack_enabled' => $enabled,
            'slack_webhook_url_encrypted' => $webhook,
        ]);
    }

    private function assertDeliveryReason(int $alertId, string $channel, string $reason): void
    {
        $delivery = AlertNotificationDelivery::query()
            ->where('greplio_alert_id', $alertId)
            ->where('channel', $channel)
            ->firstOrFail();

        $this->assertSame(AlertNotificationDeliveryStatus::SKIPPED, $delivery->status);
        $this->assertSame($reason, $delivery->metadata['reason']);
    }
}
