<?php

namespace App\Services\ContinuousIntelligence;

use App\Models\ProspectReport;
use App\Services\BusinessTwin\BusinessIntelligenceContext;
use App\Services\GrowthReport\KeywordDiscovery;
use App\Services\ProfileOptimization\SimulatedExecutionGuard;
use App\Services\Prospects\ProspectSettingsService;
use Throwable;

/**
 * New searches between report builds, from evidence already held and, when AI is on, the existing
 * keyword discovery prompt. A discovered search has no demand figure until it is measured.
 */
class SearchDiscovery
{
    public function __construct(
        private readonly KeywordDiscovery $keywords,
        private readonly ProspectSettingsService $settings,
        private readonly SearchQuality $quality,
        private readonly SimulatedExecutionGuard $deployment,
        private readonly KeywordNormalizer $normalizer,
        private readonly KeywordSeedDiscovery $seedDiscovery,
        private readonly KeywordRelevanceService $relevance,
        private readonly ApiKeywordDiscovery $apiDiscovery,
    ) {}

    /**
     * @param  array<string, mixed>  $observation
     * @return array<string, mixed> the observation with `discovered` brought up to date
     */
    public function update(ProspectReport $report, array $observation): array
    {
        $pool = (array) ($observation['search_pool'] ?? []);
        // Searches Google itself observed for this connected business join the pool with their source.
        foreach ((array) ($observation['google_terms'] ?? []) as $term) {
            $keyword = is_array($term)
                ? (string) ($term['searchKeyword'] ?? $term['keyword'] ?? $term['query'] ?? $term['value'] ?? '')
                : (string) $term;
            $keyword = trim($keyword);
            if ($keyword !== '') {
                $pool[] = ['keyword' => mb_strtolower($keyword), 'volume' => null, 'confirmed' => false, 'source' => 'google_terms'];
            }
        }

        // Evidence the owner or Google confirmed joins the pool without AI, and
        // actual competitor evidence joins it as unconfirmed ideas to research.
        foreach ($this->seedDiscovery->seeds($observation) as $seed) {
            if (in_array($seed['source'], ['primary_category', 'listed_service', 'owner_confirmed', 'competitor_category', 'competitor_service', 'competitor_website'], true)) {
                $pool[] = ['keyword' => $seed['keyword'], 'volume' => null, 'confirmed' => $seed['confirmed'], 'source' => $seed['source']];
            }
        }

        // Provider-first recurring discovery. The existing paid switch gates it,
        // so a schedule alone can never spend; each result keeps its source.
        if ($this->apiDiscoveryDue($observation)) {
            try {
                $answer = $this->apiDiscovery->discover($observation, 'intelligence:'.$report->uuid.':api-discovery');
                foreach ($answer['rows'] as $row) {
                    $pool[] = ['keyword' => $row['keyword'], 'volume' => $row['volume'] ?? null, 'confirmed' => false, 'source' => $row['source']];
                }
                $observation['api_discovery_status'] = $answer['status'];
                $observation['api_discovery_succeeded'] = $answer['succeeded'];
                if ($answer['status'] === 'completed') {
                    $observation['api_discovery_at'] = now()->toIso8601String();
                    $observation['api_discovery_fingerprint'] = $observation['context_fingerprint'] ?? null;
                }
            } catch (Throwable $exception) {
                // Discovery from held evidence still works; the provider is tried again next time.
                report($exception);
            }
        }

        if ($this->aiDue($observation)) {
            try {
                foreach ($this->keywords->propose($this->context($observation), $report->uuid) as $row) {
                    // AI may name the business type, but it can never confirm a service.
                    $confirmed = $this->relevance->isBusinessTypeTerm((string) $row['keyword'], $observation)
                        && (bool) ($row['confirmed'] ?? false);
                    $pool[] = ['keyword' => $row['keyword'], 'volume' => null, 'confirmed' => $confirmed, 'source' => 'ai'];
                }
                $observation['ai_discovery_at'] = now()->toIso8601String();
                $observation['discovery_fingerprint'] = $observation['context_fingerprint'] ?? null;
            } catch (Throwable $exception) {
                // Discovery from held evidence still works; the model is asked again at the next check.
                report($exception);
            }
        }

        $observation['rejected'] = $this->rejected($observation, $pool);
        $observation['discovered'] = $this->merge($observation, $pool);

        return $observation;
    }

