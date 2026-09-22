<?php

namespace Tests\Feature;

use App\Constants\ReportLocationScope;
use App\Constants\ReportPeriodType;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Services\Greplio\ReputationReportService;
use App\Services\Greplio\WeeklyReportService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;

class WeeklyReportServiceTest extends FeatureTest
{
    public function test_existing_weekly_report_behavior_still_generates_all_location_weekly_report(): void
    {
        [$tenantA,, $periodStart, $periodEnd] = $this->seedReportScenario();

        $report = app(WeeklyReportService::class)->generateForTenant($tenantA, $periodStart, $periodEnd);

        $this->assertSame(ReportPeriodType::WEEKLY, $report->period_type);
        $this->assertSame(ReportLocationScope::ALL, $report->location_scope);
        $this->assertNull($report->location_ids);
        $this->assertSame(2, $report->metrics['total_new_reviews']);
        $this->assertSame(3.5, $report->metrics['average_rating']);
    }

    public function test_daily_report_uses_selected_day_range(): void
    {
        [$tenantA,, , , , $riskyLocation] = $this->seedReportScenario();

        $report = app(ReputationReportService::class)->generateDailyReport(
            $tenantA,
            Carbon::parse('2026-05-20'),
            [$riskyLocation->id],
        );

        $this->assertSame(ReportPeriodType::DAILY, $report->period_type);
        $this->assertSame('2026-05-20', $report->period_start->toDateString());
        $this->assertSame('2026-05-20', $report->period_end->toDateString());
        $this->assertSame(1, $report->metrics['total_new_reviews']);
        $this->assertSame([$riskyLocation->id], $report->location_ids);
    }

    public function test_monthly_report_uses_month_range(): void
    {
        [$tenantA] = $this->seedReportScenario();

        $report = app(ReputationReportService::class)->generateMonthlyReport(
            $tenantA,
            Carbon::parse('2026-05-15'),
        );

        $this->assertSame(ReportPeriodType::MONTHLY, $report->period_type);
        $this->assertSame('2026-05-01', $report->period_start->toDateString());
        $this->assertSame('2026-05-31', $report->period_end->toDateString());
        $this->assertSame(3, $report->metrics['total_new_reviews']);
    }

    public function test_custom_report_uses_exact_range(): void
    {
        [$tenantA] = $this->seedReportScenario();

        $report = app(ReputationReportService::class)->generateCustomReport(
            $tenantA,
            Carbon::parse('2026-05-19'),
            Carbon::parse('2026-05-19'),
        );

        $this->assertSame(ReportPeriodType::CUSTOM, $report->period_type);
        $this->assertSame('2026-05-19', $report->period_start->toDateString());
        $this->assertSame('2026-05-19', $report->period_end->toDateString());
        $this->assertSame(1, $report->metrics['total_new_reviews']);
    }

    public function test_empty_location_ids_include_all_tenant_locations(): void
    {
        [$tenantA,, $periodStart, $periodEnd, $strongLocation, $riskyLocation] = $this->seedReportScenario();

        $report = app(ReputationReportService::class)->generateReport(
            $tenantA,
            ReportPeriodType::WEEKLY,
            $periodStart,
            $periodEnd,
        );

        $this->assertSame(ReportLocationScope::ALL, $report->location_scope);
        $this->assertNull($report->location_ids);
        $this->assertEqualsCanonicalizing([
            $strongLocation->id,
            $riskyLocation->id,
        ], $report->metrics['location_ids']);
        $this->assertSame(2, $report->metrics['total_new_reviews']);
    }

    public function test_one_location_id_includes_only_that_location(): void
    {
        [$tenantA,, $periodStart, $periodEnd, $strongLocation, $riskyLocation] = $this->seedReportScenario();

        $report = app(ReputationReportService::class)->generateReport(
            $tenantA,
            ReportPeriodType::WEEKLY,
            $periodStart,
            $periodEnd,
            [$riskyLocation->id],
        );

        $this->assertSame(ReportLocationScope::SINGLE, $report->location_scope);
        $this->assertSame([$riskyLocation->id], $report->location_ids);
        $this->assertSame(1, $report->metrics['total_new_reviews']);
        $this->assertNotContains('Strong Tenant Location', collect($report->metrics['best_performing_locations'])->pluck('location_name')->all());
        $this->assertNotSame($strongLocation->id, $report->metrics['location_ids'][0]);
    }

