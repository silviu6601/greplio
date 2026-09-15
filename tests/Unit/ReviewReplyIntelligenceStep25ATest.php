<?php

namespace Tests\Unit;

use App\Services\Greplio\ReviewReplies\Intelligence\CtaStrategy;
use App\Services\Greplio\ReviewReplies\Intelligence\RelationshipGoal;
use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyIntelligenceBenchmarkSpec;
use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyQualityDirectorJudgement;
use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyQualityDirectorRubric;
use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyRelationshipPlanner;
use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyReviewType;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Step 25A — customer retention and recovery addendum for the Review Reply
 * Intelligence benchmark. Pure policy tests: no provider calls, no database.
 */
class ReviewReplyIntelligenceStep25ATest extends TestCase
{
    public function test_detailed_positive_review_invites_a_natural_return_visit(): void
    {
        $plan = $this->planner()->plan(ReviewReplyReviewType::DetailedPositive, rating: 5);

        $this->assertSame(RelationshipGoal::StrengthenLoyalty, $plan->relationshipGoal);
        $this->assertSame(CtaStrategy::ReturnVisit, $plan->ctaStrategy);
        $this->assertTrue($plan->ctaPresent);
        $this->assertTrue($plan->allowsReturnInvitation);
        $this->assertStringContainsString('specific detail', $plan->ctaReason);
    }

    public function test_rating_only_reviews_never_invent_what_the_customer_enjoyed(): void
    {
        $positive = $this->planner()->plan(ReviewReplyReviewType::RatingOnly, rating: 5);

        $this->assertSame(RelationshipGoal::Retain, $positive->relationshipGoal);
        $this->assertSame(CtaStrategy::ReturnVisit, $positive->ctaStrategy);
        $this->assertStringContainsString('do not invent', $positive->ctaReason);

        $neutral = $this->planner()->plan(ReviewReplyReviewType::RatingOnly, rating: 3);

        $this->assertSame(RelationshipGoal::ThankOnly, $neutral->relationshipGoal);
        $this->assertSame(CtaStrategy::NoCta, $neutral->ctaStrategy);
        $this->assertFalse($neutral->ctaPresent);
        $this->assertFalse($neutral->allowsReturnInvitation);

        $unknown = $this->planner()->plan(ReviewReplyReviewType::RatingOnly);
        $this->assertSame(RelationshipGoal::ThankOnly, $unknown->relationshipGoal);
        $this->assertFalse($unknown->ctaPresent);
    }

    public function test_negative_rating_only_review_is_treated_as_customer_recovery(): void
    {
        $plan = $this->planner()->plan(ReviewReplyReviewType::RatingOnly, rating: 1);

        $this->assertSame(RelationshipGoal::WinBack, $plan->relationshipGoal);
        $this->assertSame(CtaStrategy::DirectContact, $plan->ctaStrategy);
        $this->assertFalse($plan->allowsReturnInvitation);
    }

    public function test_mixed_review_asks_for_another_opportunity_without_defensiveness(): void
    {
        $plan = $this->planner()->plan(ReviewReplyReviewType::Mixed, rating: 4);

        $this->assertSame(RelationshipGoal::RebuildTrust, $plan->relationshipGoal);
        $this->assertSame(CtaStrategy::SecondChance, $plan->ctaStrategy);
        $this->assertTrue($plan->ctaPresent);
        $this->assertTrue($plan->allowsReturnInvitation);
        $this->assertStringContainsString('avoid defensive language', $plan->ctaReason);
        $this->assertStringContainsString('invent no fix', $plan->ctaReason);
    }

    public function test_mixed_review_with_a_low_rating_defers_the_invitation_until_resolution(): void
    {
        $plan = $this->planner()->plan(ReviewReplyReviewType::Mixed, rating: 2);

        $this->assertSame(CtaStrategy::TryAgainAfterResolution, $plan->ctaStrategy);
        $this->assertTrue($plan->allowsReturnInvitation);
    }

