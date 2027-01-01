<?php

namespace App\Services\ContinuousIntelligence;

use App\Services\BusinessManager\ServiceIdentity;
use App\Services\BusinessTwin\BusinessIntelligenceContext;
use App\Services\Prospects\GrowthOpportunityEngine as Engine;
use App\Services\Prospects\QueryTaxonomy;
use App\Services\Prospects\SearchIntelligenceService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Deterministic opportunity candidates from one observation. The Growth Opportunity Engine decides
 * eligibility, score, priority and confidence; this only states what the evidence shows.
 */
class OpportunityCandidates
{
    public function __construct(
        private readonly QueryTaxonomy $taxonomy,
        private readonly SearchQuality $quality,
        private readonly KeywordRelevanceService $relevance,
        private readonly SearchInterpretation $interpretation,
    ) {}

    /**
     * @param  array<string, mixed>  $observation
     * @return array<int, array<string, mixed>>
     */
    public function from(array $observation): array
    {
        $business = $observation['business'];

        // Growth work is never recommended for a business that may not be operating.
        if (($business['operating']['eligible'] ?? true) === false) {
            return [$this->candidate(Engine::TYPE_INCONSISTENCY, 'operating-status', 'Confirm the business is still operating', [
                'summary' => (string) ($business['operating']['note'] ?: 'Public evidence leaves the operating status unconfirmed.'),
                'why_it_matters' => 'Growth work is on hold until you confirm the business is open and taking customers.',
                'recommended_improvement' => 'Confirm the current status before anything else is prepared.',
                'owner_involvement' => 'confirmation',
                'evidence' => ['operating' => $business['operating']],
                'factors' => ['business_relevance' => 100, 'feasibility' => 90],
            ])];
        }

        // Demand that may belong to another trade supports no recommendation.
        $observation['demand'] = array_values(array_filter($observation['demand'],
            fn (array $row): bool => $this->quality->ambiguity((string) $row['keyword'], $observation) === null));

        $rows = $this->unclaimed($observation, [
            ...$this->searches($observation),
            ...$this->confirmations($observation),
            ...$this->discovered($observation),
            ...$this->comparisons($observation),
            ...$this->trust($observation),
            ...$this->unmeasured($observation),
            ...$this->trends($observation),
            ...$this->profile($observation),
        ]);
        $offered = [];

        return array_map(function (array $candidate) use (&$offered): array {
            $text = $candidate['future_action']['prepared']['text'] ?? null;

            if ($text !== null && in_array($text, $offered, true)) {
                $candidate['future_action']['prepared'] = null;
            }
            $offered[] = $text;

            return $this->truthful($candidate);
        }, $rows);
    }

    /**
     * The competitor-derived findings shown on the Competitor Intelligence screen. These are the
     * same deterministic candidates the Growth Opportunity Engine sees, so one finding never tells
     * two different stories.
     *
     * @param  array<string, mixed>  $observation
     * @return array<int, array<string, mixed>>
     */
    public function gaps(array $observation): array
    {
        $rows = [...$this->searches($observation), ...$this->comparisons($observation), ...$this->trust($observation)];

        return array_values(array_filter($rows, function (array $candidate): bool {
            if ($candidate['type'] === Engine::TYPE_UNCONFIRMED_SERVICE) {
                return in_array($candidate['evidence']['source'] ?? null, ['category', 'competitors'], true);
            }

            return in_array($candidate['type'], [
                Engine::TYPE_WEAK_VISIBILITY,
                Engine::TYPE_COMPETITOR_GAP,
                Engine::TYPE_PROFILE_IMPROVEMENT,
                Engine::TYPE_CONTENT,
            ], true);
        }));
    }

    /**
     * Nothing may present a service as offered before the owner says so: a declined one disappears,
     * and wording that names an unanswered one is held back until it is answered.
     */
    private function unclaimed(array $observation, array $candidates): array
    {
        $asked = array_column(array_filter($candidates, fn (array $c): bool => $c['type'] === Engine::TYPE_UNCONFIRMED_SERVICE && ! in_array($c['evidence']['source'] ?? null, ['category', 'competitors'], true)), 'offering');
        [$pending, $names] = $this->claims($observation, $asked);
        $kept = [];

        foreach ($candidates as $candidate) {
            if ($candidate['type'] === Engine::TYPE_UNCONFIRMED_SERVICE) {
                $kept[] = $candidate;

                continue;
            }
            $keyword = (string) data_get($candidate, 'keyword_cluster.keyword', '');
            // The owner projection also carries the other names of what they declined.
            $declined = array_values(array_unique([...($observation['declined'] ?? []), ...($observation['owner']['declined_services'] ?? [])]));
            if ($keyword !== '' && (app(BusinessIntelligenceContext::class)->mentionsAny($keyword, $declined)
                || collect($declined)->contains(fn (string $s): bool => $names($keyword, $s, false)))) {
                continue;
            }
            $blocked = [...$pending, ...$declined];
            $held = $candidate['future_action']['prepared'] ?? null;
            // Wording is held on a loose match; the owner is only sent to a question the search itself names.
            $inWording = $held === null ? [] : array_values(array_filter($blocked, fn (string $s): bool => $names($keyword.' '.$held['text'], $s, true)));
            $inSearch = $keyword === '' ? [] : array_values(array_filter($pending, fn (string $s): bool => $names($keyword, $s, false)));
            if ($inWording !== []) {
                $candidate['future_action']['prepared'] = null;
            }
            // A search asks only about the service it names; other wording asks about what it would have claimed.
            $ask = array_slice(array_values(array_unique($keyword === '' ? array_intersect($inWording, $pending) : $inSearch)), 0, 3);
            if ($ask !== []) {
                $candidate['evidence']['ask_first'] = $ask;
                // A search waiting on an answer asks only for it; "nothing for you to do" would contradict the question.
                $candidate['recommended_improvement'] = str_starts_with((string) $candidate['offering_key'], 'discovered')
                    ? 'Tell me whether you offer '.implode(', ', $ask).'. I will not check this search until you do.'
                    : rtrim($candidate['recommended_improvement'], '.').'. First tell me whether you offer '.implode(', ', $ask).'.';
            }
            $kept[] = $candidate;
        }

        return $kept;
    }

