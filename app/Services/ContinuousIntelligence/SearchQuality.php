<?php

namespace App\Services\ContinuousIntelligence;

/**
 * Deterministic reading of an unmeasured search idea. Measured demand is never judged here.
 * Rejected ideas are dropped; uncertain ones are kept apart and never become a recommendation.
 */
class SearchQuality
{
    public const CREDIBLE = 'credible';

    public const UNCERTAIN = 'uncertain';

    public const REJECTED = 'rejected';

    private const GENERIC = ['near', 'best', 'local', 'shop', 'store', 'service', 'services', 'company', 'place', 'places', 'open', 'with', 'from', 'that', 'your'];

    /** @param  array<string, mixed>  $observation */
    public function of(string $keyword, array $observation): string
    {
        $keyword = mb_strtolower(trim($keyword));
        $words = preg_split('/\s+/u', $keyword, -1, PREG_SPLIT_NO_EMPTY);

        // How a business is contacted, information requests and "online near me" are not searches for a business.
        if (count($words) > 8
            || preg_match('/\b(by|over the) (phone|email|text|mail)\b|\b(how (to|do)|what is|questions?|phone number)\b|\b(warranty|allergen|contact) information\b/u', $keyword) === 1
            || preg_match('/\b(cancel(lation)?|reschedul\w*) (policy|my|an? appointment|booking)\b|\b(refund|return|privacy|shipping|warranty) policy( near me)?$|^(cancel|reschedule)\b/u', $keyword) === 1
            || preg_match('/\bonline\b.*\bnear me\b/u', $keyword) === 1) {
            return self::REJECTED;
        }
        // A feature on its own or a channel: someone may search it, unproven.
        if (count(array_diff($words, ['near', 'me'])) > 6
            || preg_match('/\b(accessible|accessibility|parking|wifi|online (ordering|booking))\b/u', $keyword) === 1) {
            return self::UNCERTAIN;
        }
        $city = mb_strtolower((string) ($observation['city'] ?? ''));
        $known = $this->stems(implode(' ', [
            ...(array) data_get($observation, 'business.categories', []),
            ...array_column((array) ($observation['demand'] ?? []), 'keyword'),
            ...(array) ($observation['listed_services'] ?? []),
        ]), $city);

        // Two offerings in one phrase are believed only when the business shows both ("heating and air conditioning").
        foreach (preg_split('/\s+and\s+|\s*&\s*/u', $keyword, -1, PREG_SPLIT_NO_EMPTY) as $part) {
            if (array_intersect($this->stems($part, $city), $known) === []) {
                return self::UNCERTAIN;
            }
        }

        return self::CREDIBLE;
    }

    /** @return array<int, string> */
    private function stems(string $text, string $city): array
    {
        $words = array_filter(preg_split('/\W+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY),
            fn (string $w): bool => mb_strlen($w) > 2 && ! in_array($w, self::GENERIC, true) && ! str_contains($city, $w));

        return array_values(array_unique(array_map(fn (string $w): string => mb_substr(rtrim($w, 's'), 0, 5), $words)));
    }
}
