<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioNotification;
use App\Constants\TenancyPermissionConstants;
use App\Dto\GreplioNotificationEvent;
use App\Jobs\Greplio\GreplioWebPushNotificationJob;
use App\Models\AlertNotificationDelivery;
use App\Models\AlertNotificationPreference;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserPushSubscription;
use App\Services\Greplio\Notifications\GreplioNotificationCoreService;
use App\Services\Greplio\Notifications\GreplioWebPushService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class GreplioNativeWebPushStep20A2Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config()->set('services.greplio.web_push.public_key', 'public-key');
        config()->set('services.greplio.web_push.private_key', 'private-key');
    }

    private function adminFor(Tenant $tenant): User
    {
        $user = User::factory()->create();
        $tenant->users()->attach($user);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function event(Tenant $tenant, User $user): GreplioNotificationEvent
    {
        return new GreplioNotificationEvent(
            eventType: 'test_push',
            category: GreplioNotification::CATEGORY_SYSTEM_ACCOUNT,
            severity: GreplioNotification::SEVERITY_INFORMATIONAL,
            tenantId: (int) $tenant->id,
            locationId: null,
            title: 'Greplio browser notifications are working.',
            message: 'Test push notification.',
            actionUrl: '/dashboard/'.$tenant->uuid,
            dedupeKey: 'test-push-'.$tenant->id.'-'.$user->id,
            occurredAt: now(),
            recipientUserId: (int) $user->id,
        );
    }

    private function enablePush(Tenant $tenant, User $user, string $category, bool $enabled = true): void
    {
        AlertNotificationPreference::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::WEB_PUSH,
            'alert_type' => $category,
            'enabled' => $enabled,
        ]);
    }

    public function test_subscription_encrypted_and_endpoint_deduped(): void
    {
        $user = User::factory()->create();
        $endpoint = 'https://push.example.test/ep-1';
        $row = UserPushSubscription::query()->create([
            'user_id' => $user->id,
            'endpoint' => $endpoint,
            'endpoint_hash' => hash('sha256', $endpoint),
            'p256dh' => 'aGVsbG8=',
            'auth_secret' => 'c2VjcmV0',
        ]);
        $fresh = UserPushSubscription::query()->find($row->id);

        $this->assertSame($endpoint, $fresh->endpoint);
        $raw = DB::table('user_push_subscriptions')->where('id', $row->id)->value('endpoint');
        $this->assertStringNotContainsString('push.example.test', (string) $raw);

        $second = UserPushSubscription::query()->firstOrCreate([
            'user_id' => $user->id,
            'endpoint_hash' => hash('sha256', $endpoint),
        ], ['endpoint' => $endpoint, 'p256dh' => 'x', 'auth_secret' => 'y']);
        $this->assertSame($row->id, $second->id);
    }

    public function test_multiple_devices_and_unsubscribe_preserves_others(): void
    {
        $user = User::factory()->create();
        foreach (['https://push.example.test/a', 'https://push.example.test/b'] as $endpoint) {
            UserPushSubscription::query()->create([
                'user_id' => $user->id,
                'endpoint' => $endpoint,
                'endpoint_hash' => hash('sha256', $endpoint),
                'p256dh' => 'a',
                'auth_secret' => 'b',
                'device_label' => 'Chrome on Linux',
            ]);
        }

        $a = UserPushSubscription::query()->where('user_id', $user->id)->first();
        $a->update(['revoked_at' => now(), 'failure_reason' => 'user_disabled']);

        $this->assertSame(1, UserPushSubscription::query()->where('user_id', $user->id)->whereNull('revoked_at')->count());
    }

    public function test_push_disabled_preference_skips_and_email_independent(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        UserPushSubscription::factory()->create(['user_id' => $admin->id]);
        $this->enablePush($tenant, $admin, GreplioNotification::CATEGORY_SYSTEM_ACCOUNT, false);

        $result = app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $admin))[0];

        $this->assertArrayNotHasKey('web_push_delivery_id', $result);
        $this->assertSame(1, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::EMAIL)->count());
        $this->assertSame(0, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::WEB_PUSH)->count());
    }

    public function test_push_enabled_creates_logical_delivery_and_accepted(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        UserPushSubscription::factory()->create(['user_id' => $admin->id]);
        $this->enablePush($tenant, $admin, GreplioNotification::CATEGORY_SYSTEM_ACCOUNT);

        $fake = new class extends GreplioWebPushService
        {
            public function vapidReady(): bool
            {
                return true;
            }

            public function send(array $payloads): array
            {
                return ['accepted' => count($payloads), 'failed' => 0, 'revoked' => 0];
            }
        };
        app()->instance(GreplioWebPushService::class, $fake);

        $result = app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $admin))[0];
        $pushId = $result['web_push_delivery_id'];
        (new GreplioWebPushNotificationJob((int) $pushId))->handle($fake);

        $delivery = AlertNotificationDelivery::query()->find($pushId);
        $this->assertSame(AlertNotificationChannel::WEB_PUSH, $delivery->channel);
        $this->assertSame(AlertNotificationDeliveryStatus::SENT, $delivery->status);
        $this->assertSame(1, $delivery->metadata['push_result']['accepted']);
    }

    public function test_no_active_subscription_skips_push(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $this->enablePush($tenant, $admin, GreplioNotification::CATEGORY_SYSTEM_ACCOUNT);

        $result = app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $admin))[0];

        $this->assertArrayNotHasKey('web_push_delivery_id', $result);
    }
}
