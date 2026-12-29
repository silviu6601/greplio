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
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class GoogleBusinessOnboardingTest extends FeatureTest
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

    public function test_add_location_starts_a_google_first_onboarding_without_manual_location_fields(): void
    {
        [$tenant, $user] = $this->tenantContext();

        Livewire::test(AddLocation::class)
            ->assertSet('channels', [])
            ->assertSee(__('Connect Google Business Profile'))
            ->assertSee(__('I use bundle.social to connect securely to Google.'))
            ->assertSee(__('Finish later'))
            ->assertDontSee(__('Step 1 of 2'))
            ->assertDontSee(__("I've finished signing in"))
            ->assertDontSee(__('What should I call this location?'));

        $onboarding = LocationOnboarding::query()->whereBelongsTo($tenant)->whereBelongsTo($user)->firstOrFail();

        $this->assertSame(LocationOnboardingStatus::STARTED, $onboarding->status);
        $this->assertSame(0, $tenant->locations()->count());
    }

    public function test_dashboard_primary_action_opens_the_add_location_step(): void
    {
        [$tenant] = $this->tenantContext();
        $this->configureBundleSocial();
        Http::fake([
            'https://bundle.test/api/v1/team/' => Http::response(['id' => 'team_dashboard_direct']),
            'https://bundle.test/api/v1/social-account/connect' => Http::response([
                'url' => 'https://accounts.google.com/o/oauth2/v2/auth?client_id=greplio',
            ]),
        ]);

        Livewire::test(Dashboard::class)
            ->call('connectGoogleBusiness')
            ->assertRedirect('https://accounts.google.com/o/oauth2/v2/auth?client_id=greplio');
    }

    public function test_connect_creates_an_isolated_team_and_redirects_to_direct_google_oauth(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();

        Http::fake([
            'https://bundle.test/api/v1/team/' => Http::response(['id' => 'team_connect', 'name' => 'Greplio - Main Street']),
            'https://bundle.test/api/v1/social-account/connect' => Http::response([
                'url' => 'https://accounts.google.com/o/oauth2/v2/auth?client_id=greplio',
            ]),
        ]);

        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Main Street']);
        $user->locations()->attach($location, ['tenant_id' => $tenant->id, 'access_level' => 'manager']);

        Livewire::test(ConnectGoogleBusiness::class, ['location' => $location->id])
            ->call('connect')
            ->assertRedirect('https://accounts.google.com/o/oauth2/v2/auth?client_id=greplio');

        $location->refresh();
        $this->assertSame('team_connect', $location->bundle_team_id);
        $this->assertSame('connecting', $location->google_connection_status);

        Http::assertSent(static fn (Request $request): bool => $request->hasHeader('x-api-key', 'test-bundle-key')
            && str_ends_with($request->url(), '/api/v1/team/')
            && $request['name'] === 'Greplio - Main Street');

        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/social-account/connect')
            && $request['teamId'] === 'team_connect'
            && $request['type'] === 'GOOGLE_BUSINESS'
            && str_contains((string) $request['redirectUrl'], '/google-callback')
            && str_contains((string) $request['redirectUrl'], 'attempt='));
        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/social-account/create-portal-link'));
    }

    public function test_team_creation_is_idempotent_per_location(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();

        Http::fake([
            'https://bundle.test/api/v1/team/' => Http::response(['id' => 'team_once', 'name' => 'Greplio - Branch']),
        ]);

        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Branch']);
        $user->locations()->attach($location, ['tenant_id' => $tenant->id, 'access_level' => 'manager']);

        $service = app(GoogleBusinessConnectionService::class);
        $this->assertSame('team_once', $service->ensureTeam($location));
        $this->assertSame('team_once', $service->ensureTeam($location->refresh()));

        Http::assertSentCount(1);
    }

    public function test_provider_cannot_redirect_the_customer_outside_google_authorization(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();

        Http::fake([
            'https://bundle.test/api/v1/team/' => Http::response(['id' => 'team_untrusted_redirect']),
            'https://bundle.test/api/v1/social-account/connect' => Http::response([
                'url' => 'https://malicious.example/oauth',
            ]),
        ]);

        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Main Street']);
        $user->locations()->attach($location, ['tenant_id' => $tenant->id, 'access_level' => 'manager']);

        Livewire::test(ConnectGoogleBusiness::class, ['location' => $location->id])
            ->call('connect')
            ->assertNoRedirect()
            ->assertSet('inlineError', __("I couldn't start the Google connection. Please try again in a moment."));
    }

    public function test_reconnect_page_does_not_show_a_premature_manual_check_action(): void
    {
        [$tenant, $user] = $this->tenantContext();

        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user->locations()->attach($location, ['tenant_id' => $tenant->id, 'access_level' => 'manager']);

        Livewire::test(ConnectGoogleBusiness::class, ['location' => $location->id])
            ->assertSee(__('Connect Google Business Profile'))
            ->assertSee(__('Finish later'))
            ->assertDontSee(__('Step 1 of 2'))
            ->assertDontSee(__("I've finished signing in"))
            ->assertDontSee(__('Check Google again'));
    }

    public function test_the_only_eligible_business_is_connected_without_asking(): void
    {
        Queue::fake();
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();
        $account = [
            'id' => 'account_1', 'type' => 'GOOGLE_BUSINESS', 'teamId' => 'team_single',
            'channels' => [['id' => 'google_single', 'name' => 'Only Business', 'address' => '1 Main Road']],
        ];
        Http::fake([
            'https://bundle.test/api/v1/social-account/by-type*' => Http::response($account),
            'https://bundle.test/api/v1/social-account/set-channel' => Http::response($account + ['externalId' => 'google_single']),
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'bundle_team_id' => 'team_single']);
        $user->locations()->attach($location, ['tenant_id' => $tenant->id, 'access_level' => 'manager']);

        $this->get(app(GoogleBusinessConnectionService::class)->callbackUrl($location, $tenant))
            ->assertRedirect(Overview::getUrl(['location' => $location->id], true, 'dashboard', $tenant));

        $this->assertSame('google_single', $location->refresh()->google_location_id);
    }

    public function test_callback_reconciles_google_channels_for_the_customer(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();

        Http::fake([
            'https://bundle.test/api/v1/social-account/by-type*' => Http::response([
                'id' => 'account_1',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_callback',
                'channels' => [
                    ['id' => 'google_1', 'name' => 'Main Street', 'address' => '1 Main Road'],
                    ['id' => 'google_2', 'name' => 'Second Street', 'address' => '2 Main Road'],
                ],
            ]),
        ]);

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Main Street',
            'bundle_team_id' => 'team_callback',
        ]);
        $user->locations()->attach($location, ['tenant_id' => $tenant->id, 'access_level' => 'manager']);

        $this->get(app(GoogleBusinessConnectionService::class)->callbackUrl($location, $tenant))
            ->assertRedirect(ConnectGoogleBusiness::getUrl(['location' => $location->id], true, 'dashboard', $tenant));

        $this->assertSame([
            ['id' => 'google_1', 'name' => 'Main Street', 'address' => '1 Main Road', 'avatar_url' => null],
            ['id' => 'google_2', 'name' => 'Second Street', 'address' => '2 Main Road', 'avatar_url' => null],
        ], session('google_business_channels'));

        $this->assertSame('account_1', $location->refresh()->google_account_id);
    }

    public function test_choosing_a_google_location_links_it_to_the_local_location(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();

        Http::fake([
            'https://bundle.test/api/v1/social-account/by-type*' => Http::response([
                'id' => 'account_1',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_choose',
                'externalId' => 'google_1',
                'channels' => [
                    ['id' => 'google_1', 'name' => 'Main Street', 'address' => '1 Main Road'],
                ],
            ]),
            'https://bundle.test/api/v1/social-account/set-channel' => Http::response([
                'id' => 'account_1',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_choose',
                'externalId' => 'google_1',
                'channels' => [
                    ['id' => 'google_1', 'name' => 'Main Street', 'address' => '1 Main Road'],
                ],
            ]),
        ]);

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Main Street',
            'bundle_team_id' => 'team_choose',
        ]);
        $user->locations()->attach($location, ['tenant_id' => $tenant->id, 'access_level' => 'manager']);

        Livewire::test(ConnectGoogleBusiness::class, ['location' => $location->id])
            ->set('selectedChannelId', 'google_1')
            ->call('addSelectedLocation')
            ->assertHasNoErrors()
            ->assertRedirect(Overview::getUrl(['location' => $location->id], true, 'dashboard', $tenant));

        $location->refresh();
        $this->assertSame('google_1', $location->google_location_id);
        $this->assertSame('Main Street', $location->google_location_name);
        $this->assertSame('1 Main Road', $location->google_location_address);
        $this->assertSame('connected', $location->google_connection_status);
        $this->assertNotNull($location->google_connected_at);
        $this->assertTrue($location->isGoogleConnected());

        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/social-account/set-channel')
            && $request['teamId'] === 'team_choose'
            && $request['channelId'] === 'google_1');
    }

    public function test_customers_without_bundle_social_configuration_get_no_provider_calls(): void
    {
        [$tenant, $user] = $this->tenantContext();
        config()->set('services.bundle_social.enabled', false);
        config()->set('services.bundle_social.api_key', null);
        Http::fake();

        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user->locations()->attach($location, ['tenant_id' => $tenant->id, 'access_level' => 'manager']);

        Livewire::test(ConnectGoogleBusiness::class, ['location' => $location->id])
            ->call('connect')
            ->assertOk();

        Http::assertNothingSent();
        $this->assertNull($location->refresh()->bundle_team_id);
    }

    public function test_a_customer_cannot_open_another_tenants_onboarding(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $foreignTenant = $this->createTenant();
        $foreignLocation = Location::factory()->create(['tenant_id' => $foreignTenant->id]);

        try {
            $this->get(ConnectGoogleBusiness::getUrl(
                ['location' => $foreignLocation->id],
                true,
                'dashboard',
                $tenant,
            ))->assertNotFound();
        } catch (HttpExceptionInterface $exception) {
            $this->assertContains($exception->getStatusCode(), [403, 404]);
        } catch (ModelNotFoundException) {
            $this->assertTrue(true);
        }
    }

    public function test_second_location_cannot_connect_the_same_google_profile(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();

        Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Already connected',
            'google_location_id' => 'google_existing',
            'google_connection_status' => 'connected',
        ]);

        Http::fake([
            'https://bundle.test/api/v1/social-account/by-type*' => Http::response([
                'id' => 'account_second',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_second',
                'channels' => [
                    ['id' => 'google_existing', 'name' => 'Duplicate profile', 'address' => '1 Same Street'],
                ],
            ]),
        ]);

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Second location',
            'bundle_team_id' => 'team_second',
        ]);
        $user->locations()->attach($location, [
            'tenant_id' => $tenant->id,
            'access_level' => LocationAccessLevel::MANAGER->value,
        ]);

        Livewire::test(ConnectGoogleBusiness::class, ['location' => $location->id])
            ->set('selectedChannelId', 'google_existing')
            ->call('addSelectedLocation')
            ->assertNoRedirect();

        $this->assertNull($location->refresh()->google_location_id);
        $this->assertSame('error', $location->google_connection_status);
        $this->assertSame(1, Location::query()->where('google_location_id', 'google_existing')->count());
    }

    public function test_viewer_cannot_connect_or_disconnect_a_location(): void
    {
        $tenant = $this->createTenant();
        $viewer = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $viewer, TenancyPermissionConstants::ROLE_STAFF_USER);

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'bundle_team_id' => 'team_viewer',
            'google_location_id' => 'google_viewer',
            'google_connection_status' => 'connected',
        ]);
        $viewer->locations()->attach($location, [
            'tenant_id' => $tenant->id,
            'access_level' => LocationAccessLevel::VIEWER->value,
        ]);

        $this->actingAs($viewer);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $this->expectException(HttpExceptionInterface::class);

        Livewire::test(ConnectGoogleBusiness::class, ['location' => $location->id])
            ->call('disconnect');
    }

    public function test_add_business_goes_to_google_and_an_approved_setup_goes_to_the_choice(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();
        Http::fake([
            'https://bundle.test/api/v1/team*' => Http::response(['id' => 'team_direct']),
            'https://bundle.test/api/v1/social-account/connect' => Http::response(['url' => 'https://accounts.google.com/o/oauth2/v2/auth?client_id=greplio']),
        ]);

        Livewire::withQueryParams(['start' => 1])->test(AddLocation::class)
            ->assertRedirect('https://accounts.google.com/o/oauth2/v2/auth?client_id=greplio');

        LocationOnboarding::query()->where('tenant_id', $tenant->id)->update(['status' => LocationOnboardingStatus::READY->value]);

        Livewire::test(Dashboard::class)->call('connectGoogleBusiness')
            ->assertRedirect(AddLocation::getUrl([], true, 'dashboard', $tenant));
    }
}