    /**
     * @param  array<string, mixed>  $observation
     * @param  array<int, array<string, mixed>>  $pool
     * @return array<int, array<string, mixed>>
     */
    public function merge(array $observation, array $pool): array
    {
        $language = (string) ($observation['language'] ?? 'en');
        $key = fn (string $keyword): string => $this->normalizer->variantKey(
            $keyword,
            $language,
            [$observation['city'] ?? ''],
        );
        $known = array_flip(array_map($key, array_column($observation['demand'], 'keyword')));
        $kept = [];

        foreach ((array) ($observation['discovered'] ?? []) as $row) {
            $kept[$key($row['keyword'])] = $row;
        }

        foreach ($pool as $row) {
            $k = $key((string) $row['keyword']);
            $source = (string) ($row['source'] ?? '');
            $heldSource = (string) ($kept[$k]['source'] ?? '');
            // First-party and owner-confirmed evidence replaces a legacy/AI suggestion for the
            // same phrase; the observed source wins without re-asking the owner.
            $preferObserved = isset($kept[$k]) && in_array($heldSource, ['legacy_ai', 'ai'], true)
                && in_array($source, ['google_terms', 'listed_service', 'owner_confirmed'], true);
            // AI and website ideas are only kept when they share the business's
            // own vocabulary; provider-suggested terms stay as unconfirmed ideas.
            $state = $this->relevance->state((string) $row['keyword'], $observation, $source);
            if ($k === '' || isset($known[$k]) || (isset($kept[$k]) && ! $preferObserved)
                || $this->namesACompetitor($row['keyword'], $observation)
                || ($source !== 'evidence' && $state === KeywordRelevanceService::IRRELEVANT)) {
                continue;
            }
            $kept[$k] = ['keyword' => mb_strtolower((string) $row['keyword']), 'volume' => $row['volume'] ?? null,
                'confirmed' => (bool) ($row['confirmed'] ?? false), 'source' => $source, 'first_seen' => now()->toIso8601String()];
        }

        // The oldest leave first, so discovery never stops.
        return array_slice($this->classified(array_values($kept), $observation), -config('continuous_intelligence.limits.discovered'));
    }

    /** @return array<int, string> Ideas set aside as irrelevant, kept so the decision can be seen. */
    private function rejected(array $observation, array $pool): array
    {
        $keywords = array_map(fn (array $row): string => mb_strtolower((string) $row['keyword']), [...(array) ($observation['discovered'] ?? []), ...$pool]);
        $found = array_filter($keywords, fn (string $k): bool => $this->quality->of($k, $observation) === SearchQuality::REJECTED);

        return array_slice(array_values(array_unique([...(array) ($observation['rejected'] ?? []), ...$found])), -config('continuous_intelligence.limits.discovered'));
    }

    /** Re-reads what is already held, without looking for anything new. */
    public function classify(array $observation): array
    {
        $observation['discovered'] = $this->classified((array) ($observation['discovered'] ?? []), $observation);

        return $observation;
    }

    private function classified(array $rows, array $observation): array
    {
        // Measured demand settles whether a phrase is searched, never whose customers are
        // searching. Information, contact and navigation wording stays rejected even with volume.
        $rows = array_map(function (array $row) use ($observation): array {
            $quality = $this->quality->of((string) $row['keyword'], $observation);
            if ($quality !== SearchQuality::REJECTED && ($row['volume'] ?? 0) > 0 && $this->quality->ambiguity((string) $row['keyword'], $observation) === null) {
                $quality = SearchQuality::CREDIBLE;
            }

            return [...$row, 'quality' => $quality];
        }, $rows);
        // AI/legacy suggestions in a secondary language are research material, not primary
        // measurement targets. A first-party observed search keeps its source and stays.
        $rows = array_map(function (array $row) use ($observation): array {
            // Only evidence the owner or Google itself confirmed can say the business offers
            // this work. Historical rows often kept `confirmed` from an older classification,
            // so the flag is always re-derived from the source here.
            $row['confirmed'] = in_array($row['source'] ?? null, ['primary_category', 'listed_service', 'owner_confirmed'], true);
            if (in_array($row['source'] ?? null, ['ai', 'legacy_ai'], true) && $this->languageUncertain((string) $row['keyword'], $observation)) {
                $row['quality'] = SearchQuality::UNCERTAIN;
            }

            return $row;
        }, $rows);

        // A search for work the owner said they do not do is never one to chase.
        $declined = (array) ($observation['owner']['declined_services'] ?? []);

        return array_values(array_filter($rows, fn (array $row): bool => $row['quality'] !== SearchQuality::REJECTED
            && ! app(BusinessIntelligenceContext::class)->mentionsAny((string) $row['keyword'], $declined)));
    }

