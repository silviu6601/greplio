<?php

namespace App\Services\Greplio\ContentIdeas;

/**
 * Step 29A — the single rule table behind the grounding audit.
 *
 * It is a review aid, not a substitute for human review: a rule only fires when
 * an opportunity mentions a claim type (offer, price, award, event, staff,
 * history, fear marketing) that the verified context does not support.
 */
class ContentOpportunityGroundingGuard
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function rules(): array
    {
        return [
            [
                'code' => 'unsupported_offer',
                'pattern' => '/(% off|\bdiscount\b|\bvoucher\b|\bcoupon\b|\bpromotion\b|special offer|happy hour|\bfree\b|\bcomplimentary\b|two for one|2 for 1)/i',
                'support' => ['% off', 'discount', 'voucher', 'coupon', 'promotion', 'special offer', 'happy hour', 'free', 'complimentary', 'two for one', '2 for 1'],
            ],
            [
                'code' => 'unsupported_price',
                'pattern' => '/(\d+([.,]\d+)?)\s*(lei|ron|eur|€|\$)|(\bprice\b|\bpricing\b|\bcost\b|\bcosts\b)/i',
                'support' => ['lei', 'ron', 'eur', '€', '$', 'price', 'pricing', 'cost'],
            ],
            [
                'code' => 'unsupported_award',
                'pattern' => '/(award|award-winning|#1|number one|best in|voted)/i',
                'support' => ['award', 'award-winning', '#1', 'number one', 'best in', 'voted'],
            ],
            [
                'code' => 'invented_event',
                /*
                 * Step 34B — "a fair picture of the experience" is not an
                 * event. A bare "fair" no longer fires; only a real event
                 * phrase does.
                 */
                'pattern' => '/(festival|concert|\bmarket\b|\bparade\b|\bfunfair\b|street fair|trade fair|craft fair|\bfanfare\b|\bparty\b)/i',
                'support' => ['festival', 'concert', 'market', 'parade', 'funfair', 'street fair', 'trade fair', 'craft fair', 'fanfare', 'party'],
            ],
            [
                'code' => 'invented_staff',
                /*
                 * Step 34B — a role noun alone ("your dentist may recommend")
                 * is general education, not a named staff member. This fires
                 * only when a role is claimed as this business's own or is
                 * tied to a person.
                 */
                'pattern' => '/(\bour\s+(new\s+)?(dr\.?|doctor|dentist|chef|barista|sommelier|medical director|hygienist)\b)|(\b(dr|doctor|dentist|chef|barista|sommelier)\b\.?\s+(?-i:[A-Z][a-z]{2,}))|(\bmedical director\b)/i',
                'support' => ['dr.', 'doctor', 'dentist', 'chef', 'barista', 'sommelier', 'medical director', 'hygienist'],
            ],
            [
                'code' => 'unsupported_history',
                'pattern' => '/(since (19|20)\d{2}|est\.? (19|20)\d{2}|\d+ years of)/i',
                'support' => ['since 19', 'since 20', 'est. 19', 'est. 20', 'years of'],
            ],
            [
                'code' => 'fear_marketing',
                'pattern' => '/(dangerous|deadly|will lose your|serious damage|untreated .{0,20}(kill|lose|dying))/i',
                'support' => [],
            ],
            [
                'code' => 'complaint_as_promotion',
                'pattern' => '/(rude|dirty|slow service|cold food|long wait|noisy|disappoint)/i',
                'support' => [],
                /*
                 * A coverage bullet may legitimately prepare the reader for a
                 * real review theme ("arrive before peak hours to reduce the
                 * chance of a long wait"), so only the idea's own pitch is
                 * checked here.
                 */
                'fields' => ['title', 'why_now', 'content_angle'],
            ],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $opportunities
     * @param  array<string, mixed>  $facts
     * @return array{summary: array<string, int>, findings: array<int, array<string, mixed>>, rules: array<int, array<string, string>>}
     */
    public function evaluate(array $opportunities, array $facts): array
    {
        $rules = $this->rules();
        $contextText = $this->contextText($facts);
        $findings = [];
        $counts = [];

        foreach ($rules as $rule) {
            $counts[$rule['code']] = 0;
        }

        foreach ($opportunities as $idea) {
            foreach ($rules as $rule) {
                if (preg_match($rule['pattern'], $this->ideaText($idea, $rule['fields'] ?? null), $matches) !== 1) {
                    continue;
                }

                $supported = $rule['support'] !== [] && $this->contextSupports($contextText, $rule['support']);
                $counts[$rule['code']]++;

                $findings[] = [
                    'title' => (string) ($idea['title'] ?? ''),
                    'rule' => $rule['code'],
                    'matched' => $matches[0],
                    'supported_by_verified_context' => $supported,
                    'verdict' => $supported ? 'supported' : 'unsupported',
                ];
            }
        }

        $unsupported = array_values(array_filter($findings, fn (array $finding): bool => $finding['verdict'] === 'unsupported'));

        return [
            'summary' => [
                'opportunities_checked' => count($opportunities),
                'findings' => count($findings),
                'supported_findings' => count($findings) - count($unsupported),
                'unsupported_facts' => count($unsupported),
            ],
            'rule_counts' => $counts,
            'rules' => array_map(fn (array $rule): array => ['code' => $rule['code'], 'pattern' => $rule['pattern']], $rules),
            'findings' => $findings,
        ];
    }

    /**
     * @param  array<string, mixed>  $idea
     * @param  array<int, string>|null  $fields
     */
    public function ideaText(array $idea, ?array $fields = null): string
    {
        $points = is_array($idea['key_points'] ?? null) ? implode(' ', array_map('strval', $idea['key_points'])) : '';

        $available = [
            'title' => (string) ($idea['title'] ?? ''),
            'why_now' => (string) ($idea['why_now'] ?? ''),
            'content_angle' => (string) ($idea['content_angle'] ?? ''),
            'key_points' => $points,
            'suggested_visual' => (string) ($idea['suggested_visual'] ?? ''),
        ];

        if ($fields !== null) {
            $available = array_intersect_key($available, array_flip($fields));
        }

        return trim(implode(' ', array_filter($available, fn (string $value): bool => $value !== '')));
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    public function contextText(array $facts): string
    {
        return mb_strtolower((string) json_encode($facts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * @param  array<int, string>  $support
     */
    public function contextSupports(string $contextText, array $support): bool
    {
        foreach ($support as $needle) {
            if ($needle !== '' && str_contains($contextText, mb_strtolower($needle))) {
                return true;
            }
        }

        return false;
    }
}
