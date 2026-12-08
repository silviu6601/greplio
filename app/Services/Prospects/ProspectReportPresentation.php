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
            'executive_summary' => $this->executiveSummary($report),
            'thirty_second_summary' => $this->thirtySecondSummary($report),
            'ai_manager_features' => $this->aiManagerFeatures(),
            'ai_manager_price' => $this->aiManagerPricePerLocation(),
            'ai_manager_trust_statement' => $this->aiManagerTrustStatement(),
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

        if (trim($summary) === '' || preg_match('/no additional business-specific/i', $summary) === 1) {
            return $this->composedCustomerSummary($report);
        }

        return trim($summary);
    }

    /**
     * Structured, plain-language business growth assessment. It is composed
     * deterministically from the immutable report snapshot so HTML and PDF
     * always show the same narrative without a second AI call.
     *
     * @return array{lead: string, strengths: array<int, string>, opportunities: array<int, array{title: string, detail: string}>, uncertainties: array<int, string>, next: string}
     */
    public function executiveSummary(ProspectReport $report): array
    {
        $dimensions = (array) data_get($report->business_understanding, 'dimensions', []);
        $opportunities = $this->executiveOpportunities($report);

        return [
            'lead' => $this->executiveLead($report, $dimensions),
            'strengths' => $this->executiveStrengths($report),
            'opportunities' => $opportunities,
            'uncertainties' => $this->executiveUncertainties($report, $dimensions),
            'next' => $this->executiveNext($report, $opportunities),
        ];
    }

    /**
     * Short, plain-English "Your audit in 30 seconds" narrative composed
     * deterministically from the immutable snapshot. Kept between 60 and
     * 100 words and free of internal terminology.
     */
    public function thirtySecondSummary(ProspectReport $report): string
    {
        $name = trim((string) $report->business_name);
        $name = $name !== '' ? $name : 'your business';
        $category = trim((string) $report->category);
        $opportunities = $this->executiveOpportunities($report);
        $strengths = $this->executiveStrengths($report);
        $topics = array_map(fn (array $opportunity): string => $opportunity['title'], $opportunities);
        $identity = $category !== ''
            ? "This is a quick review of {$name}, {$category}."
            : "This is a quick review of {$name}.";

        if ($strengths !== []) {
            $whatWorks = 'Your listing already covers some important basics, including '.$this->shortStrength($strengths[0]).'.';
        } else {
            $whatWorks = 'Your listing is missing a few important basics that customers look for.';
        }

        if ($topics !== []) {
            $whatImprove = 'The clearest areas to improve are '.$this->joinNatural(array_slice($topics, 0, 3)).'.';
        } else {
            $whatImprove = 'No urgent gap was supported by the evidence I reviewed.';
        }

        return trim(sprintf(
            '%s %s %s Greplio can prepare these improvements, explain the steps clearly, and apply them only after you approve. This audit is a snapshot of what is visible today, not a promise of future rankings or revenue.',
            $identity,
            $whatWorks,
            $whatImprove,
        ));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function aiManagerFeatures(): array
    {
        return (array) config('greplio-ai-manager.features', []);
    }

    public function aiManagerPricePerLocation(): int
    {
        return (int) config('greplio-ai-manager.pricing_per_location_usd', 99);
    }

    public function aiManagerTrustStatement(): string
    {
        return 'Greplio is designed to keep its recommendations up to date with the latest Google rules and best practices.';
    }

    private function shortStrength(string $strength): string
    {
        $strength = trim($strength);
        $strength = preg_replace('/\s+is set on your Google profile\.?$/i', '', $strength) ?? $strength;
        $strength = preg_replace('/\s+is already appropriate\.?$/i', '', $strength) ?? $strength;

        return mb_strtolower(mb_substr($strength, 0, 1)).mb_substr($strength, 1);
    }

    /**
     * @param  array<int, string>  $items
     */
    private function joinNatural(array $items): string
    {
        $items = array_values(array_filter(array_map('trim', $items), fn (string $item): bool => $item !== ''));

        if (count($items) <= 1) {
            return $items[0] ?? '';
        }

        if (count($items) === 2) {
            return $items[0].' and '.$items[1];
        }

        return implode(', ', array_slice($items, 0, -1)).' and '.$items[count($items) - 1];
    }

    /**
     * @param  array<string, mixed>  $dimensions
     */
    private function executiveLead(ProspectReport $report, array $dimensions): string
    {
        $understanding = trim((string) ($dimensions['summary'] ?? ''));

        if ($understanding !== '') {
            return $understanding;
        }

        return $this->customerSummary($report);
    }

    /**
     * @return array<int, string>
     */
    private function executiveStrengths(ProspectReport $report): array
    {
        return collect((array) $report->strengths)
            ->map(fn (mixed $strength): string => trim((string) $strength))
            ->filter(fn (string $strength): bool => $strength !== '')
            ->take(5)
            ->values()
            ->all();
    }

    /**
     * @return array<int, array{title: string, detail: string}>
     */
    private function executiveOpportunities(ProspectReport $report): array
    {
        $priority = [
            'search_relevance' => 0,
            'trust_reputation' => 1,
            'customer_decision' => 2,
            'customer_experience' => 3,
            'accuracy' => 4,
            'measurement' => 5,
        ];

        return collect((array) $report->opportunities)
            ->sortBy(fn (array $opportunity): array => [
                $priority[$opportunity['impact_category'] ?? 'customer_experience'] ?? 3,
                ($opportunity['requires_confirmation'] ?? false) ? 1 : 0,
            ])
            ->map(fn (array $opportunity): ?array => [
                'title' => trim((string) ($opportunity['title'] ?? '')),
                'detail' => trim((string) ($opportunity['why_it_matters'] ?? '')),
            ])
            ->filter(fn (?array $opportunity): bool => is_array($opportunity)
                && $opportunity['title'] !== ''
                && $opportunity['detail'] !== '')
            ->take(4)
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $dimensions
     * @return array<int, string>
     */
    private function executiveUncertainties(ProspectReport $report, array $dimensions): array
    {
        $gaps = collect((array) ($dimensions['gaps'] ?? []))
            ->map(fn (mixed $gap): string => trim((string) (is_array($gap) ? ($gap['detail'] ?? '') : $gap)))
            ->filter(fn (string $gap): bool => $gap !== '')
            ->take(4);

        $limitations = collect((array) $report->limitations)
            ->map(fn (mixed $limitation): string => trim((string) $limitation))
            ->filter(fn (string $limitation): bool => $limitation !== '')
            ->take(3);

        return $gaps->merge($limitations)
            ->unique()
            ->take(5)
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array{title: string, detail: string}>  $opportunities
     */
    private function executiveNext(ProspectReport $report, array $opportunities): string
    {
        if ($opportunities === []) {
            return 'No material weakness was verified, so Greplio would focus on monitoring rather than inventing changes.';
        }

        $preparedCount = collect((array) $report->prepared_work)->filter(
            fn (mixed $value, string $key): bool => in_array($key, ['description', 'services', 'google_posts', 'photo_shot_list'], true)
                && filled($value),
        )->count();

        if ($preparedCount > 0) {
            return 'Greplio has prepared draft improvements from this evidence and will apply them only after you approve.';
        }

        return 'Greplio can prepare these improvements as soon as the missing details are confirmed.';
    }

    private function composedCustomerSummary(ProspectReport $report): string
    {
        $name = trim((string) $report->business_name);
        $name = $name !== '' ? $name : 'this business';
        $opportunities = collect((array) $report->opportunities)->count();

        if ($opportunities === 0) {
            return "I reviewed the available evidence for {$name} and did not identify a material weakness that is supported by that evidence.";
        }

        return "I reviewed the available evidence for {$name} and found ".$opportunities.' evidence-backed improvement(s) worth your attention.';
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

        if (isset($hours['periods']) && is_array($hours['periods'])) {
            return $this->openingHoursFromPeriods($hours['periods']);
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
     * Google Business Profile `regularHours.periods` shape:
     * [openDay, closeDay, openTime{hours,minutes}, closeTime{hours,minutes}].
     *
     * @param  array<int, array<string, mixed>>  $periods
     */
    private function openingHoursFromPeriods(array $periods): ?string
    {
        $dayOrder = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
        $byDay = [];

        foreach ($periods as $period) {
            if (! is_array($period)) {
                continue;
            }

            $openDay = strtolower((string) ($period['openDay'] ?? ''));
            $closeDay = strtolower((string) ($period['closeDay'] ?? ''));
            $open = $this->periodTime($period['openTime'] ?? null);
            $close = $this->periodTime($period['closeTime'] ?? null);

            if (! in_array($openDay, $dayOrder, true) || $open === null || $close === null) {
                continue;
            }

            $day = $openDay === $closeDay ? $openDay : $openDay;
            $interval = $open === '00:00' && $close === '23:59'
                ? '24 hours'
                : $open.'–'.$close;
            $byDay[$day][] = $interval;
        }

        $parts = [];

        foreach ($dayOrder as $day) {
            if (isset($byDay[$day])) {
                $parts[] = ucfirst($day).': '.implode(', ', array_unique($byDay[$day]));
            } else {
                $parts[] = ucfirst($day).': closed';
            }
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * @param  array<string, mixed>|null  $time
     */
    private function periodTime(?array $time): ?string
    {
        if (! is_array($time)) {
            return null;
        }

        $hours = (int) ($time['hours'] ?? $time['hour'] ?? 0);
        $minutes = (int) ($time['minutes'] ?? $time['minute'] ?? 0);

        if ($hours === 24 && $minutes === 0) {
            return '23:59';
        }

        return sprintf('%02d:%02d', $hours, $minutes);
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
