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

class GreplioNotificationEmailDeliveryTest extends FeatureTest
{
    public function test_email_notification_sent_when_preference_allows_and_user_has_email(): void
    {
        Mail::fake();
        Http::preventStrayRequests();

        [$tenant, $alert] = $this->alertFixture();
        $user = $this->createUser($tenant, attributes: ['email' => 'email-delivery-manager@example.test']);
        $preference = app(AlertNotificationPreferenceService::class)->updatePreference($tenant, $user, AlertNotificationChannel::EMAIL, GreplioAlertType::CUSTOM, true);

        app(GreplioNotificationDeliveryService::class)->deliverEmail($tenant, $alert, $user, $preference);

        Mail::assertSent(GreplioNotificationMail::class);
        $this->assertDatabaseHas(AlertNotificationDelivery::class, [
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::EMAIL,
            'status' => AlertNotificationDeliveryStatus::SENT,
        ]);
    }

    public function test_email_skipped_when_preference_disabled(): void
    {
        Mail::fake();
        Http::preventStrayRequests();

        [$tenant, $alert] = $this->alertFixture();
        $user = $this->createUser($tenant, attributes: ['email' => 'email-disabled-manager@example.test']);
        $preference = app(AlertNotificationPreferenceService::class)->updatePreference($tenant, $user, AlertNotificationChannel::EMAIL, GreplioAlertType::CUSTOM, false);

        app(GreplioNotificationDeliveryService::class)->deliverEmail($tenant, $alert, $user, $preference);

        Mail::assertNothingSent();
        $delivery = AlertNotificationDelivery::query()->where('user_id', $user->id)->where('channel', AlertNotificationChannel::EMAIL)->firstOrFail();
        $this->assertSame(AlertNotificationDeliveryStatus::SKIPPED, $delivery->status);
        $this->assertSame('preference_disabled', $delivery->metadata['reason']);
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
