<?php

namespace Tests\Feature;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\ReviewReportabilityStatus;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use Illuminate\Support\Facades\File;

class ExportReportableReviewsCommandTest extends FeatureTest
{
    public function test_jsonl_and_csv_exports_are_scoped_utf8_safe_and_exclude_secrets(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Cafenea Ștefan']);
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => "Serviciu rău\nWrong business.",
            'raw_payload' => ['access_token' => 'never-export-this'],
        ]);
        ReviewReportabilityAnalysis::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'recommended_policy_category' => null,
            'metadata' => [
                'model' => 'gpt-5.6-terra',
                'reasoning_effort' => 'low',
                'max_output_tokens' => null,
                'category_gate_rejected' => true,
                'category_gate_passed' => false,
                'rejected_category' => GoogleReviewReportCategory::PERSONAL_INFORMATION,
                'rejected_category_reason' => 'No private personal or financial data pattern was found.',
                'reportability_guardrail_reason' => 'No private personal or financial data pattern was found.',
            ],
        ]);
        ReviewReportabilityAnalysis::factory()->create();

        foreach (['jsonl', 'csv'] as $format) {
            $this->artisan('greplio:export-reportable-reviews', ['--tenant' => $tenant->id, '--format' => $format, '--all' => true])
                ->expectsOutput('total_exported: 1')
                ->expectsOutputToContain('generated_file:')
                ->assertSuccessful();

            $file = collect(File::glob(storage_path("app/greplio/exports/tenant-{$tenant->id}-reportable-reviews-*.{$format}")))->sortDesc()->first();
            $contents = File::get($file);
            $this->assertStringContainsString('Cafenea Ștefan', $contents);
            $this->assertStringContainsString('google_report_category', $contents);
            $this->assertStringContainsString('report_chance_score', $contents);
            $this->assertStringContainsString('report_chance_label', $contents);
            $this->assertStringContainsString('evidence', $contents);
            $this->assertStringContainsString('category_gate_rejected', $contents);
            $this->assertStringContainsString('rejected_category_reason', $contents);
            $this->assertStringContainsString('reportability_guardrail_reason', $contents);
            $this->assertStringNotContainsString('never-export-this', $contents);
            File::delete($file);
        }
    }

    public function test_limit_and_status_filter_are_applied(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        foreach ([ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW, ReviewReportabilityStatus::NOT_REPORTABLE] as $status) {
            // The limit/status path still applies the tenant rating threshold,
            // so the fixtures must be inside the default threshold.
            $review = Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 1,
            ]);
            ReviewReportabilityAnalysis::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'review_id' => $review->id,
                'rating' => 1,
                'status' => $status,
            ]);
        }

        $this->artisan('greplio:export-reportable-reviews', [
            '--tenant' => $tenant->id,
            '--status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            '--limit' => 1,
        ])->expectsOutput('total_exported: 1')->assertSuccessful();

        $file = collect(File::glob(storage_path("app/greplio/exports/tenant-{$tenant->id}-reportable-reviews-*.jsonl")))->sortDesc()->first();
        File::delete($file);
    }
}