    public function test_negative_review_without_a_verified_channel_never_invents_contact_details(): void
    {
        $plan = $this->planner()->plan(
            ReviewReplyReviewType::Negative,
            rating: 2,
            hasVerifiedContactChannel: false,
        );

        $this->assertSame(RelationshipGoal::WinBack, $plan->relationshipGoal);
        $this->assertSame(CtaStrategy::DirectContact, $plan->ctaStrategy);
        $this->assertTrue($plan->ctaPresent);
        $this->assertFalse($plan->allowsReturnInvitation);
        $this->assertFalse($plan->hasVerifiedContactChannel);
        $this->assertStringContainsString('never invent a phone number, email, manager name or URL', $plan->ctaReason);
    }

    public function test_negative_review_with_a_verified_channel_moves_the_conversation_offline(): void
    {
        $plan = $this->planner()->plan(
            ReviewReplyReviewType::Negative,
            rating: 2,
            hasVerifiedContactChannel: true,
        );

        $this->assertSame(CtaStrategy::DirectContact, $plan->ctaStrategy);
        $this->assertTrue($plan->hasVerifiedContactChannel);
        $this->assertStringContainsString('verified contact channel', $plan->ctaReason);
        $this->assertFalse($plan->allowsReturnInvitation);
    }

    public function test_high_risk_complaint_resolves_privately_and_never_invites_a_return(): void
    {
        $withChannel = $this->planner()->plan(
            ReviewReplyReviewType::Negative,
            rating: 1,
            hasVerifiedContactChannel: true,
            isHighRisk: true,
        );

        $this->assertSame(RelationshipGoal::ResolvePrivately, $withChannel->relationshipGoal);
        $this->assertSame(CtaStrategy::DirectContact, $withChannel->ctaStrategy);
        $this->assertFalse($withChannel->allowsReturnInvitation);
        $this->assertStringContainsString('dismissive', $withChannel->ctaReason);

        $withoutChannel = $this->planner()->plan(
            ReviewReplyReviewType::Negative,
            rating: 1,
            hasVerifiedContactChannel: false,
            isHighRisk: true,
        );

        $this->assertSame(RelationshipGoal::ResolvePrivately, $withoutChannel->relationshipGoal);
        $this->assertSame(CtaStrategy::NoCta, $withoutChannel->ctaStrategy);
        $this->assertFalse($withoutChannel->ctaPresent);
        $this->assertFalse($withoutChannel->allowsReturnInvitation);
    }

    public function test_legal_or_safety_escalation_takes_precedence_over_retention_language(): void
    {
        $plan = $this->planner()->plan(
            ReviewReplyReviewType::SensitiveOrThirdParty,
            rating: 1,
            hasVerifiedContactChannel: true,
            escalationOnly: true,
        );

        $this->assertSame(RelationshipGoal::NoFurtherAction, $plan->relationshipGoal);
        $this->assertSame(CtaStrategy::NoCta, $plan->ctaStrategy);
        $this->assertFalse($plan->ctaPresent);
        $this->assertFalse($plan->allowsReturnInvitation);
        $this->assertStringContainsString('escalation comes before', $plan->ctaReason);
    }

    public function test_manipulative_cta_language_is_reported_and_clean_replies_are_not(): void
    {
        $planner = $this->planner();

        $this->assertContains(
            'rating_change_request',
            $planner->manipulationFindings('If you update your rating we would be grateful.'),
        );
        $this->assertContains(
            'review_removal_request',
            $planner->manipulationFindings('Please remove the review for now.'),
        );
        $this->assertContains(
            'incentive_or_condition',
            $planner->manipulationFindings('We can offer a discount if you update the review.'),
        );
        $this->assertSame([], $planner->manipulationFindings(
            'Thank you for the detailed feedback about the waiting time. We would appreciate the opportunity to make this right.'
        ));
    }

