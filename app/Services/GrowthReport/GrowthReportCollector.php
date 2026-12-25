<?php

namespace App\Services\GrowthReport;

use App\Models\ProspectReport;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessment;
use App\Services\ProfileOptimization\Score\Assessment\SearchDemand;
use App\Services\ProfileOptimization\Score\Assessment\ServiceExtraction;
use App\Services\ProfileOptimization\Score\ProfileScoreEvidence;
use App\Services\Prospects\GeographicRankingScanService;
use App\Services\Prospects\KeywordIntelligenceService;
use App\Services\Prospects\ProspectBudgetService;
use App\Services\Prospects\SearchIntelligenceService;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

/**
 * Gathers the public evidence of one report. Each step is saved when it succeeds, so a retry
 * buys nothing twice. A source that fails is left out and later reads as not verified.
 */
class GrowthReportCollector
{
    public function __construct(
        private readonly GrowthReportStore $store,
        private readonly DataForSeoClient $client,
        private readonly ProspectBudgetService $budgets,
        private readonly ProfileScoreEvidence $facts,
    ) {}

    /** @return array<string, mixed> */
    public function collect(ProspectReport $report): array
    {
        $evidence = $this->store->json($report, 'evidence.json');
        $save = function (string $key, mixed $value) use (&$evidence, $report): void {
            $evidence[$key] = $value;
            $this->store->put($report, 'evidence.json', $evidence);
        };
        $business = (array) $report->business_snapshot;
        $facts = $this->facts->factsFromReport($report);
        $city = self::city((string) ($facts['address'] ?? $report->address))
            ?? throw new RuntimeException('The city could not be read from the address.');
        $internal = data_get($report->source_metadata, 'authorization_mode') === 'internal_validation';
        $identity = [$city, $report->place_id, $report->cid];

        foreach ([
            'info' => fn () => $this->client->businessInfoByIdentityLive(...$identity),
            'reviews' => fn () => $this->client->googleReviewsLive($city, $report->place_id, $report->cid, 'en', 20),
            'posts' => fn () => $this->client->googleMyBusinessUpdatesLive($city, $report->place_id, $report->cid, 'en'),
        ] as $key => $call) {
            if (! isset($evidence[$key])) {
                try {
                    $save($key, $this->buy($report, $key, 0.01, $internal, $call) + ['collected_at' => now()->toIso8601String()]);
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        }
        if (! isset($evidence['info'])) {
            throw new RuntimeException('The business listing could not be read.');
        }
        if (! isset($evidence['web'])) {
            // A reader that could not run is retried next time; the report says the site was not read.
            try {
                $save('web', $this->website($report, (string) ($facts['website'] ?? '')));
            } catch (Throwable $exception) {
                report($exception);
                $evidence['web'] = [];
            }
        }

        $vertical = app(ProfileAssessment::class)->vertical((string) $facts['category']);
        $info = (array) data_get($evidence, 'info.items.0.items.0', []);
        $advertised = array_column(app(ServiceExtraction::class)->fromWebsite((array) ($evidence['web']['pages'] ?? []), $vertical), 'name');

        if (! isset($evidence['discovery'])) {
            $save('discovery', app(KeywordDiscovery::class)->propose([
                'category' => $facts['category'], 'additional_categories' => array_values((array) ($info['additional_categories'] ?? [])),
                'listed_services' => array_values(array_filter(array_column((array) ($info['services'] ?? []), 'title'))),
                'website_services' => $advertised,
                'comparable_listings' => array_values(array_unique(array_filter(array_column((array) data_get($report->competitor_comparison, 'competitors', []), 'category')))),
            ], $report->uuid));
        }
        if (! isset($evidence['demand'])) {
            $category = mb_strtolower(trim((string) $facts['category']));
            $keywords = app(KeywordDiscovery::class)->clean(array_map(fn (string $k): array => ['keyword' => $k], [
                ...array_column(array_slice((array) data_get($report->search_demand, 'acquisition_keywords', []), 0, 12), 'keyword'),
                "{$category} near me",
                ...array_map(fn (string $s): string => mb_strtolower($s).' near me', array_slice($advertised, 0, 6)),
                ...array_column($evidence['discovery'], 'keyword'),
            ]));
            $keywords = array_column($keywords, 'keyword');
            $response = $this->buy($report, 'demand', 0.1, $internal, fn () => $this->client->keywordSearchVolumeLive($keywords, $city, 'United States', 'en'));
            $save('demand', ['source' => 'Google Ads keyword volume', 'collected_at' => now()->toIso8601String(), 'city' => $city, 'country' => 'United States', 'language' => 'en',
                'location_code' => $this->client->resolveAdsLocationCode($city), 'requested' => $keywords, 'items' => $response['items']]);
        }
        if (! isset($evidence['intent'])) {
            $rows = array_map(fn (array $i): array => ['keyword' => $i['keyword'], 'search_volume_local' => $i['search_volume'] ?? null], $evidence['demand']['items']);
            $result = app(KeywordIntelligenceService::class)->reclassify(['acquisition_keywords' => $rows], $business, $city, 'United States', 'en');
            $save('intent', $result['groups'] ?? $result);
        }
        $this->scan($report, $evidence, $facts, $info, $advertised, $vertical, $internal, $save);
        // Places that could not be checked are not places where the business is missing.
        $evidence['scans'] = array_filter($evidence['scans'] ?? [], self::measured(...));
        if ($evidence['scans'] === []) {
            throw new RuntimeException('No search could be measured on the map.');
        }

        return $evidence;
    }

    /** Measures the searches with the most demand among those a customer of this business would use. */
    private function scan(ProspectReport $report, array $evidence, array $facts, array $info, array $advertised, ?string $vertical, bool $internal, \Closure $save): void
    {
        $business = (array) $report->business_snapshot;
        $offerings = [(string) $facts['category'], ...array_map(strval(...), (array) ($info['additional_categories'] ?? [])), ...$advertised, (string) ($facts['address'] ?? '')];
        $rows = app(SearchDemand::class)->rows($evidence['demand']['items'] ?? [], $evidence['intent'], [], $offerings, $advertised, (string) $facts['category']);
        $rows = self::unconfirmed($rows, $evidence);
        $rows = array_filter($rows, fn (array $row): bool => in_array($row['group'], ['customer', 'confirm'], true) && ($row['volume'] ?? 0) > 0);
        $rows = app(SearchDemand::class)->distinct(array_values($rows), (string) $evidence['demand']['city']);
        usort($rows, fn (array $a, array $b): int => [$a['group'] === 'confirm', -$a['volume']] <=> [$b['group'] === 'confirm', -$b['volume']]);
        $keywords = self::distinctIntents($rows, (string) $facts['category'], config('growth_report.max_scans'));
        // A business with no measurable demand is still shown where it stands for its own category.
        $keywords = $keywords ?: [mb_strtolower((string) $facts['category']).' near me'];

        $lat = (float) data_get($business, 'location.latitude');
        $lng = (float) data_get($business, 'location.longitude');
        if ($lat === 0.0 && $lng === 0.0) {
            throw new RuntimeException('The listing has no map position.');
        }
        $radius = config('growth_report.scan_radius_meters.'.$vertical) ?? config('growth_report.scan_radius_meters.default');
        $context = app(SearchIntelligenceService::class)->resolveContext($business['country_code'] ?? null, null, (string) $business['address'], (string) $business['address'], $lat, $lng);
        $scans = (array) ($evidence['scans'] ?? []);
        foreach ($keywords as $keyword) {
            if (isset($scans[$keyword]) && self::measured($scans[$keyword])) {
                continue;
            }
            try {
                $scan = app(GeographicRankingScanService::class)->scan($keyword, (string) $business['address'], [$lat, $lng], $business, $context['language'], $radius,
                    internalValidation: $internal, reference: "growth-scan:{$report->uuid}:".md5($keyword.$radius), country: $context['country'], gridColumns: 10, gridRows: 10);
                // A failed measurement never replaces a better one.
                if (self::measured($scan) || ! isset($scans[$keyword])) {
                    $scans[$keyword] = $scan;
                    $save('scans', $scans);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        if ($scans === []) {
            throw new RuntimeException('No search could be measured on the map.');
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    public static function unconfirmed(array $rows, array $evidence): array
    {
        $unsure = array_column(array_filter((array) ($evidence['discovery'] ?? []), fn (array $d): bool => ! $d['confirmed']), 'keyword');
        // Delivery the listing itself announces is not waiting for confirmation.
        $published = (string) data_get($evidence, 'info.items.0.items.0.description');
        if (preg_match('/\b(we deliver|delivery)\b/i', $published) === 1) {
            $unsure = array_filter($unsure, fn (string $keyword): bool => preg_match('/deliver/i', $keyword) !== 1
                || (preg_match('/same.day/i', $keyword) === 1 && preg_match('/same.day/i', $published) !== 1));
        }

        // Job seekers, and people looking for a shipping counter, are not this business's customers.
        $rows = array_filter($rows, fn (array $row): bool => preg_match('/^shipping\b|\b(hygienist|jobs?|hiring|careers?)\b/i', $row['keyword']) !== 1);

        return array_values(array_map(fn (array $row): array => $row['group'] === 'customer' && in_array($row['keyword'], $unsure, true) ? [...$row, 'group' => 'confirm'] : $row, $rows));
    }

    /**
     * One search per intent, so that wordings of the same thing do not crowd out the business's
     * services. The general "find me one" search is measured once.
     *
     * @param  array<int, array{keyword: string}>  $rows  in order of preference
     * @return array<int, string>
     */
    public static function distinctIntents(array $rows, string $category, int $limit): array
    {
        $stems = fn (string $text): array => array_values(array_unique(array_map(
            fn (string $word): string => mb_substr($word, 0, 4),
            array_diff(preg_split('/[^\pL\pN]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY), ['near', 'me', 'nearest', 'to', 'in', 'a', 'the', 'my', 'best', 'local', 'find', 'pro', 'professional', 'service', 'services', 'work', 'company']),
        )));
        $general = $stems($category);
        $chosen = [];
        foreach ($rows as $row) {
            $words = $stems($row['keyword']);
            sort($words);
            $intent = array_diff($words, $general) === [] ? '*' : implode(' ', $words);
            $chosen[$intent] ??= $row['keyword'];
        }

        return array_slice(array_values($chosen), 0, $limit);
    }

    /** @param  array{points?: array<int, array{status?: string}>}  $scan */
    public static function measured(array $scan): bool
    {
        $points = $scan['points'] ?? [];
        $failed = count(array_filter($points, fn (array $point): bool => ($point['status'] ?? null) === 'provider_failure'));

        return $points !== [] && $failed * 20 <= count($points);
    }

    public static function city(string $address): ?string
    {
        return preg_match('/(?:^|,)\s*([^,\d][^,]*),\s*[A-Z]{2}(?:\s+\d{5}(?:-\d{4})?)?(?:,\s*(?:US|USA|United States))?\s*$/u', trim($address), $m) ? trim($m[1]) : null;
    }

    private function buy(ProspectReport $report, string $step, float $estimate, bool $internal, \Closure $call): array
    {
        $reference = "growth:{$report->uuid}:{$step}:".now()->format('YmdHis');
        $this->budgets->reserve($estimate, $reference, internalValidation: $internal);
        try {
            $response = $call();
        } catch (Throwable $exception) {
            // A failed call is charged at its estimate rather than left reserved for good.
            $this->budgets->settle($reference, $estimate);

            throw $exception;
        }
        $this->budgets->settle($reference, $response['cost_usd'] ?? $estimate);

        return $response;
    }

    /** Read-only page observations; a business without a reachable website has none. */
    private function website(ProspectReport $report, string $url): array
    {
        $user = (string) config('growth_report.browser_user');
        if ($url === '' || ($user === '' && function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            return [];
        }
        // The page being read is untrusted: no worker environment, and no root.
        $directory = (string) (config('growth_report.browser_dir') ?: base_path());
        $command = [config('growth_report.node'), $directory.'/scripts/collect-website-observations.mjs', '-', '-'];
        $environment = array_filter(['PATH='.getenv('PATH'), 'HOME=/tmp', config('growth_report.chromium') ? 'CHROMIUM='.config('growth_report.chromium') : null]);
        $identity = $user === '' ? [] : ['setpriv', '--reuid='.$user, '--regid=nogroup', '--clear-groups'];
        $result = Process::path($directory)->timeout(120)->input(json_encode([['type' => 'report', 'url' => $url]]))->run([...$identity, 'env', '-i', ...$environment, ...$command]);

        if (! $result->successful()) {
            throw new RuntimeException('The website reader failed: '.mb_substr($result->errorOutput(), 0, 400));
        }

        return (array) (json_decode($result->output(), true)['report'] ?? []);
    }
}
