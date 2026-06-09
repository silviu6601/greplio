<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioAlertType;
use App\Mail\Greplio\GreplioNotificationMail;
use App\Models\AlertNotificationDelivery;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Services\Greplio\AlertNotificationPreferenceService;
use App\Services\Greplio\Notifications\GreplioNotificationDeliveryService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

class GreplioNotificationDeliveryServiceTest extends FeatureTest
{
    public function test_dedupes_recipients_before_delivery(): void
    {
        Mail::fake();
        Http::preventStrayRequests();

        [$tenant, $alert] = $this->alertFixture();
        $user = $this->createUser($tenant, attributes: ['email' => 'ops@example.test']);
        app(AlertNotificationPreferenceService::class)->updatePreference($tenant, $user, AlertNotificationChannel::EMAIL, GreplioAlertType::CUSTOM, true);

        app(GreplioNotificationDeliveryService::class)->deliverToRecipients(
            $tenant,
            collect([$user, $user]),
            GreplioAlertType::CUSTOM,
            ['alert' => $alert],
        );

        Mail::assertSent(GreplioNotificationMail::class, 1);
        $this->assertSame(1, AlertNotificationDelivery::query()
            ->where('user_id', $user->id)
            ->where('channel', AlertNotificationChannel::EMAIL)
            ->where('status', AlertNotificationDeliveryStatus::SENT)
            ->count());
    }

    public function test_blocked_and_cross_tenant_users_are_skipped(): void
    {
        Mail::fake();
        Http::preventStrayRequests();

        [$tenant, $alert] = $this->alertFixture();
        $blocked = $this->createUser($tenant, attributes: ['email' => 'blocked@example.test', 'is_blocked' => true]);
        $foreign = $this->createUser(attributes: ['email' => 'foreign-delivery@example.test']);

        app(AlertNotificationPreferenceService::class)->updatePreference($tenant, $blocked, AlertNotificationChannel::EMAIL, GreplioAlertType::CUSTOM, true);

        $service = app(GreplioNotificationDeliveryService::class);
        $service->deliverEmail($tenant, $alert, $blocked, app(AlertNotificationPreferenceService::class)->effectivePreference($tenant, $blocked, AlertNotificationChannel::EMAIL, GreplioAlertType::CUSTOM));
        $service->deliverEmail($tenant, $alert, $foreign, app(AlertNotificationPreferenceService::class)->updatePreference($tenant, null, AlertNotificationChannel::EMAIL, GreplioAlertType::CUSTOM, true, 'fallback@example.test'));

        Mail::assertNothingSent();
        $this->assertSame(2, AlertNotificationDelivery::query()
            ->where('channel', AlertNotificationChannel::EMAIL)
            ->where('status', AlertNotificationDeliveryStatus::SKIPPED)
            ->whereJsonContains('metadata->reason', 'blocked_user')
            ->count());
    }

    public function test_delivery_metadata_does_not_store_raw_alert_message(): void
    {
        Mail::fake();
        Http::preventStrayRequests();

        [$tenant, $alert] = $this->alertFixture();
        $alert->update(['message' => 'Customer private text should not be copied.']);
        $user = $this->createUser($tenant, attributes: ['email' => 'metadata-safe@example.test']);
        app(AlertNotificationPreferenceService::class)->updatePreference($tenant, $user, AlertNotificationChannel::EMAIL, GreplioAlertType::CUSTOM, true);

        app(GreplioNotificationDeliveryService::class)->deliverEmail(
            $tenant,
            $alert->refresh(),
            $user,
            app(AlertNotificationPreferenceService::class)->effectivePreference($tenant, $user, AlertNotificationChannel::EMAIL, GreplioAlertType::CUSTOM),
        );

        $metadata = AlertNotificationDelivery::query()
            ->where('user_id', $user->id)
            ->where('channel', AlertNotificationChannel::EMAIL)
            ->firstOrFail()
            ->metadata;

        $this->assertArrayNotHasKey('alert_message', $metadata);
        $this->assertStringNotContainsString('Customer private text', json_encode($metadata));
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
}
