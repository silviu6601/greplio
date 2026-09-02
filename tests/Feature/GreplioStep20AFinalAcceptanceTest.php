<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\GreplioNotification;
use App\Constants\TenancyPermissionConstants;
use App\Dto\GreplioNotificationEvent;
use App\Models\AlertNotificationDelivery;
use App\Models\Location;
use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Notifications\ClientTwilioConnectionService;
use App\Services\Greplio\Notifications\GreplioNotificationCoreService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

class GreplioStep20AFinalAcceptanceTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Queue::fake();
    }

    private function connect(Tenant $tenant, string $sid): void
    {
        ReviewRequestSendingSetting::query()->create([
            'tenant_id' => $tenant->id,
            'use_tenant_twilio_credentials' => true,
            'twilio_account_sid_encrypted' => encrypt($sid),
            'twilio_auth_token_encrypted' => encrypt('token-'.$sid),
            'sms_from_number' => '+12025550123',
        ]);
    }

    private function event(Tenant $tenant, User $user, string $key): GreplioNotificationEvent
    {
        return new GreplioNotificationEvent(
            eventType: 'acceptance',
            category: GreplioNotification::CATEGORY_REPUTATION_RISK,
            severity: GreplioNotification::SEVERITY_IMPORTANT,
            tenantId: (int) $tenant->id,
            locationId: null,
            title: 'Acceptance notification',
            message: 'Acceptance message.',
            actionUrl: '/dashboard/'.$tenant->uuid,
            dedupeKey: $key,
            occurredAt: now(),
            recipientUserId: (int) $user->id,
        );
    }

    public function test_twenty_client_isolation(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $tenant = $this->createTenant();
            $this->connect($tenant, 'ACclient'.($i + 1));
        }
        $tenants = Tenant::query()->latest('id')->limit(20)->get();
        foreach ($tenants as $index => $tenant) {
            $sid = app(ClientTwilioConnectionService::class)->resolveForTenant($tenant)['sid'];
            $this->assertSame('ACclient'.(20 - $index), $sid);
        }
    }

    public function test_100_location_500_user_fixture(): void
    {
        $tenant = $this->createTenant();
        $admin = User::factory()->create();
        $tenant->users()->attach($admin);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);
        for ($i = 0; $i < 100; $i++) {
            Location::factory()->create(['tenant_id' => $tenant->id]);
        }
        $users = User::factory()->count(500)->create();
        $tenant->users()->attach($users->pluck('id')->all());

        $this->assertSame(100, Location::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(501, $tenant->users()->count()); // 1 admin + 500 fixture users
        $result = app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $admin, 'scale-1'));
        $this->assertNotEmpty($result);
        $this->assertSame(1, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::EMAIL)->count());
    }

    public function test_30_day_persistent_condition_no_spam(): void
    {
        $tenant = $this->createTenant();
        $admin = User::factory()->create();
        $tenant->users()->attach($admin);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);
        $core = app(GreplioNotificationCoreService::class);
        for ($day = 0; $day < 30; $day++) {
            $core->dispatch($this->event($tenant, $admin, 'persistent-condition'));
        }
        $this->assertSame(1, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::EMAIL)->count());

        $core->dispatch($this->event($tenant, $admin, 'recurrence-after-resolve'));
        $this->assertSame(2, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::EMAIL)->count());
    }
}