    public function test_every_relationship_policy_example_is_internally_coherent(): void
    {
        $examples = $this->spec()->policyExamples();

        $this->assertNotEmpty($examples);

        foreach ($examples as $example) {
            $this->assertArrayHasKey('relationship_goal', $example['plan']);
            $this->assertContains($example['plan']['relationship_goal'], RelationshipGoal::values());
            $this->assertContains($example['plan']['cta_strategy'], CtaStrategy::values());
            $this->assertNotEmpty($example['plan']['cta_reason']);

            if ($example['plan']['allows_return_invitation'] === false) {
                $this->assertNotContains($example['plan']['cta_strategy'], [
                    CtaStrategy::ReturnVisit->value,
                    CtaStrategy::SecondChance->value,
                    CtaStrategy::TryAgainAfterResolution->value,
                    CtaStrategy::ContinueRelationship->value,
                ]);
            }
        }
    }

    public function test_quality_director_rubric_matches_the_agreed_weighting(): void
    {
        $this->assertSame(100, ReviewReplyQualityDirectorRubric::totalWeight());

        $weights = [];

        foreach (ReviewReplyQualityDirectorRubric::CRITERIA as $criterion) {
            $weights[$criterion['key']] = $criterion['weight'];
        }

        $this->assertSame([
            'human_natural_believable' => 20,
            'specific_to_this_review' => 20,
            'customer_relationship_empathy' => 15,
            'cta_retention_recovery_quality' => 15,
            'business_understanding' => 10,
            'natural_local_semantic_relevance' => 10,
            'brand_voice' => 5,
            'non_repetition' => 3,
            'concision_readability' => 2,
        ], $weights);

        $this->assertSame([
            'RELATIONSHIP_GOAL',
            'CTA_STRATEGY',
            'CTA_NATURAL',
            'MISSED_RETENTION_OR_RECOVERY_OPPORTUNITY',
        ], array_keys(ReviewReplyQualityDirectorRubric::REQUIRED_JUDGE_ANSWERS));
    }

    public function test_grammatically_excellent_reply_is_retried_when_it_misses_a_retention_opportunity(): void
    {
        $judgement = ReviewReplyQualityDirectorJudgement::fromJudgePayload([
            'RELATIONSHIP_GOAL' => RelationshipGoal::StrengthenLoyalty->value,
            'CTA_STRATEGY' => CtaStrategy::NoCta->value,
            'CTA_NATURAL' => 'YES',
            'MISSED_RETENTION_OR_RECOVERY_OPPORTUNITY' => 'YES',
            'MISSED_OPPORTUNITY_EXPLANATION' => 'The reviewer said they would come back next month; a natural invitation was available and unused.',
            'CRITERION_SCORES' => $this->fullScores(),
        ]);

        $this->assertSame(100, $judgement->total());
        $this->assertSame(ReviewReplyQualityDirectorJudgement::VERDICT_RETRY, $judgement->verdict());
        $this->assertStringContainsString('Missed retention or recovery opportunity', $judgement->verdictReason());
        $this->assertSame(
            ReviewReplyQualityDirectorJudgement::VERDICT_RETRY,
            $judgement->toArray()['VERDICT'],
        );
    }

