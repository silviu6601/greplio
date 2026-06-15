<?php

namespace Tests\Feature;

use App\Constants\ReputationTaskStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Services\Greplio\GreplioDashboardMetricsService;
use Carbon\CarbonImmutable;

class GreplioDashboardMetricsTest extends FeatureTest
{
    public function test_canonical_rating_and_total_reviews_use_latest_business_profile_snapshot_not_review_rows(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        BusinessProfileSnapshot::factory()->create([
            'location_id' => $location->id,
            'rating' => 3.20,
            'review_count' => 50,
            'synced_at' => now()->subDay(),
        ]);
        BusinessProfileSnapshot::factory()->create([
            'location_id' => $location->id,
            'rating' => 4.80,
            'review_count' => 240,
            'synced_at' => now(),
        ]);

        foreach (range(1, 10) as $index) {
            Review::factory()->create([
                'location_id' => $location->id,
                'rating' => 1,
                'created_at' => now()->subMinutes($index),
            ]);
        }

        $metrics = $this->metrics([$location->id], $tenant);

        $this->assertSame(4.8, $metrics['stats']['canonical_average_rating']);
        $this->assertSame(240, $metrics['stats']['canonical_total_reviews']);
        $this->assertSame(10, $metrics['stats']['new_reviews_in_period']);
        $this->assertSame('business_profile_snapshot', $metrics['metadata']['data_source']);
    }

    public function test_multi_location_rating_is_weighted_by_profile_review_count(): void
    {
        $tenant = $this->createTenant();
        $alpha = Location::factory()->create(['tenant_id' => $tenant->id]);
        $beta = Location::factory()->create(['tenant_id' => $tenant->id]);
        BusinessProfileSnapshot::factory()->create(['location_id' => $alpha->id, 'rating' => 5.00, 'review_count' => 100, 'synced_at' => now()]);
        BusinessProfileSnapshot::factory()->create(['location_id' => $beta->id, 'rating' => 3.00, 'review_count' => 300, 'synced_at' => now()]);

        $metrics = $this->metrics([$alpha->id, $beta->id], $tenant);

        $this->assertSame(3.5, $metrics['stats']['canonical_average_rating']);
        $this->assertSame(400, $metrics['stats']['canonical_total_reviews']);
    }

    public function test_missing_profile_snapshot_returns_waiting_state_instead_of_zero_rating(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        Review::factory()->create(['location_id' => $location->id, 'rating' => 5]);

        $metrics = $this->metrics([$location->id], $tenant);

        $this->assertNull($metrics['stats']['canonical_average_rating']);
        $this->assertSame(0, $metrics['stats']['canonical_total_reviews']);
        $this->assertSame('no_data', $metrics['metadata']['data_source']);
        $this->assertSame('waiting_for_sync', $metrics['stats']['profile_sync_status']);
        $this->assertNull($metrics['stats']['reputation_score']);
    }

    public function test_reputation_score_uses_available_real_metrics_without_faking_when_profile_data_exists(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        BusinessProfileSnapshot::factory()->create(['location_id' => $location->id, 'rating' => 4.60, 'review_count' => 120, 'synced_at' => now()]);
        Review::factory()->create(['location_id' => $location->id, 'rating' => 5, 'is_answered' => true, 'created_at' => now()]);
        ReputationTask::factory()->create(['location_id' => $location->id, 'status' => ReputationTaskStatus::COMPLETED, 'created_at' => now()]);

        $metrics = $this->metrics([$location->id], $tenant);

        $this->assertIsInt($metrics['stats']['reputation_score']);
        $this->assertGreaterThan(0, $metrics['stats']['reputation_score']);
        $this->assertLessThanOrEqual(100, $metrics['stats']['reputation_score']);
    }

