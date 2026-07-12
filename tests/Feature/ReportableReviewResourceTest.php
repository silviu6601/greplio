<?php

namespace Tests\Feature;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\ReviewReportabilityCategory;
use App\Constants\ReviewReportabilityStatus;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use ReflectionClass;

class ReportableReviewResourceTest extends FeatureTest
{
    public function test_reportable_reviews_resource_exposes_policy_validation_workflow_without_debug_fields(): void
    {
        $resourceSource = file_get_contents((new ReflectionClass(ReviewReportabilityAnalysisResource::class))->getFileName());
        $listSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewReportabilityAnalyses/Pages/ListReviewReportabilityAnalyses.php'));
        $headerSource = file_get_contents(resource_path('views/filament/dashboard/review-reportability/header.blade.php'));
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/review-reportability/details.blade.php'));
        $analyzerSource = file_get_contents(app_path('Services/Greplio/ReviewReportability/DeterministicReviewReportabilityAnalyzer.php'));

        foreach ([
            'Reportable Reviews',
            'Find reviews that may match Google’s report categories.',
            'Policy source:',
            'Live cached',
            'Fallback pack',
            'Refresh Google policy cache',
        ] as $expected) {
            $this->assertStringContainsString($expected, $listSource.$resourceSource.$headerSource);
        }

        foreach ([
            "TextColumn::make('evidence_snippets')",
            "->label(__('Received'))",
            "->label(__('Re-check with current Google categories'))",
            "->label(__('Google Report Category'))",
            'Category description',
            "->label(__('Mark not reportable'))",
            '$record->validGoogleReportCategory() !== null',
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

    public function test_old_internal_categories_never_render_as_google_report_category_labels(): void
    {
        $this->assertSame('No matching Google report category', GoogleReviewReportCategory::label(ReviewReportabilityCategory::FAKE_ENGAGEMENT_OR_SPAM));
        $this->assertSame('No matching Google report category', GoogleReviewReportCategory::label(ReviewReportabilityCategory::DANGEROUS_OR_ILLEGAL_CONTENT));
        $this->assertNull(GoogleReviewReportCategory::validValue(ReviewReportabilityCategory::FAKE_ENGAGEMENT_OR_SPAM));
        $this->assertNull(GoogleReviewReportCategory::validValue(ReviewReportabilityCategory::DANGEROUS_OR_ILLEGAL_CONTENT));
    }

    public function test_stale_table_and_detail_values_use_customer_safe_category_and_evidence(): void
    {
        $review = Review::factory()->create([
            'rating' => 1,
            'review_text' => 'This place is a scam for the 4th of July.',
        ]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            'recommended_policy_category' => ReviewReportabilityCategory::FAKE_ENGAGEMENT_OR_SPAM,
            'evidence_snippets' => ['repeated_generic_text', 'suspected_spam', 'service wait_time staff'],
            'matched_signals' => ['fake_engagement_or_spam:repeated_generic_text'],
        ])->load('review');

        $this->assertSame('No matching Google report category', $analysis->googleReportCategoryLabel());
        $this->assertSame(['Serious allegation, but no clear Google report category.'], $analysis->customerEvidenceSnippets());
        $this->assertStringNotContainsString('Fake Engagement Or Spam', $analysis->googleReportCategoryLabel());
        $this->assertStringNotContainsString('repeated_generic_text', implode(' ', $analysis->customerEvidenceSnippets()));
        $this->assertStringNotContainsString('suspected_spam', implode(' ', $analysis->customerEvidenceSnippets()));
        $this->assertStringNotContainsString('wait_time', implode(' ', $analysis->customerEvidenceSnippets()));
    }

    public function test_evidence_fallback_is_customer_facing_when_no_exact_policy_evidence_exists(): void
    {
        $analysis = ReviewReportabilityAnalysis::factory()->make([
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'recommended_policy_category' => ReviewReportabilityCategory::DANGEROUS_OR_ILLEGAL_CONTENT,
            'evidence_snippets' => ['dangerous_or_illegal_content:service', 'service'],
        ]);

        $this->assertSame(['No clear Google policy evidence found.'], $analysis->customerEvidenceSnippets());
    }
}
