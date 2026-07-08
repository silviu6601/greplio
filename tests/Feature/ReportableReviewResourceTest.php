<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use ReflectionClass;

class ReportableReviewResourceTest extends FeatureTest
{
    public function test_reportable_reviews_resource_exposes_policy_validation_workflow_without_debug_fields(): void
    {
        $resourceSource = file_get_contents((new ReflectionClass(ReviewReportabilityAnalysisResource::class))->getFileName());
        $listSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewReportabilityAnalyses/Pages/ListReviewReportabilityAnalyses.php'));
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/review-reportability/details.blade.php'));
        $analyzerSource = file_get_contents(app_path('Services/Greplio/ReviewReportability/DeterministicReviewReportabilityAnalyzer.php'));

        foreach ([
            'Reportable Reviews',
            'Check reviews against Google policy signals before deciding whether to report them.',
            'Google policy checked',
            'Policy cache may be stale - refresh recommended',
            'Using fallback policy pack',
            'Refresh Google policy cache',
        ] as $expected) {
            $this->assertStringContainsString($expected, $listSource.$resourceSource);
        }

        foreach ([
            "TextColumn::make('evidence_snippets')",
            "->label(__('Received'))",
            "->label(__('Re-check with current Google categories'))",
            "->label(__('Google Report Category'))",
            'Category description',
            "->label(__('Mark not reportable'))",
            '$record->recommended_policy_category !== null',
            'ReviewReportabilityStatus::POSSIBLY_REPORTABLE',
            'policy_summary_categories',
            'Google decides',
        ] as $expected) {
            $this->assertStringContainsString($expected, $resourceSource.$viewSource.$analyzerSource);
        }

        foreach ([
            'raw_payload',
            'provider_raw_payload',
            'DataForSEO',
            'api_key',
            'system_prompt',
            'fake_engagement_or_spam',
            'dangerous_or_illegal_content',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $resourceSource.$viewSource);
        }
    }
}
