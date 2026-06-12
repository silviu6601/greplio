<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewSyncStatus;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationSeoProviderTask;
use App\Models\LocationSeoSuggestion;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Models\ReviewSyncRun;
use App\Models\WeeklyReport;
use Illuminate\Support\Facades\Artisan;

class GreplioLocationMonitoringAuditCommandTest extends FeatureTest
{
    public function test_audit_command_outputs_status_without_secrets_or_provider_ids(): void
    {
        config()->set('services.dataforseo.login', 'secret-login');
        config()->set('services.dataforseo.password', 'secret-password');
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
            'name' => 'Greplio Clinic',
        ]);
        $identity = ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'provider_location_id' => 'provider-secret-id',
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJAuditSecretPlace',
            'place_id' => 'ChIJAuditSecretPlace',
            'cid' => '33333333333333333',
        ]);
        $completedReviewRun = ReviewSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::COMPLETED,
            'raw_task_id' => 'task-secret-review',
        ]);
        ReviewSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::FAILED,
            'raw_task_id' => 'task-secret-review-old-failed',
        ]);
        ReviewSyncRun::factory()->count(2)->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'task-secret-review-active-duplicate',
        ]);
        BusinessProfileSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'task-secret-profile',
        ]);
        BusinessProfileSyncRun::factory()->count(2)->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'task-secret-profile-active-duplicate',
        ]);
        LocationSeoProviderTask::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'task_id' => 'task-secret-seo',
            'status' => 'pending',
        ]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
        ]);
        ReviewRiskAlert::factory()->create(['review_id' => $review->id]);
        ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
        ]);
        ReputationTask::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);
        WeeklyReport::query()->create([
            'tenant_id' => $tenant->id,
            'period_type' => 'weekly',
            'period_start' => now()->startOfWeek(),
            'period_end' => now()->endOfWeek(),
            'location_scope' => 'all',
            'location_scope_key' => 'all',
            'summary_text' => 'Weekly summary',
            'metrics' => [],
            'recommended_actions' => [],
            'generated_at' => now(),
        ]);
        $completedReviewRun->touch();

        $exitCode = Artisan::call('greplio:location-monitoring-audit', [
            '--tenant' => $tenant->id,
            '--location' => $location->id,
            '--json' => true,
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('"provider_credentials_configured": true', $output);
        $this->assertStringContainsString('"external_identity_present": true', $output);
        $this->assertStringContainsString('"latest_review_sync_status": "completed"', $output);
        $this->assertStringContainsString('"latest_review_completed_at":', $output);
        $this->assertStringContainsString('"latest_review_failed_at":', $output);
        $this->assertStringContainsString('"active_review_sync_runs_count": 2', $output);
        $this->assertStringContainsString('"duplicate_active_review_sync_runs_count": 1', $output);
        $this->assertStringContainsString('"latest_review_task_processed":', $output);
        $this->assertStringContainsString('"latest_business_profile_sync_status": "running"', $output);
        $this->assertStringContainsString('"active_business_profile_sync_runs_count": 3', $output);
        $this->assertStringContainsString('"duplicate_active_business_profile_sync_runs_count": 1', $output);
        $this->assertStringContainsString('"pending_seo_provider_tasks_count": 1', $output);
        $this->assertStringContainsString('"report_count": 1', $output);
        $this->assertStringContainsString('"daily_monitoring_eligible": true', $output);
        $this->assertStringNotContainsString('secret-login', $output);
        $this->assertStringNotContainsString('secret-password', $output);
        $this->assertStringNotContainsString('provider-secret-id', $output);
        $this->assertStringNotContainsString('task-secret', $output);
    }

    public function test_audit_command_reports_next_action_for_manual_location(): void
    {
        config()->set('services.dataforseo.login', null);
        config()->set('services.dataforseo.password', null);
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);

        $exitCode = Artisan::call('greplio:location-monitoring-audit', [
            '--tenant' => $tenant->id,
            '--location' => $location->id,
            '--json' => true,
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('"provider_credentials_configured": false', $output);
        $this->assertStringContainsString('"external_identity_present": false', $output);
        $this->assertStringContainsString('Connect a Google Business Profile.', $output);
    }
}
