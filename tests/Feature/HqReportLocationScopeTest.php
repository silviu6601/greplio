<?php

namespace Tests\Feature;

use App\Constants\ReportPeriodType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\Review;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\HqReportLocationScopeService;
use App\Services\Greplio\ReputationReportService;
use App\Services\TenantPermissionService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;

class HqReportLocationScopeTest extends FeatureTest
{
    public function test_hq_admin_report_includes_all_tenant_locations(): void
    {
        [$tenant, $report, $alpha, $beta, $gamma] = $this->reportFixture();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        $this->actingAsReportViewer($user, $tenant);
        $scopedReport = $this->scopedReport($report, $user, $tenant);

        $this->assertSame([$report->id], WeeklyReportResource::getEloquentQuery()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$alpha->id, $beta->id, $gamma->id], $scopedReport->metrics['location_ids']);
        $this->assertSame(3, $scopedReport->metrics['total_new_reviews']);
        $this->assertReportContainsLocations($scopedReport, ['Alpha HQ', 'Beta Branch', 'Gamma Office']);
    }

    public function test_user_with_view_all_locations_report_includes_all_tenant_locations(): void
    {
        [$tenant, $report, $alpha, $beta, $gamma] = $this->reportFixture();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);

        $this->actingAsReportViewer($user, $tenant);
        $scopedReport = $this->scopedReport($report, $user, $tenant);

        $this->assertEqualsCanonicalizing([$alpha->id, $beta->id, $gamma->id], $scopedReport->metrics['location_ids']);
        $this->assertSame(3, $scopedReport->metrics['total_new_reviews']);
    }

    public function test_location_manager_only_sees_assigned_location_in_hq_report_and_export(): void
    {
        [$tenant, $report, $alpha] = $this->reportFixture();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS]);
        $this->assignLocation($tenant, $user, $alpha);

        $this->actingAsReportViewer($user, $tenant);
        $scopedReport = $this->scopedReport($report, $user, $tenant);
        $html = view('greplio.hq-reports.pdf', ['report' => $report->loadMissing('tenant')])->render();

        $this->assertSame([$report->id], WeeklyReportResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$alpha->id], $scopedReport->metrics['location_ids']);
        $this->assertSame(1, $scopedReport->metrics['total_new_reviews']);
        $this->assertStringContainsString('Alpha HQ', $html);
        $this->assertStringNotContainsString('Beta Branch', $html);
        $this->assertStringNotContainsString('Gamma Office', $html);
        $this->assertStringNotContainsString('Other Tenant Location', $html);
    }

    public function test_regional_manager_assigned_to_two_locations_only_sees_those_locations(): void
    {
        [$tenant, $report, $alpha, $beta] = $this->reportFixture();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS]);
        $this->assignLocation($tenant, $user, $alpha, LocationUserAssignment::ROLE_REGIONAL_MANAGER);
        $this->assignLocation($tenant, $user, $beta, LocationUserAssignment::ROLE_REGIONAL_MANAGER);

        $this->actingAsReportViewer($user, $tenant);
        $scopedReport = $this->scopedReport($report, $user, $tenant);

        $this->assertEqualsCanonicalizing([$alpha->id, $beta->id], $scopedReport->metrics['location_ids']);
        $this->assertSame(2, $scopedReport->metrics['total_new_reviews']);
        $this->assertReportContainsLocations($scopedReport, ['Alpha HQ', 'Beta Branch']);
        $this->assertReportDoesNotContainLocations($scopedReport, ['Gamma Office', 'Other Tenant Location']);
    }

    public function test_unassigned_tenant_user_sees_no_hq_report_location_data(): void
    {
        [$tenant, $report] = $this->reportFixture();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS]);

        $this->actingAsReportViewer($user, $tenant);
        $scopedReport = $this->scopedReport($report, $user, $tenant);

        $this->assertTrue(WeeklyReportResource::getEloquentQuery()->pluck('id')->isEmpty());
        $this->assertSame([], $scopedReport->metrics['location_ids']);
        $this->assertSame(0, $scopedReport->metrics['total_new_reviews']);
        $this->assertReportDoesNotContainLocations($scopedReport, ['Alpha HQ', 'Beta Branch', 'Gamma Office', 'Other Tenant Location']);
    }

    public function test_cross_tenant_location_data_never_appears_in_scoped_report(): void
    {
        [$tenant, $report, $alpha] = $this->reportFixture();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS]);
        $this->assignLocation($tenant, $user, $alpha);

        $this->actingAsReportViewer($user, $tenant);
        $scopedReport = $this->scopedReport($report, $user, $tenant);

        $this->assertReportDoesNotContainLocations($scopedReport, ['Other Tenant Location']);
        $this->assertStringNotContainsString('Other Tenant Location', $scopedReport->summary_text);
    }

    /**
     * @return array{0: Tenant, 1: WeeklyReport, 2: Location, 3: Location, 4: Location}
     */
    private function reportFixture(): array
    {
        $tenant = $this->createTenant();
        $periodStart = CarbonImmutable::parse('2026-05-18')->startOfDay();
        $periodEnd = CarbonImmutable::parse('2026-05-24')->endOfDay();

        $alpha = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Alpha HQ']);
        $beta = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Beta Branch']);
        $gamma = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Gamma Office']);
        $otherTenantLocation = Location::factory()->create(['name' => 'Other Tenant Location']);

        Review::factory()->create(['location_id' => $alpha->id, 'rating' => 5, 'reviewed_at' => $periodStart->addDay()]);
        Review::factory()->create(['location_id' => $beta->id, 'rating' => 2, 'is_risky' => true, 'reviewed_at' => $periodStart->addDays(2)]);
        Review::factory()->create(['location_id' => $gamma->id, 'rating' => 4, 'reviewed_at' => $periodStart->addDays(3)]);
        Review::factory()->create(['location_id' => $otherTenantLocation->id, 'rating' => 1, 'is_risky' => true, 'reviewed_at' => $periodStart->addDay()]);

        $report = app(ReputationReportService::class)->generateReport(
            $tenant,
            ReportPeriodType::WEEKLY,
            $periodStart,
            $periodEnd,
        );

        return [$tenant, $report, $alpha, $beta, $gamma];
    }

    private function assignLocation(Tenant $tenant, User $user, Location $location, ?string $role = LocationUserAssignment::ROLE_LOCATION_MANAGER): void
    {
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
            'assignment_role' => $role,
        ]);
    }

    private function actingAsReportViewer(User $user, Tenant $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }

    private function scopedReport(WeeklyReport $report, User $user, Tenant $tenant): WeeklyReport
    {
        return app(HqReportLocationScopeService::class)->reportForViewer($report->loadMissing('tenant'), $user, $tenant);
    }

    /**
     * @param  array<int, string>  $locationNames
     */
    private function assertReportContainsLocations(WeeklyReport $report, array $locationNames): void
    {
        $names = $this->reportLocationNames($report);

        foreach ($locationNames as $locationName) {
            $this->assertContains($locationName, $names);
        }
    }

    /**
     * @param  array<int, string>  $locationNames
     */
    private function assertReportDoesNotContainLocations(WeeklyReport $report, array $locationNames): void
    {
        $names = $this->reportLocationNames($report);

        foreach ($locationNames as $locationName) {
            $this->assertNotContains($locationName, $names);
        }
    }

    /**
     * @return array<int, string>
     */
    private function reportLocationNames(WeeklyReport $report): array
    {
        return collect($report->metrics['best_performing_locations'] ?? [])
            ->merge($report->metrics['weakest_riskiest_locations'] ?? [])
            ->pluck('location_name')
            ->unique()
            ->values()
            ->all();
    }
}
