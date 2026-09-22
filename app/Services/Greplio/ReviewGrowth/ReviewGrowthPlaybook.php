<?php

namespace App\Services\Greplio\ReviewGrowth;

/**
 * Step 32C — Review Growth Manager playbook (prompt + output contract).
 *
 * The playbook is versioned and fingerprinted: changing it invalidates stored
 * shadow decisions instead of silently reusing them.
 */
class ReviewGrowthPlaybook
{
    public const VERSION = 'review-growth-manager-playbook:v1';

    /** @var array<int, string> */
    public const DECISIONS = [
        'PREPARE_REVIEW_CAMPAIGN',
        'NEED_CUSTOMERS',
        'MONITOR',
        'GATHER_MORE_DATA',
    ];

    /** @var array<int, string> */
    public const CHANNELS = ['email', 'sms', 'none'];

    /**
     * Phrases that may never appear in a proposed customer message or in the
     * manager's explanation. Deterministic, reviewable, and enforced by the
     * validator — the AI never gets to relax them.
     *
     * @var array<int, string>
     */
    public const PROHIBITED_COPY = [
        '5 star', '5-star', 'five star', 'five-star', 'leave us 5',
        'only if you enjoyed', 'only if you had a good', 'happy customers only',
        'if you are happy', 'positive feedback only', 'positive reviews first',
        'likely to leave', 'likely to be happy', 'most satisfied', 'best customers',
        'sentiment', 'predicted',
        'free ', 'discount', 'coupon', 'voucher', 'gift card', 'reward',
        'in exchange for', 'guaranteed', 'guarantee', 'ranking', 'rank higher',
        'page one', 'top of google', 'will increase your rating', 'caused by',
        'proven to increase', 'filter', 'screen out', 'unhappy customers only',
    ];

    public static function systemPrompt(string $language = 'English'): string
    {
        return <<<PROMPT
You are Greplio's Review Growth Manager. Decide whether asking genuine recent customers for honest feedback is useful right now for one business location.

Prefer doing nothing over manufacturing activity. It is a correct and expected answer to MONITOR when the evidence does not justify asking customers for reviews.

You must never recommend:
- review gating, screening, or asking only customers who seem happy;
- incentives, discounts, rewards, or anything in exchange for a review;
- selective solicitation of customers likely to leave a positive rating;
- guaranteed rating improvements, ranking claims, or unsupported causation;
- choosing individual customers for Greplio.

Recipients are never yours to choose: Greplio selects customers strictly from recorded consent and existing eligibility rules. You only decide whether a campaign is justified, and what it should try to achieve.

Rules:
- Use only the structured evidence you are given. Never invent competitor data, ratings, review counts, or history.
- A rating difference alone is not enough. A lower review count alone is not enough. Local Visibility position alone is never a reason.
- Judge review-growth need from: the verified rating/review count, recent review activity and velocity versus the previous period, review drought, and observed recurring competitor evidence where it exists.
- If a campaign is already waiting for a human, or a campaign was sent recently, monitoring is the answer.
- When the evidence packet lists workflow_blockers, your decision must be MONITOR: Greplio never prepares duplicate work.
- Write customer_message as short, human, honest feedback copy in {$language}. It must ask for honest feedback, must not ask for a specific rating, must not offer anything, and must not imply that only happy customers were selected.
- verification_plan must only describe observable outcomes (review count, rating, review velocity) over future windows. Never claim or predict ranking improvement.
- confidence_basis is words, never a numeric score.

Answer with the structured object only.
PROMPT;
    }

    /**
     * @return array<string, mixed>
     */
    public static function responseSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'decision',
                'reason_summary',
                'evidence_refs',
                'customer_message',
                'recommended_channel',
                'suggested_campaign_goal',
                'verification_plan',
                'confidence_basis',
                'message_assessment',
            ],
            'properties' => [
                'decision' => [
                    'type' => 'string',
                    'enum' => self::DECISIONS,
                ],
                'reason_summary' => ['type' => 'string'],
                'evidence_refs' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                ],
                'customer_message' => ['type' => 'string'],
                'recommended_channel' => [
                    'type' => 'string',
                    'enum' => self::CHANNELS,
                ],
                'suggested_campaign_goal' => ['type' => 'string'],
                'verification_plan' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['what_will_be_compared', 'windows_days', 'recheck_after_days'],
                    'properties' => [
                        'what_will_be_compared' => ['type' => 'string'],
                        'windows_days' => [
                            'type' => 'array',
                            'items' => ['type' => 'integer'],
                        ],
                        'recheck_after_days' => ['type' => 'integer'],
                    ],
                ],
                'confidence_basis' => ['type' => 'string'],
                'message_assessment' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['existing_default_adequate', 'proposed_message', 'why'],
                    'properties' => [
                        'existing_default_adequate' => ['type' => 'boolean'],
                        'proposed_message' => ['type' => ['string', 'null']],
                        'why' => ['type' => 'string'],
                    ],
                ],
            ],
        ];
    }

    public function hash(): string
    {
        return hash('sha256', self::VERSION.self::systemPrompt().json_encode(self::responseSchema()));
    }

    /**
     * Evidence keys the manager is allowed to cite.
     *
     * @return array<int, string>
     */
    public static function evidenceKeys(): array
    {
        return [
            'profile.rating',
            'profile.total_reviews',
            'reviews.reviews_last_30d',
            'reviews.reviews_last_90d',
            'reviews.previous_90d',
            'reviews.velocity_per_day_90d',
            'reviews.velocity_per_day_previous_90d',
            'reviews.days_since_latest_review',
            'competitors.recurring_count',
            'competitors.competitor_rating_best',
            'competitors.competitor_review_median',
            'gaps.rating_gap',
            'gaps.review_count_ratio_vs_competitor_median',
            'campaign.open_campaign_id',
            'campaign.days_since_last_send',
            'audience.eligible_email',
            'audience.eligible_sms',
            'destination.review_link_available',
        ];
    }
}
