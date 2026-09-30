<?php

namespace App\Services\Greplio\Marketing;

use App\Constants\GreplioAiTask;
use App\Constants\MarketingPlatform;
use App\Models\MarketingForbiddenClaim;
use App\Models\MarketingPost;

/**
 * Deterministic, grounded claim validation for Greplio corporate marketing.
 *
 * The hard rules below are the last line of defence before autonomous
 * publishing. They are grounded in the seeded approved product facts and the
 * forbidden-claims list, never in the model's own judgement. An optional AI
 * pass (marketing_claim_validation) adds nuance on top; it can never override
 * a hard deterministic failure.
 */
class MarketingClaimValidator
{
    /**
     * @return array{ok: bool, violations: array<int, array{rule: string, severity: string, message: string}>, hard_failures: array<int, string>}
     */
    public function validate(string $content, ?MarketingPost $post = null): array
    {
        $violations = [];

        foreach ($this->rules() as $rule) {
            if (preg_match_all($rule['pattern'], $content, $matches, PREG_OFFSET_CAPTURE) === 0) {
                continue;
            }

            /*
             * Negation-aware rules must not punish copy that explicitly
             * refuses a claim ("Greplio does not guarantee rankings").
             */
            if (($rule['negation_aware'] ?? false) === true && $this->allMatchesNegated($content, $matches[0])) {
                continue;
            }

            $violations[] = [
                'rule' => $rule['rule'],
                'severity' => $rule['severity'],
                'message' => $rule['message'],
            ];
        }

        foreach ($this->configuredForbiddenClaims() as $key => $claim) {
            if ($claim === '' || ! $this->mentionsForbiddenTheme($content, $claim)) {
                continue;
            }

            $violations[] = [
                'rule' => 'forbidden_claim:'.$key,
                'severity' => 'hard',
                'message' => 'Content matches the forbidden claim "'.$claim.'".',
            ];
        }

        $hardFailures = array_values(array_map(
            static fn (array $violation): string => $violation['rule'],
            array_filter($violations, static fn (array $violation): bool => $violation['severity'] === 'hard'),
        ));

        return [
            'ok' => $hardFailures === [],
            'violations' => $violations,
            'hard_failures' => array_values(array_unique($hardFailures)),
        ];
    }

    /**
     * Validates a full post: core copy plus every platform variant, including
     * CTA and platform-limit rules.
     *
     * @return array{ok: bool, violations: array<int, array{rule: string, severity: string, message: string}>, hard_failures: array<int, string>}
     */
    public function validatePost(MarketingPost $post): array
    {
        $parts = [(string) $post->internal_title, (string) $post->topic, (string) $post->core_copy];

        foreach ($post->variants()->get() as $variant) {
            $parts[] = (string) $variant->text;
            $parts[] = (string) $variant->description;
        }

        $result = $this->validate(implode("\n", array_filter($parts)));
        $violations = $result['violations'];

        // CTA rule: a CTA text requires a resolvable CTA URL.
        if (filled($post->cta_text) && blank($post->cta_url)) {
            $violations[] = [
                'rule' => 'cta_url_required',
                'severity' => 'hard',
                'message' => 'A CTA is present without a CTA URL.',
            ];
        }

        if (filled($post->cta_url) && ! $this->isSafeUrl((string) $post->cta_url)) {
            $violations[] = [
                'rule' => 'cta_url_invalid',
                'severity' => 'hard',
                'message' => 'The CTA URL is not a safe public URL.',
            ];
        }

        // Platform limit rules.
        foreach ($post->variants()->get() as $variant) {
            $platform = MarketingPlatform::fromBundle($variant->platform);
            if ($platform === null) {
                continue;
            }

            $length = mb_strlen((string) $variant->text);

            if ($length > $platform->textLimit()) {
                $violations[] = [
                    'rule' => 'platform_limit:'.$platform->value,
                    'severity' => 'hard',
                    'message' => $platform->label().' copy exceeds the '.$platform->textLimit().' character limit.',
                ];
            }

            if ($platform->requiresMedia() && $post->media()->where('type', 'image')->doesntExist()) {
                $violations[] = [
                    'rule' => 'platform_media_required:'.$platform->value,
                    'severity' => 'soft',
                    'message' => $platform->label().' requires media; no image is attached.',
                ];
            }
        }

        $hardFailures = array_values(array_unique(array_map(
            static fn (array $violation): string => $violation['rule'],
            array_filter($violations, static fn (array $violation): bool => $violation['severity'] === 'hard'),
        )));

        return [
            'ok' => $hardFailures === [],
            'violations' => $violations,
            'hard_failures' => $hardFailures,
        ];
    }

