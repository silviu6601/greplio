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

class GreplioNotificationTeamsDeliveryTest extends FeatureTest
{
    public function test_teams_sends_webhook_when_enabled_configured_and_preference_allows(): void
    {
        Mail::fake();
        Http::fake(['example.webhook.office.com/*' => Http::response(['ok' => true])]);

        [$tenant, $alert] = $this->alertFixture(message: 'Unsafe raw review text.');
        $this->teamsSetting($tenant);
        $user = $this->createUser($tenant, attributes: ['email' => 'teams@example.test']);
        $preference = app(AlertNotificationPreferenceService::class)->updatePreference($tenant, $user, AlertNotificationChannel::TEAMS, GreplioAlertType::CUSTOM, true);

        app(GreplioNotificationDeliveryService::class)->deliverTeams($tenant, $alert, $user, $preference);

        Http::assertSent(function ($request): bool {
            $payload = $request->data();

            $this->assertStringNotContainsString('Unsafe raw review text', json_encode($payload));

            return $request->url() === 'https://example.webhook.office.com/webhookb2/secret'
                && $payload['title'] === 'Greplio: Operational notice';
        });
        $this->assertDatabaseHas(AlertNotificationDelivery::class, [
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::TEAMS,
            'status' => AlertNotificationDeliveryStatus::SENT,
        ]);
    }

    public function test_teams_skips_when_disabled(): void
    {
        Http::preventStrayRequests();

        [$tenant, $alert] = $this->alertFixture();
        $this->teamsSetting($tenant, enabled: false);
        $user = $this->createUser($tenant);
        $preference = app(AlertNotificationPreferenceService::class)->updatePreference($tenant, $user, AlertNotificationChannel::TEAMS, GreplioAlertType::CUSTOM, true);

        app(GreplioNotificationDeliveryService::class)->deliverTeams($tenant, $alert, $user, $preference);

        $this->assertDeliveryReason($alert->id, 'sender_disabled');
    }

    public function test_teams_skips_when_webhook_missing(): void
    {
        Http::preventStrayRequests();

        [$tenant, $alert] = $this->alertFixture();
        $this->teamsSetting($tenant, webhook: null);
        $user = $this->createUser($tenant);
        $preference = app(AlertNotificationPreferenceService::class)->updatePreference($tenant, $user, AlertNotificationChannel::TEAMS, GreplioAlertType::CUSTOM, true);

        app(GreplioNotificationDeliveryService::class)->deliverTeams($tenant, $alert, $user, $preference);

        $this->assertDeliveryReason($alert->id, 'teams_not_configured');
    }

    public function test_teams_skips_when_preference_disabled(): void
    {
        Http::preventStrayRequests();

        [$tenant, $alert] = $this->alertFixture();
        $this->teamsSetting($tenant);
        $user = $this->createUser($tenant);
        $preference = app(AlertNotificationPreferenceService::class)->updatePreference($tenant, $user, AlertNotificationChannel::TEAMS, GreplioAlertType::CUSTOM, false);

        app(GreplioNotificationDeliveryService::class)->deliverTeams($tenant, $alert, $user, $preference);

        $this->assertDeliveryReason($alert->id, 'preference_disabled');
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

    private function teamsSetting($tenant, bool $enabled = true, ?string $webhook = 'https://example.webhook.office.com/webhookb2/secret'): void
    {
        ReviewRequestSendingSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'teams_enabled' => $enabled,
            'teams_webhook_url_encrypted' => $webhook,
        ]);
    }

    private function assertDeliveryReason(int $alertId, string $reason): void
    {
        $delivery = AlertNotificationDelivery::query()
            ->where('greplio_alert_id', $alertId)
            ->where('channel', AlertNotificationChannel::TEAMS)
            ->firstOrFail();

        $this->assertSame(AlertNotificationDeliveryStatus::SKIPPED, $delivery->status);
        $this->assertSame($reason, $delivery->metadata['reason']);
    }
}
