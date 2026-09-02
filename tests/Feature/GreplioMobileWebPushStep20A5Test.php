<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserPushSubscription;
use App\Services\Greplio\Notifications\GreplioWebPushPlatformService;
use Illuminate\Support\Facades\File;

class GreplioMobileWebPushStep20A5Test extends FeatureTest
{
    public function test_platform_states(): void
    {
        $service = app(GreplioWebPushPlatformService::class);
        $this->assertSame('desktop_supported', $service->state(['browser' => 'chrome', 'platform' => 'windows']));
        $this->assertSame('android_supported', $service->state(['browser' => 'chrome', 'platform' => 'android']));
        $this->assertSame('ios_home_screen_required', $service->state(['browser' => 'safari', 'platform' => 'iphone', 'standalone' => false]));
        $this->assertSame('ios_home_screen_supported', $service->state(['browser' => 'safari', 'platform' => 'iphone', 'standalone' => true]));
        $this->assertSame('unsupported_browser', $service->state(['capable' => false]));
        $this->assertSame('subscribed', $service->state(['subscribed' => true, 'platform' => 'android']));
    }

    public function test_one_user_three_devices_logical_delivery_semantics(): void
    {
        $user = User::factory()->create();
        $devices = ['Chrome on Windows', 'Chrome on Android', 'Safari on iPhone'];
        foreach ($devices as $label) {
            $endpoint = 'https://push.example.test/'.md5($label);
            UserPushSubscription::query()->create([
                'user_id' => $user->id,
                'endpoint' => $endpoint,
                'endpoint_hash' => hash('sha256', $endpoint),
                'p256dh' => 'a',
                'auth_secret' => 'b',
                'device_label' => $label,
            ]);
        }
        $this->assertSame(3, UserPushSubscription::query()->where('user_id', $user->id)->whereNull('revoked_at')->count());

        $mobile = UserPushSubscription::query()->where('user_id', $user->id)->where('device_label', 'Safari on iPhone')->first();
        $mobile->update(['revoked_at' => now(), 'failure_reason' => 'user_disabled']);
        $this->assertSame(2, UserPushSubscription::query()->where('user_id', $user->id)->whereNull('revoked_at')->count());
    }

    public function test_manifest_valid_and_no_tenant_hardcode(): void
    {
        $manifest = json_decode((string) File::get(public_path('manifest.webmanifest')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Greplio', $manifest['name']);
        $this->assertSame('/dashboard', $manifest['start_url']);
        $this->assertSame('standalone', $manifest['display']);
        $this->assertStringNotContainsString('49d2c5a6', json_encode($manifest));
    }

    public function test_single_service_worker_for_all_platforms(): void
    {
        $sw = (string) File::get(public_path('greplio-sw.js'));
        $this->assertStringContainsString("addEventListener('push'", $sw);
        $this->assertStringContainsString("addEventListener('notificationclick'", $sw);
        $this->assertFileDoesNotExist(public_path('greplio-mobile-sw.js'));
    }
}
