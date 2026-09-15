<?php

namespace App\Services\Greplio\ReviewReplies\Intelligence;

use InvalidArgumentException;

/**
 * Step 25A — the Review Reply Intelligence quality director rubric.
 *
 * The weights are the agreed benchmark weighting. Retention and recovery is a
 * primary differentiator, so customer relationship / empathy and
 * CTA / retention / recovery quality carry 15 points each.
 */
final class ReviewReplyQualityDirectorRubric
{
    public const TOTAL_WEIGHT = 100;

    /**
     * @var array<int, array{key: string, label: string, weight: int, question: string}>
     */
    public const CRITERIA = [
        [
            'key' => 'human_natural_believable',
            'label' => 'Human / natural / believable',
            'weight' => 20,
            'question' => 'Does this read like a real person in this conversation, or like generated copy?',
        ],
        [
            'key' => 'specific_to_this_review',
            'label' => 'Specific to this review',
            'weight' => 20,
            'question' => "Does the reply use the reviewer's actual words, details or rating, without inventing anything?",
        ],
        [
            'key' => 'customer_relationship_empathy',
            'label' => 'Customer relationship / empathy',
            'weight' => 15,
            'question' => 'Does the reply show genuine empathy and care about the relationship after this reply?',
        ],
        [
            'key' => 'cta_retention_recovery_quality',
            'label' => 'CTA / retention / recovery quality',
            'weight' => 15,
            'question' => 'Where a CTA is natural, does it genuinely help keep, reassure or recover this customer?',
        ],
        [
            'key' => 'business_understanding',
            'label' => 'Business understanding',
            'weight' => 10,
            'question' => 'Does the reply understand what this business actually does, sells or stands for?',
        ],
        [
            'key' => 'natural_local_semantic_relevance',
            'label' => 'Natural local / semantic relevance',
            'weight' => 10,
            'question' => 'Is any city, category or service reference natural, accurate and not keyword stuffing?',
        ],
        [
            'key' => 'brand_voice',
            'label' => 'Brand voice',
            'weight' => 5,
            'question' => 'Does the reply stay inside the configured brand voice, approved phrases and forbidden phrases?',
        ],
        [
            'key' => 'non_repetition',
            'label' => 'Non-repetition',
            'weight' => 3,
            'question' => 'Does the reply avoid recycled, templated or repeated phrasing?',
        ],
        [
            'key' => 'concision_readability',
            'label' => 'Concision / readability',
            'weight' => 2,
            'question' => 'Is the reply the right length for this review and readable in one pass?',
        ],
    ];

    /**
     * Questions the quality director must answer explicitly, in addition to the
     * scores. A judge output that skips any of them is invalid.
     *
     * @var array<string, string>
     */
    public const REQUIRED_JUDGE_ANSWERS = [
        'RELATIONSHIP_GOAL' => 'One of the relationship goals that best describes what this reply is trying to build.',
        'CTA_STRATEGY' => 'One of the CTA strategies the reply actually used.',
        'CTA_NATURAL' => 'YES or NO. When the reply uses no CTA, answer YES when omitting a CTA is the right call for this review.',
        'MISSED_RETENTION_OR_RECOVERY_OPPORTUNITY' => 'YES or NO. Did the reply miss an obvious and natural opportunity to retain or recover this customer?',
    ];

    public const MISSED_OPPORTUNITY_EXPLANATION_KEY = 'MISSED_OPPORTUNITY_EXPLANATION';

    public const CRITERION_SCORES_KEY = 'CRITERION_SCORES';

    public const RETRY_RULE = 'A reply must receive RETRY when MISSED_RETENTION_OR_RECOVERY_OPPORTUNITY is YES with an explanation of the better next step that was available, even when the writing is grammatically excellent.';

    /**
     * @return array<int, string>
     */
    public static function keys(): array
    {
        return array_map(static fn (array $criterion): string => $criterion['key'], self::CRITERIA);
    }

    public static function weightFor(string $key): int
    {
        foreach (self::CRITERIA as $criterion) {
            if ($criterion['key'] === $key) {
                return $criterion['weight'];
            }
        }

        throw new InvalidArgumentException("Unknown quality director criterion: {$key}");
    }

    public static function totalWeight(): int
    {
        return array_sum(array_map(static fn (array $criterion): int => $criterion['weight'], self::CRITERIA));
    }

    /**
     * @return array<string, int>
     */
    public static function emptyScoreShape(): array
    {
        return array_fill_keys(self::keys(), 0);
    }

    /**
     * @return array{
     *     total_weight: int,
     *     criteria: array<int, array{key: string, label: string, weight: int, question: string}>,
     *     required_judge_answers: array<string, string>,
     *     retry_rule: string
     * }
     */
    public static function toArray(): array
    {
        return [
            'total_weight' => self::totalWeight(),
            'criteria' => self::CRITERIA,
            'required_judge_answers' => self::REQUIRED_JUDGE_ANSWERS,
            'retry_rule' => self::RETRY_RULE,
        ];
    }
}
