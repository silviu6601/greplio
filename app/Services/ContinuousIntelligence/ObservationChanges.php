<?php

namespace App\Services\ContinuousIntelligence;

use App\Services\Prospects\RankingComparisonService;

/** Only what two observations actually support: like is compared with like, the rest says so. */
class ObservationChanges
{
    public function __construct(
        private readonly RankingComparisonService $rankings,
        private readonly OpportunityCandidates $candidates,
        private readonly CompetitorProfiles $profiles,
    ) {}

    /**
     * @param  ?array<string, mixed>  $previous  the earlier intelligence section
     * @param  array<string, mixed>  $observation
     * @param  array<string, string>  $opportunities  key => title
     * @return array{baseline: bool, items: array<int, array{kind: string, text: string}>}
     */
    public function between(?array $previous, array $observation, array $opportunities): array
    {
        if ($previous === null) {
            return ['baseline' => true, 'items' => []];
        }

        $items = [];
        $add = function (string $kind, string $text) use (&$items): void {
            $items[] = ['kind' => $kind, 'text' => $text];
        };
        $before = $previous['observation'];

        foreach (array_diff_key($opportunities, $previous['opportunities']) as $title) {
            $add('new_opportunity', $title);
        }
        // A card can leave the list for many reasons. Only a measured gain is called resolved.
        foreach ($previous['opportunities'] as $title) {
            $search = preg_match('/^Get found for (“.+”)$/u', $title, $match) === 1 ? $match[1] : null;
            if ($search !== null && in_array("Protect your position for {$search}", $opportunities, true)) {
                $add('resolved', "You are now showing well for {$search}.");
            }
        }

        foreach ($observation['ranking'] as $keyword => $scan) {
            $held = $before['ranking'][$keyword] ?? null;
            if ($held === null) {
                $add('new_information', "First measurement for \u{201C}{$keyword}\u{201D}.");

                continue;
            }
            if (($held['observed_at'] ?? null) === ($scan['observed_at'] ?? null)) {
                continue;
            }
            if (! $this->rankings->compare($held, $scan)['comparable']) {
                $add('not_comparable', "\u{201C}{$keyword}\u{201D} was measured differently this time, so I don't compare the two.");

                continue;
            }
            [, $old, $of] = $this->candidates->coverage($held);
            [, $new, $now] = $this->candidates->coverage($scan);
            if ($old !== $new || $of !== $now) {
                $add('measurement', "\u{201C}{$keyword}\u{201D}: top three at {$new} of {$now} points, previously {$old} of {$of}.");
            }
            $known = array_column($held['competitors'], 'place_id');
            foreach ($scan['competitors'] as $competitor) {
                if ($competitor['top3'] > 0 && ! in_array($competitor['place_id'], $known, true)) {
                    $add('competitor', "{$competitor['name']} is newly showing in the top three for \u{201C}{$keyword}\u{201D}.");
                }
            }
        }

        $volumes = array_column($before['demand'], 'volume', 'keyword');
        foreach ($observation['demand'] as $row) {
            $old = $volumes[$row['keyword']] ?? null;
            if ($old !== null && $row['volume'] !== null && $old !== $row['volume']) {
                $add('measurement', "Monthly searches for \u{201C}{$row['keyword']}\u{201D}: ".number_format($row['volume']).', previously '.number_format($old).'.');
            }
        }
        foreach (['reviews' => 'Google reviews', 'rating' => 'Google rating'] as $key => $label) {
            $old = $before['business'][$key] ?? null;
            $new = $observation['business'][$key] ?? null;
            if ($old !== null && $new !== null && $old != $new) {
                $add('measurement', "{$label}: {$new}, previously {$old}.");
            }
        }
        foreach (array_diff($observation['unavailable'], $before['unavailable']) as $keyword) {
            $add('unavailable', "\u{201C}{$keyword}\u{201D} could not be measured this time.");
        }

        $seen = array_column((array) ($before['discovered'] ?? []), 'keyword');
        foreach ((array) ($observation['discovered'] ?? []) as $row) {
            if (! in_array($row['keyword'], $seen, true) && ($row['quality'] ?? null) !== SearchQuality::UNCERTAIN) {
                $add('new_search', "I started watching \u{201C}{$row['keyword']}\u{201D}.");
            }
        }
        $items = [...$items, ...$this->profiles->changes((array) ($before['competitors'] ?? []), (array) ($observation['competitors'] ?? []))];

        return ['baseline' => false, 'items' => $items];
    }
}
