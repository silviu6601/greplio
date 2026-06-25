<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\BusinessProfileSnapshots\Pages\ListBusinessProfileSnapshots;
use App\Filament\Dashboard\Resources\Locations\Pages\ListLocations;
use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Services\Greplio\DataForSeoConnectionCheckService;
use App\Services\Greplio\DataForSeoLocationSyncDispatchService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Livewire\Livewire;

class DataForSeoLiveSyncReadinessTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_missing_credentials_returns_safe_message_without_http_call(): void
    {
        config()->set('services.dataforseo.login', null);
        config()->set('services.dataforseo.password', null);

        $result = app(DataForSeoConnectionCheckService::class)->check();

        $this->assertFalse($result['ok']);
        $this->assertSame('DataForSEO credentials missing', $result['title']);
        $this->assertSame('Add DATAFORSEO_LOGIN and DATAFORSEO_PASSWORD before running live syncs.', $result['message']);

        Http::assertNothingSent();
    }

    public function test_connection_check_does_not_leak_credentials(): void
    {
        config()->set('services.dataforseo.login', 'live-login@example.test');
        config()->set('services.dataforseo.password', 'super-secret-password');
        config()->set('services.dataforseo.base_url', 'https://api.dataforseo.test');

        Http::fake([
            'https://api.dataforseo.test/v3/appendix/user_data' => Http::response([
                'status_code' => 40100,
                'status_message' => 'Invalid live-login@example.test super-secret-password',
            ]),
        ]);

        $result = app(DataForSeoConnectionCheckService::class)->check();

        $this->assertFalse($result['ok']);
        $this->assertSame('DataForSEO connection failed', $result['title']);
        $this->assertStringNotContainsString('live-login@example.test', $result['message']);
        $this->assertStringNotContainsString('super-secret-password', $result['message']);
        $this->assertStringContainsString('[redacted]', $result['message']);
    }

    public function test_sync_reviews_action_dispatches_job_for_own_tenant_location(): void
    {
        Bus::fake();

        [$location, $identity] = $this->locationWithGoogleIdentity();

        $this->actAsTenantUser($location->tenant);

        Livewire::test(ListLocations::class)
            ->callTableAction('syncReviewsNow', $location);

        Bus::assertDispatched(DataForSeoReviewSyncJob::class, fn (DataForSeoReviewSyncJob $job): bool => $job->locationId === $location->id
            && $job->externalLocationIdentityId === $identity->id
            && $job->options['depth'] === 10
            && $job->options['trigger'] === 'dashboard_action');
        Bus::assertNotDispatched(DataForSeoBusinessProfileSyncJob::class);
        Http::assertNothingSent();
    }

    public function test_sync_profile_action_dispatches_job_for_own_tenant_location(): void
    {
        Bus::fake();

        [$location, $identity] = $this->locationWithGoogleIdentity();

        $this->actAsTenantUser($location->tenant);

        Livewire::test(ListLocations::class)
            ->callTableAction('syncBusinessProfileNow', $location);

        $syncRun = BusinessProfileSyncRun::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($syncRun);
        Bus::assertDispatched(DataForSeoBusinessProfileSyncJob::class, fn (DataForSeoBusinessProfileSyncJob $job): bool => $job->locationId === $location->id
            && $job->externalLocationIdentityId === $identity->id
            && $job->businessProfileSyncRunId === $syncRun->id);
        Bus::assertNotDispatched(DataForSeoReviewSyncJob::class);
        Http::assertNothingSent();
    }

    public function test_manual_location_refresh_actions_are_limited_per_location_action_day_without_blocking_dispatch_service(): void
    {
        Bus::fake();

        $tenant = $this->createTenant();
        [$reviewLocation] = $this->locationWithGoogleIdentity($tenant);
        [$profileLocation] = $this->locationWithGoogleIdentity($tenant);
        [$monitoringLocation] = $this->locationWithGoogleIdentity($tenant);

        $this->actAsTenantUser($reviewLocation->tenant);

        $component = Livewire::test(ListLocations::class);

        foreach (range(1, 11) as $attempt) {
            $component->callTableAction('syncReviewsNow', $reviewLocation);
            $component->callTableAction('syncBusinessProfileNow', $profileLocation);
            $component->callTableAction('syncAllNow', $monitoringLocation);
        }

        Bus::assertDispatchedTimes(DataForSeoReviewSyncJob::class, 20);
        Bus::assertDispatchedTimes(DataForSeoBusinessProfileSyncJob::class, 20);

        app(DataForSeoLocationSyncDispatchService::class)->dispatchReviewSync($reviewLocation->tenant, $reviewLocation);

        Bus::assertDispatchedTimes(DataForSeoReviewSyncJob::class, 21);
        Bus::assertDispatched(DataForSeoReviewSyncJob::class, fn (DataForSeoReviewSyncJob $job): bool => $job->locationId === $reviewLocation->id
            && $job->options['depth'] === 10);
        Http::assertNothingSent();
    }

    public function test_business_profiles_page_sync_action_dispatches_job_for_own_tenant_location(): void
    {
        Bus::fake();

        [$location, $identity] = $this->locationWithGoogleIdentity();

        $this->actAsTenantUser($location->tenant);

        Livewire::test(ListBusinessProfileSnapshots::class)
            ->callAction('syncBusinessProfileNow', [
                'location_id' => $location->id,
            ]);

        $syncRun = BusinessProfileSyncRun::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($syncRun);
        Bus::assertDispatched(DataForSeoBusinessProfileSyncJob::class, fn (DataForSeoBusinessProfileSyncJob $job): bool => $job->locationId === $location->id
            && $job->externalLocationIdentityId === $identity->id
            && $job->businessProfileSyncRunId === $syncRun->id);
        Bus::assertNotDispatched(DataForSeoReviewSyncJob::class);
        Http::assertNothingSent();
    }

    public function test_location_without_google_identity_fails_safely(): void
    {
        Bus::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $this->actAsTenantUser($tenant);

        Livewire::test(ListLocations::class)
            ->callTableAction('syncReviewsNow', $location);

        Bus::assertNothingDispatched();
        Http::assertNothingSent();
    }

    public function test_demo_fake_seeded_identity_is_blocked_from_live_sync_dispatch(): void
    {
        Bus::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJDemoBrightHarborAustin01',
            'place_id' => 'ChIJDemoBrightHarborAustin01',
            'cid' => '100000000000000001',
            'metadata' => [
                'source' => 'greplio-demo-seeder',
            ],
        ]);

        $this->actAsTenantUser($tenant);

        Livewire::test(ListLocations::class)
            ->callTableAction('syncReviewsNow', $location);

        Bus::assertNothingDispatched();
        Http::assertNothingSent();
    }

    public function test_fake_place_id_is_blocked_from_live_sync_dispatch(): void
    {
        Bus::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'external_id_type' => 'place_id',
            'external_id_value' => 'fake-place-id',
            'place_id' => 'fake-place-id',
            'cid' => null,
            'metadata' => [
                'source' => 'google_places_autocomplete',
            ],
        ]);

        $this->actAsTenantUser($tenant);

        Livewire::test(ListLocations::class)
            ->callTableAction('syncReviewsNow', $location);

        Bus::assertNothingDispatched();
        Http::assertNothingSent();
    }

    public function test_foreign_tenant_location_is_rejected(): void
    {
        Bus::fake();

        $tenant = $this->createTenant();
        $foreignTenant = $this->createTenant();
        $foreignLocation = Location::factory()->create([
            'tenant_id' => $foreignTenant->id,
        ]);

        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $foreignTenant->id,
            'location_id' => $foreignLocation->id,
            'provider_slug' => 'google',
            'external_id_type' => 'place_id',
            'external_id_value' => 'foreign-place-id',
            'place_id' => 'foreign-place-id',
            'cid' => null,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('current tenant');

        app(DataForSeoLocationSyncDispatchService::class)->dispatchReviewSync($tenant, $foreignLocation);

        Bus::assertNothingDispatched();
    }

    /**
     * @return array{0: Location, 1: ExternalLocationIdentity}
     */
    private function locationWithGoogleIdentity($tenant = null): array
    {
        $tenant ??= $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $identity = ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJa147K9HX3IAR-lwiGIQv9i4',
            'place_id' => 'ChIJa147K9HX3IAR-lwiGIQv9i4',
            'cid' => null,
            'metadata' => [
                'source' => 'google_places_autocomplete',
            ],
        ]);

        return [$location, $identity];
    }

    private function actAsTenantUser($tenant): void
    {
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