    /**
     * @return array<int, array{rule: string, severity: string, message: string, pattern: string}>
     */
    private function rules(): array
    {
        return [
            [
                'rule' => 'guarantee_language',
                'severity' => 'hard',
                'message' => 'Guarantee language is not allowed.',
                'pattern' => '/\bguarantee(d|s)?\b/i',
                'negation_aware' => true,
            ],
            [
                'rule' => 'guaranteed_ranking',
                'severity' => 'hard',
                'message' => 'Ranking outcomes cannot be claimed.',
                'pattern' => '/\b(higher|better|top)\s+ranking(s)?\b.{0,40}\b(guarantee|assured|promise)/i',
            ],
            [
                'rule' => 'guaranteed_review_growth',
                'severity' => 'hard',
                'message' => 'Review-growth outcomes cannot be claimed.',
                'pattern' => '/\b(double|triple|boost|increase)\b.{0,30}\b(reviews|5[- ]star|five[- ]star)/i',
                'negation_aware' => true,
            ],
            [
                'rule' => 'get_more_five_star_reviews',
                'severity' => 'hard',
                'message' => 'Use "build a consistent process for earning genuine reviews" instead.',
                'pattern' => '/\bget more\s+(5|five)[- ]star reviews/i',
                'negation_aware' => true,
            ],
            [
                'rule' => 'review_removal_guarantee',
                'severity' => 'hard',
                'message' => 'Review removal cannot be promised.',
                'pattern' => '/(guarantee|ensure|will).{0,40}\b(remove|delete|take down)\b.{0,20}\b(review|reviews)/i',
                'negation_aware' => true,
            ],
            [
                'rule' => 'fabricated_statistic',
                'severity' => 'hard',
                'message' => 'Fabricated statistics are not allowed.',
                'pattern' => '/\b\d{1,3}(\.\d+)?\s?%\s+(more|increase|boost|higher|growth|improvement)/i',
            ],
            [
                'rule' => 'fabricated_revenue_outcome',
                'severity' => 'hard',
                'message' => 'Customer revenue outcomes cannot be claimed.',
                'pattern' => '/\b(increased|boosted|doubled|grew)\b.{0,30}\b(revenue|sales|profit)\b/i',
                'negation_aware' => true,
            ],
            [
                'rule' => 'fabricated_money_saving',
                'severity' => 'hard',
                'message' => 'Money-saving outcomes cannot be claimed.',
                'pattern' => '/\bsaved\b.{0,40}\$\s?\d/i',
                'negation_aware' => true,
            ],
            [
                'rule' => 'fabricated_testimonial',
                'severity' => 'hard',
                'message' => 'Fabricated testimonials and case studies are not allowed.',
                'pattern' => '/(our customer (said|reported|achieved|told us)|customer testimonial|case study (shows|found|proves))/i',
            ],
            [
                'rule' => 'review_gating',
                'severity' => 'hard',
                'message' => 'Review gating is prohibited.',
                'pattern' => '/(review gating|only (ask|show|send|route).{0,40}(happy|satisfied|positive) customers?|filter out (unhappy|negative) customers?)/i',
            ],
            [
                'rule' => 'incentivised_reviews',
                'severity' => 'hard',
                'message' => 'Incentivising reviews is prohibited.',
                'pattern' => '/(discount|gift|reward|incentive|free (item|meal|service)).{0,40}(in exchange for|for|to leave).{0,20}review/i',
            ],
            [
                'rule' => 'automatic_review_replies',
                'severity' => 'hard',
                'message' => 'Greplio does not auto-post review replies.',
                'pattern' => '/\b(auto(matically)?[-\s]?)(post|publish|send|respond)(es|ed|s|ing)?\b[^.]{0,60}\brepl(y|ies)\b/i',
                'negation_aware' => true,
            ],
            [
                'rule' => 'unsupported_platform_claim',
                'severity' => 'hard',
                'message' => 'Greplio customer social scope is Google Business Profile only.',
                'pattern' => '/\bgreplio\b.{0,80}\b(facebook|instagram|tiktok|youtube|snapchat)\b/i',
                'negation_aware' => true,
            ],
            [
                'rule' => 'unsupported_platform_connect',
                'severity' => 'hard',
                'message' => 'Greplio does not connect Facebook/Instagram/TikTok accounts.',
                'pattern' => '/(connect|connects|publish(es)? to|post(s)? to|schedule(s)? to).{0,30}\b(facebook|instagram|tiktok|youtube)\b(?!\s+(posts?|pages?)\b)/i',
                'negation_aware' => true,
            ],
            [
                'rule' => 'ai_hype_language',
                'severity' => 'soft',
                'message' => 'Avoid generic AI hype language.',
                'pattern' => '/\b(revolutionary|game[- ]chang(er|ing)|cutting[- ]edge|world[- ]class)\b/i',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function configuredForbiddenClaims(): array
    {
        return MarketingForbiddenClaim::query()
            ->enabled()
            ->pluck('claim', 'key')
            ->map(static fn ($claim): string => (string) $claim)
            ->all();
    }

    /**
     * A configured forbidden claim is only a violation when the content
     * actually asserts it as a contiguous phrase. Bag-of-words matching was
     * too aggressive for long marketing copy (any text mentioning reviews,
     * stars and "more" tripped it), so only consecutive significant n-grams
     * from the claim count. Statements that refuse a claim ("Greplio does not
     * guarantee rankings") never contain the asserted n-gram.
     */
    private function mentionsForbiddenTheme(string $content, string $claim): bool
    {
        $tokens = $this->significantTokens($claim);

        if (count($tokens) < 2) {
            return false;
        }

        $haystack = preg_replace('/\s+/u', ' ', mb_strtolower($content)) ?? '';

        foreach ([3, 2] as $length) {
            for ($start = 0; $start + $length <= count($tokens); $start++) {
                $ngram = array_slice($tokens, $start, $length);
                $pattern = '/(?<![a-z0-9])'.implode('[^a-z0-9]+', array_map(
                    static fn (string $token): string => preg_quote($token, '/'),
                    $ngram,
                )).'(?![a-z0-9])/';

                if (preg_match($pattern, $haystack) === 1) {
                    return ! $this->isNegated($haystack, $ngram[0]);
                }
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private function significantTokens(string $claim): array
    {
        $stopwords = ['the', 'a', 'an', 'and', 'or', 'for', 'to', 'of', 'in', 'on', 'with', 'is', 'are', 'be'];
        $tokens = preg_split('/[^\p{L}\p{N}%$]+/u', mb_strtolower($claim)) ?: [];

        return array_values(array_filter(
            array_unique($tokens),
            static fn (string $token): bool => $token !== '' && strlen($token) > 2 && ! in_array($token, $stopwords, true),
        ));
    }

    private function isNegated(string $haystack, string $firstToken): bool
    {
        if ($firstToken === '') {
            return false;
        }

        $quoted = preg_quote($firstToken, '/');
        $negations = ['not', 'never', 'no', "doesn't", "don't", 'cannot', "can't", 'without', 'refuses'];

        foreach ($negations as $negation) {
            $pattern = '/(?<![a-z0-9])'.preg_quote($negation, '/').'(?:\s+\S+){0,3}\s+'.$quoted.'(?![a-z0-9])/';

            if (preg_match($pattern, $haystack) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * True only when every matched occurrence is preceded by a negation.
     *
     * @param  array<int, array{0: string, 1: int}>  $matches
     */
    private function allMatchesNegated(string $content, array $matches): bool
    {
        if ($matches === []) {
            return false;
        }

        foreach ($matches as [$matched, $offset]) {
            $haystack = mb_strtolower($content);
            $before = mb_substr($haystack, max(0, $offset - 60), min(60, $offset));

            if (preg_match('/(?<![a-z0-9])(not|never|no|doesn\'t|don\'t|cannot|can\'t|without|refuse[sd]?)\s+(\S+\s+){0,3}$/', $before) !== 1) {
                return false;
            }
        }

        return true;
    }

    private function isSafeUrl(string $url): bool
    {
        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true);
    }

    /**
     * JSON schema for the optional AI nuance pass. The model returns a
     * verdict object; the AI result is never allowed to override a hard
     * deterministic failure.
     *
     * @return array<string, mixed>
     */
    public static function responseSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['ok', 'violations', 'notes'],
            'properties' => [
                'ok' => ['type' => 'boolean'],
                'violations' => ['type' => 'array', 'items' => ['type' => 'string']],
                'notes' => ['type' => 'string'],
            ],
        ];
    }

    public static function task(): string
    {
        return GreplioAiTask::MARKETING_CLAIM_VALIDATION;
    }
}
