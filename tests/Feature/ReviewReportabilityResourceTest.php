<?php

namespace Tests\Feature;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\ReportabilityAction;
use App\Constants\ReportabilityPolicyCategory;
use App\Constants\ReportabilityVerdict;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewReportStatus;
use App\Constants\ReviewReportSuccessChance;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\Pages\ListReviewReportabilityAnalyses;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Services\Greplio\Reportability\ReportableReviewCaseService;
use App\Services\Greplio\ReviewReportabilityService;
use App\Support\Greplio\Reportability\ReportabilityReportingGuide;
use Filament\Facades\Filament;
use Livewire\Livewire;
use ReflectionClass;

/**
 * Step 45B — the Reportable Reviews queue is the canonical human-decision
 * workflow (Step 27B / Step 39A).
 *
 * Product contract: a canonical STRONG_CASE is worth reporting, a POSSIBLE_CASE
 * is a possible report, and anything without a plausible policy match stays
 * hidden. The owner decides whether to submit; Google makes the final decision.
 */
class ReviewReportabilityResourceTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        /*
         * The canonical Reportable Reviews engine is the shipped production
         * contract (GREPLIO_REPORTABILITY_CANONICAL_ENABLED=true in .env). The
         * queue, the actionable count and the case view all read it.
         */
        config()->set('services.greplio.reportability_canonical_enabled', true);
    }

    public function test_reportability_resource_declares_the_current_columns_filters_actions_and_tabs(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewReportabilityAnalysisResource::class))->getFileName());
        $listSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewReportabilityAnalyses/Pages/ListReviewReportabilityAnalyses.php'));

        foreach ([
            "TextColumn::make('review')",
            "TextColumn::make('greplio_found')",
            "TextColumn::make('policy')",
            "TextColumn::make('recommendation')",
            'ReviewManagementLocationColumn',
            "->label(__('Review'))",
            "->label(__('Greplio found'))",
            "->label(__('Policy'))",
            "->label(__('Recommendation'))",
            "SelectFilter::make('location_id')",
            "->recordAction('reviewCase')",
            'reviewCaseAction',
            'openInGoogleAction',
            'markReportedAction',
            'replyHandoffAction',
            'markNoActionResult',
            'markGoogleDeclinedAction',
            'markRemovedAction',
            'reopenCaseAction',
            'recheckAction',
            'actionableCount',
            'getNavigationBadge',
        ] as $expected) {
            $this->assertStringContainsString($expected, $source);
        }

        foreach ([
            'Needs review',
            'Reported',
            'Closed',
            'All cases',
            'Tab::make',
            'Reportable Reviews',
        ] as $expected) {
            $this->assertStringContainsString($expected, $listSource.$source);
        }
    }

    public function test_actionable_count_tracks_visible_canonical_cases_and_badge_is_not_rendered(): void
    {
        $tenant = $this->createTenant();
        $otherTenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        // Counted: a strong and a possible canonical case that still need the owner.
        $this->canonicalCase($tenant, ReportabilityVerdict::STRONG_CASE);
        $this->canonicalCase($tenant, ReportabilityVerdict::POSSIBLE_CASE);

        // Hidden: no plausible policy match.
        $this->canonicalCase($tenant, ReportabilityVerdict::NOT_REPORTABLE);

        // Hidden: already handled by a human.
        $this->canonicalCase($tenant, ReportabilityVerdict::STRONG_CASE, [
            'report_status' => ReviewReportStatus::REPORTED_MANUALLY,
            'manually_reported_at' => now(),
        ]);

        // Other tenant — never counted.
        $this->canonicalCase($otherTenant, ReportabilityVerdict::STRONG_CASE);

        $this->assertSame(2, ReviewReportabilityAnalysisResource::actionableCount());
        $this->assertNull(ReviewReportabilityAnalysisResource::getNavigationBadge());
    }

    public function test_mark_reported_action_updates_status_and_removes_the_case_from_the_count(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $case = $this->canonicalCase($tenant, ReportabilityVerdict::STRONG_CASE);

        $this->assertSame(1, ReviewReportabilityAnalysisResource::actionableCount());

        $source = file_get_contents((new ReflectionClass(ReviewReportabilityAnalysisResource::class))->getFileName());
        $this->assertStringContainsString('markReported', $source);

        app(ReviewReportabilityService::class)->markManuallyReported($case, $user);

        $case->refresh();
        $this->assertSame(ReviewReportStatus::REPORTED_MANUALLY, $case->report_status);
        $this->assertNotNull($case->manually_reported_at);
        $this->assertSame($user->id, $case->manually_reported_by);

        $this->assertSame(0, ReviewReportabilityAnalysisResource::actionableCount());
        $this->assertNull(ReviewReportabilityAnalysisResource::getNavigationBadge());
    }

    public function test_report_case_actions_are_gated_on_report_status(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewReportabilityAnalysisResource::class))->getFileName());

        // The reported/closed actions are visible until the row already has the
        // matching status, so a human can always move a case forward.
        $this->assertStringContainsString('REPORTED_MANUALLY', $source);
        $this->assertStringContainsString('ReviewReportStatus::REMOVED', $source);
        $this->assertStringContainsString('ReviewReportStatus::REJECTED_BY_GOOGLE', $source);
        $this->assertStringContainsString('ReviewReportStatus::NO_ACTION', $source);
    }

    public function test_table_uses_the_current_columns_and_short_actions(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewReportabilityAnalysisResource::class))->getFileName());

        foreach ([
            "->label(__('Review'))",
            "->label(__('Greplio found'))",
            "->label(__('Policy'))",
            "->label(__('Recommendation'))",
            'ReviewManagementLocationColumn',
            "->recordAction('reviewCase')",
            "->label(__('Open in Google to report'))",
            "->label(__('Mark as reported'))",
            "->label(__('Dismiss'))",
            "->label(__('Google removed it'))",
            "->label(__('Google did not remove it'))",
            'Google decides whether a reported review stays or is removed.',
        ] as $expected) {
            $this->assertStringContainsString($expected, $source);
        }

        foreach ([
            "->label(__('Manual Status'))",
            "->label(__('Manual Report Status'))",
            "->label(__('Copy Suggested Report Note'))",
            "->label(__('Mark Removed / Resolved'))",
            "->label(__('Delete analysis'))",
            'Report chance is an estimate, not a guarantee.',
        ] as $unexpected) {
            $this->assertStringNotContainsString($unexpected, $source);
        }
    }

    public function test_reportable_reviews_page_renders_the_current_subheading_and_inline_help(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviewReportabilityAnalyses::class)
            ->assertOk()
            ->assertSee('Reportable Reviews')
            ->assertSee('Reviews that may conflict with current Google review policies')
            ->assertSee('How it works?')
            ->assertSee('How Google review reporting works')
            ->assertSee('Google only removes reviews that violate its policies');
    }

    public function test_external_link_uses_the_persisted_report_url_and_resource_never_renders_raw_data(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewReportabilityAnalysisResource::class))->getFileName());

        $this->assertStringContainsString('reportUrl', $source);
        $this->assertStringContainsString('$record->report_url', $source);

        // No provider payload, reviewer profile data or model prompt ever reaches
        // the customer surface.
        $this->assertStringNotContainsString('raw_payload', $source);
        $this->assertStringNotContainsString('reviewer_profile_url', $source);
        $this->assertStringNotContainsString('reviewer_profile_image_url', $source);
        $this->assertStringNotContainsString('vnext_provider', $source);
        $this->assertStringNotContainsString('vnext_model', $source);
        $this->assertStringNotContainsString('prompt', $source);
    }

    public function test_case_view_renders_the_current_structured_sections_and_footer_actions(): void
    {
        $resourceSource = file_get_contents((new ReflectionClass(ReviewReportabilityAnalysisResource::class))->getFileName());

        foreach ([
            'reviewCaseAction',
            'caseSchema',
            'slideOver',
            'extraModalFooterActions',
            "Section::make(__('Customer review'))",
            "Section::make(__('Why Greplio flagged it'))",
            "Section::make(__('Google policy'))",
            "Section::make(__('Evidence'))",
            "Section::make(__('Greplio recommends'))",
            "Section::make(__('How to report this review'))",
            "Section::make(__('Report status'))",
            'openInGoogleFromCase',
            'markReportedFromCase',
            'replyFromCase',
            'openOriginalFromCase',
            'viewCustomerIssueFromCase',
            'markDeclinedFromCase',
            'markRemovedFromCase',
            'dismissFromCase',
            'reopenFromCase',
            'recheckFromCase',
            'Google decides whether a reported review stays or is removed.',
            'Greplio cannot submit a report to Google for you.',
        ] as $expected) {
            $this->assertStringContainsString($expected, $resourceSource);
        }

        $this->assertStringNotContainsString("implode(' | '", $resourceSource);
        $this->assertStringNotContainsString('reviewer_profile_url', $resourceSource);
        $this->assertStringNotContainsString('raw_payload', $resourceSource);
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

    public function test_report_chance_requires_valid_category_evidence_and_note(): void
    {
        $tenant = $this->createTenant();

        $noCategoryNoEvidence = $this->reportabilityAnalysis($tenant, [
            'status' => ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
            'recommended_policy_category' => null,
            'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
            'suggested_report_note' => null,
            'metadata' => ['category_gate_passed' => false],
        ]);
        // No plausible policy match: the customer never sees "None"; the chance
        // floors at the honest Very low tier.
        $this->assertSame(ReviewReportSuccessChance::VERY_LOW, $noCategoryNoEvidence->reportSuccessChance());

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
        $this->assertSame(ReviewReportSuccessChance::VERY_LOW, $missingEvidence->reportSuccessChance());

        $missingNote = $this->reportabilityAnalysis($tenant, [
            'status' => ReviewReportabilityStatus::LIKELY_REPORTABLE,
            'recommended_policy_category' => GoogleReviewReportCategory::LOW_QUALITY_INFORMATION,
            'evidence_snippets' => ['Off-topic or promotional.'],
            'suggested_report_note' => null,
            'metadata' => ['category_gate_passed' => true],
        ]);
        $this->assertSame(ReviewReportSuccessChance::VERY_LOW, $missingNote->reportSuccessChance());
    }

    public function test_reporting_is_a_human_decision_with_explicit_uncertainty(): void
    {
        $resourceSource = file_get_contents((new ReflectionClass(ReviewReportabilityAnalysisResource::class))->getFileName());

        $this->assertStringContainsString('Google decides whether a reported review stays or is removed.', $resourceSource);
        $this->assertStringContainsString('Greplio cannot submit a report to Google for you.', $resourceSource);

        // The educational section carries the same truth statement.
        $this->assertStringContainsString('not automatically reportable', ReportabilityReportingGuide::truthStatement());
        $this->assertNotEmpty(ReportabilityReportingGuide::steps());

        $headerSource = file_get_contents(resource_path('views/filament/dashboard/review-reportability/header.blade.php'));
        $this->assertStringContainsString('Google makes the final decision', $headerSource);
        $this->assertStringContainsString('does not guarantee removal', $headerSource);
    }

    public function test_no_guaranteed_removal_wording_appears(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewReportabilityAnalysisResource::class))->getFileName());
        $headerSource = file_get_contents(resource_path('views/filament/dashboard/review-reportability/header.blade.php'));

        $allSources = $source.$headerSource;

        $this->assertStringNotContainsString('guaranteed removal', $allSources);
        $this->assertStringNotContainsString('Guaranteed removal', $allSources);
    }

    public function test_copy_report_note_requires_category_and_gate_pass(): void
    {
        $tenant = $this->createTenant();

        $notReportable = $this->reportabilityAnalysis($tenant, [
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'recommended_policy_category' => null,
            'suggested_report_note' => 'Some note',
            'metadata' => ['category_gate_passed' => false],
        ]);

        $this->assertFalse($notReportable->canCopyReportNote());
        $this->assertSame(ReviewReportSuccessChance::VERY_LOW, $notReportable->reportSuccessChance());

        // The cautious note is still produced, but it is explicitly flagged as a
        // low-confidence candidate so a manager is never misled.
        $note = $notReportable->augmentedReportNote();
        $this->assertNotNull($note);
        $this->assertStringContainsString('low-confidence report candidate', (string) $note);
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

    /**
     * Create a canonical vNext reportability case (the shipped contract).
     */
    private function canonicalCase($tenant, string $verdict, array $overrides = []): ReviewReportabilityAnalysis
    {
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'formatted_address' => '100 Policy St, Austin, TX 78701',
        ]);

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_text' => 'Off-topic promotional content unrelated to this business.',
            'rating' => 1,
        ]);

        $visible = in_array($verdict, ReportableReviewCaseService::VISIBLE_VERDICTS, true);

        return ReviewReportabilityAnalysis::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'decision_engine' => 'vnext',
            'vnext_state' => ReportableReviewCaseService::STATE_READY,
            'vnext_verdict' => $verdict,
            'vnext_policy_category' => $visible ? ReportabilityPolicyCategory::OFF_TOPIC : null,
            'vnext_recommended_action' => $verdict === ReportabilityVerdict::STRONG_CASE
                ? ReportabilityAction::REPORT
                : ReportabilityAction::REVIEW_EVIDENCE,
            'vnext_plain_reason' => 'The review text is unrelated to this business.',
            'vnext_customer_guidance' => 'Open the review in Google and report it under the closest policy reason.',
            'vnext_evidence_from_review' => ['Off-topic promotional text.'],
            'vnext_missing_evidence' => [],
            'report_status' => ReviewReportStatus::NOT_REPORTED,
        ], $overrides));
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
