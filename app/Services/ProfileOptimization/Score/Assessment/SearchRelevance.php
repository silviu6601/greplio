<?php

namespace App\Services\ProfileOptimization\Score\Assessment;

/**
 * Whether a measured search is one a local business can fairly be judged on: it must show
 * buying intent for something the business offers. Ranking scans never imply search demand.
 */
class SearchRelevance
{
    private const INFORMATIONAL = '/\b(how|what|why|diy|ideas?|tips|tutorial|meaning|rates?|prices?|cost|salary|jobs?|free|tuner|app|online|manual|chords?)\b/i';

    private const LOCAL = '/\b(near me|nearby|nearest|near|in [a-z]{3,})\b/i';

    /**
     * @param  array<int, string>  $offerings  categories, evidenced services and place names for the business
     * @return array{intent: string, geographic: bool, offered: bool, commercial: bool, reason: string}
     */
    public function classify(string $keyword, array $offerings): array
    {
        $keyword = mb_strtolower(trim($keyword));
        $geographic = preg_match(self::LOCAL, $keyword) === 1;
        $vocabulary = [];
        foreach ($offerings as $offering) {
            foreach (preg_split('/\W+/', mb_strtolower($offering)) as $word) {
                if (mb_strlen($word) >= 4 && ! in_array($word, ['store', 'shop', 'near', 'service'], true)) {
                    $vocabulary[mb_substr($word, 0, 4)] = true;
                }
            }
        }
        $words = preg_split('/\W+/', $keyword);
        $matched = array_filter($words, fn (string $word): bool => mb_strlen($word) >= 4 && isset($vocabulary[mb_substr($word, 0, 4)]));
        $offered = $matched !== [];
        // A place name from the address makes a search local even without "near me".
        $geographic = $geographic || count($matched) >= 2;

        // An explicit place overrides price words: "hotel with free parking near me" is still a purchase.
        $informational = preg_match(self::INFORMATIONAL, $keyword) === 1 && preg_match(self::LOCAL, $keyword) !== 1;
        $intent = match (true) {
            $informational => 'informational',
            $geographic => 'local',
            default => 'product_or_service',
        };
        $commercial = ! $informational && $offered;

        return ['intent' => $intent, 'geographic' => $geographic, 'offered' => $offered, 'commercial' => $commercial, 'reason' => match (true) {
            $informational => 'Looks like a search for information or a tool, not for a local business.',
            ! $offered => 'No public evidence connects this search to what you offer.',
            $geographic => 'A local search for something your public information shows you offer.',
            default => 'A search for something you offer, without a place in the wording.',
        }];
    }
}