    public function test_review_rows_are_used_for_recent_reviews_unanswered_risk_drafts_and_tasks(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        BusinessProfileSnapshot::factory()->create(['location_id' => $location->id, 'rating' => 4.20, 'review_count' => 99, 'synced_at' => now()]);
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 2,
            'is_answered' => false,
            'is_risky' => true,
            'created_at' => now(),
            'reviewed_at' => now(),
        ]);
        ReviewReplyDraft::factory()->create(['review_id' => $review->id, 'status' => ReviewReplyDraftStatus::PENDING_REVIEW]);
        ReviewRiskAlert::factory()->create(['review_id' => $review->id, 'status' => ReviewRiskAlertStatus::OPEN, 'severity' => 'critical']);
        ReputationTask::factory()->overdue()->create(['location_id' => $location->id, 'status' => ReputationTaskStatus::OPEN]);

        $metrics = $this->metrics([$location->id], $tenant);

        $this->assertSame(1, $metrics['stats']['new_reviews_in_period']);
        $this->assertSame(1, $metrics['stats']['unanswered_reviews']);
        $this->assertSame(1, $metrics['stats']['risky_reviews']);
        $this->assertSame(1, $metrics['stats']['open_risk_alerts']);
        $this->assertSame(1, $metrics['stats']['pending_reply_drafts']);
        $this->assertSame(1, $metrics['stats']['overdue_tasks']);
        $this->assertSame(1, $metrics['stats']['urgent_risk_alerts']);
        $this->assertCount(1, $metrics['recent_reviews']);
        $this->assertNotEmpty($metrics['recommended_actions']);
    }

    public function test_date_filter_does_not_distort_current_canonical_rating(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        BusinessProfileSnapshot::factory()->create(['location_id' => $location->id, 'rating' => 4.60, 'review_count' => 120, 'synced_at' => now()]);
        Review::factory()->create(['location_id' => $location->id, 'rating' => 1, 'created_at' => now()->subMonths(2)]);

        $metrics = app(GreplioDashboardMetricsService::class)->metricsForTenant(
            $tenant,
            [$location->id],
            null,
            CarbonImmutable::now()->startOfMonth(),
            CarbonImmutable::now()->endOfMonth(),
        );

        $this->assertSame(4.6, $metrics['stats']['canonical_average_rating']);
        $this->assertSame(120, $metrics['stats']['canonical_total_reviews']);
        $this->assertSame(0, $metrics['stats']['new_reviews_in_period']);
    }

    public function test_growth_summary_reports_absolute_and_percent_changes_for_24h_7d_and_31d(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        BusinessProfileSnapshot::factory()->create(['location_id' => $location->id, 'rating' => 4.60, 'review_count' => 120, 'synced_at' => now()]);
        Review::factory()->create(['location_id' => $location->id, 'created_at' => now()->subHours(2)]);
        Review::factory()->create(['location_id' => $location->id, 'created_at' => now()->subDays(2)]);
        Review::factory()->create(['location_id' => $location->id, 'created_at' => now()->subDays(10)]);
        Review::factory()->create(['location_id' => $location->id, 'created_at' => now()->subDays(40)]);

        $metrics = app(GreplioDashboardMetricsService::class)->metricsForTenant(
            $tenant,
            [$location->id],
            null,
            CarbonImmutable::now()->subDays(30)->startOfDay(),
            CarbonImmutable::now()->endOfDay(),
        );

        $this->assertSame(['24h', '7d', '31d'], collect($metrics['growth_summary'])->pluck('label')->all());
        $this->assertSame(1, $metrics['growth_summary'][0]['reviews']);
        $this->assertSame('started_tracking', $metrics['growth_summary'][0]['state']);
        $this->assertSame(100, $metrics['growth_summary'][0]['percent_delta']);
        $this->assertSame(2, $metrics['growth_summary'][1]['reviews']);
        $this->assertSame(1, $metrics['growth_summary'][1]['delta']);
        $this->assertSame(100, $metrics['growth_summary'][1]['percent_delta']);
        $this->assertSame(3, $metrics['growth_summary'][2]['reviews']);
        $this->assertSame(2, $metrics['growth_summary'][2]['delta']);
        $this->assertSame(200, $metrics['growth_summary'][2]['percent_delta']);
    }

    public function test_location_filter_and_accessible_locations_scope_all_metrics(): void
    {
        $tenant = $this->createTenant();
        $visible = Location::factory()->create(['tenant_id' => $tenant->id]);
        $hidden = Location::factory()->create(['tenant_id' => $tenant->id]);
        BusinessProfileSnapshot::factory()->create(['location_id' => $visible->id, 'rating' => 5.00, 'review_count' => 10, 'synced_at' => now()]);
        BusinessProfileSnapshot::factory()->create(['location_id' => $hidden->id, 'rating' => 1.00, 'review_count' => 1000, 'synced_at' => now()]);
        Review::factory()->create(['location_id' => $visible->id, 'is_answered' => false]);
        Review::factory()->create(['location_id' => $hidden->id, 'is_answered' => false]);

        $metrics = app(GreplioDashboardMetricsService::class)->metricsForTenant($tenant, [$visible->id], $visible->id);

        $this->assertSame(5.0, $metrics['stats']['canonical_average_rating']);
        $this->assertSame(10, $metrics['stats']['canonical_total_reviews']);
        $this->assertSame(1, $metrics['stats']['unanswered_reviews']);
        $this->assertCount(1, $metrics['locations']);
        $this->assertSame($visible->id, $metrics['locations'][0]['location_id']);
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function metrics(array $locationIds, mixed $tenant): array
    {
        return app(GreplioDashboardMetricsService::class)->metricsForTenant(
            $tenant,
            $locationIds,
            null,
            CarbonImmutable::now()->startOfMonth(),
            CarbonImmutable::now()->endOfMonth(),
        );
    }
}
