<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\GreplioExecutiveDashboardService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

/**
 * Step 24H.2.1 — dashboard location links must use the canonical route key.
 *
 * `Location::getRouteKeyName()` is `uuid`, so any customer-visible location URL
 * built from the numeric database id resolves to a 404.
 */
class GreplioDashboardLocationLinkStep24H21Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        Http::preventStrayRequests();
    }

    public function test_dashboard_location_urls_use_the_location_uuid(): void
    {
        [$tenant, $admin, $locations] = $this->tenantWithLocations(2);

        $rows = app(GreplioExecutiveDashboardService::class)
            ->locations($tenant, $admin, $locations->pluck('id')->all(), '30d');

        $this->assertCount(2, $rows);

        foreach ($rows as $row) {
            $expected = $locations->firstWhere('id', $row['location_id']);
            $this->assertNotNull($expected, 'Dashboard row must belong to a tenant location.');

            $this->assertStringContainsString(
                (string) $expected->getRouteKey(),
                $row['url'],
                'Dashboard location links must contain the location uuid.',
            );

            $this->assertDoesNotMatchRegularExpression(
                '#/locations/\d+(/|$)#',
                $row['url'],
                'Dashboard location links must never use the numeric database id.',
            );
        }
    }

    public function test_dashboard_location_urls_resolve_to_the_correct_location_page(): void
    {
        [$tenant, $admin, $locations] = $this->tenantWithLocations(1);
        $location = $locations->first();

        $rows = app(GreplioExecutiveDashboardService::class)
            ->locations($tenant, $admin, [$location->id], '30d');

        $this->assertCount(1, $rows);

        $this->get($rows[0]['url'])
            ->assertSuccessful()
            ->assertSee((string) $location->name);
    }

    public function test_dashboard_location_links_stay_within_accessible_locations(): void
    {
        [$tenant, $admin, $locations] = $this->tenantWithLocations(1);

        $otherTenant = $this->createTenant();
        $otherLocation = Location::factory()->create([
            'tenant_id' => $otherTenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);

        $rows = app(GreplioExecutiveDashboardService::class)
            ->locations($tenant, $admin, $locations->pluck('id')->all(), '30d');

        $urls = array_column($rows, 'url');
        $joined = implode(' ', $urls);

        $this->assertStringNotContainsString((string) $otherLocation->getRouteKey(), $joined);
        $this->assertStringNotContainsString('/locations/'.$otherLocation->id, $joined);
    }

    public function test_location_route_key_is_still_uuid(): void
    {
        $this->assertSame('uuid', (new Location)->getRouteKeyName());
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Collection<int, Location>}
     */
    private function tenantWithLocations(int $count): array
    {
        $tenant = $this->createTenant();
        $admin = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $locations = collect(range(1, $count))->map(fn (int $index): Location => Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Link Venue '.$index,
            'status' => LocationStatus::ACTIVE,
        ]));

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $this->assertNotEmpty(
            app(LocationAccessService::class)->accessibleLocationIds($admin, $tenant)->all(),
        );

        return [$tenant, $admin, $locations];
    }
}
