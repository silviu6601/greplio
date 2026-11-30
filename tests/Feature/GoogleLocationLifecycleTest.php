<?php

namespace Tests\Feature;

use App\Constants\LocationAccessLevel;
use App\Constants\LocationOnboardingStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\Onboarding\AddLocation;
use App\Filament\Dashboard\Pages\Onboarding\ConnectGoogleBusiness;
use App\Models\Location;
use App\Models\LocationOnboarding;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LocationAccessService;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class GoogleLocationLifecycleTest extends FeatureTest
{
    /**
     * @return array{0: Tenant, 1: User}
     */
    private function tenantContext(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        return [$tenant, $user];
    }

    private function configureBundleSocial(): void
    {
        config()->set('services.bundle_social.enabled', true);
        config()->set('services.bundle_social.api_key', 'test-bundle-key');
        config()->set('services.bundle_social.base_url', 'https://bundle.test');
    }

    public function test_reopening_onboarding_resumes_the_same_pending_setup(): void
    {
        [$tenant, $user] = $this->tenantContext();

        $first = Livewire::test(AddLocation::class);
        $firstId = $first->get('onboardingId');

        $second = Livewire::test(AddLocation::class);

        $this->assertSame($firstId, $second->get('onboardingId'));
        $this->assertSame(
            1,
            LocationOnboarding::query()->whereBelongsTo($tenant)->whereBelongsTo($user)->count(),
        );
    }

    public function test_connect_uses_the_pending_team_and_returns_to_the_onboarding_callback(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();

        Http::fake([
            'https://bundle.test/api/v1/team/' => Http::response(['id' => 'team_onboarding']),
            'https://bundle.test/api/v1/social-account/create-portal-link' => Http::response([
                'url' => 'https://connect.bundle.test/google',
            ]),
        ]);

        $component = Livewire::test(AddLocation::class)
            ->call('connect')
            ->assertRedirect('https://connect.bundle.test/google');

        $onboarding = LocationOnboarding::query()
            ->whereBelongsTo($tenant)
            ->whereBelongsTo($user)
            ->firstOrFail();

        $this->assertSame('team_onboarding', $onboarding->bundle_team_id);
        $this->assertSame(LocationOnboardingStatus::CONNECTING, $onboarding->status);

        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/social-account/create-portal-link')
            && $request['teamId'] === 'team_onboarding'
            && str_contains((string) $request['redirectUrl'], 'onboarding='.$onboarding->getKey()));
    }

    public function test_google_callback_and_selection_create_the_location_from_google_data(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();

        Http::fake([
            'https://bundle.test/api/v1/social-account/by-type*' => Http::response([
                'id' => 'account_onboarding',
                'channels' => [
                    [
                        'id' => 'google_profile_1',
                        'name' => 'Google Business Name',
                        'address' => '10 Google Street',
                        'avatarUrl' => 'https://images.test/avatar.png',
                    ],
                ],
            ]),
        ]);

        $onboarding = LocationOnboarding::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'bundle_team_id' => 'team_onboarding_callback',
            'status' => LocationOnboardingStatus::CONNECTING->value,
        ]);

        $this->get(route('onboarding.google.callback', [
            'tenant' => $tenant->uuid,
            'onboarding' => $onboarding->id,
        ]))->assertRedirect(AddLocation::getUrl([], true, 'dashboard', $tenant));

        $component = Livewire::test(AddLocation::class)
            ->assertSet('channels.0.name', 'Google Business Name')
            ->call('chooseLocation', 'google_profile_1')
            ->assertRedirect(Dashboard::getUrl([], true, 'dashboard', $tenant));

        $component
            ->call('chooseLocation', 'google_profile_1')
            ->assertRedirect(Dashboard::getUrl([], true, 'dashboard', $tenant));

        $location = $tenant->locations()->firstOrFail();

        $this->assertSame(1, $tenant->locations()->count());
        $this->assertSame('Google Business Name', $location->name);
        $this->assertSame('10 Google Street', $location->google_location_address);
        $this->assertSame('google_profile_1', $location->google_location_id);
        $this->assertSame('team_onboarding_callback', $location->bundle_team_id);
        $this->assertSame('account_onboarding', $location->google_account_id);
        $this->assertTrue($location->isGoogleConnected());
        $this->assertSame(
            LocationAccessLevel::MANAGER->value,
            $user->locations()->whereKey($location->id)->firstOrFail()->pivot->access_level,
        );
        $this->assertModelMissing($onboarding);
    }

    public function test_duplicate_google_profile_is_rejected_without_creating_another_location(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();

        $existing = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Already connected',
            'google_location_id' => 'google_duplicate',
            'google_connection_status' => 'connected',
        ]);

        Http::fake([
            'https://bundle.test/api/v1/social-account/by-type*' => Http::response([
                'id' => 'account_duplicate',
                'channels' => [
                    ['id' => 'google_duplicate', 'name' => 'Duplicate', 'address' => '1 Same Street'],
                ],
            ]),
        ]);

        LocationOnboarding::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'bundle_team_id' => 'team_duplicate',
            'status' => LocationOnboardingStatus::READY->value,
        ]);

        Livewire::test(AddLocation::class)
            ->call('chooseLocation', 'google_duplicate')
            ->assertNoRedirect();

        $this->assertSame(1, $tenant->locations()->count());
        $this->assertSame($existing->id, $tenant->locations()->sole()->id);
        $this->assertDatabaseHas('location_onboardings', [
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
        ]);
    }

    public function test_cancelling_onboarding_deletes_the_pending_remote_team_and_local_setup(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();
        Http::fake([
            'https://bundle.test/api/v1/team/team_cancel' => Http::response(['id' => 'team_cancel']),
        ]);

        $onboarding = LocationOnboarding::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'bundle_team_id' => 'team_cancel',
            'status' => LocationOnboardingStatus::CONNECTING->value,
        ]);

        Livewire::test(AddLocation::class)
            ->assertActionHasIcon('cancelOnboarding', 'heroicon-o-x-mark')
            ->assertActionHasColor('cancelOnboarding', 'danger')
            ->mountAction('cancelOnboarding')
            ->callMountedAction()
            ->assertRedirect(Dashboard::getUrl([], true, 'dashboard', $tenant));

        $this->assertModelMissing($onboarding);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/api/v1/team/team_cancel'));
    }

    public function test_cancel_keeps_the_setup_resumable_when_remote_cleanup_fails(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();
        Http::fake([
            'https://bundle.test/api/v1/team/team_cancel_failure' => Http::response([], 503),
        ]);

        $onboarding = LocationOnboarding::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'bundle_team_id' => 'team_cancel_failure',
            'status' => LocationOnboardingStatus::CONNECTING->value,
        ]);

        Livewire::test(AddLocation::class)
            ->mountAction('cancelOnboarding')
            ->callMountedAction();

        $this->assertModelExists($onboarding);
        $this->assertSame(LocationOnboardingStatus::ERROR, $onboarding->refresh()->status);
    }

    public function test_connected_location_can_disconnect_and_reconnect_with_the_same_team(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Main Street',
            'bundle_team_id' => 'team_reconnect',
            'google_account_id' => 'account_reconnect',
            'google_location_id' => 'google_reconnect',
            'google_location_name' => 'Main Street',
            'google_location_address' => '1 Main Road',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);
        app(LocationAccessService::class)->assign(
            $user,
            $location,
            LocationAccessLevel::MANAGER,
        );

        Http::fake([
            'https://bundle.test/api/v1/social-account/disconnect' => Http::response([
                'id' => 'account_reconnect',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_reconnect',
            ]),
            'https://bundle.test/api/v1/social-account/create-portal-link' => Http::response([
                'url' => 'https://connect.bundle.test/reconnect',
            ]),
        ]);

        Livewire::test(ConnectGoogleBusiness::class, ['location' => $location->id])
            ->assertActionHasIcon('disconnectGoogle', 'heroicon-o-link-slash')
            ->assertActionHasColor('disconnectGoogle', 'danger')
            ->mountAction('disconnectGoogle')
            ->callMountedAction()
            ->assertOk();

        $location->refresh();
        $this->assertFalse($location->isGoogleConnected());
        $this->assertSame('team_reconnect', $location->bundle_team_id);
        $this->assertNull($location->google_location_id);

        Livewire::test(ConnectGoogleBusiness::class, ['location' => $location->id])
            ->call('connect')
            ->assertRedirect('https://connect.bundle.test/reconnect');

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/api/v1/social-account/disconnect')
            && $request['teamId'] === 'team_reconnect'
            && $request['type'] === 'GOOGLE_BUSINESS');

        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/social-account/create-portal-link')
            && $request['teamId'] === 'team_reconnect');

        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/team/'));
    }

    public function test_google_permission_error_is_kept_as_an_attention_state(): void
    {
        [$tenant, $user] = $this->tenantContext();

        $onboarding = LocationOnboarding::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'bundle_team_id' => 'team_permission_error',
            'status' => LocationOnboardingStatus::CONNECTING->value,
        ]);

        $this->get(route('onboarding.google.callback', [
            'tenant' => $tenant->uuid,
            'onboarding' => $onboarding->id,
            'error' => 'google-business-not-enough-permissions',
        ]))->assertRedirect(AddLocation::getUrl([], true, 'dashboard', $tenant));

        $this->assertSame(LocationOnboardingStatus::ERROR, $onboarding->refresh()->status);
        $this->assertStringContainsString(
            'allow access',
            (string) session("google_business_onboarding_{$onboarding->id}_error"),
        );
    }
}