    private function languageUncertain(string $keyword, array $observation): bool
    {
        if (mb_strtolower((string) ($observation['language'] ?? 'en')) !== 'ro') {
            return false;
        }
        $folded = app(KeywordNormalizer::class)->fold($keyword);
        if (preg_match('/[ăâîșț]/u', $folded) === 1) {
            return false;
        }

        return preg_match('/\b(cabinet|stomatolog|clinica|dentar|dentara|medic|programare|programari|preturi|pret|tratament|urgenta|urgente|implant|detartraj)\b/u', $folded) !== 1;
    }

    /** A rival's trading name is not a search this business should chase. */
    private function namesACompetitor(string $keyword, array $observation): bool
    {
        $trade = preg_split('/\W+/u', mb_strtolower(implode(' ', $observation['business']['categories']).' services repair shop near'), -1, PREG_SPLIT_NO_EMPTY);
        $keyword = ' '.mb_strtolower($keyword).' ';

        foreach ($observation['ranking'] as $scan) {
            foreach ($scan['competitors'] as $competitor) {
                $lead = array_slice(preg_split('/\W+/u', mb_strtolower((string) $competitor['name']), -1, PREG_SPLIT_NO_EMPTY), 0, 2);
                if (count($lead) === 2 && array_diff($lead, $trade) !== [] && str_contains($keyword, ' '.implode(' ', $lead).' ')) {
                    return true;
                }
            }
        }

        return false;
    }

    private function aiDue(array $observation): bool
    {
        $last = $observation['ai_discovery_at'] ?? null;
        // The same business context never pays for a second discovery run inside its freshness window.
        $contextChanged = ($observation['discovery_fingerprint'] ?? null) !== ($observation['context_fingerprint'] ?? null);

        // Outside development only an approved discovery prompt runs.
        return config('continuous_intelligence.ai_enabled') && $this->settings->aiEnabled()
            && ($this->deployment->isDevelopmentDeployment() || $this->keywords->approved())
            && ($last === null || $contextChanged || now()->subDays((int) config('continuous_intelligence.freshness_days.discovery'))->toIso8601String() > $last);
    }

    private function apiDiscoveryDue(array $observation): bool
    {
        if (! config('continuous_intelligence.paid_refresh_enabled')) {
            return false;
        }
        $last = $observation['api_discovery_at'] ?? null;
        $contextChanged = ($observation['api_discovery_fingerprint'] ?? null) !== ($observation['context_fingerprint'] ?? null);

        return $last === null || $contextChanged
            || now()->subDays((int) config('continuous_intelligence.freshness_days.discovery'))->toIso8601String() > $last;
    }

    /** @return array<string, mixed> */
    private function context(array $observation): array
    {
        return [
            'business' => ['name' => $observation['business']['name'], 'categories' => $observation['business']['categories'], 'city' => $observation['city']],
            'services_listed' => $observation['listed_services'],
            'website_services' => array_column($observation['website_services'], 'name'),
            'searches_already_tracked' => array_column($observation['demand'], 'keyword'),
            'review_topics' => $observation['review_topics'] ?? [],
            'offered_services' => (array) ($observation['owner']['offered_services'] ?? []),
            'declined_services' => (array) ($observation['owner']['declined_services'] ?? []),
            'objectives' => (array) ($observation['owner']['objectives'] ?? []),
            'operational_constraints' => (array) ($observation['owner']['operational_constraints'] ?? []),
        ];
    }
}
