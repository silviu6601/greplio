<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioNotification;
use App\Constants\TenancyPermissionConstants;
use App\Dto\GreplioNotificationEvent;
use App\Models\AlertNotificationDelivery;
use App\Models\AlertNotificationPreference;
use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserPushSubscription;
use App\Services\Greplio\Notifications\GreplioNotificationCoreService;
use App\Services\Greplio\Notifications\GreplioNotificationPolicyService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

class GreplioMultiChannelStep20A4Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
    }

    private function adminFor(Tenant $tenant): User
    {
        $user = User::factory()->create();
        $tenant->users()->attach($user);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function connectTwilio(Tenant $tenant): void
    {
        ReviewRequestSendingSetting::query()->create([
            'tenant_id' => $tenant->id,
            'use_tenant_twilio_credentials' => true,
            'twilio_account_sid_encrypted' => encrypt('ACclientA'),
            'twilio_auth_token_encrypted' => encrypt('token'),
            'sms_from_number' => '+12025550123',
        ]);
    }

    private function setPref(Tenant $tenant, User $user, string $channel, string $category, bool $enabled): void
    {
        AlertNotificationPreference::query()->updateOrCreate(
            ['tenant_id' => $tenant->id, 'user_id' => $user->id, 'channel' => $channel, 'alert_type' => $category],
            ['enabled' => $enabled],
        );
    }

    private function event(Tenant $tenant, User $user, string $category = GreplioNotification::CATEGORY_REPUTATION_RISK, string $severity = GreplioNotification::SEVERITY_IMPORTANT, string $key = 'e'): GreplioNotificationEvent
    {
        return new GreplioNotificationEvent(
            eventType: 'integration_event',
            category: $category,
            severity: $severity,
            tenantId: (int) $tenant->id,
            locationId: null,
            title: 'Test notification',
            message: 'Test message.',
            actionUrl: '/dashboard/'.$tenant->uuid,
            dedupeKey: $key.'-'.$tenant->id.'-'.$user->id,
            occurredAt: now(),
            recipientUserId: (int) $user->id,
        );
    }

    public function test_policy_matrix_defaults(): void
    {
        $policy = app(GreplioNotificationPolicyService::class);
        $this->assertTrue($policy->emailDefault(GreplioNotification::CATEGORY_REPUTATION_RISK));
        $this->assertTrue($policy->emailDefault(GreplioNotification::CATEGORY_REPORTS));
        $this->assertFalse($policy->pushDefault(GreplioNotification::CATEGORY_REPORTS));
        $this->assertFalse($policy->smsDefault());
    }

    public function test_quiet_hours_block_normal_sms_but_allow_critical(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-02 23:00:00', 'UTC'));
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $this->connectTwilio($tenant);
        $admin->forceFill(['phone_e164' => '+40700000000'])->save();
        $this->setPref($tenant, $admin, AlertNotificationChannel::SMS, GreplioNotification::CATEGORY_OPERATIONS, true);

        Queue::fake();
        $normal = app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $admin, GreplioNotification::CATEGORY_OPERATIONS, GreplioNotification::SEVERITY_NORMAL))[0];
        $this->assertArrayNotHasKey('sms_delivery_id', $normal);

        $critical = app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $admin, GreplioNotification::CATEGORY_OPERATIONS, GreplioNotification::SEVERITY_CRITICAL, 'critical'))[0];
        $this->assertArrayHasKey('sms_delivery_id', $critical);
        Carbon::setTestNow();
    }

    public function test_email_and_push_only_combination(): void
    {
        Queue::fake();
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        UserPushSubscription::factory()->create(['user_id' => $admin->id]);
        $this->setPref($tenant, $admin, AlertNotificationChannel::WEB_PUSH, GreplioNotification::CATEGORY_REPUTATION_RISK, true);

        $result = app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $admin))[0];

        $this->assertArrayHasKey('delivery_id', $result);
        $this->assertArrayHasKey('web_push_delivery_id', $result);
        $this->assertArrayNotHasKey('sms_delivery_id', $result);
    }

    public function test_all_disabled_sends_nothing(): void
    {
        Queue::fake();
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $this->setPref($tenant, $admin, AlertNotificationChannel::EMAIL, GreplioNotification::CATEGORY_REPUTATION_RISK, false);
        $this->setPref($tenant, $admin, AlertNotificationChannel::WEB_PUSH, GreplioNotification::CATEGORY_REPUTATION_RISK, false);
        $this->setPref($tenant, $admin, AlertNotificationChannel::SMS, GreplioNotification::CATEGORY_REPUTATION_RISK, false);

        $result = app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $admin));

        $this->assertSame(1, count($result));
        $this->assertSame(AlertNotificationDeliveryStatus::SKIPPED, $result[0]['status']);
        $this->assertSame(1, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::EMAIL)->count());
        $this->assertSame(0, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::WEB_PUSH)->count());
        $this->assertSame(0, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::SMS)->count());
    }

    public function test_per_channel_dedupe_and_legitimate_recurrence(): void
    {
        Queue::fake();
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        UserPushSubscription::factory()->create(['user_id' => $admin->id]);
        $this->setPref($tenant, $admin, AlertNotificationChannel::WEB_PUSH, GreplioNotification::CATEGORY_REPUTATION_RISK, true);
        $core = app(GreplioNotificationCoreService::class);

        $core->dispatch($this->event($tenant, $admin));
        $replay = $core->dispatch($this->event($tenant, $admin));
        $this->assertTrue($replay[0]['deduped']);
        $this->assertSame(1, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::WEB_PUSH)->count());

        $recur = $core->dispatch($this->event($tenant, $admin, key: 'new-recurrence'));
        $this->assertArrayHasKey('web_push_delivery_id', $recur[0]);
    }
}
