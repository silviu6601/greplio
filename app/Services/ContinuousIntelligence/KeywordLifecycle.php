<?php

namespace App\Services\ContinuousIntelligence;

use App\Services\BusinessManager\ServiceIdentity;

/**
 * Where each search found since the report stands, from discovery to monitoring, and which of
 * them may be measured next. Derived from the observation; nothing here buys anything.
 */
class KeywordLifecycle
{
    public const DISCOVERED = 'discovered';

    public const NEEDS_CONFIRMATION = 'requires_confirmation';

    public const REJECTED = 'rejected';

    public const AWAITING_DEMAND = 'awaiting_demand';

    public const AWAITING_MAP = 'awaiting_map';

    public const MEASURED = 'measured';

    public const ATTEMPTED = 'attempted';

    public const ACTIONABLE = 'actionable';

    public const MONITORING = 'monitoring';

    public function __construct(
        private readonly SearchQuality $quality,
        private readonly SearchInterpretation $interpretation,
    ) {}

    /**
     * Searches found since the report, plus report searches the owner has since confirmed.
     *
     * @param  array<string, mixed>  $observation
     * @return array<int, array{keyword: string, state: string, reason: ?string, intent: string, volume: ?int}>
     */
    public function rows(array $observation): array
    {
        $rows = collect((array) ($observation['discovered'] ?? []))->keyBy('keyword');

        foreach ((array) ($observation['demand'] ?? []) as $demand) {
            if (($demand['group'] ?? null) === 'confirm' && ! $rows->has($demand['keyword']) && $this->answered($observation, 'confirmed', $demand['keyword'])) {
                $rows[$demand['keyword']] = ['keyword' => $demand['keyword'], 'volume' => $demand['volume'], 'confirmed' => true, 'demand_checked_at' => $demand['demand_checked_at'] ?? null];
            }
        }

        $found = $rows->values()->map(fn (array $row): array => [
            'keyword' => (string) $row['keyword'],
            ...$this->state($row, $observation),
            'intent' => $this->quality->intent((string) $row['keyword'], $observation),
            'volume' => $row['volume'] ?? null,
        ])->all();

        foreach ((array) ($observation['rejected'] ?? []) as $keyword) {
            $found[] = ['keyword' => (string) $keyword, 'state' => self::REJECTED, 'reason' => 'Not a search for a business like yours.',
                'intent' => $this->quality->intent((string) $keyword, $observation), 'volume' => null];
        }

        return $found;
    }

