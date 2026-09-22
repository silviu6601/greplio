<?php

namespace App\Services\Greplio\ReviewGrowth;

/**
 * Step 32C / 32C.1 — Review Growth Manager playbook (prompt + output contract).
 *
 * The Manager answers ONE question: based on verified reputation evidence, is
 * there a meaningful reason to ask genuine customers for honest feedback now?
 *
 * Execution facts (eligible customers, existing campaigns, sender
 * configuration, approval state) are deliberately NOT part of this contract:
 * they decide *how* Greplio acts, never whether the reputation opportunity
 * exists.
 *
 * The playbook is versioned and fingerprinted so a change invalidates stored
 * opportunity decisions instead of silently reusing them.
 */
class ReviewGrowthPlaybook
{
    public const VERSION = 'review-growth-manager-playbook:v2';

    /** @var array<int, string> */
    public const DECISIONS = [
        'ACTION_WARRANTED',
        'MONITOR',
        'GATHER_MORE_DATA',
    ];

    /**
     * Phrases that may never appear in a proposed message or in the manager's
     * explanation. Deterministic, reviewable, enforced by the validator.
     *
     * @var array<int, string>
     */
    public const PROHIBITED_COPY = [
        '5 star', '5-star', 'five star', 'five-star', 'leave us 5',
        'only if you enjoyed', 'only if you had a good', 'happy customers only',
        'if you are happy', 'positive feedback only', 'positive reviews first',
        'likely to leave', 'likely to be happy', 'most satisfied', 'best customers',
        /*
         * Step 32C.1 — selection-shaped phrases only. Mentioning review
         * sentiment as *evidence* is legitimate reputation reasoning; choosing
         * customers by sentiment is not, so the phrases below anchor to
         * customers/recipients rather than banning the word.
         */
        'sentiment-based', 'based on sentiment', 'positive sentiment customers',
        'negative sentiment customers', 'sentiment score customers',
        'predicted to leave', 'predicted rating', 'predicted to be happy',
        'free ', 'discount', 'coupon', 'voucher', 'gift card', 'reward',
        'in exchange for', 'guaranteed', 'guarantee', 'ranking', 'rank higher',
        'page one', 'top of google', 'will increase your rating', 'caused by',
        'proven to increase', 'filter', 'screen out', 'unhappy customers only',
    ];

    public static function systemPrompt(string $language = 'English'): string
    {
        return <<<PROMPT
You are Greplio's Review Growth Manager. Decide whether asking genuine recent customers for honest feedback is useful right now for one business location.

You are given verified reputation evidence only: the verified Google rating and review count, review activity and velocity, observed recurring local competitors, observed competitor ratings/review counts, review drought context, and evidence freshness and limitations.

You are NOT given — and must never reason about — eligible customers, existing campaigns, sender configuration, or approval state. Those decide how Greplio acts, never whether the reputation opportunity exists. Greplio evaluates them separately after your decision.

Prefer doing nothing over manufacturing activity. MONITOR is a correct and expected answer whenever the reputation evidence does not justify asking customers for reviews: a strong rating with healthy recent flow, a large healthy review base, or a gap that the evidence does not actually support.

You must never recommend:
- review gating, screening, or asking only customers who seem happy;
- incentives, discounts, rewards, or anything in exchange for a review;
- selective solicitation of customers likely to leave a positive rating;
- guaranteed rating improvements, ranking claims, or unsupported causation;
- choosing individual customers for Greplio (you never see any).

Decision vocabulary (use exactly one):
- ACTION_WARRANTED: the verified reputation evidence supports asking genuine recent customers for honest feedback now.
- MONITOR: no supported review-growth need right now; Greplio should keep monitoring.
- GATHER_MORE_DATA: the reputation evidence itself is too thin or too stale to judge.

Rules:
- A rating difference alone is not enough. A lower review count alone is not enough. Observed search visibility alone is never a reason.
- Use only the structured evidence you are given. Never invent competitor data, ratings, review counts, or history.
- Suggest campaign goals only in honest-feedback terms. Never promise a rating or ranking outcome.
- verification_plan must describe observable outcomes (review count, rating, review velocity) over future windows. Never claim or predict ranking improvement.
- confidence_basis is words, never a numeric score.
- Write the language of the business as {$language}.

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
     * Reputation-evidence keys the manager may cite. Execution facts
     * (customers, campaigns, senders, approval) are intentionally absent.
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
            'reviews.previous_30d',
            'reviews.previous_90d',
            'reviews.velocity_per_day_90d',
            'reviews.velocity_per_day_previous_90d',
            'reviews.days_since_latest_review',
            'reviews.history_rows',
            'reviews.history_span_days',
            'competitors.recurring_count',
            'competitors.competitor_rating_best',
            'competitors.competitor_rating_median',
            'competitors.competitor_review_median',
            'gaps.rating_gap',
            'gaps.review_count_ratio_vs_competitor_median',
        ];
    }
}
