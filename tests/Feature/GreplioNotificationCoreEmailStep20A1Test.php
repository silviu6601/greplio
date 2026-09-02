<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioNotification;
use App\Constants\TenancyPermissionConstants;
use App\Dto\GreplioNotificationEvent;
use App\Jobs\Greplio\GreplioEmailNotificationJob;
use App\Mail\Greplio\UserNotificationMail;
use App\Models\AlertNotificationDelivery;
use App\Models\AlertNotificationPreference;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Notifications\GreplioNotificationCoreService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

class GreplioNotificationCoreEmailStep20A1Test extends FeatureTest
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

    private function event(Tenant $tenant, ?int $userId = null, array $overrides = []): GreplioNotificationEvent
    {
        return new GreplioNotificationEvent(
            eventType: 'review_risk_high',
            category: GreplioNotification::CATEGORY_REPUTATION_RISK,
            severity: GreplioNotification::SEVERITY_CRITICAL,
            tenantId: (int) $tenant->id,
            locationId: null,
            title: 'New reputation risk needs attention',
            message: 'A high-priority review risk was detected.',
            actionUrl: 'https://dev.greplio.com/dashboard/'.$tenant->uuid.'/reviews',
            dedupeKey: (string) ($overrides['dedupe_key'] ?? ('review-risk-'.$tenant->id.'-42')),
            occurredAt: now(),
            metadata: $overrides,
            recipientUserId: $userId,
        );
    }

    public function test_canonical_event_and_explicit_recipient_dispatch_queues_email(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $event = $this->event($tenant, (int) $admin->id);

        $result = app(GreplioNotificationCoreService::class)->dispatch($event)[0];

        $this->assertSame(AlertNotificationChannel::EMAIL, $result['channel']);
        $this->assertSame(AlertNotificationDeliveryStatus::PENDING, $result['status']);
        $delivery = AlertNotificationDelivery::query()->find($result['delivery_id']);
        $this->assertSame($event->dedupeKey, $delivery->metadata['dedupe_key']);
        $this->assertSame('review_risk_high', $delivery->metadata['event_type']);
        Mail::assertSent(UserNotificationMail::class);
    }

    public function test_operations_owner_and_tenant_admin_recipient_kinds(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $owner = $this->adminFor($tenant);
        $tenant->update(['operations_default_owner_user_id' => $owner->id]);

        $core = app(GreplioNotificationCoreService::class);
        $opsEvent = $this->event($tenant, null, ['recipient_kind' => GreplioNotification::RECIPIENT_OPERATIONS_OWNER]);
        $adminEvent = $this->event($tenant, null, ['recipient_kind' => GreplioNotification::RECIPIENT_TENANT_ADMIN]);

        $this->assertSame([(int) $owner->id], array_map(fn (User $u): int => (int) $u->id, $core->recipients($tenant, $opsEvent)));
        $this->assertSame([(int) $admin->id], array_map(fn (User $u): int => (int) $u->id, $core->recipients($tenant, $adminEvent)));
    }

    public function test_unauthorized_user_excluded_and_no_delivery(): void
    {
        $tenant = $this->createTenant();
        $outside = User::factory()->create();

        $result = app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, (int) $outside->id));

        $this->assertSame([], $result);
        $this->assertSame(0, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->count());
        Mail::assertNothingQueued();
    }

    public function test_preference_email_disabled_skips_and_user_override_enables(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        AlertNotificationPreference::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => null,
            'channel' => AlertNotificationChannel::EMAIL,
            'alert_type' => GreplioNotification::CATEGORY_REPUTATION_RISK,
            'enabled' => false,
        ]);
        $event = $this->event($tenant, (int) $admin->id);

        $result = app(GreplioNotificationCoreService::class)->dispatch($event)[0];
        $this->assertSame(AlertNotificationDeliveryStatus::SKIPPED, $result['status']);
        $this->assertSame(GreplioNotification::FAILURE_CHANNEL_DISABLED, $result['failure_category']);

        AlertNotificationPreference::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $admin->id,
            'channel' => AlertNotificationChannel::EMAIL,
            'alert_type' => GreplioNotification::CATEGORY_REPUTATION_RISK,
            'enabled' => true,
        ]);
        $second = app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, (int) $admin->id, ['dedupe_key' => 'review-risk-'.$tenant->id.'-43']));
        $this->assertSame(AlertNotificationDeliveryStatus::PENDING, $second[0]['status']);
    }

    public function test_duplicate_event_suppressed(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $core = app(GreplioNotificationCoreService::class);
        $event = $this->event($tenant, (int) $admin->id);

        $core->dispatch($event);
        $second = $core->dispatch($event)[0];

        $this->assertTrue($second['deduped']);
        $this->assertSame(1, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::EMAIL)->count());
    }

    public function test_access_revoked_before_job_execution_skips(): void
    {
        Queue::fake();
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $event = $this->event($tenant, (int) $admin->id);
        $result = app(GreplioNotificationCoreService::class)->dispatch($event)[0];
        $deliveryId = (int) $result['delivery_id'];

        DB::table('tenant_user')->where('tenant_id', $tenant->id)->where('user_id', $admin->id)->delete();
        (new GreplioEmailNotificationJob($tenant->id, (int) $admin->id, $deliveryId))->handle(app(GreplioNotificationCoreService::class));
        $delivery = AlertNotificationDelivery::query()->find($deliveryId);
        $this->assertSame(AlertNotificationDeliveryStatus::SKIPPED, $delivery->status);
        $this->assertSame(GreplioNotification::FAILURE_RECIPIENT_NOT_AUTHORIZED, $delivery->metadata['failure_category']);
        Mail::assertNothingSent();
        Queue::assertPushed(GreplioEmailNotificationJob::class);
    }

    public function test_job_accepts_email_and_marks_sent(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $result = app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, (int) $admin->id))[0];

        (new GreplioEmailNotificationJob($tenant->id, (int) $admin->id, (int) $result['delivery_id']))->handle(app(GreplioNotificationCoreService::class));

        $delivery = AlertNotificationDelivery::query()->find($result['delivery_id']);
        $this->assertSame(AlertNotificationDeliveryStatus::SENT, $delivery->status);
        Mail::assertSent(UserNotificationMail::class);
    }

    public function test_scale_bounded_recipient_resolution_no_cross_tenant(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $adminA = $this->adminFor($tenantA);
        $this->adminFor($tenantB);
        for ($i = 0; $i < 20; $i++) {
            Location::factory()->create(['tenant_id' => $tenantA->id]);
        }

        $queries = 0;
        DB::listen(function ($query) use (&$queries): void {
            $queries++;
        });
        $core = app(GreplioNotificationCoreService::class);
        $recipientsA = $core->recipients($tenantA, $this->event($tenantA, null, ['recipient_kind' => GreplioNotification::RECIPIENT_TENANT_ADMIN]));
        $used = $queries;

        $this->assertSame([(int) $adminA->id], array_map(fn (User $u): int => (int) $u->id, $recipientsA));
        $this->assertLessThan(60, $used);
        $this->assertSame([], $core->recipients($tenantB, $this->event($tenantB, (int) $adminA->id)));
    }
}