    public function test_multiple_location_ids_include_only_selected_locations(): void
    {
        [$tenantA,, $periodStart, $periodEnd, $strongLocation, $riskyLocation] = $this->seedReportScenario();

        $excludedLocation = Location::factory()->create([
            'tenant_id' => $tenantA->id,
            'name' => 'Excluded Tenant Location',
        ]);
        Review::factory()->create([
            'location_id' => $excludedLocation->id,
            'rating' => 5,
            'is_answered' => true,
            'is_risky' => false,
            'reviewed_at' => $periodStart->addDays(2),
        ]);

        $report = app(ReputationReportService::class)->generateReport(
            $tenantA,
            ReportPeriodType::WEEKLY,
            $periodStart,
            $periodEnd,
            [$strongLocation->id, $riskyLocation->id],
        );

        $this->assertSame(ReportLocationScope::SELECTED, $report->location_scope);
        $this->assertEqualsCanonicalizing([$strongLocation->id, $riskyLocation->id], $report->location_ids);
        $this->assertSame(2, $report->metrics['total_new_reviews']);
        $this->assertNotContains('Excluded Tenant Location', collect($report->metrics['best_performing_locations'])->pluck('location_name')->all());
    }

    public function test_foreign_tenant_location_ids_are_rejected(): void
    {
        [$tenantA,, $periodStart, $periodEnd, , , $otherTenantLocation] = $this->seedReportScenario();

        $this->expectException(InvalidArgumentException::class);

        app(ReputationReportService::class)->generateReport(
            $tenantA,
            ReportPeriodType::WEEKLY,
            $periodStart,
            $periodEnd,
            [$otherTenantLocation->id],
        );
    }

    public function test_reports_are_tenant_isolated(): void
    {
        [$tenantA, $tenantB, $periodStart, $periodEnd] = $this->seedReportScenario();

        $report = app(ReputationReportService::class)->generateReport(
            $tenantA,
            ReportPeriodType::WEEKLY,
            $periodStart,
            $periodEnd,
        );

        $this->assertSame($tenantA->id, $report->tenant_id);
        $this->assertStringNotContainsString('Other Tenant Location', $report->summary_text);
        $this->assertNotContains('Other Tenant Location', collect($report->metrics['best_performing_locations'])->pluck('location_name')->all());
        $this->assertNotContains('Other Tenant Location', collect($report->metrics['weakest_riskiest_locations'])->pluck('location_name')->all());
        $this->assertDatabaseMissing('weekly_reports', [
            'tenant_id' => $tenantB->id,
            'period_type' => ReportPeriodType::WEEKLY,
            'period_start' => $periodStart->toDateString(),
            'period_end' => $periodEnd->toDateString(),
        ]);
    }

    public function test_metrics_and_recommended_actions_are_generated_for_scoped_reports(): void
    {
        [$tenantA,, $periodStart, $periodEnd, , $riskyLocation] = $this->seedReportScenario();

        $report = app(ReputationReportService::class)->generateReport(
            $tenantA,
            ReportPeriodType::WEEKLY,
            $periodStart,
            $periodEnd,
            [$riskyLocation->id],
        );

        $this->assertSame(1, $report->metrics['unanswered_reviews']);
        $this->assertSame(1, $report->metrics['risky_reviews']);
        $this->assertSame(1, $report->metrics['open_risk_alerts']);
        $this->assertSame(1, $report->metrics['reply_drafts_needing_approval']);
        $this->assertContains('Reply to 1 unanswered reviews from this report period.', $report->recommended_actions);
        $this->assertContains('Triage risky reviews and resolve open risk alerts.', $report->recommended_actions);
        $this->assertContains('Approve or revise reply drafts waiting for approval.', $report->recommended_actions);
    }

