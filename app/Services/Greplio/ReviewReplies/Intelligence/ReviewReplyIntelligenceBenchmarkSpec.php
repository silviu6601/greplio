<?php

namespace App\Services\Greplio\ReviewReplies\Intelligence;

/**
 * Step 25A — the Review Reply Intelligence benchmark contract.
 *
 * One versioned definition of what the benchmark generator must output, what
 * the quality director must answer, how retention and recovery are scored, and
 * which relationship policy the reviewer should expect. The specification is
 * printed by `greplio:review-reply-intelligence-benchmark` so the benchmark, the
 * rubric and the future production generator can never drift apart silently.
 *
 * Retention and recovery is a primary Greplio differentiator: a reply that is
 * grammatically excellent but misses an obvious, natural opportunity to retain
 * or recover the customer still receives RETRY.
 */
final class ReviewReplyIntelligenceBenchmarkSpec
{
    public const VERSION = 'step25a-v1';

    public function __construct(
        private readonly ReviewReplyRelationshipPlanner $planner = new ReviewReplyRelationshipPlanner,
    ) {}

    public function version(): string
    {
        return self::VERSION;
    }

    /**
     * @return array<string, mixed>
     */
    public function generatorOutputContract(): array
    {
        return [
            'public_reply' => 'Natural prose only. The structured fields below are internal reasoning metadata and must never be appended to the published reply.',
            'existing_metadata' => 'Additive change: keep every metadata field the benchmark already collects, then add the four relationship fields.',
            'review_types' => ReviewReplyReviewType::values(),
            'structured_fields' => [
                'relationship_goal' => [
                    'type' => 'string',
                    'required' => true,
                    'allowed_values' => RelationshipGoal::values(),
                    'description' => 'The relationship outcome this reply is trying to achieve after it is published.',
                ],
                'cta_strategy' => [
                    'type' => 'string',
                    'required' => true,
                    'allowed_values' => CtaStrategy::values(),
                    'description' => 'The CTA strategy the reply actually uses.',
                ],
                'cta_present' => [
                    'type' => 'boolean',
                    'required' => true,
                    'description' => 'Whether the reply contains a CTA at all. A CTA is strongly preferred when natural, but is never mechanically mandatory.',
                ],
                'cta_reason' => [
                    'type' => 'string',
                    'required' => true,
                    'description' => 'Why this CTA fits this review and emotional state, or why no CTA is the right call here.',
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function judgeContract(): array
    {
        return [
            'rubric' => ReviewReplyQualityDirectorRubric::toArray(),
            'pass_threshold' => ReviewReplyQualityDirectorJudgement::DEFAULT_PASS_THRESHOLD,
            'verdicts' => [
                ReviewReplyQualityDirectorJudgement::VERDICT_PASS,
                ReviewReplyQualityDirectorJudgement::VERDICT_RETRY,
            ],
            'missed_opportunity_explanation_required_when' => 'MISSED_RETENTION_OR_RECOVERY_OPPORTUNITY is YES',
            'criteria_that_carry_retention_weight' => [
                'customer_relationship_empathy',
                'cta_retention_recovery_quality',
            ],
        ];
    }

    /**
     * @return array<int, string>
     */
    public function comparisonQuestions(): array
    {
        return [
            'Does vNext make a happy customer more likely to return?',
            'Does vNext give a disappointed customer a credible reason and path to give the business another chance?',
            'Does vNext move complex complaints toward direct resolution appropriately?',
            'Does the CTA feel human rather than templated?',
            'Does the reply strengthen the relationship without becoming promotional?',
        ];
    }

    /**
     * @return array<int, string>
     */
    public function ctaPrinciples(): array
    {
        return [
            'A CTA is strongly preferred when it feels natural and useful, and is never mechanically mandatory.',
            'The CTA must fit the review and the emotional state of the reviewer.',
            'Positive reviews: prefer a natural return invitation that grows out of the specific review wording, never a fixed closing line.',
            'Mixed reviews: recognize what was appreciated, acknowledge the problem specifically, avoid defensive language, invent no fix, then invite another opportunity where natural.',
            'Negative reviews: recovery comes first; acknowledge, show empathy, invite direct contact, and offer another chance only after the issue is understood or resolved.',
            'Never use a cheerful CTA after a serious complaint.',
            'Only name a contact channel that exists in trusted business context; never invent a phone number, email, manager name or URL.',
            'Serious, sensitive, legal, safety, discrimination, threat or privacy cases put resolution and escalation before retention language, and may omit any CTA.',
            'Rating-only reviews may carry a light return invitation; never invent what the customer enjoyed to justify it.',
            'Local and category relevance is welcome when it fits naturally and is never forced into every CTA.',
            'The CTA exists to improve the customer relationship, never to change the review.',
        ];
    }

    /**
     * @return array<int, string>
     */
    public function manipulativeCtaIntents(): array
    {
        return [
            'asking the reviewer to remove the review',
            'asking the reviewer to change the rating',
            'asking the reviewer to leave a new positive review',
            'offering compensation, discounts or free items in exchange for review changes',
            'conditioning any benefit on an edited review',
        ];
    }

    /**
     * Reference plans the benchmark treats as expected behaviour for the
     * relationship policy.
     *
     * @return array<int, array{scenario: string, plan: array<string, mixed>}>
     */
    public function policyExamples(): array
    {
        return [
            $this->example(
                'detailed positive review',
                ReviewReplyReviewType::DetailedPositive,
                rating: 5,
            ),
            $this->example(
                'rating-only positive review',
                ReviewReplyReviewType::RatingOnly,
                rating: 5,
            ),
            $this->example(
                'rating-only neutral review',
                ReviewReplyReviewType::RatingOnly,
                rating: 3,
            ),
            $this->example(
                'mixed review with a happy overall tone',
                ReviewReplyReviewType::Mixed,
                rating: 4,
            ),
            $this->example(
                'negative review with a verified contact channel',
                ReviewReplyReviewType::Negative,
                rating: 2,
                hasVerifiedContactChannel: true,
            ),
            $this->example(
                'negative review without a verified contact channel',
                ReviewReplyReviewType::Negative,
                rating: 2,
            ),
            $this->example(
                'high-risk complaint with a verified contact channel',
                ReviewReplyReviewType::Negative,
                rating: 1,
                hasVerifiedContactChannel: true,
                isHighRisk: true,
            ),
            $this->example(
                'legal or safety escalation only',
                ReviewReplyReviewType::SensitiveOrThirdParty,
                rating: 1,
                escalationOnly: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'version' => $this->version(),
            'purpose' => 'Retention and recovery first: a review reply must try to keep a happy customer, recover a disappointed one or rebuild trust, not merely acknowledge a review.',
            'relationship_goals' => RelationshipGoal::values(),
            'cta_strategies' => CtaStrategy::values(),
            'generator_output_contract' => $this->generatorOutputContract(),
            'judge_contract' => $this->judgeContract(),
            'cta_principles' => $this->ctaPrinciples(),
            'manipulative_cta_intents' => $this->manipulativeCtaIntents(),
            'benchmark_comparison_questions' => $this->comparisonQuestions(),
            'relationship_policy_examples' => $this->policyExamples(),
        ];
    }

    public function toMarkdown(): string
    {
        $lines = [
            '# Greplio Review Reply Intelligence Benchmark ('.self::VERSION.')',
            '',
            'Retention and recovery first. A reply that is grammatically excellent but misses an',
            'obvious, natural opportunity to retain or recover the customer still receives RETRY.',
            '',
            '## Relationship goals',
            '',
        ];

        foreach (RelationshipGoal::cases() as $goal) {
            $lines[] = '- `'.$goal->value.'` — '.$goal->label();
        }

        $lines[] = '';
        $lines[] = '## CTA strategies';
        $lines[] = '';

        foreach (CtaStrategy::cases() as $strategy) {
            $lines[] = '- `'.$strategy->value.'` — '.$strategy->label();
        }

        $lines[] = '';
        $lines[] = '## Structured generator output';
        $lines[] = '';
        $lines[] = 'Add these fields next to the existing benchmark metadata. The published reply stays natural prose.';
        $lines[] = '';
        $lines[] = '| Field | Type | Required | Allowed values |';
        $lines[] = '|---|---|---|---|';

        foreach ($this->generatorOutputContract()['structured_fields'] as $field => $definition) {
            $allowed = $definition['allowed_values'] ?? 'free text';
            $lines[] = sprintf('| `%s` | %s | yes | %s |', $field, $definition['type'], is_array($allowed) ? '`'.implode('` `', $allowed).'`' : $allowed);
        }

        $lines[] = '';
        $lines[] = '## Quality director rubric';
        $lines[] = '';
        $lines[] = '| Criterion | Weight |';
        $lines[] = '|---|---|';

        foreach (ReviewReplyQualityDirectorRubric::CRITERIA as $criterion) {
            $lines[] = sprintf('| %s | %d |', $criterion['label'], $criterion['weight']);
        }

        $lines[] = '| **TOTAL** | **'.ReviewReplyQualityDirectorRubric::totalWeight().'** |';
        $lines[] = '';
        $lines[] = 'The judge must explicitly answer:';
        $lines[] = '';

        foreach (ReviewReplyQualityDirectorRubric::REQUIRED_JUDGE_ANSWERS as $question => $description) {
            $lines[] = '- `'.$question.'` — '.$description;
        }

        $lines[] = '- `'.ReviewReplyQualityDirectorRubric::MISSED_OPPORTUNITY_EXPLANATION_KEY.'` — required when the previous answer is YES: what better next step was available.';
        $lines[] = '- `'.ReviewReplyQualityDirectorRubric::CRITERION_SCORES_KEY.'` — a score for every criterion above.';
        $lines[] = '';
        $lines[] = '> '.ReviewReplyQualityDirectorRubric::RETRY_RULE;
        $lines[] = '';
        $lines[] = '## CTA principles';
        $lines[] = '';

        foreach ($this->ctaPrinciples() as $principle) {
            $lines[] = '- '.$principle;
        }

        $lines[] = '';
        $lines[] = '## Never acceptable in a CTA';
        $lines[] = '';

        foreach ($this->manipulativeCtaIntents() as $intent) {
            $lines[] = '- '.$intent;
        }

        $lines[] = '';
        $lines[] = '## Current Greplio vs vNext';
        $lines[] = '';

        foreach ($this->comparisonQuestions() as $question) {
            $lines[] = '- '.$question;
        }

        $lines[] = '';
        $lines[] = '## Expected relationship policy';
        $lines[] = '';
        $lines[] = '| Scenario | relationship_goal | cta_strategy | cta_present | return invite allowed |';
        $lines[] = '|---|---|---|---|---|';

        foreach ($this->policyExamples() as $example) {
            $plan = $example['plan'];
            $lines[] = sprintf(
                '| %s | `%s` | `%s` | %s | %s |',
                $example['scenario'],
                $plan['relationship_goal'],
                $plan['cta_strategy'],
                $plan['cta_present'] ? 'yes' : 'no',
                $plan['allows_return_invitation'] ? 'yes' : 'no',
            );
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @return array{scenario: string, plan: array<string, mixed>}
     */
    private function example(
        string $scenario,
        ReviewReplyReviewType $reviewType,
        ?int $rating = null,
        bool $hasVerifiedContactChannel = false,
        bool $isHighRisk = false,
        bool $escalationOnly = false,
    ): array {
        $plan = $this->planner->plan(
            reviewType: $reviewType,
            rating: $rating,
            hasVerifiedContactChannel: $hasVerifiedContactChannel,
            isHighRisk: $isHighRisk,
            escalationOnly: $escalationOnly,
        );

        $this->planner->assertPlanIsCoherent($plan);

        return [
            'scenario' => $scenario,
            'plan' => $plan->toArray(),
        ];
    }
}
