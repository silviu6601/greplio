<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\GreplioNotification;
use App\Constants\GreplioNtfyStatus;
use App\Models\AlertNotificationDelivery;
use App\Models\GreplioNtfySubscription;
use App\Services\Greplio\Notifications\GreplioNotificationCoreService;
use App\Services\Greplio\Ntfy\GreplioNtfyProvisioningService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

class GreplioNtfyInfrastructureStep20BTest extends GreplioNtfyStep20BTestCase
{
    public function test_ntfy_missing_config_is_safe_and_no_delivery_is_queued(): void
    {
        [$tenant, $user] = $this->tenantUser('missing-config@example.test');
        $this->provisionUser($user);
        $this->enableNtfy($tenant, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);

        config()->set('services.greplio.ntfy.enabled', false);

        app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $user));

        $this->assertSame(0, AlertNotificationDelivery::query()
            ->where('tenant_id', $tenant->id)
            ->where('channel', AlertNotificationChannel::NTFY)
            ->count());
        $this->assertFalse(app(GreplioNtfyProvisioningService::class)->configured());
    }

    public function test_publisher_token_is_not_persisted_anywhere_in_application_schema(): void
    {
        $columns = Schema::getColumnListing('greplio_ntfy_subscriptions');
        $this->assertNotContains('publisher_token', $columns);
        $this->assertNotContains('credential', $columns);
        $this->assertNotContains('password', $columns);

        [$tenant, $user] = $this->tenantUser('schema-secret@example.test');
        $this->provisionUser($user);

        $row = GreplioNtfySubscription::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertStringNotContainsString('tk_testpublisher', json_encode($row->getAttributes()));
    }

    public function test_server_config_declares_private_by_default_behavior(): void
    {
        $config = (string) File::get(base_path('infrastructure/ntfy/server.yml'));
        $this->assertStringContainsString('auth-default-access: "deny-all"', $config);
        $this->assertStringContainsString('web-root: "disable"', $config);
        $this->assertStringContainsString('enable-signup: false', $config);
        $this->assertSame(0, preg_match('/^upstream-base-url:\s*"https:\/\/ntfy\.sh"\s*$/m', $config));
    }

    public function test_provision_creates_one_opaque_private_topic_per_user(): void
    {
        [$tenant, $user] = $this->tenantUser('opaque-topic@example.test');
        $row = $this->provisionUser($user);

        $this->assertMatchesRegularExpression('/^g-[a-f0-9]{24}$/', $row->ntfy_username);
        $this->assertMatchesRegularExpression('/^greplio-[a-f0-9]{32}$/', $row->topic);
        $this->assertSame(hash('sha256', $row->topic), $row->topic_hash);
        $this->assertSame(GreplioNtfyStatus::ACTIVE, $row->status);

        $identityMaterial = $row->topic.'|'.$row->ntfy_username;
        $this->assertNotContains((string) $user->id, explode('-', $row->topic));
        $this->assertNotContains((string) $user->id, explode('-', $row->ntfy_username));
        $this->assertStringNotContainsString((string) $user->email, $identityMaterial);
        $this->assertStringNotContainsString((string) $tenant->uuid, $identityMaterial);
        $this->assertStringNotContainsString('rooftop', strtolower($identityMaterial));

        $aclCall = collect($this->ntfyRunner->calls)->first(
            fn (array $call): bool => ($call['arguments'][0] ?? '') === 'access',
        );
        $this->assertNotNull($aclCall);
        $this->assertSame(['access', $row->ntfy_username, $row->topic, 'read-only'], $aclCall['arguments']);
    }

    public function test_repeat_provisioning_is_idempotent(): void
    {
        [$tenant, $user] = $this->tenantUser('idempotent@example.test');

        $first = app(GreplioNtfyProvisioningService::class)->provision($user);
        $callsAfterFirst = count($this->ntfyRunner->calls);
        $second = app(GreplioNtfyProvisioningService::class)->provision($user);

        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertNull($second['credentials']);
        $this->assertSame($first['subscription']->id, $second['subscription']->id);
        $this->assertSame($callsAfterFirst, count($this->ntfyRunner->calls));
        $this->assertSame(1, GreplioNtfySubscription::query()->where('user_id', $user->id)->count());
    }

    public function test_rotation_creates_credential_shown_once_and_never_persisted(): void
    {
        [$tenant, $user] = $this->tenantUser('rotation@example.test');
        $row = $this->provisionUser($user);

        $result = app(GreplioNtfyProvisioningService::class)->rotate($user);

        $this->assertSame($row->id, $result['subscription']->id);
        $this->assertSame(48, strlen($result['credentials']['password']));
        $this->assertTrue($this->ntfyRunner->commandCount('user change-pass') === 1);

        $fresh = GreplioNtfySubscription::query()->findOrFail($row->id);
        $this->assertStringNotContainsString($result['credentials']['password'], json_encode($fresh->getAttributes()));
    }

    public function test_disconnect_revokes_identity_and_keeps_history(): void
    {
        [$tenant, $user] = $this->tenantUser('disconnect@example.test');
        $row = $this->provisionUser($user);

        $this->assertTrue(app(GreplioNtfyProvisioningService::class)->disconnect($user));
        $this->assertTrue($this->ntfyRunner->commandCount('user del') === 1);
        $this->assertNull(app(GreplioNtfyProvisioningService::class)->activeForUser($user));

        $row->refresh();
        $this->assertSame(GreplioNtfyStatus::REVOKED, $row->status);
        $this->assertNotNull($row->revoked_at);
    }

    public function test_user_deletion_revokes_ntfy_access(): void
    {
        [$tenant, $user] = $this->tenantUser('user-delete@example.test');
        $row = $this->provisionUser($user);
        $username = $row->ntfy_username;

        $user->delete();

        $this->assertTrue($this->ntfyRunner->commandCount('user del') === 1);
        $row = GreplioNtfySubscription::query()->where('ntfy_username', $username)->first();

        $this->assertNotNull($row);
        $this->assertSame(GreplioNtfyStatus::REVOKED, $row->status);
        $this->assertNotNull($row->revoked_at);
    }

    public function test_client_removal_keeps_topic_when_other_membership_remains(): void
    {
        Http::fake(['*' => Http::response([], 200)]);
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $user = $this->adminFor($tenantA);
        $tenantB->users()->attach($user);
        $this->provisionUser($user);
        $row = GreplioNtfySubscription::query()->where('user_id', $user->id)->active()->firstOrFail();

        $tenantA->users()->detach($user);

        $row->refresh();
        $this->assertSame(GreplioNtfyStatus::ACTIVE, $row->status);
        $this->assertSame(1, GreplioNtfySubscription::query()->where('user_id', $user->id)->active()->count());

        $this->enableNtfy($tenantB, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);
        $this->enableNtfy($tenantA, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);

        $core = app(GreplioNotificationCoreService::class);
        $resultA = $core->dispatch($this->event($tenantA, $user));
        $resultB = $core->dispatch($this->event($tenantB, $user));

        $this->assertSame([], $resultA);
        $this->assertCount(1, $resultB);
        $this->assertArrayHasKey('ntfy_delivery_id', $resultB[0]);
    }

    public function test_multi_client_user_uses_one_topic_and_no_repairing(): void
    {
        Http::fake(['*' => Http::response([], 200)]);
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $user = $this->adminFor($tenantA);
        $tenantB->users()->attach($user);
        $this->enableNtfy($tenantA, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);
        $this->enableNtfy($tenantB, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);

        $row = $this->provisionUser($user);

        $core = app(GreplioNotificationCoreService::class);
        $core->dispatch($this->event($tenantA, $user));
        $core->dispatch($this->event($tenantB, $user));

        $this->assertSame(1, GreplioNtfySubscription::query()->where('user_id', $user->id)->active()->count());
        $this->assertSame(2, AlertNotificationDelivery::query()
            ->where('user_id', $user->id)
            ->where('channel', AlertNotificationChannel::NTFY)
            ->count());
        $this->assertSame(1, GreplioNtfySubscription::query()->where('user_id', $user->id)->count());

        // Removing Client A access stops A events but B continues without re-pairing.
        $tenantA->users()->detach($user);
        $before = AlertNotificationDelivery::query()->where('user_id', $user->id)->where('channel', AlertNotificationChannel::NTFY)->count();
        $core->dispatch($this->event($tenantA, $user, ['dedupe_key' => 'a-2']));
        $core->dispatch($this->event($tenantB, $user, ['dedupe_key' => 'b-2']));
        $after = AlertNotificationDelivery::query()->where('user_id', $user->id)->where('channel', AlertNotificationChannel::NTFY)->count();

        $this->assertSame($before + 1, $after);
        $this->assertSame(1, GreplioNtfySubscription::query()->where('user_id', $user->id)->active()->count());
    }

    public function test_unknown_config_does_not_expose_identity_or_credential_material(): void
    {
        Queue::fake();
        [$tenant, $user] = $this->tenantUser('secret-audit@example.test');
        $row = $this->provisionUser($user);
        $this->enableNtfy($tenant, $user, GreplioNotification::CATEGORY_REPUTATION_RISK);

        app(GreplioNotificationCoreService::class)->dispatch($this->event($tenant, $user));
        $delivery = AlertNotificationDelivery::query()
            ->where('tenant_id', $tenant->id)
            ->where('channel', AlertNotificationChannel::NTFY)
            ->firstOrFail();

        $payload = json_encode($delivery->getAttributes());
        $this->assertStringNotContainsString($row->topic, $payload);
        $this->assertStringNotContainsString($row->ntfy_username, $payload);
        $this->assertStringNotContainsString('tk_testpublisher', $payload);
    }
}
