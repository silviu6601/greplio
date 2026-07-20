<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use Illuminate\Support\Facades\File;

class GreplioExportReportableReviewsCommandTest extends FeatureTest
{
    public function test_export_is_tenant_scoped_and_includes_report_success_audit_fields(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create(['location_id' => $location->id]);
        ReviewReportabilityAnalysis::factory()->create([
            'review_id' => $review->id,
            'metadata' => ['report_success_chance' => 'None'],
        ]);
        ReviewReportabilityAnalysis::factory()->create();

        $this->artisan('greplio:export-reportable-reviews', ['--tenant' => $tenant->id, '--all' => true])
            ->expectsOutput('total_exported: 1')
            ->assertSuccessful();

        $file = collect(File::glob(storage_path("app/greplio/exports/tenant-{$tenant->id}-reportable-reviews-*.jsonl")))->sortDesc()->first();
        $contents = File::get($file);

        foreach (['report_chance_label', 'report_chance_score', 'report_recommendation', 'visible_queue', 'should_show_in_default_queue', 'evidence_summary', 'policy_source', 'valid_google_report_category', 'category_gate_passed', 'category_gate_rejected', 'rejected_category_reason', 'report_note', 'owner_internal_note', 'evidence_quote', 'reportability_guardrail_reason', 'report_chance_guardrail', 'confidence_score'] as $field) {
            $this->assertStringContainsString($field, $contents);
        }

        File::delete($file);
    }
}
