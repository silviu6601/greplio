<?php

namespace App\Services\ProfileOptimization\Score\Assessment;

/**
 * Whether a business can be treated as trading, and therefore whether growth outreach may be suggested.
 * A customer's report is an allegation; only the listing's own status is treated as established.
 */
class OperatingStatus
{
    /**
     * @param  array<int, array<string, mixed>>  $reviews
     * @return array{state: string, eligible: bool, note: ?string, reports: int, latest_report: ?string}
     */
    public function assess(?string $listingStatus, array $reviews): array
    {
        $reports = array_values(array_filter($reviews, fn (array $row): bool => $this->reportsClosure((string) ($row['review_text'] ?? ''))));
        $times = array_filter(array_map(fn (array $row): int|false => strtotime((string) ($row['timestamp'] ?? '')), $reports));
        $latest = $times === [] ? null : date('F j, Y', max($times));

        [$state, $note] = match (true) {
            $listingStatus === 'closed_forever' => ['listed_closed', 'Your Google listing is marked permanently closed.'],
            $listingStatus === 'temporary_closed' => ['listed_closed', 'Your Google listing is marked temporarily closed.'],
            $reports !== [] => ['unconfirmed_report', (count($reports) === 1 ? 'A customer review' : count($reports).' customer reviews')
                .($latest === null ? '' : ' (latest '.$latest.')').' '.(count($reports) === 1 ? 'alleges' : 'allege')
                .' that the business has closed or its phone is disconnected. This is not confirmed.'],
            default => ['not_in_question', null],
        };

        return ['state' => $state, 'eligible' => $state === 'not_in_question', 'note' => $note, 'reports' => count($reports), 'latest_report' => $latest];
    }

    public function reportsClosure(string $text): bool
    {
        return preg_match('/out of bu\w*ness|permanently closed|closed (down|permanently|for good)|(phone|number) (is |has been )?disconnected|no longer in business/i', $text) === 1;
    }
}
