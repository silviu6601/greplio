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
            'status' => ReviewReportabilityStatus::LIKELY_REPORTABLE,
            'recommended_policy_category' => GoogleReviewReportCategory::LOW_QUALITY_INFORMATION,
            'metadata' => ['model' => 'gpt-5.6-terra', 'reasoning_effort' => 'low', 'max_output_tokens' => null],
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
            $this->assertStringContainsString('evidence', $contents);
            $this->assertStringNotContainsString('never-export-this', $contents);
            File::delete($file);
        }
    }

    public function test_limit_and_status_filter_are_applied(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        foreach ([ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW, ReviewReportabilityStatus::NOT_REPORTABLE] as $status) {
            $review = Review::factory()->create(['location_id' => $location->id]);
            ReviewReportabilityAnalysis::factory()->create(['review_id' => $review->id, 'status' => $status]);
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