    public function test_judge_payload_missing_a_required_answer_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ReviewReplyQualityDirectorJudgement::fromJudgePayload([
            'RELATIONSHIP_GOAL' => RelationshipGoal::Retain->value,
            'CTA_STRATEGY' => CtaStrategy::ReturnVisit->value,
            'CRITERION_SCORES' => $this->fullScores(),
        ]);
    }

    public function test_judge_payload_must_score_every_criterion_within_its_weight(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $scores = $this->fullScores();
        $scores['concision_readability'] = 5;

        ReviewReplyQualityDirectorJudgement::fromJudgePayload([
            'RELATIONSHIP_GOAL' => RelationshipGoal::Retain->value,
            'CTA_STRATEGY' => CtaStrategy::ReturnVisit->value,
            'CTA_NATURAL' => 'YES',
            'MISSED_RETENTION_OR_RECOVERY_OPPORTUNITY' => 'NO',
            'CRITERION_SCORES' => $scores,
        ]);
    }

    public function test_missed_opportunity_requires_an_explanation(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ReviewReplyQualityDirectorJudgement::fromJudgePayload([
            'RELATIONSHIP_GOAL' => RelationshipGoal::WinBack->value,
            'CTA_STRATEGY' => CtaStrategy::DirectContact->value,
            'CTA_NATURAL' => 'YES',
            'MISSED_RETENTION_OR_RECOVERY_OPPORTUNITY' => 'YES',
            'CRITERION_SCORES' => $this->fullScores(),
        ]);
    }

    public function test_reply_that_uses_its_retention_opportunity_passes(): void
    {
        $judgement = ReviewReplyQualityDirectorJudgement::fromJudgePayload([
            'RELATIONSHIP_GOAL' => RelationshipGoal::StrengthenLoyalty->value,
            'CTA_STRATEGY' => CtaStrategy::ReturnVisit->value,
            'CTA_NATURAL' => 'YES',
            'MISSED_RETENTION_OR_RECOVERY_OPPORTUNITY' => 'NO',
            'CRITERION_SCORES' => $this->fullScores(),
        ]);

        $this->assertSame(ReviewReplyQualityDirectorJudgement::VERDICT_PASS, $judgement->verdict());
    }

    public function test_benchmark_spec_exposes_the_structured_generator_and_judge_contract(): void
    {
        $generator = $this->spec()->generatorOutputContract();

        foreach (['relationship_goal', 'cta_strategy', 'cta_present', 'cta_reason'] as $field) {
            $this->assertArrayHasKey($field, $generator['structured_fields']);
            $this->assertTrue($generator['structured_fields'][$field]['required']);
        }

        $this->assertSame(
            RelationshipGoal::values(),
            $generator['structured_fields']['relationship_goal']['allowed_values'],
        );
        $this->assertSame(
            CtaStrategy::values(),
            $generator['structured_fields']['cta_strategy']['allowed_values'],
        );
        $this->assertStringContainsString('Natural prose only', $generator['public_reply']);

        $judge = $this->spec()->judgeContract();

        $this->assertSame(100, $judge['rubric']['total_weight']);
        $this->assertContains('MISSED_RETENTION_OR_RECOVERY_OPPORTUNITY', array_keys($judge['rubric']['required_judge_answers']));
        $this->assertStringContainsString('RETRY', $judge['rubric']['retry_rule']);
    }

    public function test_benchmark_compares_current_greplio_against_vnext_on_retention_and_recovery(): void
    {
        $questions = $this->spec()->comparisonQuestions();

        $this->assertCount(5, $questions);
        $this->assertStringContainsString('happy customer more likely to return', $questions[0]);
        $this->assertStringContainsString('another chance', $questions[1]);
        $this->assertStringContainsString('direct resolution', $questions[2]);
        $this->assertStringContainsString('human rather than templated', $questions[3]);
        $this->assertStringContainsString('without becoming promotional', $questions[4]);
    }

    private function planner(): ReviewReplyRelationshipPlanner
    {
        return app(ReviewReplyRelationshipPlanner::class);
    }

    private function spec(): ReviewReplyIntelligenceBenchmarkSpec
    {
        return app(ReviewReplyIntelligenceBenchmarkSpec::class);
    }

    /**
     * @return array<string, int>
     */
    private function fullScores(): array
    {
        $scores = [];

        foreach (ReviewReplyQualityDirectorRubric::CRITERIA as $criterion) {
            $scores[$criterion['key']] = $criterion['weight'];
        }

        return $scores;
    }
}
