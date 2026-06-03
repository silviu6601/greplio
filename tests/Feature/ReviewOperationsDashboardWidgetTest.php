<?php

namespace Tests\Feature;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Widgets\ReviewOperationsOverviewWidget;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Services\Greplio\ReviewOperationsMetricsService;
use Filament\Facades\Filament;

class ReviewOperationsDashboardWidgetTest extends FeatureTest
{
    public function test_review_operations_metrics_are_tenant_scoped(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();

        $locationA = Location::factory()->create([
            'tenant_id' => $tenantA->id,
        ]);
        $locationB = Location::factory()->create([
            'tenant_id' => $tenantB->id,
        ]);

        $oldAnsweredReview = Review::factory()->create([
            'location_id' => $locationA->id,
            'rating' => 4,
            'is_answered' => true,
            'is_risky' => false,
            'created_at' => now()->subWeeks(2),
        ]);
        $newUnansweredRiskyReview = Review::factory()->create([
            'location_id' => $locationA->id,
            'rating' => 2,
            'is_answered' => false,
            'is_risky' => true,
            'created_at' => now(),
        ]);
        Review::factory()->create([
            'location_id' => $tenantB->locations()->first()?->id ?? $locationB->id,
            'rating' => 1,
            'is_answered' => false,
            'is_risky' => true,
            'created_at' => now(),
        ]);

        ReviewRiskAlert::factory()->create([
            'review_id' => $newUnansweredRiskyReview->id,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $oldAnsweredReview->id,
            'status' => ReviewRiskAlertStatus::RESOLVED,
        ]);

        ReviewReplyDraft::factory()->create([
            'review_id' => $newUnansweredRiskyReview->id,
            'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL,
        ]);
        ReviewReplyDraft::factory()->create([
            'review_id' => $oldAnsweredReview->id,
            'status' => ReviewReplyDraftStatus::DRAFT,
        ]);

        $metrics = app(ReviewOperationsMetricsService::class)->metricsForTenant($tenantA);

        $this->assertSame(2, $metrics['total_reviews']);
        $this->assertSame(1, $metrics['new_reviews_this_week']);
        $this->assertSame(1, $metrics['unanswered_reviews']);
        $this->assertSame(1, $metrics['open_risk_alerts']);
        $this->assertSame(1, $metrics['reply_drafts_needing_approval']);
        $this->assertSame(3.0, $metrics['average_rating']);
        $this->assertSame(1, $metrics['risky_reviews']);
    }

    public function test_review_operations_widget_requires_view_review_permission(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $this->assertFalse(ReviewOperationsOverviewWidget::canView());

        $userWithPermission = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);

        $this->actingAs($userWithPermission);
        $this->setDashboardTenant($tenant);

        $this->assertTrue(ReviewOperationsOverviewWidget::canView());
    }

    public function test_review_operations_widget_returns_false_without_authenticated_user(): void
    {
        $this->assertFalse(ReviewOperationsOverviewWidget::canView());
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(
            Filament::getPanel('dashboard'),
        );

        Filament::setTenant($tenant);
    }
}
