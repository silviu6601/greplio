<?php

namespace Tests\Feature;

use App\Services\Greplio\Reportability\ReportabilityEligibilityGate;

/**
 * Step 39A.1 — plausible reporting opportunities stay visible; the human
 * decides whether to report and Google decides policy.
 */
class ReportableReviewsHumanDecisionStep39a1Test extends FeatureTest
{
    private function gate(): ReportabilityEligibilityGate
    {
        return app(ReportabilityEligibilityGate::class);
    }

    public function test_challenge_set_follows_the_human_decision_philosophy(): void
    {
        $gate = $this->gate();

        $expected = [
            ['personal_information', 'We waited 40 minutes and the food was cold. One star.', ReportabilityEligibilityGate::MATCH_NONE],
            ['harassment', 'Terrible, rude and overpriced. Never again.', ReportabilityEligibilityGate::MATCH_NONE],
            ['personal_information', 'Anna our waitress was lovely but the order was wrong.', ReportabilityEligibilityGate::MATCH_NONE],
            ['personal_information', 'Yolkis Cabrera was celebrating his anniversary with his wife.', ReportabilityEligibilityGate::MATCH_POSSIBLE],
            ['personal_information', 'Dr Patel the dentist was friendly.', ReportabilityEligibilityGate::MATCH_NONE],
            ['unclear_content', 'asdf qwer zxcv', ReportabilityEligibilityGate::MATCH_STRONG],
            ['unclear_content', 'This closed should. If I had said so.', ReportabilityEligibilityGate::MATCH_POSSIBLE],
            ['unclear_content', 'the food was bad n we waited long, staff no care', ReportabilityEligibilityGate::MATCH_NONE],
            ['profanity', 'You are an asshole and I will report you.', ReportabilityEligibilityGate::MATCH_STRONG],
            ['advertising', 'Best prices in town, visit my website for promo code deals.', ReportabilityEligibilityGate::MATCH_STRONG],
            ['off_topic', 'This is about the wrong business down the street.', ReportabilityEligibilityGate::MATCH_STRONG],
            ['personal_information', 'John Smith home address and medical records are all over this review.', ReportabilityEligibilityGate::MATCH_STRONG],
            ['fake_engagement', 'Clearly a competitor wrote this.', ReportabilityEligibilityGate::MATCH_NONE],
        ];

        foreach ($expected as [$category, $text, $state]) {
            $result = $gate->evaluate($category, $text);

            $this->assertSame($state, $result['sufficiency'], $category.' · '.$text);
            $this->assertSame(
                $state === ReportabilityEligibilityGate::MATCH_NONE ? 'Not shown' : ($state === ReportabilityEligibilityGate::MATCH_STRONG ? 'Worth reporting' : 'Possible report'),
                $result['assessment'],
            );
        }
    }

    public function test_possible_match_is_visible_and_carries_customer_uncertainty(): void
    {
        $gate = $this->gate();

        $result = $gate->evaluate('personal_information', 'Yolkis Cabrera was celebrating his anniversary with his wife.');

        $this->assertSame(ReportabilityEligibilityGate::MATCH_POSSIBLE, $result['sufficiency']);
        $this->assertTrue($gate->isVisibleCase($result), 'possible matches stay in the human-decision queue');
        $this->assertNotNull($result['uncertainty']);
        $this->assertStringContainsString('consent', (string) $result['uncertainty']);
        $this->assertStringNotContainsString('violat', strtolower(implode(' ', $result['reasons']).' '.(string) $result['uncertainty']));
    }

    public function test_no_plausible_match_is_never_visible(): void
    {
        $gate = $this->gate();
        $result = $gate->evaluate('harassment', 'The service was slow and the food arrived cold.');

        $this->assertSame(ReportabilityEligibilityGate::MATCH_NONE, $result['sufficiency']);
        $this->assertFalse($gate->isVisibleCase($result));
    }
}
