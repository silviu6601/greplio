<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\GreplioNotification;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages\ListAlertNotificationPreferences;
use App\Models\AlertNotificationDelivery;
use App\Models\GreplioNtfySubscription;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class GreplioNtfyUiStep20BTest extends GreplioNtfyStep20BTestCase
{
    public function test_notification_preferences_renders_mobile_app_section_without_credentials(): void
    {
        [$tenant, $user] = $this->tenantUser('ui-page@example.test');
        $row = $this->provisionUser($user);
        $this->enableNtfy($tenant, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListAlertNotificationPreferences::class)
            ->assertSee('Mobile app notifications')
            ->assertSee('ntfy app')
            ->assertDontSee($row->topic)
            ->assertDontSee($row->ntfy_username)
            ->assertDontSee('tk_testpublisher');
    }

    public function test_delivery_history_channel_uses_customer_safe_mobile_app_label(): void
    {
        $options = AlertNotificationChannel::options();

        $this->assertSame('Mobile App', $options[AlertNotificationChannel::NTFY]);
        $this->assertStringNotContainsString('ntfy', strtolower((string) $options[AlertNotificationChannel::NTFY]));
    }

    public function test_state_endpoint_exposes_no_topic_or_credential(): void
    {
        [$tenant, $user] = $this->tenantUser('state-safe@example.test');
        $row = $this->provisionUser($user);
        $this->actingAsDashboardUser($user, $tenant);

        $response = $this->get(route('ntfy.state', ['tenant' => $tenant->uuid]))->assertOk()->json();

        $this->assertTrue($response['connected']);
        $this->assertStringNotContainsString($row->topic, json_encode($response));
        $this->assertStringNotContainsString($row->ntfy_username, json_encode($response));
        $this->assertArrayNotHasKey('credentials', $response);
    }

    public function test_disconnect_reset_actions_keep_delivery_history(): void
    {
        Http::fake(['*' => Http::response([], 200)]);
        [$tenant, $user] = $this->tenantUser('history@example.test');
        $this->provisionUser($user);
        $this->enableNtfy($tenant, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);
        $this->actingAsDashboardUser($user, $tenant);

        $this->post(route('ntfy.test', ['tenant' => $tenant->uuid]))->assertOk();
        $before = AlertNotificationDelivery::query()
            ->where('tenant_id', $tenant->id)
            ->where('channel', AlertNotificationChannel::NTFY)
            ->count();

        $this->post(route('ntfy.disconnect', ['tenant' => $tenant->uuid]))->assertOk();

        $after = AlertNotificationDelivery::query()
            ->where('tenant_id', $tenant->id)
            ->where('channel', AlertNotificationChannel::NTFY)
            ->count();
        $this->assertSame($before, $after);
        $this->assertNull(GreplioNtfySubscription::query()->where('user_id', $user->id)->active()->first());
    }
}
