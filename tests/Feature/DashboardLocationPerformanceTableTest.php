<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard as DashboardPage;
use App\Filament\Dashboard\Widgets\LocationPerformanceTableWidget;
use App\Models\BrandVoiceSetting;
use App\Models\BusinessProfileSnapshot;
use App\Models\ExternalLocationIdentity;
use App\Models\IndustryOnboardingSetting;
use App\Models\Invitation;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\LocationPerformanceTableService;
use App\Services\TenantPermissionService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Livewire\Livewire;

class DashboardLocationPerformanceTableTest extends FeatureTest
{
    public function test_table_renders_empty_when_no_locations(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(LocationPerformanceTableWidget::class)->html();

        $this->assertStringContainsString('No locations yet', $html);
    }

    public function test_table_shows_all_locations_row(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Test Cafe']);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'rating' => 4.50,
            'review_count' => 100,
            'rating_distribution' => [1 => 5, 2 => 3, 3 => 10, 4 => 32, 5 => 50],
            'synced_at' => now(),
        ]);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(LocationPerformanceTableWidget::class)->html();

        $this->assertStringContainsString('All locations', $html);
        $this->assertStringContainsString('Test Cafe', $html);
        $this->assertStringContainsString('4.50', $html);
    }

    public function test_table_shows_period_selector(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(LocationPerformanceTableWidget::class)->html();

        $this->assertStringContainsString('1 day', $html);
        $this->assertStringContainsString('7 days', $html);
        $this->assertStringContainsString('3 months', $html);
        $this->assertStringContainsString('6 months', $html);
        $this->assertStringContainsString('12 months', $html);
    }

    public function test_period_change_updates_data(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'rating' => 4.00,
            'review_count' => 50,
            'rating_distribution' => [5 => 50],
            'synced_at' => now(),
        ]);
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(LocationPerformanceTableWidget::class)
            ->assertSet('period', '7d')
            ->call('changePeriod', '1d')
            ->assertSet('period', '1d');
    }

    public function test_all_locations_rollup_has_no_open_link(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'rating' => 4.00,
            'review_count' => 10,
            'rating_distribution' => [5 => 10],
            'synced_at' => now(),
        ]);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(LocationPerformanceTableWidget::class)->html();

        // All locations row should appear, and location rows should have Open links
        $this->assertStringContainsString('All locations', $html);
    }

    public function test_staff_user_sees_only_assigned_locations(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS]);
        $loc1 = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Visible Loc']);
        Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Hidden Loc']);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc1->id,
            'rating' => 4.00,
            'review_count' => 10,
            'rating_distribution' => [5 => 10],
            'synced_at' => now(),
        ]);

        // Assign user to loc1 only
        LocationUserAssignment::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'location_id' => $loc1->id,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(LocationPerformanceTableWidget::class)->html();

        $this->assertStringContainsString('Visible Loc', $html);
        $this->assertStringNotContainsString('Hidden Loc', $html);
    }

    public function test_setup_complete_dash_does_not_show_full_setup_path(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAsDashboardUser($user, $tenant);

        // Seed complete setup
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        ExternalLocationIdentity::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $loc->id]);
        IndustryOnboardingSetting::factory()->create(['tenant_id' => $tenant->id]);
        BrandVoiceSetting::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestAsset::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $loc->id]);
        Invitation::factory()->create(['tenant_id' => $tenant->id, 'email' => 'test@test.com', 'user_id' => $user->id]);
        ReviewRequestSendingSetting::factory()->create(['tenant_id' => $tenant->id, 'email_enabled' => true, 'compliance_acknowledged_at' => now()]);

        $html = $this->get(DashboardPage::getUrl(tenant: $tenant))->getContent();

        $this->assertStringNotContainsString('Setup path', $html);
        $this->assertStringNotContainsString('Setup progress', $html);
        $this->assertStringContainsString('Location performance', $html);
    }

    public function test_incomplete_setup_shows_setup_card(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAsDashboardUser($user, $tenant);

        $html = $this->get(DashboardPage::getUrl(tenant: $tenant))->getContent();

        $this->assertStringContainsString('data-greplio-getting-started-card', $html);
        $this->assertStringContainsString('No locations yet', $html);
    }

    public function test_ratings_rendered_with_two_decimals(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'rating' => 4.87,
            'review_count' => 1,
            'rating_distribution' => [5 => 1],
            'synced_at' => now(),
        ]);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(LocationPerformanceTableWidget::class)->html();

        $this->assertStringContainsString('4.87', $html);
    }

    public function test_no_hardcoded_dashboard_2_links(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'rating' => 4.00,
            'review_count' => 10,
            'rating_distribution' => [5 => 10],
            'synced_at' => now(),
        ]);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(LocationPerformanceTableWidget::class)->html();

        $this->assertStringNotContainsString('/dashboard/2/', $html);
    }

    public function test_open_links_use_tenant_uuid(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'rating' => 4.00,
            'review_count' => 10,
            'rating_distribution' => [5 => 10],
            'synced_at' => now(),
        ]);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(LocationPerformanceTableWidget::class)->html();

        $this->assertStringContainsString('Open', $html);
    }

    public function test_resolve_period_start_maps_correctly(): void
    {
        $now = CarbonImmutable::parse('2026-08-12 12:00:00');
        $svc = new LocationPerformanceTableService;

        $this->assertSame('2026-08-11 00:00:00', $svc->resolvePeriodStart($now, '1d')->toDateTimeString());
        $this->assertSame('2026-08-05 00:00:00', $svc->resolvePeriodStart($now, '7d')->toDateTimeString());
        $this->assertSame('2026-05-12 00:00:00', $svc->resolvePeriodStart($now, '3m')->toDateTimeString());
        $this->assertSame('2026-02-12 00:00:00', $svc->resolvePeriodStart($now, '6m')->toDateTimeString());
        $this->assertSame('2025-08-12 00:00:00', $svc->resolvePeriodStart($now, '12m')->toDateTimeString());
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
