<?php

namespace Tests\Feature;

use App\Console\Commands\GreplioGoogleReviewPolicyRefreshCommand;
use App\Console\Commands\GreplioReportabilityPolicyPackPinCommand;
use App\Constants\ReportabilityAction;
use App\Constants\ReportabilityPolicyCategory;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\Pages\ListReviewReportabilityAnalyses;
use App\Models\Location;
use App\Models\ReportabilityIntelligenceAnalysis;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\Reportability\ReportabilityIntelligenceEngine;
use App\Services\Greplio\Reportability\ReportableReviewCaseService;
use App\Services\Greplio\ReviewReportabilityService;
use App\Support\Greplio\Reportability\ReportabilityReportingGuide;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;

/**
 * Step 27B.2 — the Reportable Reviews user guidance.
 *
 * No external provider calls: HTTP is faked and the AI router is mocked.
 */
class ReportableReviewsGuidanceStep27B2Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
        config()->set('services.greplio.reportability_canonical_enabled', true);
        config()->set('services.greplio.reportability_auto_analyze_enabled', true);
    }

    public function test_drawer_explains_how_to_report_a_personal_information_case(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant);

        $review = $this->review($tenant, $location, 'Yolkis Cabrera went there with his wife.', 1, 'Guidance Guest');
        $this->analysis($tenant, $location, $review, 'POSSIBLE_CASE', ReportabilityPolicyCategory::PERSONAL_INFORMATION,
            'The review names a third party.', ['"Yolkis Cabrera"']);
        app(ReportableReviewCaseService::class)->materializeTenant($tenant->id);

        $case = ReviewReportabilityAnalysis::query()->where('review_id', $review->id)->firstOrFail();

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviewReportabilityAnalyses::class)
            ->mountTableAction('reviewCase', $case)
            ->assertMountedActionModalSee([
                'How to report this review',
                'Personal information',
                'Choose the closest Google reporting reason related to personal information or privacy.',
                'Open the review in Google.',
                'Choose Google\'s report or flag review action.',
                'Select the reporting reason that best matches the policy Greplio identified.',
                'Submit the report in Google.',
                'Return to Greplio and mark the case as reported.',
                'What happens next',
                'Google reviews the report and decides whether the review violates its policy. This can take several days.',
                'If Google finds no violation, you may be able to submit a one-time appeal through Google\'s Reviews Management Tool.',
                ReportabilityReportingGuide::managementToolUrl(),
                ReportabilityReportingGuide::appealUrl(),
            ])
            ->assertMountedActionModalDontSee([
                'Report to Google',
                'removal probability',
                'POSSIBLE_CASE',
                'deepseek',
                'confidence',
            ]);
    }

    public function test_drawer_uses_the_unclear_content_guidance_for_an_unclear_case(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant);

        $review = $this->review($tenant, $location, 'asdf qwer zxcv', 1);
        $this->analysis($tenant, $location, $review, 'POSSIBLE_CASE', ReportabilityPolicyCategory::UNCLEAR_CONTENT,
            'The wording may be unclear enough to conflict with Google\'s unclear-content policy.', ['"asdf qwer zxcv"']);
        app(ReportableReviewCaseService::class)->materializeTenant($tenant->id);

        $case = ReviewReportabilityAnalysis::query()->where('review_id', $review->id)->firstOrFail();

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviewReportabilityAnalyses::class)
            ->mountTableAction('reviewCase', $case)
            ->assertMountedActionModalSee([
                'How to report this review',
                'Unclear content',
                'Choose the closest Google reporting reason related to content that is unclear or hard to understand.',
            ])
            ->assertMountedActionModalDontSee([
                'Choose the closest Google reporting reason related to personal information or privacy.',
            ]);
    }

    public function test_more_evidence_cases_are_hidden_from_the_reportable_queue(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant);

        $review = $this->review($tenant, $location, 'Something happened but it is hard to tell what.', 2);
        $this->analysis($tenant, $location, $review, 'NOT_ENOUGH_EVIDENCE', null,
            'The review does not show a clear policy problem yet.', []);
        $cases = app(ReportableReviewCaseService::class);
        $cases->materializeTenant($tenant->id);

        $case = ReviewReportabilityAnalysis::query()->where('review_id', $review->id)->firstOrFail();

        /*
         * Step 39A — only a credible (STRONG_CASE) or possible (POSSIBLE_CASE)
         * case is a visible reportable case; "more evidence needed" is hidden
         * and reporting guidance is irrelevant for it.
         */
        $visible = $cases->scopeVisibleCases(ReviewReportabilityAnalysis::query()->whereKey($case->id))->exists();
        $this->assertFalse($visible);
        $this->assertFalse(ReportabilityReportingGuide::reportingIsRelevant('more_evidence'));
        $this->assertTrue(ReportabilityReportingGuide::reportingIsRelevant('strong'));
        $this->assertTrue(ReportabilityReportingGuide::reportingIsRelevant('possible'));
    }

    public function test_drawer_keeps_the_outcome_guidance_but_hides_the_steps_once_reported(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant);

        $review = $this->review($tenant, $location, 'Call me on +1 (555) 010-9999 for a discount code.', 1);
        $this->analysis($tenant, $location, $review, 'POSSIBLE_CASE', ReportabilityPolicyCategory::ADVERTISING_AND_SOLICITATION,
            'The review is an advertisement with contact details.', ['Call me on +1 (555) 010-9999']);
        app(ReportableReviewCaseService::class)->materializeTenant($tenant->id);

        $case = ReviewReportabilityAnalysis::query()->where('review_id', $review->id)->firstOrFail();
        app(ReviewReportabilityService::class)->markManuallyReported($case, $user);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviewReportabilityAnalyses::class)
            ->set('activeTab', 'reported')
            ->mountTableAction('reviewCase', $case->refresh())
            ->assertMountedActionModalSee([
                'What happens next',
                'Reported manually',
            ])
            ->assertMountedActionModalDontSee([
                'How to report this review',
                'Submit the report in Google.',
            ]);
    }

    public function test_page_shows_the_bottom_guide_with_the_truth_statement(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant);

        $review = $this->review($tenant, $location, 'asdf qwer zxcv', 1);
        $this->analysis($tenant, $location, $review, 'POSSIBLE_CASE', ReportabilityPolicyCategory::UNCLEAR_CONTENT,
            'The wording may be unclear.', ['"This closed should."']);
        app(ReportableReviewCaseService::class)->materializeTenant($tenant->id);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviewReportabilityAnalyses::class)
            ->assertOk()
            ->assertSee('How Google review reporting works')
            ->assertSee('Greplio finds a possible policy issue.')
            ->assertSee('You review the evidence.')
            ->assertSee('You report the review directly in Google.')
            ->assertSee('Mark it as reported in Greplio and track the result.')
            ->assertSee('A low rating or negative review is not automatically reportable. Google only removes reviews that violate its policies.');
    }

    public function test_guidance_links_come_from_the_structured_policy_taxonomy(): void
    {
        $this->assertSame(
            ReportabilityPolicyCategory::REVIEWS_MANAGEMENT_TOOL_URL,
            ReportabilityReportingGuide::managementToolUrl(),
        );
        $this->assertSame(
            ReportabilityPolicyCategory::APPEAL_HELP_URL,
            ReportabilityReportingGuide::appealUrl(),
        );
    }

    public function test_guidance_renders_without_a_provider_call(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant);

        $review = $this->review($tenant, $location, 'asdf qwer zxcv', 1);
        $this->analysis($tenant, $location, $review, 'POSSIBLE_CASE', ReportabilityPolicyCategory::UNCLEAR_CONTENT,
            'The wording may be unclear.', ['"This closed should."']);
        app(ReportableReviewCaseService::class)->materializeTenant($tenant->id);

        $case = ReviewReportabilityAnalysis::query()->where('review_id', $review->id)->firstOrFail();

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        // Any provider attempt would throw: Http is faked, stray requests are
        // prevented and the router must not run while the page renders.
        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        Livewire::test(ListReviewReportabilityAnalyses::class)
            ->assertOk()
            ->mountTableAction('reviewCase', $case)
            ->assertOk();
    }

    public function test_policy_refresh_stays_operator_only_and_is_not_exposed_to_customers(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant);

        $review = $this->review($tenant, $location, 'asdf qwer zxcv', 1);
        $this->analysis($tenant, $location, $review, 'POSSIBLE_CASE', ReportabilityPolicyCategory::UNCLEAR_CONTENT,
            'The wording may be unclear.', ['"This closed should."']);
        app(ReportableReviewCaseService::class)->materializeTenant($tenant->id);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        // The manual refresh tooling exists for operators only.
        $this->assertTrue(class_exists(GreplioGoogleReviewPolicyRefreshCommand::class));
        $this->assertTrue(class_exists(GreplioReportabilityPolicyPackPinCommand::class));

        // The customer page never renders a policy-refresh control.
        Livewire::test(ListReviewReportabilityAnalyses::class)
            ->assertOk()
            ->assertDontSee('Refresh policy')
            ->assertDontSee('Refresh Google')
            ->assertDontSee('policy pack');
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function actor(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);

        return [$tenant, $user];
    }

    private function location(Tenant $tenant, string $name = 'Guidance Location'): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
        ]);
    }

    private function review(Tenant $tenant, Location $location, string $text, int $rating, string $reviewer = 'Guest'): Review
    {
        return Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => $rating,
            'review_text' => $text,
            'reviewer_name' => $reviewer,
            'reviewed_at' => now()->subDays(2),
        ]);
    }

    /**
     * @param  array<int, string>  $evidence
     */
    private function analysis(
        Tenant $tenant,
        Location $location,
        Review $review,
        string $verdict,
        ?string $category,
        string $reason,
        array $evidence,
    ): ReportabilityIntelligenceAnalysis {
        return ReportabilityIntelligenceAnalysis::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'prompt_version' => ReportabilityIntelligenceEngine::PROMPT_VERSION,
            'policy_pack_version' => 'reportability-policy-pack:test',
            'policy_pack_hash' => str_repeat('a', 64),
            'context_fingerprint' => 'fingerprint-'.fake()->unique()->randomNumber(6),
            'provider' => 'deepseek',
            'model' => 'deepseek-v4-pro',
            'verdict' => $verdict,
            'policy_category' => $category,
            'plain_reason' => $reason,
            'evidence_from_review' => $evidence,
            'missing_evidence' => [],
            'recommended_action' => ReportabilityAction::REVIEW_EVIDENCE,
            'customer_guidance' => 'Review the evidence before deciding.',
            'sensitive' => false,
            'contract_valid' => true,
            'analyzed_at' => now(),
            'review_occurred_at' => $review->reviewed_at,
        ]);
    }

    private function setDashboardTenant(Tenant $tenant): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
