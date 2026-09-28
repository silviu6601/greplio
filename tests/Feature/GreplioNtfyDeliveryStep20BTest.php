<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioNotification;
use App\Jobs\Greplio\GreplioEmailNotificationJob;
use App\Jobs\Greplio\GreplioNtfyNotificationJob;
use App\Jobs\Greplio\GreplioWebPushNotificationJob;
use App\Models\AlertNotificationDelivery;
use App\Models\AlertNotificationPreference;
use App\Models\GreplioAlert;
use App\Models\GreplioNtfySubscription;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserPushSubscription;
use App\Services\Greplio\Notifications\GreplioNotificationCoreService;
use App\Services\Greplio\Ntfy\GreplioNtfyProvisioningService;
use App\Services\Greplio\Ntfy\GreplioNtfyPublisher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\HttpException;

class GreplioNtfyDeliveryStep20BTest extends GreplioNtfyStep20BTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_core_reuses_canonical_event_and_queues_one_logical_delivery(): void
    {
        Queue::fake();

        [$tenant, $user] = $this->tenantUser('core-reuse@example.test');
        $this->provisionUser($user);
        $this->enableNtfy($tenant, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);

        $result = app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $user))[0];

        $this->assertArrayHasKey('ntfy_delivery_id', $result);
        $delivery = AlertNotificationDelivery::query()->find($result['ntfy_delivery_id']);
        $this->assertSame(AlertNotificationChannel::NTFY, $delivery->channel);
        $this->assertSame(AlertNotificationDeliveryStatus::PENDING, $delivery->status);
        $this->assertSame('reputation_risk', $delivery->metadata['category']);

        Queue::assertPushed(GreplioNtfyNotificationJob::class, fn (GreplioNtfyNotificationJob $job): bool => $job->deliveryId === (int) $delivery->id);
        $this->assertSame(1, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::NTFY)->count());
    }

    public function test_accepted_publish_marks_sent_and_updates_subscription(): void
    {
        Http::fake(['*' => Http::response(['id' => 'test-message-id'], 200)]);
        [$tenant, $user] = $this->tenantUser('accepted@example.test');
        $row = $this->provisionUser($user);
        $this->enableNtfy($tenant, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);

        $result = app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $user))[0];
        $delivery = AlertNotificationDelivery::query()->find($result['ntfy_delivery_id']);

        $this->assertSame(AlertNotificationDeliveryStatus::SENT, $delivery->status);
        $this->assertNotNull($delivery->sent_at);
        $row->refresh();
        $this->assertNotNull($row->last_success_at);
    }

    public function test_transient_failures_retry_bounded_without_duplicate_row(): void
    {
        [$tenant, $user] = $this->tenantUser('transient@example.test');
        $this->provisionUser($user);
        $this->enableNtfy($tenant, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);

        $delivery = $this->createDelivery($tenant, $user);
        Http::fakeSequence()->pushStatus(500)->pushStatus(500)->pushStatus(500);
        app(GreplioNtfyNotificationJob::class, ['deliveryId' => $delivery->id])->handle(app(GreplioNtfyPublisher::class), app(GreplioNotificationCoreService::class));
        app(GreplioNtfyNotificationJob::class, ['deliveryId' => $delivery->id])->handle(app(GreplioNtfyPublisher::class), app(GreplioNotificationCoreService::class));
        app(GreplioNtfyNotificationJob::class, ['deliveryId' => $delivery->id])->handle(app(GreplioNtfyPublisher::class), app(GreplioNotificationCoreService::class));

        $delivery->refresh();
        $this->assertSame(AlertNotificationDeliveryStatus::FAILED, $delivery->status);
        $this->assertSame(2, (int) ($delivery->metadata['retry_count'] ?? 0));
        $this->assertSame(GreplioNotification::FAILURE_NTFY_UNAVAILABLE, $delivery->metadata['failure_category']);
        $this->assertSame(1, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::NTFY)->count());
    }

    public function test_retry_recovers_without_duplicate(): void
    {
        [$tenant, $user] = $this->tenantUser('recover@example.test');
        $this->provisionUser($user);
        $this->enableNtfy($tenant, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);

        $delivery = $this->createDelivery($tenant, $user);
        $job = fn (): GreplioNtfyNotificationJob => app(GreplioNtfyNotificationJob::class, ['deliveryId' => $delivery->id]);
        Http::fakeSequence()->pushStatus(500)->pushStatus(500)->pushStatus(200);
        $job()->handle(app(GreplioNtfyPublisher::class), app(GreplioNotificationCoreService::class));
        $job()->handle(app(GreplioNtfyPublisher::class), app(GreplioNotificationCoreService::class));
        $job()->handle(app(GreplioNtfyPublisher::class), app(GreplioNotificationCoreService::class));

        $delivery->refresh();
        $this->assertSame(AlertNotificationDeliveryStatus::SENT, $delivery->status);
        $this->assertSame(1, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::NTFY)->count());
    }

    public function test_auth_and_topic_access_failures_are_permanent(): void
    {
        [$tenant, $user] = $this->tenantUser('permanent@example.test');
        $this->provisionUser($user);
        $this->enableNtfy($tenant, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);

        Http::fakeSequence()->pushStatus(403)->pushStatus(404);
        $delivery = $this->createDelivery($tenant, $user);
        app(GreplioNtfyNotificationJob::class, ['deliveryId' => $delivery->id])->handle(app(GreplioNtfyPublisher::class), app(GreplioNotificationCoreService::class));
        $delivery->refresh();
        $this->assertSame(AlertNotificationDeliveryStatus::FAILED, $delivery->status);
        $this->assertSame(GreplioNotification::FAILURE_NTFY_AUTH, $delivery->metadata['failure_category']);
        $this->assertSame(0, (int) ($delivery->metadata['retry_count'] ?? 0));

        $delivery2 = $this->createDelivery($tenant, $user, 'second');
        app(GreplioNtfyNotificationJob::class, ['deliveryId' => $delivery2->id])->handle(app(GreplioNtfyPublisher::class), app(GreplioNotificationCoreService::class));
        $delivery2->refresh();
        $this->assertSame(AlertNotificationDeliveryStatus::FAILED, $delivery2->status);
        $this->assertSame(GreplioNotification::FAILURE_NTFY_TOPIC_ACCESS, $delivery2->metadata['failure_category']);
    }

    public function test_mobile_default_off_and_setup_creates_category_preferences_without_touching_others(): void
    {
        [$tenant, $user] = $this->tenantUser('defaults@example.test');
        $this->assertFalse(app(GreplioNotificationCoreService::class)->ntfyAllowed($tenant, $user, GreplioNotification::CATEGORY_REPUTATION_RISK));

        $this->actingAsDashboardUser($user, $tenant);
        $this->post(route('ntfy.setup', ['tenant' => $tenant->uuid]))
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->assertTrue(app(GreplioNotificationCoreService::class)->ntfyAllowed($tenant, $user, GreplioNotification::CATEGORY_REPUTATION_RISK));
        $this->assertTrue(app(GreplioNotificationCoreService::class)->ntfyAllowed($tenant, $user, GreplioNotification::CATEGORY_HUMAN_APPROVAL));
        $this->assertTrue(app(GreplioNotificationCoreService::class)->ntfyAllowed($tenant, $user, GreplioNotification::CATEGORY_CONNECTION_SETUP));
        $this->assertFalse(app(GreplioNotificationCoreService::class)->ntfyAllowed($tenant, $user, GreplioNotification::CATEGORY_REPORTS));
        // Step 37C — system-account events are delivered under the canonical
        // Operations category, which is on by default, so the legacy
        // system-account key now follows it.
        $this->assertTrue(app(GreplioNotificationCoreService::class)->ntfyAllowed($tenant, $user, GreplioNotification::CATEGORY_SYSTEM_ACCOUNT));

        $this->assertSame(0, AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->whereIn('channel', [AlertNotificationChannel::EMAIL, AlertNotificationChannel::WEB_PUSH, AlertNotificationChannel::SMS])
            ->count());
    }

    public function test_disabled_category_stops_ntfy_but_email_continues(): void
    {
        Http::fake(['*' => Http::response([], 200)]);
        [$tenant, $user] = $this->tenantUser('disabled-category@example.test');
        $this->provisionUser($user);
        $this->enableNtfy($tenant, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);

        app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $user));
        $this->assertSame(1, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::NTFY)->count());

        AlertNotificationPreference::query()->updateOrCreate([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::NTFY,
            'alert_type' => GreplioNotification::CATEGORY_REPUTATION_RISK,
        ], ['enabled' => false]);

        app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $user, ['dedupe_key' => 'risk-2']));
        $this->assertSame(1, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::NTFY)->count());
        $this->assertSame(2, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::EMAIL)->count());
    }

    public function test_not_connected_user_receives_email_only(): void
    {
        [$tenant, $user] = $this->tenantUser('not-connected@example.test');
        $this->enableNtfy($tenant, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);

        $result = app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $user))[0];

        $this->assertArrayNotHasKey('ntfy_delivery_id', $result);
        $this->assertSame(1, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::EMAIL)->count());
        $this->assertSame(0, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::NTFY)->count());
    }

    public function test_mobile_notifications_obey_quiet_hours_with_critical_bypass(): void
    {
        [$tenant, $user] = $this->tenantUser('quiet@example.test');
        $tenant->update(['timezone' => 'UTC']);
        $user->update(['timezone' => 'UTC']);
        $this->provisionUser($user);
        $this->enableNtfy($tenant, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);
        Carbon::setTestNow(now()->setTime(23, 0));

        app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $user, [
            'dedupe_key' => 'quiet-normal',
            'severity' => GreplioNotification::SEVERITY_NORMAL,
        ]));
        $this->assertSame(0, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::NTFY)->count());

        Http::fake(['*' => Http::response([], 200)]);
        app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $user, [
            'dedupe_key' => 'quiet-critical',
            'severity' => GreplioNotification::SEVERITY_CRITICAL,
        ]));
        $this->assertSame(1, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::NTFY)->count());
    }

    public function test_persistent_condition_dedupe_and_legitimate_recurrence(): void
    {
        Queue::fake();

        [$tenant, $user] = $this->tenantUser('dedupe@example.test');
        $this->provisionUser($user);
        $this->enableNtfy($tenant, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);

        $core = app(GreplioNotificationCoreService::class);
        for ($i = 0; $i < 30; $i++) {
            $core->dispatch($this->event($tenant, $user, ['dedupe_key' => 'persistent-1']));
        }

        $this->assertSame(1, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::NTFY)->count());

        $core->dispatch($this->event($tenant, $user, ['dedupe_key' => 'recurrence-1']));
        $this->assertSame(2, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('channel', AlertNotificationChannel::NTFY)->count());
    }

    public function test_ntfy_outage_does_not_affect_email_or_web_push(): void
    {
        Queue::fake();

        [$tenant, $user] = $this->tenantUser('outage@example.test');
        $this->provisionUser($user);
        $this->enableNtfy($tenant, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);
        UserPushSubscription::factory()->create(['user_id' => $user->id]);
        AlertNotificationPreference::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::WEB_PUSH,
            'alert_type' => GreplioNotification::CATEGORY_REPUTATION_RISK,
            'enabled' => true,
        ]);

        $result = app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $user))[0];

        $this->assertArrayHasKey('delivery_id', $result);
        $this->assertArrayHasKey('web_push_delivery_id', $result);
        $this->assertArrayHasKey('ntfy_delivery_id', $result);

        Queue::assertPushed(GreplioEmailNotificationJob::class);
        Queue::assertPushed(GreplioWebPushNotificationJob::class);
        Queue::assertPushed(GreplioNtfyNotificationJob::class);
    }

    public function test_test_endpoint_sends_safe_message_and_rate_limits_without_domain_state(): void
    {
        [$tenant, $user] = $this->tenantUser('test-endpoint@example.test');
        $this->actingAsDashboardUser($user, $tenant);
        $this->post(route('ntfy.setup', ['tenant' => $tenant->uuid]))->assertOk();

        Http::fake(['*' => Http::response([], 200)]);
        for ($i = 0; $i < (int) config('services.greplio.ntfy.max_test_per_hour'); $i++) {
            $this->post(route('ntfy.test', ['tenant' => $tenant->uuid]))->assertOk();
        }
        $this->post(route('ntfy.test', ['tenant' => $tenant->uuid]))->assertStatus(429);

        $this->assertSame(0, GreplioAlert::query()->where('tenant_id', $tenant->id)->count());
        $tests = AlertNotificationDelivery::query()
            ->where('tenant_id', $tenant->id)
            ->where('channel', AlertNotificationChannel::NTFY)
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.is_test')) = '1'")
            ->get();
        $this->assertCount((int) config('services.greplio.ntfy.max_test_per_hour'), $tests);

        foreach ($tests as $test) {
            $this->assertStringContainsString('working', (string) $test->metadata['message']);
            $this->assertStringContainsString('test', strtolower((string) $test->metadata['title']));
            $this->assertStringNotContainsString('review text', (string) $test->metadata['message']);
        }

        Http::assertSent(function ($request): bool {
            $body = $request->data();

            return ($body['topic'] ?? '') !== ''
                && str_contains((string) ($body['message'] ?? ''), 'working');
        });
    }

    public function test_action_url_must_be_https_greplio_controlled(): void
    {
        Http::fake(['*' => Http::response([], 200)]);
        [$tenant, $user] = $this->tenantUser('action-url@example.test');
        $this->provisionUser($user);
        $this->enableNtfy($tenant, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);

        $delivery = $this->createDelivery($tenant, $user, 'external', 'https://evil.example.com/open?q=1');
        app(GreplioNtfyNotificationJob::class, ['deliveryId' => $delivery->id])->handle(app(GreplioNtfyPublisher::class), app(GreplioNotificationCoreService::class));

        Http::assertSent(function ($request): bool {
            $body = $request->data();

            return ! array_key_exists('click', $body);
        });
    }

    public function test_action_url_https_greplio_is_preserved(): void
    {
        Http::fake(['*' => Http::response([], 200)]);
        [$tenant, $user] = $this->tenantUser('action-url-safe@example.test');
        $this->provisionUser($user);
        $this->enableNtfy($tenant, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);

        $url = 'https://dev.greplio.com/dashboard/'.$tenant->uuid.'/reviews';
        $delivery = $this->createDelivery($tenant, $user, 'internal', $url);
        app(GreplioNtfyNotificationJob::class, ['deliveryId' => $delivery->id])->handle(app(GreplioNtfyPublisher::class), app(GreplioNotificationCoreService::class));

        Http::assertSent(function ($request) use ($url): bool {
            return ($request->data()['click'] ?? null) === $url;
        });
    }

    public function test_100_location_500_user_fixture_bounded_recipient_and_one_topic(): void
    {
        Http::fake(['*' => Http::response([], 200)]);
        [$tenant, $user] = $this->tenantUser('scale@example.test');
        for ($i = 0; $i < 100; $i++) {
            Location::factory()->create(['tenant_id' => $tenant->id]);
        }
        $users = User::factory()->count(500)->create();
        $tenant->users()->attach($users->pluck('id')->all());
        $this->provisionUser($user);
        $this->enableNtfy($tenant, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);

        app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $user));

        $this->assertSame(100, Location::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(501, $tenant->users()->count());
        $this->assertSame(1, GreplioNtfySubscription::query()->where('user_id', $user->id)->active()->count());
        $this->assertSame(1, AlertNotificationDelivery::query()
            ->where('tenant_id', $tenant->id)
            ->where('channel', AlertNotificationChannel::NTFY)
            ->count());
    }

    public function test_twenty_client_isolation_no_cross_tenant_leak(): void
    {
        Http::fake(['*' => Http::response([], 200)]);
        $pairs = [];
        for ($i = 0; $i < 20; $i++) {
            [$tenant, $user] = $this->tenantUser('client-'.$i.'@example.test');
            $this->provisionUser($user);
            $this->enableNtfy($tenant, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);
            $pairs[] = [$tenant, $user];
        }

        foreach ($pairs as [$tenant, $user]) {
            app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $user));
        }

        foreach ($pairs as [$tenant, $user]) {
            $this->assertSame(1, AlertNotificationDelivery::query()
                ->where('tenant_id', $tenant->id)
                ->where('user_id', $user->id)
                ->where('channel', AlertNotificationChannel::NTFY)
                ->count());
            $other = AlertNotificationDelivery::query()
                ->where('tenant_id', '!=', $tenant->id)
                ->where('user_id', $user->id)
                ->where('channel', AlertNotificationChannel::NTFY)
                ->count();
            $this->assertSame(0, $other);
        }
    }

    public function test_lost_phone_reset_keeps_one_identity_and_rotates_credential(): void
    {
        [$tenant, $user] = $this->tenantUser('lost-phone@example.test');
        $row = $this->provisionUser($user);

        $rotated = app(GreplioNtfyProvisioningService::class)->rotate($user);

        $this->assertSame($row->ntfy_username, $rotated['credentials']['username']);
        $this->assertSame($row->id, $rotated['subscription']->id);
        $this->assertNotNull($rotated['credentials']['password']);
        $this->assertTrue($this->ntfyRunner->commandCount('user change-pass') === 1);

        $row->refresh();
        $this->assertSame('active', $row->status);
    }

    public function test_unauthorized_tenant_user_cannot_reach_endpoints(): void
    {
        [$tenant, $owner] = $this->tenantUser('owner@example.test');
        $outsider = User::factory()->create();

        $this->actingAsDashboardUser($outsider, $tenant);
        $statuses = [];
        foreach ([
            fn () => $this->get(route('ntfy.state', ['tenant' => $tenant->uuid])),
            fn () => $this->post(route('ntfy.setup', ['tenant' => $tenant->uuid])),
        ] as $call) {
            try {
                $call();
                $statuses[] = 200;
            } catch (HttpException $exception) {
                $statuses[] = $exception->getStatusCode();
            }
        }

        $this->assertSame([403, 403], $statuses);
    }

    private function createDelivery(Tenant $tenant, User $user, string $suffix = 'default', ?string $actionUrl = null): AlertNotificationDelivery
    {
        return AlertNotificationDelivery::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::NTFY,
            'status' => AlertNotificationDeliveryStatus::PENDING,
            'metadata' => [
                'event_type' => 'delivery_test',
                'category' => GreplioNotification::CATEGORY_REPUTATION_RISK,
                'severity' => GreplioNotification::SEVERITY_IMPORTANT,
                'title' => 'Greplio test title',
                'message' => 'Greplio safe delivery message.',
                'location_id' => null,
                'dedupe_key' => 'dedupe-'.$suffix,
                'action_url' => $actionUrl,
                'failure_category' => null,
                'retry_count' => 0,
            ],
        ]);
    }
}
