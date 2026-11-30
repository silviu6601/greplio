<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\Onboarding\AddLocation;
use App\Filament\Dashboard\Pages\Onboarding\ConnectGoogleBusiness;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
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

    public function test_adding_a_location_creates_a_tenant_scoped_location_and_assigns_the_creator(): void
    {
        [$tenant, $user] = $this->tenantContext();

        Livewire::test(AddLocation::class)
            ->set('name', 'Main Street')
            ->call('submit')
            ->assertHasNoErrors()
            ->assertRedirect();

        $location = Location::query()->where('tenant_id', $tenant->id)->firstOrFail();

        $this->assertSame('Main Street', $location->name);
        $this->assertTrue($user->locations()->whereKey($location->id)->exists());
    }

    public function test_dashboard_primary_action_opens_the_add_location_step(): void
    {
        [$tenant] = $this->tenantContext();

        Livewire::test(Dashboard::class)
            ->call('addFirstLocation')
            ->assertRedirect(AddLocation::getUrl([], true, 'dashboard', $tenant));
    }

    public function test_connect_creates_an_isolated_team_and_redirects_to_the_hosted_google_flow(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();

        Http::fake([
            'https://bundle.test/api/v1/team/' => Http::response(['id' => 'team_connect', 'name' => 'Greplio - Main Street']),
            'https://bundle.test/api/v1/social-account/create-portal-link/' => Http::response(['url' => 'https://connect.bundle.test/session']),
        ]);

        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Main Street']);
        $user->locations()->attach($location, ['tenant_id' => $tenant->id, 'access_level' => 'manager']);

        Livewire::test(ConnectGoogleBusiness::class, ['location' => $location->id])
            ->call('connect')
            ->assertRedirect('https://connect.bundle.test/session');

        $location->refresh();
        $this->assertSame('team_connect', $location->bundle_team_id);
        $this->assertSame('connecting', $location->google_connection_status);

        Http::assertSent(static fn (Request $request): bool => $request->hasHeader('x-api-key', 'test-bundle-key')
            && str_ends_with($request->url(), '/api/v1/team/')
            && $request['name'] === 'Greplio - Main Street');

        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/social-account/create-portal-link/')
            && $request['teamId'] === 'team_connect'
            && $request['socialAccountTypes'] === ['GOOGLE_BUSINESS']
            && str_contains((string) $request['redirectUrl'], '/google-callback'));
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

    public function test_callback_reconciles_google_channels_for_the_customer(): void
    {
        [$tenant, $user] = $this->tenantContext();
        $this->configureBundleSocial();

        Http::fake([
            'https://bundle.test/api/v1/social-account/by-type*' => Http::response([
                'id' => 'account_1',
                'type' => 'GOOGLE_BUSINESS',
                'channels' => [
                    ['id' => 'google_1', 'name' => 'Main Street', 'address' => '1 Main Road'],
                ],
            ]),
        ]);

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Main Street',
            'bundle_team_id' => 'team_callback',
        ]);
        $user->locations()->attach($location, ['tenant_id' => $tenant->id, 'access_level' => 'manager']);

        $this->get(route('onboarding.google.callback', [
            'tenant' => $tenant->uuid,
            'location' => $location->id,
        ]))->assertRedirect(ConnectGoogleBusiness::getUrl(['location' => $location->id], true, 'dashboard', $tenant));

        $this->assertSame([
            ['id' => 'google_1', 'name' => 'Main Street', 'address' => '1 Main Road', 'avatar_url' => null],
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
            ->call('chooseLocation', 'google_1')
            ->assertRedirect(Dashboard::getUrl([], true, 'dashboard', $tenant));

        $location->refresh();
        $this->assertSame('google_1', $location->google_location_id);
        $this->assertSame('Main Street', $location->google_location_name);
        $this->assertSame('1 Main Road', $location->google_location_address);
        $this->assertSame('connected', $location->google_connection_status);
        $this->assertNotNull($location->google_connected_at);
        $this->assertTrue($location->isGoogleConnected());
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
}