    /** @return array<int, string> Unanswered services this search names. */
    public function waitingOn(string $keyword, array $observation): array
    {
        $observation += ['listed_services' => [], 'website_services' => [], 'city' => ''];
        [$pending, $names] = $this->claims($observation, array_column($this->confirmations($observation), 'offering'));
        // A search can only wait on the service it names. Its interpretation
        // removes price, place, hours, urgency and insurance modifiers, so
        // "implant dentar Iași" and "prețuri implant dentar" wait on the same
        // "implant dentar" question, while two different treatments never do.
        $reading = $this->interpretation->interpret($keyword, $observation);
        $wanted = ServiceIdentity::canonical((string) ($reading['service'] ?? $keyword));

        return array_slice(array_values(array_filter($pending, function (string $s) use ($names, $keyword, $wanted): bool {
            return $names($keyword, $s, false) || $wanted === ServiceIdentity::canonical($s);
        })), 0, 3);
    }

    /** @return array{0: array<int, string>, 1: \Closure} Services still unanswered, and the test of whether wording names one. */
    private function claims(array $observation, array $asked): array
    {
        $listed = array_map(fn (string $s): string => ServiceIdentity::canonical($s), [...$observation['listed_services'], ...$observation['business']['categories']]);
        $answered = array_map(fn (string $s): string => ServiceIdentity::canonical($s), [...($observation['confirmed'] ?? []), ...($observation['declined'] ?? [])]);
        $pending = array_filter(array_unique([...$asked, ...array_column($observation['website_services'], 'name')]),
            fn (string $s): bool => ! in_array(ServiceIdentity::canonical($s), [...$listed, ...$answered], true));
        $pending = app(BusinessIntelligenceContext::class)->without($pending, (array) ($observation['owner']['declined_services'] ?? []));
        $common = $this->stems(implode(' ', [...$observation['business']['categories'], 'repair service installation replacement sample']));
        // A search must name the whole service; wording is held back on a looser match.
        $names = function (string $text, string $service, bool $loose) use ($common, $observation): bool {
            // Repairing, installing and replacing are different work.
            if (! $loose && ! $this->sameWork($service, $text, [...$common, ...$this->stems((string) $observation['city'])])) {
                return false;
            }
            $wanted = array_values(array_diff($this->stems($service), $common)) ?: $this->stems($service);
            $found = count(array_intersect($wanted, $this->stems($text)));

            return $wanted !== [] && $found >= ($loose ? (int) ceil(count($wanted) / 2) : count($wanted));
        };

        return [array_values($pending), $names];
    }

    private function sameWork(string $service, string $search, array $common = []): bool
    {
        $offered = $this->work($service);
        $sought = $this->work($search);

        if ($offered !== [] && $sought !== [] && array_intersect($offered, $sought) === []) {
            return false;
        }

        // "Transmission repair" is not a rebuild or a flush: an unnamed job plus other words is other work.
        $job = array_intersect($offered, ['repair', 'installation', 'replacement']);

        return $job === [] || array_intersect($job, $sought) !== []
            || array_diff($this->stems($search), $this->stems($service), $common, ['shop', 'servi', 'compa', 'local', 'place', 'cheap', 'affor']) === [];
    }

    /** @return array<int, string> Every kind of work the phrase names, installing and replacing kept apart. */
    private function work(string $text): array
    {
        $work = array_values(array_diff(array_filter([$this->taxonomy->action($text)]), ['installation', 'repair']));
        foreach (['repair' => '/\b(repair(s|ed|ing)?|fix(es|ing)?)\b/i', 'installation' => '/\b(install|new (system|unit))/i', 'replacement' => '/\breplac/i'] as $name => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                $work[] = $name;
            }
        }

