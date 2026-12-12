<?php

namespace App\Services\Prospects;

use App\Models\ProspectReport;
use Illuminate\Support\Arr;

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
     * Commercial market for illustrative calculations. The Greplio subscription
     * price stays in USD; only the customer's own revenue scenario follows the
     * business's country.
     *
     * @return array{code: string, currency: string, locale: string}
     */
    public function market(ProspectReport $report): array
    {
        $country = strtoupper((string) (data_get($report->business_snapshot, 'country_code')
            ?? data_get($report->business_data, 'public_profile.country_code')
            ?? ''));
        $romanian = $country === 'RO'
            || data_get($report->search_demand, 'country') === 'Romania'
            || (bool) preg_match('/\brom[aâ]nia\b|\b(strada|str\.|bulevardul|bd\.)\s|[ăâîșțĂÂÎȘȚ]/u', (string) $report->address);

        return $romanian
            ? ['code' => 'RO', 'currency' => 'RON', 'locale' => 'ro-RO']
            : ['code' => 'US', 'currency' => 'USD', 'locale' => 'en-US'];
    }

    /**
     * @return array<string, mixed>
     */
    public function forReport(ProspectReport $report): array
    {
        $presentation = $this->buildPresentation($report);

        return $this->localize($report, $presentation);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPresentation(ProspectReport $report): array
    {
        return [
            'market' => $this->market($report),
            'area_leaders' => $this->areaLeaders($report),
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
            'tracking_keywords' => $this->trackingKeywords($report),
            'identity_verification' => $this->identityVerification($report),
            'profile_findings' => $this->profileFindings($report),
            'reviews_activity' => $this->reviewsActivity($report),
            'post_activity' => $this->postActivity($report),
            'ai_search_visibility' => $this->aiSearchVisibility($report),
            'growth_plan' => $this->growthPlan($report),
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
     * One canonical heatmap matrix shared by the HTML and PDF reports. Rows run
     * north to south and columns west to east. Only valid observations carry a
     * rank; unavailable observations stay neutral and never count as ranks.
     *
     * @param  array<string, mixed>  $scan
     * @return array{rows: array<int, array<int, array{label: string, bg: string, fg: string, title: string, center: bool}>>, total: int, valid: int, unavailable: int, top_three: int, top_ten: int, average_found: float|null, depth: int, columns: int, extent: string|null}|null
     */
    public function heatmapMatrix(array $scan, bool $metric = false): ?array
    {
        $points = array_values((array) ($scan['points'] ?? []));
        $columns = (int) data_get($scan, 'grid.columns', 0);
        $rowsCount = (int) data_get($scan, 'grid.rows', 0);

        if ($columns < 2 || $rowsCount < 2 || count($points) !== $columns * $rowsCount) {
            return null;
        }

        $depth = max(10, (int) config('services.prospect_intelligence.geo_scan_max_depth', 20));
        $cells = [];
        $valid = $unavailable = $topThree = $topTen = 0;
        $found = [];

        foreach ($points as $point) {
            $point = (array) $point;
            $position = $point['position'] ?? null;

            if (($point['status'] ?? null) === 'provider_failure') {
                $unavailable++;
                $cells[] = ['label' => '–', 'bg' => '#ffffff', 'fg' => '#475569', 'title' => 'Not measured', 'center' => false];

                continue;
            }

            $valid++;

            if (is_numeric($position)) {
                $rank = (int) $position;
                $found[] = $rank;
                $topThree += $rank <= 3 ? 1 : 0;
                $topTen += $rank <= 10 ? 1 : 0;
                [$bg, $fg] = match (true) {
                    $rank <= 3 => ['#15803d', '#ffffff'],
                    $rank <= 10 => ['#b45309', '#ffffff'],
                    default => ['#475569', '#ffffff'],
                };
                $cells[] = ['label' => (string) $rank, 'bg' => $bg, 'fg' => $fg, 'title' => 'Position '.$rank, 'center' => false];

                continue;
            }

            $cells[] = ['label' => $depth.'+', 'bg' => '#e2e8f0', 'fg' => '#334155', 'title' => 'Not found in the top '.$depth, 'center' => false];
        }

        if ($columns % 2 === 1 && $rowsCount % 2 === 1) {
            $centre = intdiv($rowsCount, 2) * $columns + intdiv($columns, 2);
            $cells[$centre]['center'] = true;
            $cells[$centre]['title'] .= ' (your business location)';
        }

        return [
            'rows' => array_chunk($cells, $columns),
            'total' => count($points),
            'valid' => $valid,
            'unavailable' => $unavailable,
            'top_three' => $topThree,
            'top_ten' => $topTen,
            'average_found' => $found === [] ? null : round(array_sum($found) / count($found), 1),
            'depth' => $depth,
            'columns' => $columns,
            'extent' => is_numeric($scan['radius_meters'] ?? null)
                ? ($metric
                    ? number_format(((float) $scan['radius_meters']) * 2 / 1000, 1).' km wide'
                    : number_format(((float) $scan['radius_meters']) * 2 / 1609.344, 1).' miles wide')
                : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $executive  Already localized executive summary.
     */
    private function romanianThirtySecondSummary(ProspectReport $report, array $executive): string
    {
        $name = trim((string) $report->business_name) !== '' ? trim((string) $report->business_name) : 'afacerea ta';
        $category = trim((string) $report->category);
        $identity = $category !== '' ? "Aceasta este o analiză rapidă a {$name}, {$category}." : "Aceasta este o analiză rapidă a {$name}.";
        $strengths = array_values((array) ($executive['strengths'] ?? []));
        $topics = array_values(array_map(fn ($opportunity): string => (string) ($opportunity['title'] ?? ''), (array) ($executive['opportunities'] ?? [])));
        $works = $strengths !== []
            ? 'Fișa ta acoperă deja câteva elemente de bază importante, inclusiv: '.rtrim(mb_strtolower(mb_substr((string) $strengths[0], 0, 1)).mb_substr((string) $strengths[0], 1), '.').'.'
            : 'Fișei tale îi lipsesc câteva elemente de bază importante pe care le caută clienții.';
        $topics = array_slice(array_filter($topics), 0, 3);
        $improve = $topics !== []
            ? 'Cele mai clare zone de îmbunătățit sunt: '.implode('; ', $topics).'.'
            : 'Dovezile analizate nu susțin nicio lacună urgentă.';

        return trim("{$identity} {$works} {$improve} Greplio poate pregăti aceste îmbunătățiri, îți explică clar pașii și le aplică doar după ce aprobi. Acest audit este o imagine a ceea ce este vizibil astăzi, nu o promisiune de clasamente sau venituri viitoare.");
    }

    /**
     * Translates deterministic English sentences for non-English markets. User
     * content (reviews, posts, competitor and business names) is never touched.
     *
     * @param  array<string, mixed>  $presentation
     * @return array<string, mixed>
     */
    private function localize(ProspectReport $report, array $presentation): array
    {
        $presentation['l10n'] = [];

        if ($presentation['market']['code'] !== 'RO') {
            return $presentation;
        }

        $keys = ['summary', 'executive_summary', 'thirty_second_summary', 'ai_manager_features', 'ai_manager_trust_statement', 'local_visibility', 'profile_readiness', 'tracking_keywords', 'ai_search_visibility', 'growth_plan'];
        $texts = [];
        $collect = function (mixed $value) use (&$collect, &$texts): void {
            if (is_string($value)) {
                $texts[] = $value;
            } elseif (is_array($value)) {
                array_walk($value, fn ($item) => $collect($item));
            }
        };

        foreach ($keys as $key) {
            $collect($presentation[$key] ?? null);
        }

        $collect((array) $report->strengths);
        $collect((array) $report->limitations);

        foreach ((array) $report->opportunities as $opportunity) {
            $collect(Arr::only((array) $opportunity, ['title', 'observed', 'comparison', 'why_it_matters', 'improvement', 'greplio_can_help']));
        }

        foreach (['acquisition_keywords', 'informational_topics', 'candidate_services'] as $group) {
            foreach ((array) data_get($report->search_demand, $group, []) as $item) {
                $collect($item['why_it_matters'] ?? null);
            }
        }

        $collect((array) data_get($report->search_demand, 'limitations', []));
        $map = app(ReportLocalizer::class)->translateMany($texts, 'RO');
        $replace = function (mixed $value) use (&$replace, $map): mixed {
            if (is_string($value)) {
                return $map[$value] ?? $value;
            }

            return is_array($value) ? array_map(fn ($item) => $replace($item), $value) : $value;
        };

        foreach ($keys as $key) {
            if (array_key_exists($key, $presentation)) {
                $presentation[$key] = $replace($presentation[$key]);
            }
        }

        if (is_string($presentation['opening_hours'] ?? null)) {
            $presentation['opening_hours'] = strtr($presentation['opening_hours'], ['Monday' => 'Luni', 'Tuesday' => 'Marți', 'Wednesday' => 'Miercuri', 'Thursday' => 'Joi', 'Friday' => 'Vineri', 'Saturday' => 'Sâmbătă', 'Sunday' => 'Duminică', 'closed' => 'închis', 'Closed' => 'Închis']);
        }

        $presentation['thirty_second_summary'] = $this->romanianThirtySecondSummary($report, (array) $presentation['executive_summary']);
        $presentation['l10n'] = $map;

        return $presentation;
    }

    /**
     * Businesses that lead the measured area, merged across every tracked
     * search. Shares are calculated from valid observations only.
     *
     * @return array<int, array{name: string, rating: float|null, review_count: int|null, top_three_share: int, top_ten_share: int}>
     */
    public function areaLeaders(ProspectReport $report, int $limit = 5): array
    {
        $scans = collect((array) data_get($report->search_visibility, 'geographic', []));
        $validCells = $scans->sum(fn ($scan): int => collect((array) data_get($scan, 'points', []))
            ->filter(fn ($point): bool => ($point['status'] ?? null) !== 'provider_failure')
            ->count());

        if ($validCells === 0) {
            return [];
        }

        $merged = [];

        foreach ($scans as $scan) {
            foreach ((array) data_get($scan, 'competitors', []) as $competitor) {
                $key = filled($competitor['place_id'] ?? null) ? 'p:'.$competitor['place_id'] : 'n:'.mb_strtolower((string) ($competitor['name'] ?? ''));
                $merged[$key] ??= ['name' => (string) ($competitor['name'] ?? ''), 'rating' => $competitor['rating'] ?? null, 'review_count' => $competitor['review_count'] ?? null, 'top_three_cells' => 0, 'top_ten_cells' => 0];
                $merged[$key]['top_three_cells'] += (int) ($competitor['top_three_cells'] ?? 0);
                $merged[$key]['top_ten_cells'] += (int) ($competitor['top_ten_cells'] ?? 0);
            }
        }

        return collect($merged)
            ->filter(fn (array $competitor): bool => $competitor['name'] !== '' && $competitor['top_ten_cells'] > 0)
            ->sortByDesc(fn (array $competitor): int => $competitor['top_three_cells'] * 1000 + $competitor['top_ten_cells'])
            ->take($limit)
            ->map(fn (array $competitor): array => [
                'name' => $competitor['name'],
                'rating' => $competitor['rating'],
                'review_count' => $competitor['review_count'],
                'top_three_share' => (int) round(100 * $competitor['top_three_cells'] / $validCells),
                'top_ten_share' => (int) round(100 * $competitor['top_ten_cells'] / $validCells),
            ])
            ->values()
            ->all();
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
                fn ($step): bool => ! $this->isSentimentSelectiveSolicitation((string) $step),
            ));
        }

        if (isset($preparedWork['description']['text'])
            && $this->isLimitationText((string) ($preparedWork['description']['text'] ?? ''))) {
            $preparedWork['description']['text'] = null;
            $preparedWork['description']['status'] = 'needs_confirmation';
        }

        return $preparedWork;
    }

    private function isSentimentSelectiveSolicitation(string $text): bool
    {
        $lower = mb_strtolower($text);
        $requestVerbs = 'ask|request|invite|encourage|solicit|target|ruga|cere|invit|încuraj|solicit';
        $sentimentSelect = 'satisfied|happy|positive|only|best|mulțum|satisfăcu|ferici|pozitiv|doar|cel mai bun|cei mai buni|experiență bună|experiență pozitivă|recenzie bună|recenzii bune';

        return preg_match('/\b('.$requestVerbs.')\w*/iu', $lower) === 1
            && preg_match('/('.$sentimentSelect.')/iu', $lower) === 1;
    }

    private function isLimitationText(string $text): bool
    {
        $lower = mb_strtolower($text);
        $markers = [
            'nu sunt furnizate',
            'nu este furnizat',
            'nu există',
            'nu sunt configurate',
            'not provided',
            'not available',
            'missing',
            'no phone',
            'no website',
            'needs confirmation',
            'nu pot fi',
            'detaliile',
            'date validate',
            'validated data',
            'nu am putut',
            'could not be',
            'insufficient',
        ];

        return collect($markers)->contains(fn (string $marker): bool => str_contains($lower, $marker));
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

    /**
     * Semantically distinct tracking keywords chosen for geographic monitoring.
     *
     * @return array<int, array<string, mixed>>
     */
    public function trackingKeywords(ProspectReport $report): array
    {
        $candidates = collect(data_get($report->search_demand, 'geo_tracking_candidates', []));

        if ($candidates->isEmpty()) {
            $candidates = collect(data_get($report->search_intelligence, 'geo_tracking_candidates', []));
        }

        return $candidates
            ->filter(fn ($candidate): bool => filled($candidate['keyword'] ?? null))
            ->take(3)
            ->map(fn (array $candidate): array => [
                'keyword' => (string) $candidate['keyword'],
                'intent' => filled($candidate['intent'] ?? null) ? (string) $candidate['intent'] : null,
                'why' => filled($candidate['why_it_matters'] ?? null) ? (string) $candidate['why_it_matters'] : null,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function identityVerification(ProspectReport $report): array
    {
        $method = (string) ($report->identity_verification ?? data_get($report->business_snapshot, 'identity_verification', ''));
        $location = (array) data_get($report->business_snapshot, 'location', []);
        $latitude = data_get($location, 'latitude', data_get($location, 'lat'));
        $longitude = data_get($location, 'longitude', data_get($location, 'lng'));

        return [
            'business_name' => trim((string) $report->business_name),
            'place_id' => $report->place_id ? (string) $report->place_id : null,
            'cid' => $report->cid ? (string) $report->cid : null,
            'address' => trim((string) $report->address),
            'method' => $method !== '' ? $method : 'not_verified',
            'method_label' => match ($method) {
                'place_id_exact' => 'Exact Google place ID match',
                'cid_exact' => 'Exact Google client ID match',
                'name_address_corroborated' => 'Name and address corroborated',
                'authorized_google' => 'Authorized Google Business Profile',
                'authorized_google_plus_public_match' => 'Authorized Google profile confirmed against the public listing',
                default => 'Identity could not be confirmed',
            },
            'latitude' => is_numeric($latitude) ? (float) $latitude : null,
            'longitude' => is_numeric($longitude) ? (float) $longitude : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function profileFindings(ProspectReport $report): array
    {
        $snapshot = (array) $report->business_snapshot;
        $available = $this->groupedAttributes((array) data_get($snapshot, 'available_attributes', []));
        $unavailable = (array) data_get($snapshot, 'unavailable_attributes', []);

        return [
            'primary_category' => filled($snapshot['category'] ?? null) ? (string) $snapshot['category'] : null,
            'additional_categories' => array_values(array_filter(
                array_map('strval', (array) ($snapshot['additional_categories'] ?? [])),
            )),
            'services' => $this->serviceRows((array) ($snapshot['services'] ?? [])),
            'attributes' => $available,
            'accessibility' => $this->accessibility($available, $unavailable),
            'total_photos' => is_numeric($snapshot['total_photos'] ?? null) ? (int) $snapshot['total_photos'] : null,
            'is_claimed' => $snapshot['is_claimed'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function reviewsActivity(ProspectReport $report): array
    {
        $activity = (array) data_get($report->business_snapshot, 'reviews_activity', []);

        return [
            'observed' => (bool) ($activity['observed'] ?? false),
            'sampled_count' => (int) ($activity['sampled_count'] ?? 0),
            'latest_review_age_days' => $activity['latest_review_age_days'] ?? null,
            'reviews_last_90_days' => (int) ($activity['reviews_last_90_days'] ?? 0),
            'observed_owner_replies' => (int) ($activity['observed_owner_replies'] ?? 0),
            'reply_rate_percent' => $activity['reply_rate_percent'] ?? null,
            'average_reply_delay_days' => $activity['average_reply_delay_days'] ?? null,
            'unanswered_count' => (int) ($activity['unanswered_count'] ?? 0),
            'recent' => (array) ($activity['recent'] ?? []),
            'limitations' => (array) ($activity['limitations'] ?? []),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function postActivity(ProspectReport $report): array
    {
        $activity = (array) data_get($report->business_snapshot, 'post_activity', []);

        return [
            'observed' => (bool) ($activity['observed'] ?? false),
            'sampled_count' => (int) ($activity['sampled_count'] ?? 0),
            'latest_post_age_days' => $activity['latest_post_age_days'] ?? null,
            'recent' => (array) ($activity['recent'] ?? []),
            'limitations' => (array) ($activity['limitations'] ?? []),
            'total_photos' => is_numeric(data_get($report->business_snapshot, 'total_photos')) ? (int) data_get($report->business_snapshot, 'total_photos') : null,
        ];
    }

    /**
     * Honest AI-search-visibility statement. Greplio's current scope is Google
     * Business Profile, so this section reports what is and is not measured.
     *
     * @return array<string, mixed>
     */
    public function aiSearchVisibility(ProspectReport $report): array
    {
        $enabled = (bool) config('services.prospect_intelligence.ai_visibility_enabled', false);

        return [
            'enabled' => $enabled,
            'observations' => $enabled ? (array) data_get($report->business_snapshot, 'ai_search_visibility', []) : [],
            'statement' => $enabled
                ? 'AI search visibility observations are available for this report.'
                : 'Greplio currently measures visibility on Google Maps and Google Search. AI assistants (such as ChatGPT or Gemini) are not part of the current Google-first scope, so AI search visibility is not yet measured or claimed.',
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function growthPlan(ProspectReport $report): array
    {
        return array_values(array_filter(
            array_map(
                fn ($week): array => is_array($week) ? [
                    'week' => (int) ($week['week'] ?? 0),
                    'title' => (string) ($week['title'] ?? ''),
                    'detail' => (string) ($week['detail'] ?? ''),
                    'owner' => (string) ($week['owner'] ?? ''),
                    'benefit' => (string) ($week['benefit'] ?? ''),
                    'requires' => (string) ($week['requires'] ?? ''),
                ] : [],
                (array) ($report->management_plan ?? []),
            ),
            fn (array $week): bool => $week !== [] && filled($week['title']),
        ));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<int, array{group: string, values: array<int, string>}>
     */
    private function groupedAttributes(array $attributes): array
    {
        $groups = [];

        foreach ($attributes as $group => $values) {
            if (! is_array($values) && ! is_string($values)) {
                continue;
            }

            $list = is_array($values) ? $values : [$values];
            $list = array_values(array_filter(array_map('strval', $list), fn (string $value): bool => trim($value) !== ''));

            if ($list !== []) {
                $groups[] = ['group' => (string) $group, 'values' => $list];
            }
        }

        return $groups;
    }

    /**
     * @param  array<int, array<string, mixed>>  $services
     * @return array<int, array<string, mixed>>
     */
    private function serviceRows(array $services): array
    {
        return array_values(array_filter(array_map(
            fn ($service): array => is_array($service) ? [
                'name' => (string) ($service['title'] ?? $service['name'] ?? ''),
                'description' => filled($service['snippet'] ?? $service['description'] ?? null)
                    ? (string) ($service['snippet'] ?? $service['description'])
                    : null,
                'price' => filled($service['price'] ?? null) ? (string) $service['price'] : null,
            ] : ['name' => (string) $service, 'description' => null, 'price' => null],
            $services,
        ), fn (array $service): bool => filled($service['name'])));
    }

    /**
     * @param  array<int, array{group: string, values: array<int, string>}>  $available
     * @param  array<string, mixed>  $unavailable
     * @return array<string, mixed>
     */
    private function accessibility(array $available, array $unavailable): array
    {
        $group = collect($available)->first(fn (array $item): bool => strtolower((string) $item['group']) === 'accessibility');
        $values = $group['values'] ?? [];
        $unavailableValues = is_array($unavailable['accessibility'] ?? null)
            ? array_values(array_map('strval', (array) $unavailable['accessibility']))
            : [];

        return [
            'available' => $values,
            'unavailable' => $unavailableValues,
            'observed' => $values !== [] || $unavailableValues !== [],
        ];
    }
}
