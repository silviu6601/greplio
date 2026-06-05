<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\GreplioAlertStatus;
use App\Constants\ReputationTaskType;
use App\Constants\ReviewRiskAlertStatus;
use App\Filament\Dashboard\Resources\GreplioAlerts\GreplioAlertResource;
use App\Models\AlertNotificationDelivery;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewRiskAlert;
use App\Services\Greplio\ReviewRiskAlertService;

class ReviewRiskAlertServiceTest extends FeatureTest
{
    public function test_high_risk_review_analysis_result_creates_review_risk_alert(): void
    {
        $result = $this->analysisResult([
            'risk_level' => 'high',
            'risk_score' => 70,
            'recommended_action' => 'escalate_to_manager',
        ]);

        $outcome = app(ReviewRiskAlertService::class)->process($result);

        $this->assertTrue($outcome['created']);
        $this->assertSame(1, ReviewRiskAlert::query()->where('review_id', $result->review_id)->count());

        $alert = ReviewRiskAlert::query()->where('review_id', $result->review_id)->firstOrFail();

        $this->assertSame($result->id, $alert->review_analysis_result_id);
        $this->assertSame('high', $alert->risk_level);
        $this->assertSame(70, $alert->risk_score);
        $this->assertSame(['service'], $alert->topics);
        $this->assertSame(['service'], $alert->complaint_categories);
        $this->assertSame('escalate_to_manager', $alert->recommended_action);
        $this->assertSame(1, ReputationTask::query()->where('source_key', 'review-risk-alert:'.$result->review_id.':v1')->count());
    }

    public function test_critical_risk_creates_or_updates_alert(): void
    {
        $result = $this->analysisResult([
            'risk_level' => 'critical',
            'risk_score' => 95,
            'summary' => 'Critical review risk.',
        ]);

        app(ReviewRiskAlertService::class)->process($result);

        $result->update([
            'risk_score' => 100,
            'summary' => 'Updated critical review risk.',
            'complaint_categories' => ['safety', 'billing'],
        ]);

        $outcome = app(ReviewRiskAlertService::class)->process($result->refresh());
        $alert = ReviewRiskAlert::query()->where('review_id', $result->review_id)->firstOrFail();

        $this->assertTrue($outcome['updated']);
        $this->assertSame(1, ReviewRiskAlert::query()->where('review_id', $result->review_id)->count());
        $this->assertSame(100, $alert->risk_score);
        $this->assertSame('Updated critical review risk.', $alert->summary);
        $this->assertSame(['safety', 'billing'], $alert->complaint_categories);
    }

    public function test_medium_risk_with_reply_needed_creates_alert(): void
    {
        $result = $this->analysisResult([
            'risk_level' => 'medium',
            'risk_score' => 45,
            'reply_needed' => true,
            'recommended_action' => 'reply_now',
        ]);

        app(ReviewRiskAlertService::class)->process($result);

        $this->assertSame(1, ReviewRiskAlert::query()->where('review_id', $result->review_id)->count());
    }

    public function test_low_risk_does_not_create_alert(): void
    {
        $result = $this->analysisResult([
            'risk_level' => 'low',
            'risk_score' => 25,
            'reply_needed' => false,
            'recommended_action' => 'monitor',
        ]);

        $outcome = app(ReviewRiskAlertService::class)->process($result);

        $this->assertTrue($outcome['skipped']);
        $this->assertSame(0, ReviewRiskAlert::query()->where('review_id', $result->review_id)->count());
    }

    public function test_duplicate_analysis_does_not_create_duplicate_alerts(): void
    {
        $result = $this->analysisResult([
            'risk_level' => 'high',
            'risk_score' => 70,
        ]);

        app(ReviewRiskAlertService::class)->process($result);
        app(ReviewRiskAlertService::class)->process($result);

        $this->assertSame(1, ReviewRiskAlert::query()->where('review_id', $result->review_id)->count());
    }

    public function test_existing_open_alert_is_updated(): void
    {
        $result = $this->analysisResult([
            'risk_level' => 'high',
            'risk_score' => 70,
        ]);
        $alert = app(ReviewRiskAlertService::class)->process($result)['alert'];

        $result->update([
            'risk_level' => 'critical',
            'risk_score' => 90,
            'sentiment' => 'negative',
        ]);

        app(ReviewRiskAlertService::class)->process($result->refresh());

        $alert->refresh();
        $this->assertSame('critical', $alert->risk_level);
        $this->assertSame(90, $alert->risk_score);
        $this->assertSame('negative', $alert->sentiment);
    }

    public function test_resolved_alert_is_not_reopened_unless_forced(): void
    {
        $result = $this->analysisResult([
            'risk_level' => 'high',
            'risk_score' => 70,
        ]);
        $alert = app(ReviewRiskAlertService::class)->process($result)['alert'];
        $alert->update([
            'status' => ReviewRiskAlertStatus::RESOLVED,
            'resolved_at' => now(),
        ]);

        $skipped = app(ReviewRiskAlertService::class)->process($result->refresh());

        $this->assertTrue($skipped['skipped']);
        $this->assertSame(ReviewRiskAlertStatus::RESOLVED, $alert->refresh()->status);

        app(ReviewRiskAlertService::class)->process($result->refresh(), force: true);

        $this->assertSame(ReviewRiskAlertStatus::OPEN, $alert->refresh()->status);
        $this->assertNull($alert->resolved_at);
    }