    public function test_filament_routes_and_resource_labels_still_work(): void
    {
        $this->assertTrue(Route::has('filament.dashboard.resources.weekly-reports.index'));
        $this->assertTrue(Route::has('filament.dashboard.resources.weekly-reports.view'));
        /* Step 33B.1 — customer copy no longer says "HQ". */
        $this->assertSame('Report History', WeeklyReportResource::getNavigationLabel());
        $this->assertSame('Report History', WeeklyReportResource::getPluralModelLabel());
        $this->assertSame('Report', WeeklyReportResource::getModelLabel());
        $this->assertSame('Reports', WeeklyReportResource::getNavigationGroup());
    }

    /**
     * @return array{0: Tenant, 1: Tenant, 2: CarbonImmutable, 3: CarbonImmutable, 4: Location, 5: Location, 6: Location}
     */
    private function seedReportScenario(): array
    {
        $periodStart = CarbonImmutable::parse('2026-05-18')->startOfDay();
        $periodEnd = CarbonImmutable::parse('2026-05-24')->endOfDay();

        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();

        $strongLocation = Location::factory()->create([
            'tenant_id' => $tenantA->id,
            'name' => 'Strong Tenant Location',
        ]);
        $riskyLocation = Location::factory()->create([
            'tenant_id' => $tenantA->id,
            'name' => 'Risky Tenant Location',
        ]);
        $otherTenantLocation = Location::factory()->create([
            'tenant_id' => $tenantB->id,
            'name' => 'Other Tenant Location',
        ]);

        Review::factory()->create([
            'location_id' => $strongLocation->id,
            'rating' => 5,
            'is_answered' => true,
            'is_risky' => false,
            'reviewed_at' => $periodStart->addDay(),
        ]);

        $riskyReview = Review::factory()->create([
            'location_id' => $riskyLocation->id,
            'rating' => 2,
            'is_answered' => false,
            'is_risky' => true,
            'reviewed_at' => $periodStart->addDays(2),
        ]);

        Review::factory()->create([
            'location_id' => $strongLocation->id,
            'rating' => 1,
            'is_answered' => false,
            'is_risky' => true,
            'reviewed_at' => $periodStart->subWeek(),
        ]);

        $otherTenantReview = Review::factory()->create([
            'location_id' => $otherTenantLocation->id,
            'rating' => 1,
            'is_answered' => false,
            'is_risky' => true,
            'reviewed_at' => $periodStart->addDay(),
        ]);

        ReviewRiskAlert::factory()->create([
            'review_id' => $riskyReview->id,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $otherTenantReview->id,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        ReviewReplyDraft::factory()->create([
            'review_id' => $riskyReview->id,
            'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL,
        ]);
        ReviewReplyDraft::factory()->create([
            'review_id' => $otherTenantReview->id,
            'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL,
        ]);

        ReputationTask::factory()->create([
            'location_id' => $strongLocation->id,
            'status' => ReputationTaskStatus::COMPLETED,
            'completed_at' => $periodStart->addDays(3),
        ]);
        ReputationTask::factory()->create([
            'location_id' => $riskyLocation->id,
            'status' => ReputationTaskStatus::OPEN,
            'due_at' => $periodStart->addDay(),
        ]);
        ReputationTask::factory()->create([
            'location_id' => $riskyLocation->id,
            'status' => ReputationTaskStatus::IN_PROGRESS,
            'due_at' => $periodEnd->addDay(),
        ]);
        ReputationTask::factory()->create([
            'location_id' => $otherTenantLocation->id,
            'status' => ReputationTaskStatus::OPEN,
            'due_at' => $periodStart->addDay(),
        ]);

        return [
            $tenantA,
            $tenantB,
            $periodStart,
            $periodEnd,
            $strongLocation,
            $riskyLocation,
            $otherTenantLocation,
        ];
    }
}
