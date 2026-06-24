<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use ReflectionClass;

class ReviewReportabilityResourceTest extends FeatureTest
{
    public function test_reportability_resource_declares_required_filters_actions_and_manual_steps(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewReportabilityAnalysisResource::class))->getFileName());
        $listSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewReportabilityAnalyses/Pages/ListReviewReportabilityAnalyses.php'));

        foreach ([
            'Reportable Reviews',
            "SelectFilter::make('rating')",
            "SelectFilter::make('status')",
            "SelectFilter::make('recommended_policy_category')",
            "SelectFilter::make('confidence_level')",
            "SelectFilter::make('location_id')",
            "TernaryFilter::make('manually_reported_at')",
            "Filter::make('created_at')",
            "Action::make('viewReportabilityDetails')",
            'openOriginalReviewAction',
            "Action::make('copySuggestedReportNote')",
            "Action::make('copySuggestedPublicResponse')",
            "Action::make('markManuallyReported')",
            "Action::make('updateReportStatus')",
            "BulkAction::make('analyzeSelected')",
            "BulkAction::make('reanalyzeSelected')",
            "BulkAction::make('markManuallyReported')",
            "BulkAction::make('updateReportStatus')",
            "BulkAction::make('exportCsv')",
            "BulkAction::make('deleteAnalyses')",
            "Action::make('deleteAnalysis')",
        ] as $expected) {
            $this->assertStringContainsString($expected, $source);
        }

        foreach ([
            'Needs review',
            'Likely reportable',
            'Possibly reportable',
            'Human review',
            'Reported manually',
            'Removed / resolved',
            'Tab::make',
            'All locations',
        ] as $expected) {
            $this->assertStringContainsString($expected, $listSource);
        }
    }

    public function test_original_review_link_uses_safe_url_service_and_resource_excludes_raw_payloads_profiles_and_prompts(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewReportabilityAnalysisResource::class))->getFileName());

        $this->assertStringContainsString('ReviewOriginalUrlService::class', $source);
        $this->assertStringContainsString('safeUrlForReview', $source);
        $this->assertStringNotContainsString('raw_payload', $source);
        $this->assertStringNotContainsString('reviewer_profile_url', $source);
        $this->assertStringNotContainsString('reviewer_profile_image_url', $source);
        $this->assertStringNotContainsString('prompt', $source);
    }

    public function test_details_modal_renders_structured_tables_copy_targets_steps_and_disclaimer_callout(): void
    {
        $resourceSource = file_get_contents((new ReflectionClass(ReviewReportabilityAnalysisResource::class))->getFileName());
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/review-reportability/details.blade.php'));

        foreach ([
            "view('filament.dashboard.review-reportability.details'",
            'reviewSummaryRows',
            'recommendationRows',
            'evidenceRows',
            'modalWidth',
            'extraModalFooterActions',
            'openOriginalReviewFromDetails',
            'markManuallyReportedFromDetails',
            'updateReportStatusFromDetails',
            'reanalyzeFromDetails',
            'greplio-report-note-',
            'greplio-report-response-',
        ] as $expected) {
            $this->assertStringContainsString($expected, $resourceSource);
        }

        foreach ([
            'Review Summary',
            'Recommendation',
            'Evidence',
            '<table',
            'Suggested Manual Report Note',
            'Suggested Public Response',
            'Manual Reporting Steps',
            'Disclaimer',
            'navigator.clipboard.writeText',
            "document.execCommand('copy')",
            'Text selected. Press Ctrl+C / Cmd+C.',
            '<ol',
            '<li>{{ $step }}</li>',
        ] as $expected) {
            $this->assertStringContainsString($expected, $viewSource);
        }

        $this->assertStringNotContainsString("implode(' | '", $resourceSource);
        $this->assertStringNotContainsString('ProviderRawPayload', $viewSource);
        $this->assertStringNotContainsString('reviewer_profile_url', $viewSource);
        $this->assertStringNotContainsString('reviewer_profile_image_url', $viewSource);
        $this->assertStringNotContainsString('api_key', $viewSource);
    }

    public function test_reviews_resource_keeps_reportability_filter_but_not_reportability_row_actions(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewResource::class))->getFileName());

        $this->assertStringContainsString("Filter::make('low_rating_reportability_needed')", $source);
        $this->assertStringContainsString('latestReportabilityAnalysis', $source);
        $this->assertStringContainsString('Possible issue', $source);
        $this->assertStringContainsString('Not reportable', $source);
        $this->assertStringNotContainsString("Action::make('checkReportability')", $source);
        $this->assertStringNotContainsString("Action::make('viewReportability')", $source);
        $this->assertStringNotContainsString('ReviewReportabilityService $service', $source);
        $this->assertStringNotContainsString('Reportability: possible', $source);
    }

    public function test_no_automatic_google_reporting_is_declared(): void
    {
        $resourceSource = file_get_contents((new ReflectionClass(ReviewReportabilityAnalysisResource::class))->getFileName());
        $reviewResourceSource = file_get_contents((new ReflectionClass(ReviewResource::class))->getFileName());

        $this->assertStringNotContainsString('Google_Service', $resourceSource.$reviewResourceSource);
        $this->assertStringNotContainsString('business.manage', $resourceSource.$reviewResourceSource);
        $this->assertStringNotContainsString('accounts.locations.reviews', $resourceSource.$reviewResourceSource);
    }
}