    public function test_command_processes_pending_analysis_results(): void
    {
        $result = $this->analysisResult([
            'risk_level' => 'high',
            'risk_score' => 70,
        ]);

        $this->artisan('greplio:process-review-risk-alerts', [
            '--tenant-id' => $result->tenant_id,
        ])->expectsOutput('Review risk analysis results processed: 1')
            ->expectsOutput('Review risk alerts created: 1')
            ->assertSuccessful();

        $this->assertSame(1, ReviewRiskAlert::query()->where('review_id', $result->review_id)->count());
    }

    public function test_command_dry_run_writes_nothing(): void
    {
        $result = $this->analysisResult([
            'risk_level' => 'high',
            'risk_score' => 70,
        ]);

        $this->artisan('greplio:process-review-risk-alerts', [
            '--tenant-id' => $result->tenant_id,
            '--dry-run' => true,
        ])->expectsOutput('Review risk analysis results processed: 1')
            ->assertSuccessful();

        $this->assertSame(0, ReviewRiskAlert::query()->where('review_id', $result->review_id)->count());
    }

    public function test_command_tenant_location_and_review_filters_are_respected(): void
    {
        $result = $this->analysisResult([
            'risk_level' => 'high',
            'risk_score' => 70,
        ]);
        $otherResult = $this->analysisResult([
            'risk_level' => 'critical',
            'risk_score' => 90,
        ]);

        $this->artisan('greplio:process-review-risk-alerts', [
            '--tenant-id' => $result->tenant_id,
            '--location-id' => $result->location_id,
            '--review-id' => $result->review_id,
        ])->assertSuccessful();

        $this->assertSame(1, ReviewRiskAlert::query()->where('review_id', $result->review_id)->count());
        $this->assertSame(0, ReviewRiskAlert::query()->where('review_id', $otherResult->review_id)->count());
    }

    public function test_cross_tenant_analysis_result_cannot_create_alert(): void
    {
        $result = $this->analysisResult([
            'risk_level' => 'high',
            'risk_score' => 70,
        ]);
        $otherTenant = $this->createTenant();

        $result->forceFill([
            'tenant_id' => $otherTenant->id,
        ])->save();

        $this->expectException(\InvalidArgumentException::class);

        app(ReviewRiskAlertService::class)->process($result->refresh());
    }

    public function test_greplio_alerts_ui_does_not_expose_provider_payload_fields(): void
    {
        $resourceSource = file_get_contents((new \ReflectionClass(GreplioAlertResource::class))->getFileName());
        $tableSource = file_get_contents(base_path('app/Filament/Dashboard/Resources/GreplioAlerts/Tables/GreplioAlertsTable.php'));
        $infolistSource = file_get_contents(base_path('app/Filament/Dashboard/Resources/GreplioAlerts/Schemas/GreplioAlertInfolist.php'));
        $source = $resourceSource.$tableSource.$infolistSource;

        $this->assertStringNotContainsString('ProviderRawPayload', $source);
        $this->assertStringNotContainsString('provider_raw_payloads', $source);
        $this->assertStringNotContainsString('payload_json', $source);
        $this->assertStringNotContainsString('profile_url', $source);
        $this->assertStringNotContainsString('profile_image_url', $source);
    }

    public function test_high_or_critical_notification_created_only_once(): void
    {
        $result = $this->analysisResult([
            'risk_level' => 'critical',
            'risk_score' => 95,
        ]);

        app(ReviewRiskAlertService::class)->process($result);
        app(ReviewRiskAlertService::class)->process($result);

        $greplioAlert = GreplioAlert::query()
            ->where('tenant_id', $result->tenant_id)
            ->where('review_id', $result->review_id)
            ->firstOrFail();

        $this->assertSame(GreplioAlertStatus::PENDING, $greplioAlert->status);
        $this->assertSame(1, AlertNotificationDelivery::query()
            ->where('greplio_alert_id', $greplioAlert->id)
            ->where('channel', AlertNotificationChannel::IN_APP)
            ->count());
    }

    public function test_reputation_task_is_created_for_actionable_alert(): void
    {
        $result = $this->analysisResult([
            'risk_level' => 'high',
            'risk_score' => 70,
        ]);

        app(ReviewRiskAlertService::class)->process($result);

        $task = ReputationTask::query()
            ->where('tenant_id', $result->tenant_id)
            ->where('location_id', $result->location_id)
            ->where('source_key', 'review-risk-alert:'.$result->review_id.':v1')
            ->firstOrFail();

        $this->assertSame(ReputationTaskType::REVIEW_RISK_ALERTS, $task->task_type);
        $this->assertSame($result->review_id, $task->metadata['review_id']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function analysisResult(array $overrides = []): ReviewAnalysisResult
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => $overrides['rating'] ?? 1,
            'reviewer_name' => 'Synthetic Reviewer',
            'review_text' => 'Synthetic review text.',
        ]);

        return ReviewAnalysisResult::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'analysis_version' => 'v1',
            'sentiment' => 'negative',
            'risk_score' => 70,
            'risk_level' => 'high',
            'reply_needed' => true,
            'topics' => ['service'],
            'complaint_categories' => ['service'],
            'praise_categories' => [],
            'review_highlights' => [],
            'owner_reply_quality' => 'none',
            'recommended_action' => 'escalate_to_manager',
            'summary' => 'High-risk synthetic review mentioning service. Reply needed.',
            'analyzed_at' => now(),
        ], $overrides));
    }
}
