<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\GreplioNotification;
use App\Constants\TenancyPermissionConstants;
use App\Dto\GreplioNotificationEvent;
use App\Models\AlertNotificationPreference;
use App\Models\GreplioNtfySubscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ntfy\GreplioNtfyProvisioningService;
use App\Services\Greplio\Ntfy\NtfyCommandRunner;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Fixtures\FakeNtfyCommandRunner;

abstract class GreplioNtfyStep20BTestCase extends FeatureTest
{
    protected FakeNtfyCommandRunner $ntfyRunner;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Http::preventStrayRequests();

        $this->ntfyRunner = new FakeNtfyCommandRunner;
        $this->app->instance(NtfyCommandRunner::class, $this->ntfyRunner);

        config()->set('services.greplio.ntfy.enabled', true);
        config()->set('services.greplio.ntfy.base_url', 'http://127.0.0.1:2586');
        config()->set('services.greplio.ntfy.publisher_token', 'tk_testpublisher000000000000000000');
        config()->set('services.greplio.ntfy.publisher_username', 'greplio-publisher');
        config()->set('app.url', 'https://dev.greplio.com');
    }

    protected function adminFor(Tenant $tenant): User
    {
        $user = User::factory()->create();
        $tenant->users()->attach($user);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    protected function tenantUser(string $email): array
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $user->update(['email' => $email]);

        return [$tenant, $user];
    }

    protected function actingAsDashboardUser(User $user, Tenant $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }

    protected function event(Tenant $tenant, User $user, array $overrides = []): GreplioNotificationEvent
    {
        return new GreplioNotificationEvent(
            eventType: (string) ($overrides['event_type'] ?? 'reputation_risk'),
            category: (string) ($overrides['category'] ?? GreplioNotification::CATEGORY_REPUTATION_RISK),
            severity: (string) ($overrides['severity'] ?? GreplioNotification::SEVERITY_IMPORTANT),
            tenantId: (int) $tenant->id,
            locationId: $overrides['location_id'] ?? null,
            title: (string) ($overrides['title'] ?? 'New reputation risk needs your attention at RoofTop.'),
            message: (string) ($overrides['message'] ?? 'A high-priority reputation risk needs review.'),
            actionUrl: (string) ($overrides['action_url'] ?? 'https://dev.greplio.com/dashboard/'.$tenant->uuid.'/reviews'),
            dedupeKey: (string) ($overrides['dedupe_key'] ?? 'risk-'.$tenant->id.'-'.$user->id.'-1'),
            occurredAt: now(),
            metadata: (array) ($overrides['metadata'] ?? []),
            recipientUserId: (int) $user->id,
        );
    }

    protected function enableNtfy(Tenant $tenant, User $user, string $category): void
    {
        AlertNotificationPreference::query()->updateOrCreate([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::NTFY,
            'alert_type' => $category,
        ], [
            'enabled' => true,
        ]);
    }

    protected function provisionUser(User $user): GreplioNtfySubscription
    {
        $result = app(GreplioNtfyProvisioningService::class)->provision($user);

        return $result['subscription'];
    }
}
