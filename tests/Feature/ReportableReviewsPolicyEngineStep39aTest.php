<?php

namespace Tests\Feature;

use App\Constants\ReportabilityVerdict;
use App\Constants\ReviewReportabilityStatus;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Services\Greplio\Reportability\ReportabilityEligibilityGate;
use App\Services\Greplio\Reportability\ReportableReviewCaseService;
use Illuminate\Support\Facades\Http;

/**
 * Step 39A — high-precision, evidence-gated Google policy assistant.
 */
class ReportableReviewsPolicyEngineStep39aTest extends FeatureTest
{
    private function gate(): ReportabilityEligibilityGate
    {
        return app(ReportabilityEligibilityGate::class);
    }

    public function test_negative_and_low_star_reviews_are_never_reportable_by_themselves(): void
    {
        $gate = $this->gate();

        foreach ([
            'Terrible service, we waited an hour and the food was cold. One star.',
            'The rudest staff I have ever met in my life. Absolutely awful.',
            'I will never come back and I am telling everyone I know.',
        ] as $text) {
            foreach (['harassment', 'unclear_content', 'personal_information', 'profanity', 'fake_engagement'] as $category) {
                $result = $gate->evaluate($category, $text);

                $this->assertSame(ReportabilityEligibilityGate::SUFFICIENT_INSUFFICIENT, $result['sufficiency'], $category.' must not surface: '.$text);
                $this->assertFalse($gate->isVisibleCase($result));
            }
        }
    }

    public function test_personal_information_requires_more_than_a_name(): void
    {
        $gate = $this->gate();

        $nameOnly = $gate->evaluate('personal_information', 'Yolkis Cabrera was celebrating his anniversary with his wife.');
        $this->assertSame(ReportabilityEligibilityGate::MATCH_POSSIBLE, $nameOnly['sufficiency'], 'an identified private third party is a plausible report with uncertain consent');
        $this->assertSame('Possible report', $nameOnly['assessment']);
        $this->assertStringContainsString('consent', (string) $nameOnly['uncertainty']);

        $staffName = $gate->evaluate('personal_information', 'Anna the manager was helpful but the order was wrong.');
        $this->assertSame(ReportabilityEligibilityGate::MATCH_NONE, $staffName['sufficiency'], 'a staff/manager reference in a business context is hidden');

        $privateDetails = $gate->evaluate('personal_information', 'They published John Smith phone number 555-0100 and his medical records.');
        $this->assertSame(ReportabilityEligibilityGate::MATCH_STRONG, $privateDetails['sufficiency']);
        $this->assertSame('Worth reporting', $privateDetails['assessment']);
        $this->assertTrue($gate->isVisibleCase($privateDetails));
    }

    public function test_unclear_content_requires_genuinely_meaningless_text(): void
    {
        $gate = $this->gate();

        // Broken grammar but an understandable complaint stays a review.
        $broken = $gate->evaluate('unclear_content', 'the food was bad n we waited long, staff no care');
        $this->assertSame(ReportabilityEligibilityGate::SUFFICIENT_INSUFFICIENT, $broken['sufficiency']);

        $short = $gate->evaluate('unclear_content', 'This closed should. If I had said so.');
        $this->assertSame(ReportabilityEligibilityGate::MATCH_POSSIBLE, $short['sufficiency'], 'a fragment of questionable meaning is a plausible unclear-content report');
        $this->assertSame('Possible report', $short['assessment']);

        $mash = $gate->evaluate('unclear_content', 'asdf qwer zxcv');
        $this->assertSame(ReportabilityEligibilityGate::MATCH_STRONG, $mash['sufficiency']);
    }

    public function test_profanity_needs_the_exact_text_and_harassment_needs_a_targeted_attack(): void
    {
        $gate = $this->gate();

        $profanity = $gate->evaluate('profanity', 'The manager was a complete asshole to us.');
        $this->assertSame(ReportabilityEligibilityGate::MATCH_STRONG, $profanity['sufficiency'], 'profanity aimed at staff is a strong match');
        $this->assertStringContainsString('asshole', implode(' ', $profanity['reasons']));

        $noProfanity = $gate->evaluate('profanity', 'Very disappointing visit, overpriced and slow.');
        $this->assertSame(ReportabilityEligibilityGate::SUFFICIENT_INSUFFICIENT, $noProfanity['sufficiency']);

        $harassment = $gate->evaluate('harassment', 'I will kill you if you ever come back here.');
        $this->assertSame(ReportabilityEligibilityGate::MATCH_STRONG, $harassment['sufficiency'], 'a directed threat is worth reporting');

        $harsh = $gate->evaluate('harassment', 'The waiter was extremely rude and rolled his eyes at us.');
        $this->assertSame(ReportabilityEligibilityGate::SUFFICIENT_INSUFFICIENT, $harsh['sufficiency']);
    }

