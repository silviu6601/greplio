<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioNotification;
use App\Constants\TenancyPermissionConstants;
use App\Dto\GreplioNotificationEvent;
use App\Jobs\Greplio\GreplioTeamSmsNotificationJob;
use App\Models\AlertNotificationDelivery;
use App\Models\AlertNotificationPreference;
use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Notifications\ClientTwilioConnectionService;
use App\Services\Greplio\Notifications\GreplioNotificationCoreService;
use App\Services\Greplio\Notifications\GreplioTeamSmsService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

class GreplioSharedClientTwilioStep20A3Test extends FeatureTest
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

    private function connectTwilio(Tenant $tenant, string $sid = 'ACclientA'): ReviewRequestSendingSetting
    {
        return ReviewRequestSendingSetting::query()->create([
            'tenant_id' => $tenant->id,
            'use_tenant_twilio_credentials' => true,
            'twilio_account_sid_encrypted' => encrypt($sid),
            'twilio_auth_token_encrypted' => encrypt('token-'.$sid),
            'sms_from_number' => '+12025550123',
        ]);
    }

    private function enableSms(Tenant $tenant, User $user, string $category): void
    {
        AlertNotificationPreference::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::SMS,
            'alert_type' => $category,
            'enabled' => true,
        ]);
    }

    private function event(Tenant $tenant, User $user): GreplioNotificationEvent
    {
        return new GreplioNotificationEvent(
            eventType: 'ops_overdue',
            category: GreplioNotification::CATEGORY_OPERATIONS,
            severity: GreplioNotification::SEVERITY_IMPORTANT,
            tenantId: (int) $tenant->id,
            locationId: null,
            title: 'Task overdue',
            message: 'An assigned staff task is overdue.',
            actionUrl: '/dashboard/'.$tenant->uuid.'/reputation-tasks',
            dedupeKey: 'sms-ops-'.$tenant->id.'-'.$user->id,
            occurredAt: now(),
            recipientUserId: (int) $user->id,
        );
    }

    public function test_shared_connection_resolved_from_existing_review_request_setting(): void
    {
        $tenant = $this->createTenant();
        $setting = $this->connectTwilio($tenant);
        $connection = app(ClientTwilioConnectionService::class)->resolveForTenant($tenant);

        $this->assertTrue($connection['available']);
        $this->assertSame((int) $setting->id, $connection['setting_id']);
        $this->assertSame('ACclientA', $connection['sid']);
    }

    public function test_platform_fallback_never_used_for_team_sms(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $this->enableSms($tenant, $admin, GreplioNotification::CATEGORY_OPERATIONS);
        $admin->forceFill(['phone_e164' => '+40700000000'])->save();

        $result = app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $admin))[0];

        $this->assertArrayNotHasKey('sms_delivery_id', $result);
    }

    public function test_sms_dispatches_only_when_preference_phone_and_client_twilio_ready(): void
    {
        Queue::fake();
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $this->connectTwilio($tenant, 'ACclientA');
        $this->enableSms($tenant, $admin, GreplioNotification::CATEGORY_OPERATIONS);
        $admin->forceFill(['phone_e164' => '+40700000000'])->save();

        $result = app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $admin))[0];

        $this->assertArrayHasKey('sms_delivery_id', $result);
        $delivery = AlertNotificationDelivery::query()->find($result['sms_delivery_id']);
        $this->assertSame(AlertNotificationChannel::SMS, $delivery->channel);
        $this->assertSame('+40700000000', $delivery->destination_snapshot);
    }

    public function test_team_sms_job_uses_client_credentials_and_accepts(): void
    {
        Queue::fake();
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $this->connectTwilio($tenant, 'ACclientA');
        $this->enableSms($tenant, $admin, GreplioNotification::CATEGORY_OPERATIONS);
        $admin->forceFill(['phone_e164' => '+40700000000'])->save();
        $result = app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $admin))[0];
        $deliveryId = (int) $result['sms_delivery_id'];

        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM123'], 201)]);
        (new GreplioTeamSmsNotificationJob($deliveryId))->handle(app(GreplioNotificationCoreService::class), app(GreplioTeamSmsService::class));

        $delivery = AlertNotificationDelivery::query()->find($deliveryId);
        $this->assertSame(AlertNotificationDeliveryStatus::SENT, $delivery->status, (string) ($delivery->error_message ?? $delivery->metadata['failure_category'] ?? ''));
        $this->assertSame('SM123', $delivery->metadata['provider_message_id']);
        $this->assertNotEmpty(Http::recorded());
    }

    public function test_cross_client_isolation(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $this->connectTwilio($tenantA, 'ACclientA');
        $this->connectTwilio($tenantB, 'ACclientB');

        $a = app(ClientTwilioConnectionService::class)->resolveForTenant($tenantA);
        $b = app(ClientTwilioConnectionService::class)->resolveForTenant($tenantB);
        $this->assertSame('ACclientA', $a['sid']);
        $this->assertSame('ACclientB', $b['sid']);
    }

    public function test_safety_cap_blocks_beyond_hourly_ceiling(): void
    {
        config()->set('services.greplio.sms.max_team_sms_per_hour', 2);
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $this->connectTwilio($tenant, 'ACclientA');
        $this->enableSms($tenant, $admin, GreplioNotification::CATEGORY_OPERATIONS);
        $admin->forceFill(['phone_e164' => '+40700000000'])->save();
        for ($i = 0; $i < 2; $i++) {
            AlertNotificationDelivery::query()->create([
                'tenant_id' => $tenant->id,
                'user_id' => $admin->id,
                'channel' => AlertNotificationChannel::SMS,
                'status' => 'sent',
            ]);
        }

        $this->assertFalse(app(GreplioNotificationCoreService::class)->smsCapAvailable($tenant));
    }
}