        return $work;
    }

    /** Nothing asks for approval unless the thing to approve exists. */
    private function truthful(array $candidate): array
    {
        if (($candidate['future_action']['prepared'] ?? null) !== null) {
            return $candidate;
        }
        $rewrite = fn (string $text): string => strtr($text, [
            'Approve a short, factual post' => 'Publish a short, factual post about something current',
            'then approve a short update before the period starts' => 'then publish a short update before the period starts',
        ]);
        foreach (['title', 'recommended_improvement'] as $field) {
            $candidate[$field] = preg_replace_callback('/(^|[.!?] )approve (a|an|the) /i', fn (array $m): string => $m[1].'Write '.$m[2].' ', $rewrite($candidate[$field]));
        }

        return $candidate;
    }

    /** Visibility gaps and strengths for the searches that were measured on the map. */
    private function searches(array $observation): array
    {
        $rows = [];

        foreach ($observation['demand'] as $demand) {
            $keyword = $demand['keyword'];
            $scan = $observation['ranking'][$keyword] ?? null;

            // "confirm" searches are about work the owner has not confirmed; they are asked, not ranked.
            if ($scan === null || $demand['group'] !== 'customer') {
                continue;
            }

            [$found, $top3, $total] = $this->coverage($scan);

            if ($total === 0) {
                continue;
            }

            $share = $top3 / $total;
            $strong = $share >= config('continuous_intelligence.rules.strength_top3_share');
            $rival = collect($scan['competitors'] ?? [])->firstWhere(fn (array $c): bool => ($c['comparable'] ?? $c['direct'] ?? true) === true);
            $measured = "In the top three at {$top3} of {$total} points checked for \u{201C}{$keyword}\u{201D}".($found === 0 ? '; not found in the results sampled at any of them.' : '.');
            $rivalLine = $rival && $rival['top3'] > $top3
                ? " {$rival['name']} appeared in the top three at {$rival['top3']} of the same points."
                : '';

            $rows[] = $this->candidate($strong ? Engine::TYPE_STRONG_PERFORMER : Engine::TYPE_WEAK_VISIBILITY, 'search:'.$keyword, $strong
                ? "Protect your position for \u{201C}{$keyword}\u{201D}"
                : "Get found for \u{201C}{$keyword}\u{201D}", [
                    'keyword' => $keyword,
                    'volume' => $demand['volume'],
                    'summary' => $measured.($strong ? '' : $rivalLine),
                    'why_it_matters' => $demand['volume'] === null
                        ? 'This is a search your customers use. Its search volume was not measured.'
                        : number_format($demand['volume'])." monthly searches in {$observation['city']}. These are searches, not a count of customers.",
                    'recommended_improvement' => $strong
                        ? 'Keep the profile accurate and keep asking real customers for honest reviews; check this search again next month.'
                        : 'Make sure the profile, description and website clearly state this work, using only what you confirm you offer.',
                    'owner_involvement' => $strong ? 'none' : 'approval',
                    'evidence' => ['keyword' => $keyword, 'volume' => $demand['volume'], 'top3' => $top3, 'found' => $found, 'points' => $total,
                        'measured_at' => $scan['observed_at'] ?? null, 'radius_meters' => $scan['radius_meters'] ?? null, 'competitor' => $rival, 'intent' => $this->intent($keyword)],
                    'prepared' => $strong ? null : $this->preparedFor($observation, $keyword),
                    'factors' => [
                        'business_relevance' => 100,
                        'local_demand' => $this->demandScore($demand['volume']),
                        'commercial_intent' => $this->intentScore($keyword),
                        'visibility_gap' => $strong ? null : (int) round((1 - $share) * 100),
                        'feasibility' => $strong ? 50 : 80,
                    ],
                    'success_measurement' => ['Check the same search from the same points and compare the top-three count.'],
                ]);
        }

        usort($rows, fn (array $a, array $b): int => [$a['type'], -(int) $a['volume']] <=> [$b['type'], -(int) $b['volume']]);
        $limit = config('continuous_intelligence.limits.visibility');

        return [
            ...array_slice(array_values(array_filter($rows, fn (array $r): bool => $r['type'] === Engine::TYPE_WEAK_VISIBILITY)), 0, $limit),
            ...array_slice(array_values(array_filter($rows, fn (array $r): bool => $r['type'] === Engine::TYPE_STRONG_PERFORMER)), 0, $limit),
        ];
    }

    /** Services the evidence suggests but the profile does not confirm: the owner is asked first. */
    private function confirmations(array $observation): array
    {
        // A service already on the connected Google profile is not a question for the owner.
        $listed = array_map(fn (string $s): string => ServiceIdentity::canonical($s), [...$observation['listed_services'], ...($observation['owner']['configured_services'] ?? [])]);
        $categories = array_map(fn (string $s): string => ServiceIdentity::canonical($s), $observation['business']['categories']);
        $language = (string) ($observation['language'] ?? 'en');
        $rows = [];
        $alternateNames = [];

        foreach ($observation['website_services'] as $service) {
            $name = $this->serviceName((string) $service['name'], $language);
            if ($name === '' || $this->relevance->isBusinessTypeTerm($name, $observation) || $this->isGenericHeadOnly($name, $observation)) {
                continue;
            }
            $key = $this->confirmationKey($name, $observation);
            $rows[$key] ??= ['name' => $name, 'source' => 'website', 'quote' => $service['quote'] ?? null, 'url' => $service['url'] ?? null,
                'demand' => $this->related($observation, $name)];
            $alternateNames[$key][$name] = $name;
        }

        $known = $this->stems(implode(' ', [...$observation['business']['categories'], ...array_column($observation['website_services'], 'name')]));

        foreach ($observation['demand'] as $demand) {
            if ($demand['group'] !== 'confirm'
                || $this->saysNothingNew($demand['keyword'], $known)
                || $this->relevance->isBusinessTypeTerm($demand['keyword'], $observation)
                || collect($rows)->contains(fn (array $r): bool => ($r['demand']['keyword'] ?? null) === $demand['keyword'])) {
                continue;
            }

            $reading = $this->interpretation->interpret($demand['keyword'], $observation);
            // "cabinet stomatologic Iași", "… prețuri" or "… non stop" name the business type,
            // not a service the owner must confirm. Only a distinct offering is asked about.
            if ($reading['concept'] !== SearchInterpretation::SERVICE || blank($reading['service'])) {
                continue;
            }
            $name = $reading['service'];
            if ($this->isGenericHeadOnly($name, $observation)) {
                continue;
            }
            $key = $this->confirmationKey($name, $observation);
            $rows[$key] ??= ['name' => $name, 'search' => $demand['keyword'], 'source' => 'search demand', 'quote' => null, 'url' => null, 'demand' => $demand];
            $alternateNames[$key][$demand['keyword']] = $demand['keyword'];
        }

        // Searches found since the report that are not confirmed as this business's work.
        foreach ((array) ($observation['discovered'] ?? []) as $search) {
            if (! $search['confirmed'] && $this->credible($search) && ! $this->saysNothingNew($search['keyword'], $known)) {
                // Competitor categories and services are already asked through the comparison
                // findings ("Does the category … describe you?" / "Do you offer …?"); treating them
                // again as new searches would duplicate the same owner decision in two places.
                if (in_array($search['source'] ?? null, ['competitor_category', 'competitor_service'], true)) {
                    continue;
                }
                $reading = $this->interpretation->interpret($search['keyword'], $observation);
                if ($reading['concept'] !== SearchInterpretation::SERVICE || blank($reading['service'])) {
                    continue;
                }
                $name = $reading['service'];
                if ($this->isGenericHeadOnly($name, $observation)) {
                    continue;
                }
                $key = $this->confirmationKey($name, $observation);
                $rows[$key] ??= ['name' => $name, 'search' => $search['keyword'], 'source' => 'new search', 'quote' => null, 'url' => null, 'demand' => null];
                $alternateNames[$key][$search['keyword']] = $search['keyword'];
            }
        }

        $rows = array_filter($rows, fn (array $r): bool => ! in_array(ServiceIdentity::canonical($r['name']), [...$listed, ...$categories], true));
        foreach ($rows as $key => $row) {
            $names = array_values(array_diff(array_keys($alternateNames[$key] ?? []), [(string) $row['name']]));
            if ($names !== []) {
                $rows[$key]['alternate_names'] = array_slice($names, 0, 6);
            }
        }
        usort($rows, fn (array $a, array $b): int => (int) ($b['demand']['volume'] ?? 0) <=> (int) ($a['demand']['volume'] ?? 0));

        return array_map(function (array $row) use ($observation): array {
            $demand = $row['demand'];
            $label = $row['source'] === 'website' ? $row['name'] : "\u{201C}{$row['name']}\u{201D}";

            return $this->candidate(Engine::TYPE_UNCONFIRMED_SERVICE, 'service:'.$row['name'], 'Do you offer '.$label.'?', [
                'service' => $row['name'],
                'keyword' => $demand['keyword'] ?? null,
                'volume' => $demand['volume'] ?? null,
                'summary' => match ($row['source']) {
                    'website' => 'Your website mentions it. ',
                    'new search' => 'I found it as a related search. ',
                    default => isset($row['search']) && $row['search'] !== $row['name']
                        ? 'Customers search for '.$row['search'].'. '
                        : 'Customers search for it. ',
                }
                    .(($row['alternate_names'] ?? []) !== []
                        ? 'Customers also use these related wordings: '.implode(', ', $row['alternate_names']).'. '
                        : '')
                    .'It is not confirmed on the Google profile evidence.',
                'why_it_matters' => isset($demand['volume'])
                    ? number_format($demand['volume'])." monthly searches for \u{201C}{$demand['keyword']}\u{201D} in {$observation['city']}."
                    : 'No search volume was measured for this wording, so its demand is unknown.',
                'recommended_improvement' => 'Tell me whether you offer it. Nothing is added unless you say yes.',
                'owner_involvement' => 'service_confirmation',
                'evidence' => ['city' => $observation['city'], 'source' => $row['source'], 'quote' => $row['quote'], 'url' => $row['url'], 'keyword' => $demand['keyword'] ?? null, 'volume' => $demand['volume'] ?? null],
                'factors' => [
                    'business_relevance' => $row['source'] === 'website' ? 70 : 45,
                    'local_demand' => $this->demandScore($demand['volume'] ?? null),
                    'commercial_intent' => $this->intentScore($demand['keyword'] ?? $row['name']),
                    'feasibility' => 45,
                ],
                'success_measurement' => ['Once listed, measure the related search and compare over time.'],
            ]);
        }, array_slice($rows, 0, config('continuous_intelligence.limits.confirm')));
    }

    /**
     * "General dental treatments" is broad evidence, not a service the owner
     * must confirm. A generic head word followed only by the business type is
     * skipped; a head word followed by a distinct body part, procedure or
     * capability stays a real question.
     */
    private function isGenericHeadOnly(string $name, array $observation): bool
    {
        $language = mb_strtolower((string) ($observation['language'] ?? 'en'));
        $tokens = preg_split('/\s+/u', app(KeywordNormalizer::class)->fold($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($tokens === [] || array_intersect($tokens, $this->genericHeads($language)) === []) {
            return false;
        }

        $remaining = array_values(array_diff($tokens, $this->genericHeads($language)));
        if ($remaining === []) {
            return true;
        }

        $vocabulary = $this->businessVocabularyPrefixes($observation, $language);

        foreach ($remaining as $word) {
            $prefix = mb_substr($word, 0, 6);
            if (! in_array($prefix, $vocabulary, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Two wordings name one service decision only when they differ by a
     * generic head and business-type words but keep the same capability core.
     * "tratamente dentare laser" and "tratamente stomatologice laser" both
     * reduce to "laser"; named procedures and body parts keep their full name.
     */
    private function confirmationKey(string $name, array $observation): string
    {
        $language = mb_strtolower((string) ($observation['language'] ?? 'en'));
        $tokens = preg_split('/\s+/u', app(KeywordNormalizer::class)->fold($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($tokens === [] || array_intersect($tokens, $this->genericHeads($language)) === []) {
            return ServiceIdentity::canonical($name);
        }

        $core = array_values(array_filter(
            array_diff($tokens, $this->genericHeads($language)),
            fn (string $word): bool => ! in_array(mb_substr($word, 0, 6), $this->businessVocabularyPrefixes($observation, $language), true),
        ));

        return $core === [] ? ServiceIdentity::canonical($name) : 'core:'.implode(' ', $core);
    }

    /** @return array<int, string> */
    private function businessVocabularyPrefixes(array $observation, string $language): array
    {
        $canonical = (array) data_get($observation, 'business.canonical', []);
        $labels = array_values(array_unique(array_filter([
            ...(array) data_get($observation, 'business.categories', []),
            data_get($canonical, 'primary.original_label'),
            data_get($canonical, 'primary.localized_label'),
            ...array_map(fn (array $identity): ?string => $identity['original_label'] ?? $identity['localized_label'] ?? null, (array) data_get($canonical, 'additional', [])),
        ], fn (mixed $label): bool => is_string($label) && $label !== '')));
        $terms = $labels;
        foreach ($labels as $label) {
            $terms = [...$terms, ...app(SearchIntelligenceService::class)->seedTerms(['category' => $label], $language)];
        }
        $terms = array_values(array_unique(array_filter($terms, fn (mixed $term): bool => is_string($term) && $term !== '')));
        $normalizer = app(KeywordNormalizer::class);
        $vocabulary = [];
        foreach ($terms as $term) {
            foreach (preg_split('/\s+/u', $normalizer->fold($term), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                if (mb_strlen($word) >= 3) {
                    $vocabulary[] = mb_substr($word, 0, 6);
                }
            }
        }

        return array_values(array_unique($vocabulary));
    }

    /** @return array<int, string> */
    private function genericHeads(string $language): array
    {
        $heads = [
            'ro' => ['tratament', 'tratamente', 'serviciu', 'servicii', 'terapie', 'terapii', 'consiliere', 'consultatii', 'consulturi'],
            'en' => ['treatment', 'treatments', 'service', 'services', 'therapy', 'therapies', 'counselling', 'counseling', 'consultation', 'consultations'],
            'de' => ['behandlung', 'behandlungen', 'therapie', 'therapien', 'service', 'beratung', 'beratungen'],
            'es' => ['tratamiento', 'tratamientos', 'servicio', 'servicios', 'terapia', 'terapias', 'consulta', 'consultas'],
            'fr' => ['traitement', 'traitements', 'service', 'services', 'therapie', 'therapies', 'consultation', 'consultations'],
            'it' => ['trattamento', 'trattamenti', 'servizio', 'servizi', 'terapia', 'terapie', 'consulenza', 'consulenze'],
            'pt' => ['tratamento', 'tratamentos', 'servico', 'servicos', 'terapia', 'terapias', 'consulta', 'consultas'],
        ];

        return array_values(array_unique([
            ...($heads[$language] ?? $heads['en']),
            'treatment', 'treatments', 'service', 'services', 'therapy', 'therapies', 'consultation', 'consultations',
        ]));
    }

    /**
     * The canonical offering a search names, with price, proximity, city,
     * opening-hours and urgency modifiers removed. The exact search wording is
     * preserved separately in the opportunity evidence.
     */
    private function serviceName(string $search, string $language): string
    {
        $search = trim((string) $search);
        if ($search === '') {
            return '';
        }

        $patterns = [
            'ro' => ['\bpret(uri|ul)?\b', '\bpreturi\b', '\bcost(uri|ul)?\b', '\btarif(e)?\b', '\baproape\b', '\bde mine\b', '\bnon stop\b', '\b24( de ore|h)?\b', '\bprogramari\b'],
            'en' => ['\bprice(s)?\b', '\bcost(s)?\b', '\brate(s)?\b', '\bcheap\b', '\baffordable\b', '\bhow much\b', '\bnear me\b', '\bnearby\b', '\b24 hour(s)?\b', '\bopen now\b'],
            'es' => ['\bprecio(s)?\b', '\bcoste(s)?\b', '\btarifa(s)?\b', '\bbarato(s)?\b', '\bcerca\b', '\bcerca de mi\b'],
            'de' => ['\bpreis(e)?\b', '\bkosten\b', '\bgünstig\b', '\bin der nähe\b'],
            'fr' => ['\bprix\b', '\bcouts?\b', '\btarifs?\b', '\bpas cher\b', '\bprès de\b'],
            'it' => ['\bprezzo\b', '\bprezzi\b', '\bcosto\b', '\btariffe\b', '\beconomico\b', '\bvicino a\b'],
            'pt' => ['\bpreço(s)?\b', '\bcusto(s)?\b', '\btarifa(s)?\b', '\bbarato(s)?\b', '\bperto de\b'],
            'nl' => ['\bprijs\b', '\bprijzen\b', '\bkosten\b', '\bgoedkoop\b', '\bin de buurt\b'],
            'pl' => ['\bcena\b', '\bceny\b', '\bkoszt\b', '\btanio\b', '\bw pobliżu\b'],
        ];
        $language = mb_strtolower($language);
        $patterns = $patterns[$language] ?? $patterns['en'];
        $cleaned = (string) preg_replace(array_map(fn (string $p): string => '/'.$p.'/iu', $patterns), ' ', $search);
        $cleaned = trim((string) preg_replace('/\s+/u', ' ', $cleaned), " \t\n\r\0\x0B-");

        if ($cleaned === '') {
            return $search;
        }

        return $cleaned;
    }

    /** Searches found since the report: offered work is queued for measurement, the rest is asked. */
    private function discovered(array $observation): array
    {
        $rows = [];

        foreach (array_reverse((array) ($observation['discovered'] ?? [])) as $row) {
            if (count($rows) >= config('continuous_intelligence.limits.trend') + 1) {
                break;
            }
            if (! $row['confirmed'] || ! $this->credible($row) || isset($observation['ranking'][$row['keyword']])) {
                continue;
            }
            $rows[] = $this->candidate(Engine::TYPE_UNMEASURED_OFFERING, 'discovered:'.$row['keyword'], "New search to check: \u{201C}{$row['keyword']}\u{201D}", [
                'keyword' => $row['keyword'],
                'volume' => $row['volume'],
                'summary' => 'I found this search for work you already show. Your map position for it has not been measured.',
                'why_it_matters' => $row['volume'] === null ? 'Its search volume has not been measured either.' : number_format($row['volume'])." monthly searches in {$observation['city']}.",
                'recommended_improvement' => $row['volume'] === null
                    ? 'Its search demand has not been checked yet.'
                    : 'Your map position for it has not been measured yet.',
                'evidence' => ['keyword' => $row['keyword'], 'source' => $row['source'], 'first_seen' => $row['first_seen']],
                'factors' => ['business_relevance' => 80, 'local_demand' => $this->demandScore($row['volume']), 'commercial_intent' => $this->intentScore($row['keyword']), 'feasibility' => 40],
            ]);
        }

        return $rows;
    }

    /** What several comparable businesses show and this one does not. A difference, never a cause. */
    private function comparisons(array $observation): array
    {
        // Provider-observed profiles are gaps even before a ranking scan completes; only wording
        // about the top three needs measured visibility.
        $competitors = $this->comparable($observation);
        $rows = [];
        $names = fn (array $list): string => implode(' and ', array_slice(array_column($list, 'name'), 0, 2));
        $simulated = fn (array $list, string $field): bool => collect($list)->contains(fn (array $c): bool => ($c['sources'][$field]['source'] ?? null) === 'simulated');
        $gap = function (string $field, array $own) use ($competitors): array {
            $own = array_map(fn (string $s): string => ServiceIdentity::canonical($s), $own);
            $found = [];
            foreach ($competitors as $competitor) {
                foreach ((array) $competitor[$field] as $value) {
                    if (! in_array(ServiceIdentity::canonical($value), $own, true)) {
                        $found[$value][] = $competitor;
                    }
                }
            }
            $found = array_filter($found, fn (array $c): bool => count($c) >= 2);
            uasort($found, fn (array $a, array $b): int => count($b) <=> count($a));

            return $found;
        };

        foreach (['category' => ['categories', $observation['business']['categories'], 'Does the category “%s” describe your business?'],
            'competitors' => ['services', [...$observation['listed_services'], ...array_column($observation['website_services'], 'name')], 'Do you offer “%s”?']] as $source => [$field, $own, $title]) {
            foreach (array_slice($gap($field, $own), 0, config('continuous_intelligence.limits.category'), true) as $value => $who) {
                $seen = count(array_filter($who, fn (array $c): bool => array_sum((array) ($c['visibility'] ?? [])) > 0));
                $total = count($who);
                $rows[] = $this->candidate(Engine::TYPE_UNCONFIRMED_SERVICE, $source.':'.$value, sprintf($title, $value), [
                    'service' => (string) $value,
                    'summary' => $total.' comparable businesses show it'.($seen > 0 ? ', '.$seen.' of them in the top three' : '').', including '.$names($who).'. Your profile evidence does not.',
                    'why_it_matters' => 'Customers can only match you to what your profile says. This is a difference, not the cause of any ranking.',
                    'recommended_improvement' => 'Tell me whether it is true for you. Nothing is added unless you say yes.',
                    'owner_involvement' => 'service_confirmation',
                    'evidence' => ['city' => $observation['city'], 'source' => $source, 'competitors' => [], 'observed_on' => array_column($who, 'name'), 'simulated' => $simulated($who, $field)],
                    'factors' => ['business_relevance' => 55, 'commercial_intent' => 65, 'feasibility' => 45],
                ]);
            }
        }

        $ownHours = app(CompetitorProfiles::class)->hours($observation['own_hours'] ?? null);
        // One reading from a holiday week says nothing about ordinary hours.
        $readAt = $observation['profile_at'] ?? null;
        if ($ownHours !== null && $readAt !== null && ! $this->holidayPeriod(Carbon::parse($readAt))) {
            $said = mb_strtolower(implode(' ', array_column($observation['prepared']['description'], 'text')));
            foreach (array_keys(array_filter($ownHours, fn (string $h): bool => $h === 'closed')) as $day) {
                $open = array_values(array_filter($competitors, fn (array $c): bool => ($c['hours'][$day] ?? 'closed') !== 'closed'));
                if (count($open) >= 2 && ! str_contains($said, $day) && ! str_contains($said, 'seven days')) {
                    $rows[] = $this->candidate(Engine::TYPE_PROFILE_IMPROVEMENT, 'hours:'.$day, 'Check your '.ucfirst($day).' hours', [
                        'summary' => 'The listing data I read on '.Carbon::parse($readAt)->format('F j, Y').' showed no '.ucfirst($day).' hours for you. '.$names($open).' show opening hours that day.',
                        'why_it_matters' => 'If you do take customers that day, the profile is turning them away. If you do not, nothing needs to change.',
                        'recommended_improvement' => 'Correct the hours only if they are wrong.',
                        'owner_involvement' => 'approval',
                        'evidence' => ['day' => $day, 'observed_on' => array_column($open, 'name'), 'simulated' => $simulated($open, 'hours')],
                        'factors' => ['business_relevance' => 60, 'commercial_intent' => 60, 'feasibility' => 60],
                    ]);
                    break;
                }
            }
        }

        $since = now()->subDays(30)->toIso8601String();
        $posting = array_values(array_filter($competitors, fn (array $c): bool => ($c['posts']['latest_at'] ?? '') >= $since));
        if (count($posting) >= 2 && ($observation['posts_observed'] ?? false) && ($observation['own_posts'] ?? 0) === 0) {
            $rows[] = $this->candidate(Engine::TYPE_CONTENT, 'posts:competitors', 'Publish an update of your own', [
                'summary' => $names($posting).' posted in the last 30 days. I found no post on your profile.',
                'why_it_matters' => 'A recent post shows people the business is active. It is not known to change rankings.',
                'recommended_improvement' => ($observation['prepared']['posts'][0] ?? null) ? 'Approve a short, factual post.' : 'Publish a short, factual post about something current.',
                'owner_involvement' => 'approval',
                'evidence' => ['observed_on' => array_column($posting, 'name'), 'simulated' => $simulated($posting, 'posts')],
                'prepared' => $observation['prepared']['posts'][0] ?? null,
                'factors' => ['business_relevance' => 80, 'commercial_intent' => 55, 'feasibility' => 75],
            ]);
        }

        return $rows;
    }

    private function holidayPeriod(Carbon $date): bool
    {
        $thanksgiving = Carbon::parse("fourth thursday of november {$date->year}");

        return ($date->month === 12 && $date->day >= 18) || ($date->month === 1 && $date->day <= 3)
            || $date->between($thanksgiving->copy()->subDays(3), $thanksgiving->copy()->addDays(3));
    }

    /** Comparable businesses showing clearly more customer reviews in the same results. */
    private function trust(array $observation): array
    {
        $reviews = $observation['business']['reviews'];
        $rivals = collect($observation['ranking'])->flatMap(fn (array $s): array => $s['competitors'])
            ->filter(fn (array $c): bool => ($c['comparable'] ?? $c['direct'] ?? true) === true && $c['top3'] > 0 && $c['review_count'] !== null)
            ->unique('place_id');

        if ($reviews === null || $rivals->count() < 3) {
            return [];
        }

        $median = (int) $rivals->median('review_count');

        if ($median < max(config('continuous_intelligence.rules.trust_review_minimum'), $reviews * config('continuous_intelligence.rules.trust_review_ratio'))) {
            return [];
        }

        return [$this->candidate(Engine::TYPE_COMPETITOR_GAP, 'trust:reviews', 'Build up genuine customer reviews', [
            'summary' => "You have {$reviews} Google review".($reviews === 1 ? '' : 's').". The {$rivals->count()} comparable businesses seen in the top three have a median of {$median}.",
            'why_it_matters' => ucfirst($observation['business']['customers']).' compare reviews before choosing. This shows a difference, not the cause of any ranking.',
            'recommended_improvement' => 'Ask every real customer for an honest review, without incentives or filtering.',
            'owner_involvement' => 'approval',
            'evidence' => ['own_reviews' => $reviews, 'median_competitor_reviews' => $median, 'competitors' => $rivals->take(5)->values()->all()],
            'prepared' => ['title' => 'Review request message', 'text' => "Thank you for choosing {$observation['business']['name']}. If you have a minute, would you share your honest experience in a Google review? Every comment helps us improve."],
            'factors' => ['business_relevance' => 100, 'visibility_gap' => (int) round((1 - $reviews / max($median, 1)) * 100), 'commercial_intent' => 70, 'feasibility' => 75],
            'success_measurement' => ['Compare review count and rating at the next profile check.'],
        ])];
    }

    /** A search that could not be measured is a research need, never a poor ranking. */
    private function unmeasured(array $observation): array
    {
        return array_map(fn (string $keyword): array => $this->candidate(Engine::TYPE_UNMEASURED_OFFERING, 'unmeasured:'.$keyword, "Measure \u{201C}{$keyword}\u{201D}", [
            'keyword' => $keyword,
            'summary' => 'No usable map measurement is held for this search, so your position is unknown.',
            'why_it_matters' => 'Without a measurement I cannot say whether nearby customers can find you for it.',
            'recommended_improvement' => 'A new map measurement would be needed. None is scheduled.',
            'evidence' => ['keyword' => $keyword, 'measurement' => 'unavailable'],
            'factors' => ['business_relevance' => 80, 'feasibility' => 60],
        ]), array_slice($observation['unavailable'], 0, 2));
    }

    /** Demand movement and recurring season, from the monthly search history actually held. */
    private function trends(array $observation): array
    {
        $trend = [];
        $season = [];
        $seen = [];
        $asOf = Carbon::parse($observation['demand_at'] ?: $observation['observed_at']);

        foreach ($observation['demand'] as $demand) {
            if ($demand['group'] !== 'customer') {
                continue;
            }

            $months = collect($observation['history'][$demand['keyword']] ?? [])
                ->sortByDesc(fn (array $m): int => $m['year'] * 100 + $m['month'])->values();

            if ($months->count() < 12 || $months->take(12)->avg('search_volume') < config('continuous_intelligence.rules.trend_minimum_volume')) {
                continue;
            }

            // A history that does not match the headline figure would contradict it on the same page.
            $typical = $months->take(12)->avg('search_volume');
            if ($demand['volume'] !== null && ($typical > $demand['volume'] * 2 || $typical < $demand['volume'] / 2)) {
                continue;
            }

            $recent = $months->take(3)->avg('search_volume');
            if ($demand['volume'] !== null && ($recent > $demand['volume'] * 2 || $recent < $demand['volume'] / 2)) {
                continue;
            }
            $before = $months->slice(3, 3)->avg('search_volume');
            $change = $before > 0 ? ($recent - $before) / $before : 0.0;

            // "handyman service" and "handyman services" are one movement, not two.
            $same = implode(' ', $this->stems($demand['keyword']));

            if (abs($change) >= config('continuous_intelligence.rules.trend_change') && ! in_array($same, $seen, true)) {
                $seen[] = $same;
                $up = $change > 0;
                $trend[] = $this->candidate(Engine::TYPE_CONTENT, 'trend:'.$demand['keyword'], "Searches for \u{201C}{$demand['keyword']}\u{201D} are ".($up ? 'rising' : 'falling'), [
                    'keyword' => $demand['keyword'],
                    'volume' => $demand['volume'],
                    'summary' => 'The last three months averaged '.number_format($recent).' searches, against '.number_format($before).' in the three before.',
                    'why_it_matters' => $up ? 'Now is a sensible time to show this work clearly.' : 'Expect fewer of these searches; this is demand, not your ranking.',
                    'recommended_improvement' => $up ? 'Publish a short, factual update about this work once you confirm it.' : 'No action needed beyond keeping the profile accurate.',
                    'owner_involvement' => $up ? 'approval' : 'none',
                    'evidence' => ['keyword' => $demand['keyword'], 'change' => round($change, 2), 'recent_average' => (int) $recent, 'previous_average' => (int) $before],
                    'prepared' => $up ? $this->preparedFor($observation, $demand['keyword']) : null,
                    'factors' => ['business_relevance' => 100, 'local_demand' => $this->demandScore($demand['volume']), 'commercial_intent' => $this->intentScore($demand['keyword']), 'feasibility' => $up ? 70 : 20],
                ]);
            }

            // The same two months a year earlier, compared with that year's monthly average.
            $next = [$asOf->copy()->addMonthNoOverflow()->month, $asOf->copy()->addMonthsNoOverflow(2)->month];
            $ahead = $months->take(12)->whereIn('month', $next);
            $average = $months->take(12)->avg('search_volume');

            if ($ahead->count() === 2 && $ahead->avg('search_volume') >= $average * config('continuous_intelligence.rules.season_uplift')) {
                $names = collect($next)->map(fn (int $m): string => Carbon::create(2000, $m, 1)->format('F'))->implode(' and ');
                $season[] = $this->candidate(Engine::TYPE_SEASONAL, 'season:'.$demand['keyword'], "Get ready for {$names}: \u{201C}{$demand['keyword']}\u{201D}", [
                    'keyword' => $demand['keyword'],
                    'volume' => $demand['volume'],
                    'summary' => "Last year {$names} averaged ".number_format($ahead->avg('search_volume')).' searches, against a monthly average of '.number_format($average).'.',
                    'why_it_matters' => 'Demand for this search was higher at this time last year. It may or may not repeat.',
                    'recommended_improvement' => 'Confirm availability and any offer, then approve a short update before the period starts.',
                    'owner_involvement' => 'approval',
                    'evidence' => ['keyword' => $demand['keyword'], 'months' => $next, 'season_average' => (int) $ahead->avg('search_volume'), 'year_average' => (int) $average],
                    'prepared' => $this->preparedFor($observation, $demand['keyword']),
                    'factors' => ['business_relevance' => 100, 'local_demand' => $this->demandScore($demand['volume']), 'commercial_intent' => $this->intentScore($demand['keyword']), 'feasibility' => 65],
                ]);
            }
        }

        return [
            ...array_slice($trend, 0, config('continuous_intelligence.limits.trend')),
            ...array_slice($season, 0, config('continuous_intelligence.limits.seasonal')),
        ];
    }

    /** The profile improvements the retained assessment ranked highest, with the work already drafted. */
    private function profile(array $observation): array
    {
        $asksForReviews = $this->trust($observation) !== [];
        $priorities = array_filter($observation['priorities'], fn (array $p): bool => ! ($asksForReviews && str_starts_with((string) $p['improvement'], 'Ask real customers')));
        $priorities = array_filter($priorities, fn (array $p): bool => ($observation['recurring_complaints'] ?? 0) > 0
            || ! str_starts_with((string) $p['improvement'], 'Resolve recurring problems'));

        return array_map(function (array $priority) use ($observation): array {
            $area = (string) $priority['area'];
            $improvement = (string) $priority['improvement'];
            $usPostalWording = stripos($improvement, 'state') !== false && stripos($improvement, 'ZIP') !== false;
            $usLike = in_array(strtoupper((string) ($observation['country'] ?? 'United States')), ['US', 'USA', 'UNITED STATES', 'CA'], true);
            if ($area === 'address' && $usPostalWording && ! $usLike) {
                $improvement = 'Complete the street, city and postal code shown on your listing.';
            }
            $prepared = match ($area) {
                'description' => $observation['prepared']['description'][0] ?? null,
                'posts' => $observation['prepared']['posts'][0] ?? null,
                default => null,
            };

            return $this->candidate(Engine::TYPE_PROFILE_IMPROVEMENT, 'profile:'.$area, rtrim($improvement, '.'), [
                'summary' => 'Found in the profile assessment: '.$area.'.',
                'why_it_matters' => 'A complete, accurate profile helps '.$observation['business']['customers'].' decide to contact you.',
                'recommended_improvement' => match (true) {
                    // Wording that is ready only needs checking; repeating the title says nothing.
                    $prepared !== null => 'Check the wording below and approve it only if it is accurate.',
                    str_starts_with($improvement, 'Approve a short') => 'Publish a short, factual post about something current.',
                    default => $improvement,
                },
                'owner_involvement' => 'approval',
                'evidence' => ['area' => $area, 'needs' => $priority['needs'] ?? null],
                'prepared' => $prepared,
                'factors' => ['business_relevance' => 100, 'commercial_intent' => 60, 'feasibility' => 85],
            ]);
        }, array_slice(array_values($priorities), 0, config('continuous_intelligence.limits.profile')));
    }

    private function credible(array $search): bool
    {
        return ($search['quality'] ?? SearchQuality::CREDIBLE) === SearchQuality::CREDIBLE;
    }

    private function candidate(string $type, string $key, string $title, array $values): array
    {
        return [
            'type' => $type,
            'offering' => $values['service'] ?? $values['keyword'] ?? $title,
            'offering_key' => Str::limit(Str::slug($key), 120, ''),
            'keyword_cluster' => isset($values['keyword']) ? ['keyword' => $values['keyword'], 'volume' => $values['volume'] ?? null] : null,
            'volume' => $values['volume'] ?? null,
            'title' => Str::limit($title, 200),
            'summary' => $values['summary'],
            'why_it_matters' => $values['why_it_matters'],
            'recommended_improvement' => $values['recommended_improvement'],
            'owner_involvement' => $values['owner_involvement'] ?? 'none',
            'evidence' => $values['evidence'],
            'factors' => $values['factors'],
            'success_measurement' => $values['success_measurement'] ?? [],
            'future_action' => ['prepared' => $values['prepared'] ?? null],
        ];
    }

    /** @return array{0: int, 1: int, 2: int} found, top three, valid points */
    public function coverage(array $scan): array
    {
        $points = array_filter($scan['points'], fn (array $p): bool => ($p['status'] ?? null) !== 'provider_failure');

        return [
            count(array_filter($points, fn (array $p): bool => $p['position'] !== null)),
            count(array_filter($points, fn (array $p): bool => $p['position'] !== null && $p['position'] <= 3)),
            count($points),
        ];
    }

    /** Only businesses in the same trade drive comparisons; others are seen, not compared. */
    private function comparable(array $observation): array
    {
        return array_values(array_filter(
            (array) ($observation['competitors'] ?? []),
            fn (array $competitor): bool => ($competitor['comparable'] ?? true) === true,
        ));
    }

    /** Ready-to-approve text already drafted from this business's own evidence, when one fits. */
    private function preparedFor(array $observation, string $keyword): ?array
    {
        $words = array_filter(preg_split('/\W+/', mb_strtolower($keyword)), fn (string $w): bool => mb_strlen($w) > 2 && ! in_array($w, ['near', 'best', 'with', 'the', 'and', 'for'], true));

        foreach ($observation['prepared']['posts'] as $post) {
            $text = mb_strtolower($post['title'].' '.$post['text']);

            // A review reply is not a post, and sharing one word is not being about the search.
            if ($words !== [] && str_starts_with($post['title'], 'Post') && collect($words)->every(fn (string $w): bool => preg_match('/\b'.preg_quote(rtrim($w, 's'), '/').'s?\b/u', $text) === 1)) {
                return $post;
            }
        }

        return null;
    }

    /** @return array<int, string> */
    private function stems(string $text): array
    {
        $words = array_filter(preg_split('/\W+/', mb_strtolower($text)), fn (string $w): bool => mb_strlen($w) > 3 && ! in_array($w, ['near', 'with', 'best', 'fresh', 'online'], true));

        return array_values(array_unique(array_map(fn (string $w): string => mb_substr($w, 0, 5), $words)));
    }

    /** A search that only repeats the business type, or a service already being asked about. */
    private function saysNothingNew(string $keyword, array $known): bool
    {
        $stems = $this->stems($keyword);

        if ($stems === [] || array_diff($stems, $known) === []) {
            return true;
        }

        // "flowers" adds nothing for a florist.
        return count($stems) === 1 && collect($known)->contains(fn (string $k): bool => mb_substr($k, 0, 3) === mb_substr($stems[0], 0, 3));
    }

    private function related(array $observation, string $name): ?array
    {
        $words = array_filter(preg_split('/\W+/', mb_strtolower($name)), fn (string $w): bool => mb_strlen($w) > 3 && ! in_array($w, ['repair', 'repairs', 'work', 'service', 'services', 'installation'], true));
        $rows = array_filter($observation['demand'], fn (array $d): bool => $words !== [] && collect($words)->every(fn (string $w): bool => str_contains(mb_strtolower($d['keyword']), mb_substr($w, 0, 6))));

        // A shared word is not shared intent: "water heater repair" is not "water heater installation".
        $rows = array_filter($rows, fn (array $d): bool => $this->taxonomy->actionsCompatible($name, $d['keyword']));

        foreach (['repair', 'install', 'replac', 'clean', 'inspect', 'rental', 'lesson'] as $action) {
            if (str_contains(mb_strtolower($name), $action)) {
                $rows = array_filter($rows, fn (array $d): bool => str_contains(mb_strtolower($d['keyword']), $action));
            }
        }

        return collect($rows)->sortByDesc('volume')->first();
    }

    public function intent(string $keyword): string
    {
        return $this->taxonomy->action($keyword) ?? 'local service discovery';
    }

    private function demandScore(?int $volume): ?int
    {
        return $volume === null ? null : (int) min(100, round(log10(max($volume, 1)) * 25));
    }

    private function intentScore(string $keyword): int
    {
        return preg_match('/\b(near me|emergency|book|appointment|quote|repair|install|buy|order|delivery|24)\b/i', $keyword) ? 90 : 65;
    }
}
