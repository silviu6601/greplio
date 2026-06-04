<?php

namespace Tests\Feature;

use App\Constants\ReputationTaskStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Services\Greplio\WeeklyReportService;
use Carbon\CarbonImmutable;

class WeeklyReportServiceTest extends FeatureTest
{
    public function test_report_is_tenant_scoped_and_excludes_another_tenants_data(): void
    {
        [$tenantA, $tenantB, $periodStart, $periodEnd] = $this->seedReportScenario();

        $report = app(WeeklyReportService::class)->generateForTenant($tenantA, $periodStart, $periodEnd);

        $this->assertSame($tenantA->id, $report->tenant_id);
        $this->assertStringNotContainsString('Other Tenant Location', $report->summary_text);
        $this->assertNotContains('Other Tenant Location', collect($report->metrics['best_performing_locations'])->pluck('location_name')->all());
        $this->assertNotContains('Other Tenant Location', collect($report->metrics['weakest_riskiest_locations'])->pluck('location_name')->all());
        $this->assertDatabaseMissing('weekly_reports', [
            'tenant_id' => $tenantB->id,
            'period_start' => $periodStart->toDateString(),
            'period_end' => $periodEnd->toDateString(),
        ]);
    }

    public function test_metrics_count_only_the_tenants_data(): void
    {
        [$tenantA,, $periodStart, $periodEnd] = $this->seedReportScenario();

        $report = app(WeeklyReportService::class)->generateForTenant($tenantA, $periodStart, $periodEnd);

        $this->assertSame(2, $report->metrics['total_new_reviews']);
        $this->assertSame(3.5, $report->metrics['average_rating']);
        $this->assertSame(1, $report->metrics['open_risk_alerts']);
        $this->assertSame(1, $report->metrics['reply_drafts_needing_approval']);
        $this->assertSame(1, $report->metrics['reputation_tasks_completed']);
        $this->assertSame(2, $report->metrics['overdue_or_open_tasks']);
    }

    public function test_risky_and_unanswered_reviews_appear_in_metrics(): void
    {
        [$tenantA,, $periodStart, $periodEnd] = $this->seedReportScenario();

        $report = app(WeeklyReportService::class)->generateForTenant($tenantA, $periodStart, $periodEnd);

        $this->assertSame(1, $report->metrics['unanswered_reviews']);
        $this->assertSame(1, $report->metrics['risky_reviews']);
        $this->assertStringContainsString('1 unanswered reviews', $report->summary_text);
        $this->assertStringContainsString('1 risky reviews', $report->summary_text);
    }

    public function test_recommended_actions_are_generated(): void
    {
        [$tenantA,, $periodStart, $periodEnd] = $this->seedReportScenario();

        $report = app(WeeklyReportService::class)->generateForTenant($tenantA, $periodStart, $periodEnd);

        $this->assertContains('Reply to 1 unanswered reviews from this report period.', $report->recommended_actions);
        $this->assertContains('Triage risky reviews and resolve open risk alerts.', $report->recommended_actions);
        $this->assertContains('Approve or revise reply drafts waiting for approval.', $report->recommended_actions);
        $this->assertContains('Close overdue and open reputation tasks before the next weekly review.', $report->recommended_actions);
    }

    /**
     * @return array{0: Tenant, 1: Tenant, 2: CarbonImmutable, 3: CarbonImmutable}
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

        return [$tenantA, $tenantB, $periodStart, $periodEnd];
    }
}
