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
            || preg_match('/\b(by|over the) (phone|email|text|mail)\b|\b(advice|information|questions?|policy|how to|what is|cancel|reschedule|refund)\b/u', $keyword) === 1
            || preg_match('/\bonline\b.*\bnear me\b/u', $keyword) === 1) {
            return self::REJECTED;
        }
        // Two offerings in one phrase, a feature on its own or a channel: someone may search it, unproven.
        if (count($words) > 6
            || preg_match('/\b(and|accessible|accessibility|parking|wifi|online (ordering|booking))\b|&/u', $keyword) === 1) {
            return self::UNCERTAIN;
        }
        $city = mb_strtolower((string) ($observation['city'] ?? ''));
        $known = $this->stems(implode(' ', [
            ...(array) data_get($observation, 'business.categories', []),
            ...array_column((array) ($observation['demand'] ?? []), 'keyword'),
            ...(array) ($observation['listed_services'] ?? []),
        ]), $city);

        return array_intersect($this->stems($keyword, $city), $known) === [] ? self::UNCERTAIN : self::CREDIBLE;
    }

    /** @return array<int, string> */
    private function stems(string $text, string $city): array
    {
        $words = array_filter(preg_split('/\W+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY),
            fn (string $w): bool => mb_strlen($w) > 2 && ! in_array($w, self::GENERIC, true) && ! str_contains($city, $w));

        return array_values(array_unique(array_map(fn (string $w): string => mb_substr(rtrim($w, 's'), 0, 5), $words)));
    }
}
