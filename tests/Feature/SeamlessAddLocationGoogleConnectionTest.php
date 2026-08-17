<?php

namespace Tests\Feature;

use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Constants\SubscriptionStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\Locations\Pages\AddLocationFromGoogle;
use App\Jobs\Greplio\BootstrapLocationMonitoringJob;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Product;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Models\Subscription;
use App\Services\Greplio\LocationConnectionHealthService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class SeamlessAddLocationGoogleConnectionTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        Http::preventStrayRequests();
    }

    public function test_save_location_starts_dataforseo_and_continues_to_google_connection(): void
    {
        [$tenant, $user] = $this->tenantUser();
        $this->actingAsDashboardUser($user, $tenant);
        Bus::fake();

        $component = Livewire::test(AddLocationFromGoogle::class)
            ->set('place_id', 'ChIJSeamlessPlace123')
            ->set('name', 'Seamless Dental')
            ->set('formatted_address', '123 Main St, Austin, TX 78701, USA')
            ->set('google_maps_url', 'https://maps.google.com/?cid=1234567890')
            ->set('raw_place_payload_json', json_encode([
                'place_id' => 'ChIJSeamlessPlace123',
                'name' => 'Seamless Dental',
                'formatted_address' => '123 Main St, Austin, TX 78701, USA',
                'url' => 'https://maps.google.com/?cid=1234567890',
                'source' => 'google_places_autocomplete',
            ]))
            ->call('save')
            ->assertHasNoErrors();

        $location = Location::query()->where('tenant_id', $tenant->id)->where('name', 'Seamless Dental')->firstOrFail();
        $component->assertRedirect(LocationResource::getUrl('connect-google', [
            'record' => $location,
        ], true, 'dashboard', tenant: $tenant));

        Bus::assertDispatched(BootstrapLocationMonitoringJob::class);
        Http::assertNothingSent();
    }

    public function test_connect_page_can_be_skipped_and_keeps_location_read_only(): void
    {
        [$tenant, $user] = $this->tenantUser();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->readIdentity($location);
        $this->actingAsDashboardUser($user, $tenant);

        $this->get(LocationResource::getUrl('connect-google', [
            'record' => $location,
        ], true, 'dashboard', tenant: $tenant))
            ->assertSee('Connect Google Business')
            ->assertSee('Do this later');

        $health = app(LocationConnectionHealthService::class)->forLocation($location);

        $this->assertSame('read_only', $health['state']);
        $this->assertFalse($health['posting_ready']);
        $this->assertFalse($health['review_reply_ready']);
    }

    public function test_connect_page_shows_multiple_destinations_without_internal_ids(): void
    {
        [$tenant, $user] = $this->tenantUser();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $workspace = SocialWorkspace::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => SocialProvider::BUNDLE_SOCIAL,
            'external_team_id' => 'team_seamless',
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => SocialWorkspaceStatus::ACTIVE,
            'name' => 'Seamless workspace',
        ]);
        $connection = SocialConnection::query()->create([
            'tenant_id' => $tenant->id,
            'social_workspace_id' => $workspace->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_social_account_id' => 'sa_seamless',
            'status' => SocialConnectionStatus::CONNECTED,
        ]);
        SocialDestination::query()->create([
            'tenant_id' => $tenant->id,
            'social_connection_id' => $connection->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_channel_id' => 'channel_a',
            'external_destination_id' => 'accounts/test/locations/a',
            'name' => 'Dental Downtown',
            'address' => '123 Main St',
            'destination_identity_hash' => hash('sha256', 'channel_a'),
            'status' => 'discovered',
        ]);
        SocialDestination::query()->create([
            'tenant_id' => $tenant->id,
            'social_connection_id' => $connection->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_channel_id' => 'channel_b',
            'external_destination_id' => 'accounts/test/locations/b',
            'name' => 'Dental North',
            'address' => '555 North St',
            'destination_identity_hash' => hash('sha256', 'channel_b'),
            'status' => 'discovered',
        ]);
        $this->actingAsDashboardUser($user, $tenant);

        $this->get(LocationResource::getUrl('connect-google', [
            'record' => $location,
        ], true, 'dashboard', tenant: $tenant))
            ->assertSee('Dental Downtown')
            ->assertSee('Dental North')
            ->assertDontSee('channel_a')
            ->assertDontSee('channel_b')
            ->assertDontSee('sa_seamless');
    }

    private function tenantUser(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
        ]);
        $product = Product::factory()->create(['metadata' => ['max_locations' => 10]]);
        $plan = Plan::factory()->create(['product_id' => $product->id]);
        Subscription::factory()->create([
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::ACTIVE->value,
            'ends_at' => now()->addMonth(),
        ]);

        return [$tenant, $user];
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }

    private function readIdentity(Location $location): ExternalLocationIdentity
    {
        return ExternalLocationIdentity::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'provider_location_id' => 'ChIJSeamlessReadIdentity',
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJSeamlessReadIdentity',
            'place_id' => 'ChIJSeamlessReadIdentity',
            'cid' => '1234567890123456789',
            'metadata' => ['source' => 'seamless_add_location_test'],
            'last_verified_at' => now(),
        ]);
    }
}
