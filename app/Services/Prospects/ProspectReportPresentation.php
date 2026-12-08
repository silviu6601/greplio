<?php

namespace App\Services\Prospects;

use App\Models\ProspectReport;

/**
 * Normalised, customer-facing presentation for the Growth Audit report.
 *
 * Both the HTML and PDF report templates consume this service so that
 * section content, terminology and ordering stay consistent across the two
 * formats without duplicating the underlying intelligence.
 */
class ProspectReportPresentation
{
    /**
     * @return array<string, mixed>
     */
    public function forReport(ProspectReport $report): array
    {
        return [
            'summary' => $this->customerSummary($report),
            'prepared_work' => $this->sanitizedPreparedWork((array) $report->prepared_work),
            'local_visibility' => app(LocalVisibilityService::class)->computeForReport($report),
            'profile_readiness' => app(ProfileReadinessScore::class)->compute($report),
            'competitors' => $this->competitorRows($report),
            'reputation' => $this->reputation($report),
            'opening_hours' => $this->openingHours((array) $report->business_snapshot),
        ];
    }

    public function customerSummary(ProspectReport $report): string
    {
        $summary = trim((string) $report->summary);

        $replacements = [
            'semantic opportunities' => 'meaningful opportunities',
            'semantic opportunity' => 'meaningful opportunity',
            'semantic signals' => 'signals',
            'semantic' => 'meaningful',
            'deterministic findings' => 'findings',
            'deterministic finding' => 'finding',
            'deterministic' => 'evidence-backed',
        ];

        foreach ($replacements as $from => $to) {
            $summary = preg_replace('/\b'.preg_quote($from, '/').'\b/i', $to, $summary) ?? $summary;
        }

        return trim($summary) !== '' ? $summary : 'I reviewed the publicly visible listing and could not identify a substantial immediate weakness in the information I could verify.';
    }

    /**
     * @param  array<string, mixed>  $businessSnapshot
     */
    public function openingHours(array $businessSnapshot): ?string
    {
        $hours = data_get($businessSnapshot, 'work_hours');

        if (! is_array($hours) || $hours === []) {
            return null;
        }

        $dayOrder = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
        $parts = [];

        foreach ($dayOrder as $day) {
            if (! array_key_exists($day, $hours)) {
                continue;
            }

            $intervals = (array) data_get($hours, $day);
            if ($intervals === []) {
                $parts[] = ucfirst($day).': closed';

                continue;
            }

            $times = collect($intervals)
                ->map(function ($interval): ?string {
                    $open = data_get($interval, 'open');
                    $close = data_get($interval, 'close');

                    if (! is_array($open) || ! is_array($close)) {
                        return null;
                    }

                    return $this->formatHour($open).'–'.$this->formatHour($close);
                })
                ->filter()
                ->all();

            $parts[] = ucfirst($day).': '.($times === [] ? 'closed' : implode(', ', $times));
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * @param  array{hour: int, minute: int}  $time
     */
    private function formatHour(array $time): string
    {
        $hour = (int) ($time['hour'] ?? 0);
        $minute = (int) ($time['minute'] ?? 0);

        return sprintf('%02d:%02d', $hour, $minute);
    }

    /**
     * Neutral, policy-safe prepared work. Sentiment-selective review
     * solicitation is removed from customer-facing output but historical
     * evidence is never rewritten in the database.
     *
     * @param  array<string, mixed>  $preparedWork
     * @return array<string, mixed>
     */
    public function sanitizedPreparedWork(array $preparedWork): array
    {
        if (isset($preparedWork['review_growth_plan']['steps']) && is_array($preparedWork['review_growth_plan']['steps'])) {
            $preparedWork['review_growth_plan']['steps'] = array_values(array_filter(
                $preparedWork['review_growth_plan']['steps'],
                fn ($step): bool => ! preg_match('/\b(ask|request|invite|encourage|solicit|target)\b.*\b(satisfied|happy|positive|only|best)\b/iu', (string) $step),
            ));
        }

        return $preparedWork;
    }

    /**
     * @return array<int, array{name: string, rating: string|null, review_count: string|null, sampled_best_position: string|null, is_subject: bool}>
     */
    public function competitorRows(ProspectReport $report): array
    {
        $rating = data_get($report->business_snapshot, 'rating');
        $reviewCount = data_get($report->business_snapshot, 'review_count');

        $rows = [[
            'name' => (string) $report->business_name,
            'rating' => is_numeric($rating) ? number_format((float) $rating, 1) : null,
            'review_count' => is_numeric($reviewCount) ? number_format((int) $reviewCount) : null,
            'sampled_best_position' => null,
            'is_subject' => true,
        ]];

        foreach ((array) data_get($report->competitor_comparison, 'competitors', []) as $competitor) {
            $competitorRating = data_get($competitor, 'rating');
            $competitorReviews = data_get($competitor, 'review_count');
            $rows[] = [
                'name' => (string) ($competitor['name'] ?? 'Unnamed business'),
                'rating' => is_numeric($competitorRating) ? number_format((float) $competitorRating, 1) : null,
                'review_count' => is_numeric($competitorReviews) ? number_format((int) $competitorReviews) : null,
                'sampled_best_position' => is_numeric($competitor['sampled_best_position'] ?? null)
                    ? (string) (int) $competitor['sampled_best_position']
                    : null,
                'is_subject' => false,
            ];
        }

        return $rows;
    }

    /**
     * @return array{rating: string|null, review_count: string|null, review_growth_plan: array<int, string>}
     */
    public function reputation(ProspectReport $report): array
    {
        $rating = data_get($report->business_snapshot, 'rating');
        $reviewCount = data_get($report->business_snapshot, 'review_count');
        $steps = data_get($this->sanitizedPreparedWork((array) $report->prepared_work), 'review_growth_plan.steps', []);

        return [
            'rating' => is_numeric($rating) ? number_format((float) $rating, 1) : null,
            'review_count' => is_numeric($reviewCount) ? number_format((int) $reviewCount) : null,
            'review_growth_plan' => array_values(array_filter((array) $steps, fn ($step): bool => filled((string) $step))),
        ];
    }
}
