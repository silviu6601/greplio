<?php

namespace Tests\Feature;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewReportStatus;
use App\Constants\ReviewReportSuccessChance;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\Pages\ListReviewReportabilityAnalyses;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\AiReplySetting;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Services\Greplio\GoogleReviewPolicySourceService;
use App\Services\Greplio\ReviewReportabilityService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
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
            "Action::make('markManuallyReported')",
            'refreshPolicyCacheAction',
            'markNotReportableAction',
            "Action::make('updateReportStatus')",
            "BulkAction::make('analyzeSelected')",
            "BulkAction::make('reanalyzeSelected')",
            "BulkAction::make('markManuallyReported')",
            "BulkAction::make('updateReportStatus')",
            "BulkAction::make('exportCsv')",
            "BulkAction::make('deleteAnalyses')",
            "Action::make('deleteAnalysis')",
            'getNavigationBadge',
            "->recordAction('viewReportabilityDetails')",
        ] as $expected) {
            $this->assertStringContainsString($expected, $source);
        }

        foreach ([
            'Needs review',
            'Report candidates',
            'Report now',
            'Inspect before reporting',
            'Inspect',
            'Reported manually',
            'Resolved / dismissed',
            'Tab::make',
            'All locations',
        ] as $expected) {
            $this->assertStringContainsString($expected, $listSource);
        }
    }

    public function test_reportable_reviews_navigation_badge_counts_items_needing_action(): void
    {
        $tenant = $this->createTenant();
        $otherTenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        // Should be counted: hearsay review triggers Try reporting
        $this->reportabilityAnalysis($tenant, [
            'review_text' => 'My wife went there and she told me the staff was incredibly rude to her.',
            'report_status' => ReviewReportStatus::NOT_REPORTED,
        ]);
        // Should be counted: gate-passed triggers Try reporting
        $this->reportabilityAnalysis($tenant, [
            'review_text' => 'Gate passed but low confidence.',
            'report_status' => ReviewReportStatus::NOT_REPORTED,
            'metadata' => ['category_gate_passed' => true],
        ]);
        // Should NOT be counted: removed status
        $this->reportabilityAnalysis($tenant, [
            'review_text' => 'My wife went there and she told me the staff was incredibly rude.',
            'report_status' => ReviewReportStatus::REMOVED,
        ]);
        // Should NOT be counted: manually reported
        $this->reportabilityAnalysis($tenant, [
            'review_text' => 'My wife went there.',
            'report_status' => ReviewReportStatus::REPORTED_MANUALLY,
        ]);
        // Should NOT be counted: normal complaint → Reply publicly
        $this->reportabilityAnalysis($tenant, [
            'review_text' => 'The food was cold and the service was terrible.',
            'report_status' => ReviewReportStatus::NOT_REPORTED,
        ]);
        // Other tenant — should NOT be counted
        $this->reportabilityAnalysis($otherTenant, [
            'review_text' => 'My wife went there.',
            'report_status' => ReviewReportStatus::NOT_REPORTED,
        ]);

        // Step 24A.1 — the actionable count stays a product fact; it is no
        // longer rendered as a competing sidebar badge.
        $this->assertSame(2, ReviewReportabilityAnalysisResource::actionableCount());
        $this->assertNull(ReviewReportabilityAnalysisResource::getNavigationBadge());
    }

    public function test_mark_reported_manually_action_updates_status_and_affects_badge(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        // Create a Try reporting row (has beard count)
        $analysis = $this->reportabilityAnalysis($tenant, [
            'review_text' => 'My wife went there and she told me the staff was incredibly rude to her.',
            'report_status' => ReviewReportStatus::NOT_REPORTED,
        ]);

        // The actionable count includes this row (Try reporting).
        $this->assertSame(1, ReviewReportabilityAnalysisResource::actionableCount());

        // Action source must reference the mark manually reported action
        $source = file_get_contents((new ReflectionClass(ReviewReportabilityAnalysisResource::class))->getFileName());
        $this->assertStringContainsString("Action::make('markManuallyReported')", $source);

        // Simulate the action via the service directly (avoids Livewire complexity)
        $service = app(ReviewReportabilityService::class);
        $service->markManuallyReported($analysis, $user);

        $analysis->refresh();
        $this->assertSame(ReviewReportStatus::REPORTED_MANUALLY, $analysis->report_status);
        $this->assertNotNull($analysis->manually_reported_at);
        $this->assertSame($user->id, $analysis->manually_reported_by);

        // The actionable count no longer includes this row (already handled).
        $this->assertSame(0, ReviewReportabilityAnalysisResource::actionableCount());
        $this->assertNull(ReviewReportabilityAnalysisResource::getNavigationBadge());
    }

    public function test_mark_reported_manually_action_hidden_when_already_handled(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        // The action source must filter by status (not by chance)
        $source = file_get_contents((new ReflectionClass(ReviewReportabilityAnalysisResource::class))->getFileName());
        $this->assertStringContainsString('REPORTED_MANUALLY', $source);
        $this->assertStringContainsString('ReviewReportStatus::REMOVED', $source);
        $this->assertStringContainsString('ReviewReportStatus::NO_ACTION', $source);
    }

    public function test_reportable_reviews_table_defaults_tooltips_row_click_and_short_actions_are_configured(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewReportabilityAnalysisResource::class))->getFileName());
        $columnsSource = explode('->filters([', explode('->columns([', $source)[1])[0];

        $this->assertMatchesRegularExpression(
            "/ReviewManagementLocationColumn::make\\(\\).*TextColumn::make\\('rating'\\).*TextColumn::make\\('review\\.review_text'\\).*TextColumn::make\\('status'\\).*TextColumn::make\\('recommended_policy_category'\\).*TextColumn::make\\('evidence_snippets'\\).*TextColumn::make\\('report_success_chance'\\).*TextColumn::make\\('recommended_google_reason'\\).*TextColumn::make\\('report_status'\\).*TextColumn::make\\('review\\.reviewed_at'\\).*ActionGroup::make/s",
            $source,
        );

        foreach ([
            "->label(__('Review'))",
            "->label(__('Report Status'))",
            "->label(__('Google Report Category'))",
            "->label(__('Manual Status'))",
            "->label(__('Evidence'))",
            'ReviewManagementLocationColumn',
            "TextColumn::make('review.reviewed_at')",
            "->label(__('Received'))",
            'No written review',
            "->recordAction('viewReportabilityDetails')",
            "->label(__('View analysis'))",
            "->label(__('Re-check with current Google categories'))",
            "->label(__('Refresh Google policy cache'))",
            "->label(__('Open Original Review'))",
            "->label(__('Copy Report Note'))",
            "->label(__('Report chance'))",
            'Report chance is an estimate',
            "->label(__('Mark reported manually'))",
            "->label(__('Mark not reportable'))",
            "->label(__('Dismiss / resolved'))",
            "->label(__('Update Status'))",
            "->label(__('Delete'))",
            "auth()->user()?->can('delete', \$record)",
            "->color('danger')",
            'GoogleReviewReportCategory::options()',
            'recommended_google_reason',
            '->toggleable(isToggledHiddenByDefault: true)',
        ] as $expected) {
            $this->assertStringContainsString($expected, $source);
        }

        $this->assertStringNotContainsString("->label(__('Category'))", $columnsSource);

        foreach ([
            "->label(__('Manual Report Status'))",
            "->label(__('Copy Suggested Report Note'))",
            "->label(__('Copy Suggested Public Response'))",
            "->label(__('Mark Removed / Resolved'))",
            "->label(__('Delete analysis'))",
        ] as $unexpected) {
            $this->assertStringNotContainsString($unexpected, $source);
        }
    }

    public function test_reportable_reviews_header_is_compact_and_uses_brand_voice_threshold_with_fallback_policy_source(): void
    {
        Cache::forget('greplio.google_review_policy_sources.v1');

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        AiReplySetting::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => null,
            'require_approval_for_rating_lte' => 4,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviewReportabilityAnalyses::class)
            ->assertSee('Default queue: ≤ 4 stars')
            ->assertSee('How this works')
            ->assertSee('Google removes reviews only when they violate policy. Negative, harsh, or disputed reviews are not always removable.')
            ->assertSeeHtml('<details class="group text-sm">')
            ->assertSee('Important note')
            ->assertSee('Greplio estimates whether a review may match Google')
            ->assertSee('makes the final decision')
            ->assertSee('does not guarantee removal')
            ->assertDontSeeHtml('<details open')
            ->assertSee('analyzed')
            ->assertSee('possible')
            ->assertSee('unlikely')
            ->assertSee('Greplio uses your Brand Voice approval threshold')
            ->assertSee('No strong candidates right now.');
    }

    public function test_reportable_reviews_header_shows_live_cached_policy_source_compactly(): void
    {
        Cache::forget('greplio.google_review_policy_sources.v1');
        Cache::forever('greplio.google_review_policy_sources.v1', collect(app(GoogleReviewPolicySourceService::class)->sources())
            ->map(fn (array $source): array => array_merge($source, [
                'last_checked_at' => now()->toISOString(),
                'metadata' => ['source' => 'official_google_fetch'],
            ]))
            ->all());

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviewReportabilityAnalyses::class)
            ->assertSee('Default queue: ≤ 3 stars')
            ->assertSee('Important note')
            ->assertSee('Google makes the final decision')
            ->assertSee('analyzed')
            ->assertSee('possible')
            ->assertSee('unlikely')
            ->assertSee('Greplio uses your Brand Voice approval threshold');
    }

    public function test_reportable_reviews_table_uses_report_chance_and_missing_category_labels(): void
    {
        Cache::forget('greplio.google_review_policy_sources.v1');

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $this->reportabilityAnalysis($tenant, [
            'status' => ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
            'recommended_policy_category' => null,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviewReportabilityAnalyses::class)
            ->assertSee('None')
            ->assertSee('No matching category')
            ->assertSee('No matching Google report category');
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
            'markNotReportableFromDetails',
            'updateReportStatusFromDetails',
            'reanalyzeFromDetails',
            'Estimated score',
            'Guidance',
            'greplio-report-note-',
            'Suggested reply',
        ] as $expected) {
            $this->assertStringContainsString($expected, $resourceSource);
        }

        foreach ([
            'Review',
            'Google policy analysis',
            'Evidence',
            'Google report category',
            '<table',
            'augmentedReportNote',
            'Suggested Manual Report Note',
            'Business workflow',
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
        $this->assertStringNotContainsString('fake_engagement_or_spam', $resourceSource.$viewSource);
        $this->assertStringNotContainsString('dangerous_or_illegal_content', $resourceSource.$viewSource);
        $this->assertStringNotContainsString('Related risk alerts', $resourceSource.$viewSource);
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

    public function test_report_chance_requires_valid_category_and_evidence(): void
    {
        $tenant = $this->createTenant();

        $noCategoryNoEvidence = $this->reportabilityAnalysis($tenant, [
            'status' => ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
            'recommended_policy_category' => null,
            'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
            'suggested_report_note' => null,
            'metadata' => ['category_gate_passed' => false],
        ]);
        $this->assertSame(ReviewReportSuccessChance::NONE, $noCategoryNoEvidence->reportSuccessChance());

        $valid = $this->reportabilityAnalysis($tenant, [
            'status' => ReviewReportabilityStatus::LIKELY_REPORTABLE,
            'recommended_policy_category' => GoogleReviewReportCategory::LOW_QUALITY_INFORMATION,
            'evidence_snippets' => ['Off-topic or promotional.'],
            'suggested_report_note' => 'This review may match Google\'s Low quality information category because it contains: \'Off-topic or promotional.\'',
            'metadata' => ['category_gate_passed' => true],
        ]);
        $this->assertSame(ReviewReportSuccessChance::HIGH, $valid->reportSuccessChance());

        $missingEvidence = $this->reportabilityAnalysis($tenant, [
            'status' => ReviewReportabilityStatus::LIKELY_REPORTABLE,
            'recommended_policy_category' => GoogleReviewReportCategory::LOW_QUALITY_INFORMATION,
            'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
            'suggested_report_note' => 'A note.',
            'metadata' => ['category_gate_passed' => true],
        ]);
        $this->assertSame(ReviewReportSuccessChance::NONE, $missingEvidence->reportSuccessChance());

        $missingNote = $this->reportabilityAnalysis($tenant, [
            'status' => ReviewReportabilityStatus::LIKELY_REPORTABLE,
            'recommended_policy_category' => GoogleReviewReportCategory::LOW_QUALITY_INFORMATION,
            'evidence_snippets' => ['Off-topic or promotional.'],
            'suggested_report_note' => null,
            'metadata' => ['category_gate_passed' => true],
        ]);
        $this->assertSame(ReviewReportSuccessChance::NONE, $missingNote->reportSuccessChance());
    }

    public function test_report_chance_tooltip_is_estimate_not_guarantee(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewReportabilityAnalysisResource::class))->getFileName());
        $headerSource = file_get_contents(resource_path('views/filament/dashboard/review-reportability/header.blade.php'));

        $this->assertStringContainsString('Report chance is an estimate, not a guarantee.', $source);
        $this->assertStringContainsString('Google makes the final decision', $headerSource);
        $this->assertStringContainsString('Reporting a review does not guarantee removal', $headerSource);
    }

    public function test_no_guaranteed_removal_wording_appears(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewReportabilityAnalysisResource::class))->getFileName());
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/review-reportability/details.blade.php'));
        $headerSource = file_get_contents(resource_path('views/filament/dashboard/review-reportability/header.blade.php'));

        $allSources = $source.$viewSource.$headerSource;

        $this->assertStringNotContainsString('guaranteed removal', $allSources);
        $this->assertStringNotContainsString('Guaranteed removal', $allSources);
    }

    public function test_copy_report_note_hidden_when_chance_is_none(): void
    {
        $tenant = $this->createTenant();

        $none = $this->reportabilityAnalysis($tenant, [
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'recommended_policy_category' => null,
            'suggested_report_note' => 'Some note',
            'metadata' => ['category_gate_passed' => false],
        ]);
        $this->assertFalse($none->canCopyReportNote());
        $this->assertSame(ReviewReportSuccessChance::NONE, $none->reportSuccessChance());
        $this->assertNull($none->augmentedReportNote());
    }

    public function test_report_note_includes_cautious_final_decision_wording(): void
    {
        $tenant = $this->createTenant();

        $valid = $this->reportabilityAnalysis($tenant, [
            'status' => ReviewReportabilityStatus::LIKELY_REPORTABLE,
            'recommended_policy_category' => GoogleReviewReportCategory::LOW_QUALITY_INFORMATION,
            'evidence_snippets' => ['Off-topic or promotional.'],
            'suggested_report_note' => 'This review may match Google\'s Low quality information category because it contains: \'Off-topic.\'',
            'metadata' => ['category_gate_passed' => true],
        ]);

        $note = $valid->augmentedReportNote();
        $this->assertNotNull($note);
        $this->assertStringContainsString('Google makes the final removal decision.', (string) $note);
    }

    public function test_very_low_report_note_includes_low_confidence_wording(): void
    {
        $tenant = $this->createTenant();

        $veryLow = $this->reportabilityAnalysis($tenant, [
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'recommended_policy_category' => GoogleReviewReportCategory::LOW_QUALITY_INFORMATION,
            'evidence_snippets' => ['Customer dispute or allegation.'],
            'suggested_report_note' => 'This review may match Google\'s Low quality information category because it contains: \'evidence.\'',
            'metadata' => [
                'category_gate_passed' => true,
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
            ],
        ]);

        $note = $veryLow->augmentedReportNote();
        $this->assertNotNull($note);
        $this->assertStringContainsString('Google makes the final removal decision.', (string) $note);
        $this->assertStringContainsString('low-confidence report candidate', (string) $note);
        $this->assertStringContainsString('Google may decline removal', (string) $note);
    }

    private function reportabilityAnalysis($tenant, array $overrides = []): ReviewReportabilityAnalysis
    {
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'formatted_address' => '100 Policy St, Austin, TX 78701',
        ]);

        $reviewText = $overrides['review_text'] ?? 'This is the full reportability review text.';
        $analysisMetadata = $overrides['metadata'] ?? [];

        unset($overrides['review_text'], $overrides['metadata']);

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_text' => $reviewText,
            'rating' => $overrides['rating'] ?? 1,
        ]);

        unset($overrides['rating']);

        return ReviewReportabilityAnalysis::factory()->create(array_merge([
            'review_id' => $review->id,
            'metadata' => $analysisMetadata,
        ], $overrides));
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
