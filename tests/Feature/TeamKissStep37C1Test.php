<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\CustomerNotificationCategory;
use App\Constants\GreplioNotification;
use App\Constants\GreplioNtfyStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Members;
use App\Filament\Dashboard\Pages\StaffTasks;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages\ListAlertNotificationPreferences;
use App\Filament\Dashboard\Resources\Invitations\InvitationResource;
use App\Filament\Dashboard\Resources\StaffWorkingSchedules\Pages\ListStaffWorkingSchedules;
use App\Filament\Dashboard\Resources\StaffWorkingSchedules\StaffWorkingScheduleResource;
use App\Filament\Dashboard\Widgets\MobileAppNotificationsGuide;
use App\Filament\Dashboard\Widgets\NotificationCategoryMatrixWidget;
use App\Filament\Dashboard\Widgets\NotificationChannelsWidget;
use App\Models\AlertNotificationPreference;
use App\Models\GreplioNtfySubscription;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\AlertNotificationPreferenceService;
use App\Services\Greplio\Notifications\MobileNotificationReadiness;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;

/**
 * Step 37C.1 — one canonical truth for mobile notification state.
 */
class TeamKissStep37C1Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_connected_mobile_destination_is_reported_as_connected_everywhere(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->connectMobile($user);
        $this->act($tenant, $user);

        $readiness = app(MobileNotificationReadiness::class)->forUser($tenant, $user);
        $this->assertSame(MobileNotificationReadiness::STATE_CONNECTED, $readiness['state']);
        $this->assertSame('Connected', $readiness['label']);
        $this->assertTrue($readiness['can_test']);

        Livewire::test(NotificationChannelsWidget::class)
            ->assertOk()
            ->assertSee('Mobile (your device)')
            ->assertSee('Connected')
            ->assertDontSee('Ready to connect');

        $payload = $this->get(route('ntfy.state', ['tenant' => $tenant->uuid]))->json();
        $this->assertTrue($payload['connected']);
        $this->assertSame('Connected', $payload['readiness']['label']);
        $this->assertTrue($payload['readiness']['can_test']);
    }

    public function test_unconnected_mobile_state_is_ready_to_connect_everywhere(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->act($tenant, $user);

        $readiness = app(MobileNotificationReadiness::class)->forUser($tenant, $user);
        $this->assertSame(MobileNotificationReadiness::STATE_READY_TO_CONNECT, $readiness['state']);
        $this->assertFalse($readiness['can_test'], 'the test action must be unavailable without a destination');

        Livewire::test(NotificationChannelsWidget::class)
            ->assertOk()
            ->assertSee('Ready to connect')
            ->assertDontSee('>Connected<', escape: false);

        $payload = $this->get(route('ntfy.state', ['tenant' => $tenant->uuid]))->json();
        $this->assertFalse($payload['connected']);
        $this->assertSame('Ready to connect', $payload['readiness']['label']);
        $this->assertFalse($payload['readiness']['can_test']);
    }

    public function test_mobile_is_unavailable_when_the_capability_is_not_configured(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        config()->set('services.greplio.ntfy.enabled', false);

        $readiness = app(MobileNotificationReadiness::class)->forUser($tenant, $user);

        $this->assertSame(MobileNotificationReadiness::STATE_UNAVAILABLE, $readiness['state']);
        $this->assertSame('Not available', $readiness['label']);
        $this->assertFalse($readiness['can_test']);
    }

    public function test_five_categories_render_once_in_order_and_resolve_identically(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->connectMobile($user);
        $this->act($tenant, $user);

        $expectedLabels = array_map(
            fn (string $category): string => CustomerNotificationCategory::label($category),
            CustomerNotificationCategory::CATEGORIES,
        );

        /* Mobile API payload. */
        $payload = $this->get(route('ntfy.state', ['tenant' => $tenant->uuid]))->json();
        $mobile = $payload['categories'];
        $this->assertSame(CustomerNotificationCategory::CATEGORIES, array_column($mobile, 'key'));
        $this->assertSame($expectedLabels, array_column($mobile, 'label'));
        $this->assertSame(count($mobile), count(array_unique(array_column($mobile, 'label'))));

        /* Matrix for the same subject (the signed-in person). */
        Livewire::test(NotificationCategoryMatrixWidget::class)
            ->assertOk()
            ->assertSee($expectedLabels[0])
            ->assertSee($expectedLabels[1])
            ->assertSee($expectedLabels[2])
            ->assertSee($expectedLabels[3])
            ->assertSee($expectedLabels[4]);

        $service = app(AlertNotificationPreferenceService::class);
        $matrix = $service->categoryMatrix($tenant, $user);

        foreach ($mobile as $row) {
            $this->assertSame(
                $matrix[$row['key']]['channels'][AlertNotificationChannel::NTFY],
                $row['enabled'],
                'Mobile checkbox for '.$row['key'].' must match the matrix Mobile column.',
            );
        }

        /* The widget defaults to the signed-in person, not the workspace. */
        $this->assertSame($user->id, Livewire::test(NotificationCategoryMatrixWidget::class)->get('userId'));
    }

    public function test_workspace_default_and_member_override_resolution_is_deterministic(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->act($tenant, $user);

        $service = app(AlertNotificationPreferenceService::class);
        $category = CustomerNotificationCategory::REPORTS;

        /* No rows anywhere: both subjects fall back to the deterministic default. */
        $this->assertFalse($service->categoryChannelEnabled($tenant, null, AlertNotificationChannel::NTFY, $category));
        $this->assertFalse($service->categoryChannelEnabled($tenant, $user, AlertNotificationChannel::NTFY, $category));

        $service->setCategoryChannel($tenant, null, AlertNotificationChannel::NTFY, $category, true);

        $this->assertTrue($service->categoryChannelEnabled($tenant, null, AlertNotificationChannel::NTFY, $category));
        $this->assertTrue($service->categoryChannelEnabled($tenant, $user, AlertNotificationChannel::NTFY, $category));

        $service->setCategoryChannel($tenant, $user, AlertNotificationChannel::NTFY, $category, false);

        $this->assertTrue($service->categoryChannelEnabled($tenant, null, AlertNotificationChannel::NTFY, $category));
        $this->assertFalse($service->categoryChannelEnabled($tenant, $user, AlertNotificationChannel::NTFY, $category));
    }

    public function test_legacy_engine_category_rows_still_drive_the_mobile_state(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->connectMobile($user);
        $this->act($tenant, $user);

        /* The real tenant's rows use the engine category names. */
        AlertNotificationPreference::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::NTFY,
            'alert_type' => GreplioNotification::CATEGORY_REPORTS,
            'enabled' => true,
        ]);

        $payload = $this->get(route('ntfy.state', ['tenant' => $tenant->uuid]))->json();
        $reports = collect($payload['categories'])->firstWhere('key', CustomerNotificationCategory::REPORTS);

        $this->assertNotNull($reports);
        $this->assertTrue($reports['enabled'], 'A legacy engine-category row must still resolve for the customer category.');
    }

    public function test_render_makes_no_provider_or_ai_call_and_sends_no_push(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->connectMobile($user);
        $this->act($tenant, $user);

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        Livewire::test(ListAlertNotificationPreferences::class)->assertOk();
        Livewire::test(NotificationChannelsWidget::class)->assertOk();
        Livewire::test(MobileAppNotificationsGuide::class)->assertOk();
        $this->get(route('ntfy.state', ['tenant' => $tenant->uuid]))->assertOk();

        /*
         * The only outbound request allowed here is Greplio's own cached ntfy
         * health probe (60s TTL). No AI router call, and no other host.
         */
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'ntfy.example.test'));
        Http::assertNotSent(fn ($request): bool => ! str_contains($request->url(), 'ntfy.example.test'));

        $requests = Http::recorded()->count();
        $this->get(route('ntfy.state', ['tenant' => $tenant->uuid]))->assertOk();
        $this->assertSame($requests, Http::recorded()->count(), 'the health probe must stay cached between renders');
    }

    public function test_team_smoke_pages_still_load(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->act($tenant, $user);

        foreach ([
            Members::getUrl([], true, 'dashboard', tenant: $tenant),
            InvitationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            StaffTasks::getUrl([], true, 'dashboard', tenant: $tenant),
            StaffWorkingScheduleResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            AlertNotificationPreferenceResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
        ] as $url) {
            $this->get($url)->assertSuccessful();
        }

        $this->assertStringContainsString(
            'supported location alerts',
            (string) (new ListStaffWorkingSchedules)->getSubheading(),
        );
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Location}
     */
    private function fixture(): array
    {
        config()->set('services.greplio.ntfy.enabled', true);
        config()->set('services.greplio.ntfy.base_url', 'https://ntfy.example.test');

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_UPDATE_TENANT_SETTINGS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        return [$tenant, $user, $location];
    }

    private function connectMobile(User $user): GreplioNtfySubscription
    {
        return GreplioNtfySubscription::query()->create([
            'user_id' => $user->id,
            'ntfy_username' => 'g-'.bin2hex(random_bytes(6)),
            'topic' => 'greplio-'.bin2hex(random_bytes(8)),
            'topic_hash' => hash('sha256', 'topic-'.$user->id.'-'.random_int(1, 99999)),
            'status' => GreplioNtfyStatus::ACTIVE,
            'connected_at' => now()->subDay(),
        ]);
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
