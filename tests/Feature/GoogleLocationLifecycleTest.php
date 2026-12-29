<?php

namespace Tests\Feature;

use App\Constants\LocationAccessLevel;
use App\Constants\LocationOnboardingStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\Location\Overview;
use App\Filament\Dashboard\Pages\Onboarding\AddLocation;
use App\Filament\Dashboard\Pages\Onboarding\ConnectGoogleBusiness;
use App\Models\Location;
use App\Models\LocationOnboarding;
use App\Models\Tenant;
use App\Models\User;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use App\Services\LocationAccessService;
use App\Services\LocationOnboardingService;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;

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

    /**
     * @param  array<string, string>  $parameters
     */
    private function pendingId(Tenant $tenant, User $user): int
    {
        return app(LocationOnboardingService::class)->start($user, $tenant)->getKey();
    }

    private function callbackUrl(Location|LocationOnboarding $record, Tenant $tenant, array $parameters = []): string
    {
        $url = app(GoogleBusinessConnectionService::class)->callbackUrl($record, $tenant);

        return $parameters === []
            ? $url
            : $url.'&'.http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }

    public function test_reopening_onboarding_resumes_the_same_pending_setup(): void
    {
        [$tenant, $user] = $this->tenantContext();

        $first = Livewire::test(AddLocation::class)
            ->assertSee(__('Connect Google Business Profile'))
            ->assertDontSee(__('Step 1 of 2'));
        $firstId = $first->get('onboardingId');

        $second = Livewire::test(AddLocation::class);

        $this->assertSame($firstId, $second->get('onboardingId'));
        $this->assertSame(
            1,
            LocationOnboarding::query()->whereBelongsTo($tenant)->whereBelongsTo($user)->count(),
        );
    }

    public function test_each_business_has_one_connect_action_and_connected_ones_none(): void
    {
        [$tenant, $user] = $this->tenantContext();

        // Connected in another workspace: it cannot be connected a second time.
        Location::factory()->create([
            'tenant_id' => $this->createTenant()->id,
            'google_location_id' => 'already_connected',
            'google_connection_status' => 'connected',
        ]);
        session()->put("google_business_onboarding_{$this->pendingId($tenant, $user)}_channels", [
            ['id' => 'already_connected', 'name' => 'Existing Business', 'address' => '1 Existing Road', 'avatar_url' => null],
            ['id' => 'google_new', 'name' => 'New Business', 'address' => '2 New Road', 'avatar_url' => null],
            ['id' => 'google_another', 'name' => 'Another Business', 'address' => '3 Another Road', 'avatar_url' => null],
        ]);

        Livewire::test(AddLocation::class)
            ->assertSee(__('Choose your business'))
            ->assertSee('2 New Road')
            ->assertSee(__('Already connected'))
            ->assertSee(__('Connect :business', ['business' => 'New Business']))
            ->assertDontSee(__('Connect :business', ['business' => 'Existing Business']))
            ->assertDontSeeHtml('type="radio"')
            ->assertDontSee(__('Add business'))
            ->assertSee(__('Use another Google account'));

        $this->assertSame(0, $tenant->locations()->count());
    }

    public function test_single_eligible_business_is_shown_without_a_redundant_radio_selection(): void
    {
        $this->tenantContext();

        Livewire::test(AddLocation::class)
            ->set('channels', [
                ['id' => 'google_only', 'name' => 'Only Business', 'address' => '1 Main Road, Chicago IL, US', 'avatar_url' => null],
            ])
            ->assertSet('selectedChannelId', 'google_only')
            ->assertSee('Only Business')
            ->assertSee('1 Main Road')
            ->assertDontSeeHtml('type="radio"')
            ->assertSee(__('Connect :business', ['business' => 'Only Business']));
    }

    public function test_single_eligible_business_is_connected_without_a_click(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();
        Http::fake([
            'https://bundle.test/api/v1/social-account/by-type*' => Http::response([
                'id' => 'account_single',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_single_step',
                'externalId' => null,
                'channels' => [
                    ['id' => 'google_single_step', 'name' => 'Single Business', 'address' => '1 Single Road, Chicago, IL, USA, Chicago IL, US'],
                ],
            ]),
            'https://bundle.test/api/v1/social-account/set-channel' => Http::response([
                'id' => 'account_single',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_single_step',
                'externalId' => 'google_single_step',
                'channels' => [
                    ['id' => 'google_single_step', 'name' => 'Single Business', 'address' => '1 Single Road, Chicago, IL, USA, Chicago IL, US'],
                ],
            ]),
        ]);

        $onboarding = LocationOnboarding::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'bundle_team_id' => 'team_single_step',
            'status' => LocationOnboardingStatus::READY->value,
        ]);

        // No selector and no second confirmation: opening the step connects it and opens Home.
        $page = Livewire::test(AddLocation::class);
        $page->assertRedirect(Overview::getUrl(['location' => $tenant->locations()->sole()->id], true, 'dashboard', $tenant));

        $this->assertModelMissing($onboarding);
        $this->assertSame('Single Business', $tenant->locations()->sole()->name);
        $this->assertSame('1 Single Road, Chicago IL, US', $tenant->locations()->sole()->formattedGoogleAddress());
    }

    public function test_long_business_lists_can_be_searched_without_selecting_an_ambiguous_business(): void
    {
        $this->tenantContext();

        $channels = collect(range(1, 9))
            ->map(static fn (int $number): array => [
                'id' => 'google_'.$number,
                'name' => 'Business '.$number,
                'address' => $number.' Main Road',
                'avatar_url' => null,
            ])
            ->all();

        Livewire::test(AddLocation::class)
            ->set('channels', $channels)
            ->assertSet('selectedChannelId', '')
            ->assertSee(__('Search businesses'))
            ->set('selectedChannelId', 'google_9')
            ->set('channelSearch', 'Business 9')
            ->assertSee('Business 9')
            ->assertSet('selectedChannelId', 'google_9')
            ->set('channelSearch', 'Business 2')
            ->assertSee('Business 2')
            ->assertDontSee('Business 9')
            ->assertSet('selectedChannelId', 'google_2')
            ->assertDontSeeHtml('type="radio"');

        // Filtering to one result never connects it.
        $this->assertSame(0, Filament::getTenant()->locations()->count());
    }

    public function test_empty_google_callback_result_is_explained_inline_and_keeps_the_setup(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();

        Http::fake([
            'https://bundle.test/api/v1/social-account/by-type*' => Http::response([
                'id' => 'account_empty',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_empty',
                'channels' => [],
            ]),
        ]);

        $onboarding = LocationOnboarding::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'bundle_team_id' => 'team_empty',
            'status' => LocationOnboardingStatus::CONNECTING->value,
        ]);

        $this->get($this->callbackUrl($onboarding, $tenant))
            ->assertRedirect(AddLocation::getUrl([], true, 'dashboard', $tenant));

        $this->assertSame(LocationOnboardingStatus::ERROR, $onboarding->refresh()->status);

        Livewire::test(AddLocation::class)
            ->assertSee(__("We couldn't find an available business profile."))
            ->assertSee(__('Use another Google account'))
            ->assertSee(__('Refresh available businesses'))
            ->assertSee(__('Cancel'))
            ->call('refreshBusinesses')
            ->assertSee(__("We couldn't find an available business profile."));
    }

    public function test_use_a_different_account_replaces_the_pending_provider_team(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();

        Http::fake([
            'https://bundle.test/api/v1/team/team_old' => Http::response(['id' => 'team_old']),
            'https://bundle.test/api/v1/team/' => Http::response(['id' => 'team_new']),
            'https://bundle.test/api/v1/social-account/connect' => Http::response([
                'url' => 'https://accounts.google.com/o/oauth2/v2/auth?different=1',
            ]),
        ]);

        $onboarding = LocationOnboarding::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'bundle_team_id' => 'team_old',
            'google_account_id' => 'account_old',
            'status' => LocationOnboardingStatus::READY->value,
        ]);

        Livewire::test(AddLocation::class)
            ->set('channels', [
                ['id' => 'google_old', 'name' => 'Old Business', 'address' => null, 'avatar_url' => null],
            ])
            ->call('useDifferentGoogleAccount')
            ->assertRedirect('https://accounts.google.com/o/oauth2/v2/auth?different=1');

        $this->assertSame('team_new', $onboarding->refresh()->bundle_team_id);
        $this->assertNull($onboarding->google_account_id);

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/api/v1/team/team_old'));
    }

    public function test_connect_uses_the_pending_team_and_returns_to_the_onboarding_callback(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();

        Http::fake([
            'https://bundle.test/api/v1/team/' => Http::response(['id' => 'team_onboarding']),
            'https://bundle.test/api/v1/social-account/connect' => Http::response([
                'url' => 'https://accounts.google.com/o/oauth2/v2/auth?client_id=greplio',
            ]),
        ]);

        Livewire::test(AddLocation::class)
            ->call('connect')
            ->assertRedirect('https://accounts.google.com/o/oauth2/v2/auth?client_id=greplio');

        $onboarding = LocationOnboarding::query()
            ->whereBelongsTo($tenant)
            ->whereBelongsTo($user)
            ->firstOrFail();

        $this->assertSame('team_onboarding', $onboarding->bundle_team_id);
        $this->assertSame(LocationOnboardingStatus::CONNECTING, $onboarding->status);

        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/social-account/connect')
            && $request['teamId'] === 'team_onboarding'
            && $request['type'] === 'GOOGLE_BUSINESS'
            && str_contains((string) $request['redirectUrl'], 'onboarding='.$onboarding->getKey())
            && str_contains((string) $request['redirectUrl'], 'attempt='));
        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/social-account/create-portal-link'));
    }

    public function test_callback_without_a_bound_attempt_is_rejected_before_provider_reconciliation(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();
        Http::fake();

        $onboarding = LocationOnboarding::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'bundle_team_id' => 'team_unbound_callback',
            'status' => LocationOnboardingStatus::CONNECTING->value,
        ]);

        $this->get(route('onboarding.google.callback', [
            'tenant' => $tenant->uuid,
            'onboarding' => $onboarding->id,
        ]))->assertRedirect(AddLocation::getUrl([], true, 'dashboard', $tenant));

        $this->assertSame(LocationOnboardingStatus::CONNECTING, $onboarding->refresh()->status);
        $this->assertSame(0, $tenant->locations()->count());
        $this->assertStringContainsString(
            'expired or is no longer valid',
            (string) session("google_business_onboarding_{$onboarding->id}_error"),
        );
        Http::assertNothingSent();
    }

    public function test_callback_attempt_is_bound_to_the_selected_location_record(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();
        Http::fake();

        $first = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'bundle_team_id' => 'team_first_attempt',
            'google_connection_status' => 'not_connected',
        ]);
        $second = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'bundle_team_id' => 'team_second_attempt',
            'google_connection_status' => 'not_connected',
        ]);
        app(LocationAccessService::class)->assign($user, $first, LocationAccessLevel::MANAGER);
        app(LocationAccessService::class)->assign($user, $second, LocationAccessLevel::MANAGER);

        $boundUrl = $this->callbackUrl($first, $tenant);
        parse_str((string) parse_url($boundUrl, PHP_URL_QUERY), $query);

        $this->get(route('onboarding.google.callback', [
            'tenant' => $tenant->uuid,
            'location' => $second->id,
            'attempt' => $query['attempt'],
        ]))->assertRedirect(ConnectGoogleBusiness::getUrl(
            ['location' => $second->id],
            true,
            'dashboard',
            $tenant,
        ));

        $this->assertSame('not_connected', $first->refresh()->google_connection_status);
        $this->assertSame('not_connected', $second->refresh()->google_connection_status);
        $this->assertStringContainsString('expired or is no longer valid', (string) session('google_business_error'));
        Http::assertNothingSent();
    }

    public function test_nonexistent_callback_reports_an_expired_request_without_provider_calls(): void
    {
        [$tenant] = $this->tenantContext();
        $this->configureBundleSocial();
        Http::fake();

        $this->get(route('onboarding.google.callback', [
            'tenant' => $tenant->uuid,
            'onboarding' => 999999,
            'attempt' => 'not-a-real-attempt',
        ]))->assertRedirect(Dashboard::getUrl([], true, 'dashboard', $tenant))
            ->assertSessionHas('location_connection_notice', __('This Google connection request has expired or no longer exists. Please start again.'));

        Http::assertNothingSent();
    }

    public function test_google_callback_with_verified_external_id_completes_automatically(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();

        Http::fake([
            'https://bundle.test/api/v1/social-account/by-type*' => Http::response([
                'id' => 'account_onboarding',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_onboarding_callback',
                'externalId' => 'google_profile_1',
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

        $callbackUrl = $this->callbackUrl($onboarding, $tenant);
        $response = $this->get($callbackUrl)
            ->assertRedirect(Overview::getUrl(['location' => $tenant->locations()->firstOrFail()->id], true, 'dashboard', $tenant));

        $location = $tenant->locations()->firstOrFail();
        $response->assertSessionHas('location_connection_success');
        $this->assertSame(
            'Google Business Name',
            $response->getSession()->get('location_connection_success')['name'],
        );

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

        $this->get($callbackUrl)
            ->assertRedirect(Overview::getUrl(['location' => $location->id], true, 'dashboard', $tenant))
            ->assertSessionHas('location_connection_notice', __('This Google connection is already complete.'));

        $this->assertSame(1, $tenant->locations()->count());
    }

    public function test_google_callback_without_a_verified_target_falls_back_to_selection(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();

        Http::fake([
            'https://bundle.test/api/v1/social-account/by-type*' => Http::response([
                'id' => 'account_fallback',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_fallback',
                'externalId' => null,
                'channels' => [
                    ['id' => 'google_one', 'name' => 'First Business', 'address' => '1 First Street'],
                    ['id' => 'google_two', 'name' => 'Second Business', 'address' => '2 Second Street'],
                ],
            ]),
            'https://bundle.test/api/v1/social-account/set-channel' => Http::response([
                'id' => 'account_fallback',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_fallback',
                'externalId' => 'google_two',
                'channels' => [
                    ['id' => 'google_one', 'name' => 'First Business', 'address' => '1 First Street'],
                    ['id' => 'google_two', 'name' => 'Second Business', 'address' => '2 Second Street'],
                ],
            ]),
        ]);

        $onboarding = LocationOnboarding::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'bundle_team_id' => 'team_fallback',
            'status' => LocationOnboardingStatus::CONNECTING->value,
        ]);

        $this->get($this->callbackUrl($onboarding, $tenant))
            ->assertRedirect(AddLocation::getUrl([], true, 'dashboard', $tenant))
            ->assertSessionMissing("google_business_onboarding_{$onboarding->id}_error");

        Livewire::test(AddLocation::class)
            ->assertSet('channels.0.name', 'First Business')
            ->assertSee(__('Choose your business'))
            ->call('connectChannel', 'google_two')
            ->assertHasNoErrors()
            ->assertRedirect(Overview::getUrl(['location' => $tenant->locations()->sole()->id], true, 'dashboard', $tenant));

        $this->assertSame('google_two', $tenant->locations()->sole()->google_location_id);

        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/social-account/set-channel')
            && $request['type'] === 'GOOGLE_BUSINESS'
            && $request['teamId'] === 'team_fallback'
            && $request['channelId'] === 'google_two');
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
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_duplicate',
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
            ->set('selectedChannelId', 'google_duplicate')
            ->call('addSelectedLocation')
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
            'https://bundle.test/api/v1/social-account/connect' => Http::response([
                'url' => 'https://accounts.google.com/o/oauth2/v2/auth?reconnect=1',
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
        $this->assertSame('google_reconnect', $location->google_location_id);

        Livewire::test(ConnectGoogleBusiness::class, ['location' => $location->id])
            ->call('connect')
            ->assertRedirect('https://accounts.google.com/o/oauth2/v2/auth?reconnect=1');

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/api/v1/social-account/disconnect')
            && $request['teamId'] === 'team_reconnect'
            && $request['type'] === 'GOOGLE_BUSINESS');

        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/social-account/connect')
            && $request['teamId'] === 'team_reconnect');

        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/team/'));
    }

    public function test_reconnect_callback_auto_completes_only_the_matching_google_business(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Main Street',
            'bundle_team_id' => 'team_reconnect_auto',
            'google_account_id' => 'account_reconnect_auto',
            'google_location_id' => 'google_reconnect_auto',
            'google_location_name' => 'Main Street',
            'google_location_address' => '1 Main Road',
            'google_connection_status' => 'not_connected',
        ]);
        app(LocationAccessService::class)->assign($user, $location, LocationAccessLevel::MANAGER);

        Http::fake([
            'https://bundle.test/api/v1/social-account/by-type*' => Http::response([
                'id' => 'account_reconnect_auto',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_reconnect_auto',
                'externalId' => 'google_reconnect_auto',
                'channels' => [
                    ['id' => 'google_other', 'name' => 'Other Business', 'address' => '2 Other Road'],
                    ['id' => 'google_reconnect_auto', 'name' => 'Main Street', 'address' => '1 Main Road'],
                ],
            ]),
        ]);

        $this->get($this->callbackUrl($location, $tenant))
            ->assertRedirect(Overview::getUrl(['location' => $tenant->locations()->firstOrFail()->id], true, 'dashboard', $tenant))
            ->assertSessionHas('location_connection_success');

        $location->refresh();
        $this->assertSame('google_reconnect_auto', $location->google_location_id);
        $this->assertTrue($location->isGoogleConnected());
    }

    public function test_reconnect_callback_rejects_a_different_verified_google_business(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Original Business',
            'bundle_team_id' => 'team_reconnect_mismatch',
            'google_location_id' => 'google_original',
            'google_location_name' => 'Original Business',
            'google_connection_status' => 'not_connected',
        ]);
        app(LocationAccessService::class)->assign($user, $location, LocationAccessLevel::MANAGER);

        Http::fake([
            'https://bundle.test/api/v1/social-account/by-type*' => Http::response([
                'id' => 'account_reconnect_mismatch',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_reconnect_mismatch',
                'externalId' => 'google_different',
                'channels' => [
                    ['id' => 'google_original', 'name' => 'Original Business', 'address' => null],
                    ['id' => 'google_different', 'name' => 'Different Business', 'address' => null],
                ],
            ]),
        ]);

        $this->get($this->callbackUrl($location, $tenant))->assertRedirect(ConnectGoogleBusiness::getUrl(
            ['location' => $location->id],
            true,
            'dashboard',
            $tenant,
        ));

        $location->refresh();
        $this->assertSame('google_original', $location->google_location_id);
        $this->assertSame('error', $location->google_connection_status);
        $this->assertStringContainsString(
            'does not match this Greplio location',
            (string) session('google_business_error'),
        );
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

        $this->get($this->callbackUrl($onboarding, $tenant, [
            'error' => 'google-business-not-enough-permissions',
        ]))->assertRedirect(AddLocation::getUrl([], true, 'dashboard', $tenant));

        $this->assertSame(LocationOnboardingStatus::ERROR, $onboarding->refresh()->status);
        $this->assertStringContainsString(
            'allow access',
            (string) session("google_business_onboarding_{$onboarding->id}_error"),
        );
    }

    #[DataProvider('authorizationErrorProvider')]
    public function test_canceled_or_expired_authorization_has_an_actionable_message(string $error, string $expected): void
    {
        [$tenant, $user] = $this->tenantContext();

        $onboarding = LocationOnboarding::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'bundle_team_id' => 'team_'.$error,
            'status' => LocationOnboardingStatus::CONNECTING->value,
        ]);

        $this->get($this->callbackUrl($onboarding, $tenant, ['error' => $error]))
            ->assertRedirect(AddLocation::getUrl([], true, 'dashboard', $tenant));

        $this->assertSame(LocationOnboardingStatus::ERROR, $onboarding->refresh()->status);
        $this->assertStringContainsString(
            $expected,
            (string) session("google_business_onboarding_{$onboarding->id}_error"),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function authorizationErrorProvider(): array
    {
        return [
            'canceled' => ['access_denied', 'authorization was canceled'],
            'expired' => ['google-business-expired', 'authorization window expired'],
        ];
    }

    public function test_connection_success_is_shown_inline_on_the_locations_page(): void
    {
        [$tenant, $user] = $this->tenantContext();

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Local name',
            'google_location_name' => 'Verified Google Name',
            'google_location_address' => '10 Verified Street, Chicago, IL 60601, USA, Chicago IL 60601, US',
            'google_location_id' => 'google_verified',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);
        app(LocationAccessService::class)->assign($user, $location, LocationAccessLevel::MANAGER);

        $this->withSession([
            'location_connection_success' => [
                'name' => 'Verified Google Name',
            ],
        ])->get(Dashboard::getUrl([], true, 'dashboard', $tenant))
            ->assertSuccessful()
            ->assertSee(__("I've connected your business!"))
            ->assertSee(__('Dismiss connection confirmation'))
            ->assertSee('Verified Google Name')
            ->assertSee('10 Verified Street, Chicago IL 60601, US')
            ->assertSee(__('Manage location'));
    }
}
