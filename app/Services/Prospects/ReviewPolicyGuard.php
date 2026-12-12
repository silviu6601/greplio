<?php

namespace App\Services\Prospects;

/**
 * Shared review-solicitation policy check for every generated customer-facing
 * text (summary, recommendations, growth plan, prepared messages, owner tasks).
 * Review requests must go to every eligible customer regardless of expected
 * sentiment: no gating, filtering, incentives, pressure or scripted praise.
 */
class ReviewPolicyGuard
{
    private const REQUEST = 'ask|asks|asking|request|requests|invite|invites|encourage|solicit|target|ruga|cere|cerer|invit|încuraj|colect|collect|gather|obțin';

    private const REVIEW = 'review|reviews|feedback|rating|ratings|stars|experience|opinion|mention|testimonial|recenzi|păreri|parere|opinie|experiență|experiența|mențione|evaluar|apreciere';

    private const PEOPLE = 'customers?|clients?|guests?|patients?|visitors?|diners?|clienți\w*|clienț\w*|oaspeți\w*|pacienți\w*|vizitatori\w*';

    private const MOOD = 'satisfied|happy|pleased|delighted|loyal|regular|best|great|good|positive|mulțumi\w*|satisfăcăt\w*|satisfăcu\w*|ferici\w*|încânta\w*|fideli|loiali|buni';

    private const SCORE = '(?:positive|good|great|excellent|glowing|five[- ]star|5[- ]star|bune|pozitive|excelente) (?:reviews?|ratings?|feedback|recenzii|recenzie|păreri)|(?:recenzii|recenzie) (?:pozitive|bune|excelente|de 5 stele|de cinci stele)|(?:cinci|5) stele';

    private const INCENTIVE = 'incentiv|discount in exchange|in exchange for (?:a )?review|reward(?:s|ing)? (?:for|customers)|free .{0,30} for (?:a )?review|coupon for|reducere în schimbul|în schimbul unei recenzii|cadou pentru recenzi|recompens|premiu pentru|premii pentru';

    private const GATING = 'review gating|filter (?:out )?(?:unhappy|negative|dissatisfied)|only (?:the )?(?:happy|satisfied|positive)|screen(?:ing)? customers|unhappy customers (?:privately|to)|redirect(?:ing)? (?:unhappy|negative)|doar (?:clienți|clienții)|filtr\w+ clienți';

    private const SCRIPTED = 'write (?:a )?(?:five|5)[- ]star|leave (?:a )?(?:five|5)[- ]star|predetermined|pre-written positive|text gata (?:scris )?pozitiv|scrie(?:ți)? (?:o )?recenzie (?:de )?(?:5|cinci)';

    /**
     * Neutral wording that explicitly invites every customer is compliant even
     * when a sentiment word appears in a negated sentence.
     */
    private const NEUTRAL = 'regardless of|irrespective|every (?:eligible |recent )?customer|all (?:eligible |recent )?customers|each customer|indiferent de|toți clienții|toţi clienţii|fiecare client|fără (?:a )?(?:selecta|filtra)|not only|nu doar|never (?:ask|filter|select)|do not (?:ask|filter|select)|not (?:ask|filter|select)|fără stimulente|without (?:incentive|filter|select)';

    public static function violates(string $text): bool
    {
        $lower = mb_strtolower($text);

        if ($lower === '') {
            return false;
        }

        if (preg_match('/('.self::INCENTIVE.'|'.self::GATING.'|'.self::SCRIPTED.')/iu', $lower) === 1
            && preg_match('/('.self::NEUTRAL.')/iu', $lower) !== 1) {
            return true;
        }

        $mentionsReview = preg_match('/('.self::REVIEW.')/iu', $lower) === 1;
        $selective = preg_match('/\b(?:'.self::MOOD.')\s+(?:\w+\s+){0,2}(?:'.self::PEOPLE.')|\b(?:'.self::PEOPLE.')\s+(?:\w+\s+){0,3}(?:'.self::MOOD.')\b|\bonly\s+(?:\w+\s+){0,2}(?:'.self::PEOPLE.')|\bdoar\s+(?:\w+\s+){0,2}(?:'.self::PEOPLE.')|'.self::SCORE.'/iu', $lower) === 1;
        $requesting = preg_match('/\b('.self::REQUEST.')\w*/iu', $lower) === 1;

        if ($mentionsReview && preg_match('/\bonly\s+(?:to\s+)?(?:\w+\s+){0,2}(?:'.self::PEOPLE.')\s+who\b|\bdoar\s+(?:către\s+|la\s+)?(?:'.self::PEOPLE.')\s+(?:care|mulțumi)/iu', $lower) === 1
            && preg_match('/('.self::NEUTRAL.')/iu', $lower) !== 1) {
            return true;
        }

        if ($mentionsReview && $selective && $requesting && preg_match('/('.self::NEUTRAL.')/iu', $lower) !== 1) {
            return true;
        }

        return false;
    }

    /**
     * @param  array<int, mixed>|mixed  $value
     */
    public static function anyViolation(mixed $value): bool
    {
        if (is_string($value)) {
            return self::violates($value);
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::anyViolation($item)) {
                    return true;
                }
            }
        }

        return false;
    }
}