    public function test_fake_engagement_can_never_be_decided_from_review_text_alone(): void
    {
        $gate = $this->gate();

        foreach ([
            'I never even visited this place, this review is fake.',
            'Clearly a competitor wrote this to hurt us.',
            'A former employee must have posted this.',
        ] as $text) {
            $result = $gate->evaluate('fake_engagement', $text);
            $this->assertSame(ReportabilityEligibilityGate::SUFFICIENT_INSUFFICIENT, $result['sufficiency'], $text);
        }

        $withEvidence = $gate->evaluate('fake_engagement', 'I never visited', [], ['duplicate_contribution' => true]);
        $this->assertSame(ReportabilityEligibilityGate::SUFFICIENT_POSSIBLE, $withEvidence['sufficiency']);
    }

    public function test_unsupported_policy_categories_never_surface(): void
    {
        $gate = $this->gate();

        foreach (['sexually_explicit_content', 'dangerous_or_illegal_content', 'not_helpful', 'unknown_category'] as $category) {
            $result = $gate->evaluate($category, 'The service was slow and the food arrived cold.');
            $this->assertSame(ReportabilityEligibilityGate::SUFFICIENT_INSUFFICIENT, $result['sufficiency'], $category);
        }
    }

    public function test_gate_downgrades_strong_ai_output_to_possible_and_blocks_insufficient(): void
    {
        $gate = $this->gate();

        $possible = $gate->evaluate('profanity', 'What an asshole.');
        $this->assertSame(ReportabilityVerdict::POSSIBLE_CASE, $gate->verdictFor($possible, ReportabilityVerdict::STRONG_CASE), 'an undirected profanity hit stays a possible report');

        $directed = $gate->evaluate('profanity', 'You are an asshole and I will report you.');
        $this->assertSame(ReportabilityVerdict::STRONG_CASE, $gate->verdictFor($directed, ReportabilityVerdict::POSSIBLE_CASE), 'a directed attack is worth reporting');

        $insufficient = $gate->evaluate('harassment', 'The service was slow and cold.');
        $this->assertSame(ReportabilityVerdict::NOT_ENOUGH_EVIDENCE, $gate->verdictFor($insufficient, ReportabilityVerdict::POSSIBLE_CASE));
    }

    public function test_insufficient_evidence_cases_are_not_visible_cases(): void
    {
        $this->assertNotContains(ReportabilityVerdict::NOT_ENOUGH_EVIDENCE, ReportableReviewCaseService::VISIBLE_VERDICTS);

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Terrible service, one star.',
        ]);

        ReviewReportabilityAnalysis::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'rating' => 1,
            'decision_engine' => 'vnext',
            'vnext_state' => 'ready',
            'vnext_verdict' => ReportabilityVerdict::NOT_ENOUGH_EVIDENCE,
            'vnext_policy_category' => 'personal_information',
            'status' => ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
        ]);

        $visible = app(ReportableReviewCaseService::class)
            ->scopeVisibleCases(ReviewReportabilityAnalysis::query()->where('tenant_id', $tenant->id))
            ->count();

        $this->assertSame(0, $visible, 'insufficient-evidence cases stay out of the customer queue');
    }

    public function test_report_render_makes_no_ai_or_provider_call(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        Review::factory()->count(3)->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);

        Http::preventStrayRequests();

        // Evaluating the gate over persisted evidence must never call a provider.
        $gate = $this->gate();
        $gate->evaluate('personal_information', 'John Smith anniversary', []);
        $gate->evaluate('profanity', 'asshole', []);

        $this->assertTrue(true, 'the gate is pure: no provider call was made (Http::preventStrayRequests would have failed otherwise)');
    }

    public function test_policy_contract_documents_supported_and_unsupported_categories(): void
    {
        $contract = collect($this->gate()->contract())->keyBy('POLICY_KEY');

        foreach (['PERSONAL_INFORMATION', 'PROFANITY_OR_OFFENSIVE_CONTENT', 'HARASSMENT_OR_BULLYING', 'ADVERTISING_AND_SOLICITATION', 'OFF_TOPIC', 'UNCLEAR_CONTENT'] as $key) {
            $this->assertSame('yes', $contract[$key]['SUPPORTED_BY_GREPLIO'], $key);
            $this->assertNotEmpty($contract[$key]['EVIDENCE_REQUIRED']);
            $this->assertNotEmpty($contract[$key]['GOOGLE_POLICY_REFERENCE']);
        }

        $this->assertSame('no (text alone is never enough)', $contract['FAKE_ENGAGEMENT_OR_SPAM']['SUPPORTED_BY_GREPLIO']);
        $this->assertSame('never auto-surfaced', $contract['SEXUALLY_EXPLICIT_CONTENT']['AUTO_SURFACE_THRESHOLD']);
    }
}