    /** @return array{state: string, reason: ?string} */
    public function state(array $row, array $observation): array
    {
        $keyword = (string) $row['keyword'];
        $make = fn (string $state, ?string $reason = null): array => ['state' => $state, 'reason' => $reason];

        if ($this->answered($observation, 'declined', $keyword)) {
            return $make(self::REJECTED, 'You told me you do not offer it.');
        }
        if ($doubt = $this->quality->ambiguity($keyword, $observation)) {
            return $make(self::DISCOVERED, $doubt);
        }
        if (($row['quality'] ?? SearchQuality::CREDIBLE) !== SearchQuality::CREDIBLE) {
            return $make(self::DISCOVERED, 'I am not sure customers search this way.');
        }
        if ($scan = $observation['ranking'][$keyword] ?? null) {
            $points = MeasurementState::observedPoints($scan);
            $top = count(array_filter($points, fn (array $p): bool => $p['position'] !== null && $p['position'] <= 3));

            return match (true) {
                $points === [] => $make(self::ATTEMPTED, 'The last map measurement attempt failed; I will try again.'),
                $top / count($points) >= config('continuous_intelligence.rules.strength_top3_share') => $make(self::MONITORING),
                default => $make(self::ACTIONABLE),
            };
        }
        if (($observation['business']['operating']['eligible'] ?? true) === false) {
            return $make(self::NEEDS_CONFIRMATION, 'Waiting until you confirm the business is open.');
        }
        // The primary business category is a confirmed fact, not an additional service to ask
        // about. It can be measured on Maps even while Google Ads demand is unavailable.
        if ($this->isPrimaryCategorySearch($keyword, $observation)) {
            return $make(self::AWAITING_MAP);
        }
        // A search naming this business or a known competitor is navigational, not an offering.
        if (in_array($this->interpretation->interpret($keyword, $observation)['concept'], [SearchInterpretation::OWN_BRAND, SearchInterpretation::COMPETITOR_BRAND], true)) {
            return $make(self::DISCOVERED, 'This names a business rather than a service.');
        }
        // A search that only names the known business type plus its city, neighborhood, price or
        // opening-hours qualifier stays a research candidate; it is not an unanswered service.
        if ($this->interpretation->interpret($keyword, $observation)['concept'] === SearchInterpretation::BUSINESS_TYPE) {
            return $make(self::DISCOVERED);
        }
        $reading = $this->interpretation->interpret($keyword, $observation);
        // Information, navigation and ambiguous wording stay research candidates; only a distinct
        // service reading can become an owner question or a measurement target.
        if ($reading['concept'] !== SearchInterpretation::SERVICE) {
            return $make(self::DISCOVERED, ($reading['informational'] ?? false)
                ? 'This asks for information rather than a service.'
                : 'I keep this as research because I cannot confidently read it as a service.');
        }
        // A competitor category or service is asked once, as a comparison finding on the
        // Competitor Intelligence and Growth Opportunities screens, not as a keyword question.
        if (in_array($row['source'] ?? null, ['competitor_category', 'competitor_service'], true)) {
            return $make(self::DISCOVERED);
        }
        // While a question about the work it names is open, the search is neither checked nor bought.
        if (($waiting = app(OpportunityCandidates::class)->waitingOn($keyword, $observation)) !== []) {
            return $make(self::NEEDS_CONFIRMATION, 'Tell me whether you offer '.implode(', ', $waiting).'.');
        }
        if (! ($row['confirmed'] ?? false) && ! $this->answered($observation, 'confirmed', $keyword)) {
            return $make(self::NEEDS_CONFIRMATION);
        }
        if (($row['volume'] ?? null) === null && blank($row['demand_checked_at'] ?? null)) {
            return $make(self::AWAITING_DEMAND);
        }
        if ((int) ($row['volume'] ?? 0) < (int) config('continuous_intelligence.rules.map_minimum_volume')) {
            return $make(self::MEASURED, 'Too little measured demand to be worth a map measurement.');
        }

        return $make(self::AWAITING_MAP);
    }

    /** The primary category itself, matched by its official localized or configured label. */
    private function isPrimaryCategorySearch(string $keyword, array $observation): bool
    {
        $primary = (array) data_get($observation, 'business.canonical.primary', []);
        $labels = array_values(array_filter([
            $primary['localized_label'] ?? null,
            $primary['original_label'] ?? null,
            collect((array) data_get($observation, 'business.categories', []))->first(),
        ], fn (mixed $label): bool => is_string($label) && trim($label) !== ''));
        if ($labels === []) {
            return false;
        }
        $normalizer = app(KeywordNormalizer::class);
        $folded = $normalizer->canonical($keyword);

        foreach ($labels as $label) {
            if ($folded !== '' && $folded === $normalizer->canonical((string) $label)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, string> */
    public function awaitingDemand(array $observation): array
    {
        return array_column(array_filter($this->rows($observation), fn (array $r): bool => $r['state'] === self::AWAITING_DEMAND), 'keyword');
    }

    /** @return array<int, string> Most searched first, within the number of new searches that may be tracked. */
    public function awaitingMap(array $observation): array
    {
        $rows = $this->rows($observation);
        $tracked = count(array_filter($rows, fn (array $r): bool => in_array($r['state'], [self::ACTIONABLE, self::MONITORING], true)));
        $room = max(0, (int) config('continuous_intelligence.limits.tracked_new') - $tracked);
        $waiting = collect($rows)->where('state', self::AWAITING_MAP)->sortByDesc('volume')->pluck('keyword')->all();

        return array_slice($waiting, 0, min($room, (int) config('continuous_intelligence.limits.new_measurements')));
    }

    private function answered(array $observation, string $answer, string $keyword): bool
    {
        $keyword = ServiceIdentity::canonical($keyword);

        return collect((array) ($observation[$answer] ?? []))->contains(fn (string $s): bool => ServiceIdentity::canonical($s) === $keyword);
    }
}
