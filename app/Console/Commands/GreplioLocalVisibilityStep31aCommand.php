<?php

namespace App\Console\Commands;

use App\Constants\GreplioAiTask;
use App\Dto\LocalVisibilityOrigin;
use App\Models\Location;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Tenant;
use App\Services\Greplio\LocalVisibility\LocalVisibilityIntelligenceEngine;
use App\Services\Greplio\LocalVisibility\LocalVisibilityMarketReferenceService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityMetricsService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityPlaybook;
use App\Services\Greplio\LocalVisibility\LocalVisibilityScanService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;
use ZipArchive;

/**
 * Step 31A — shadow Local Visibility vNext for every location.
 *
 * Read-only with respect to Google: it may run the existing approved local
 * visibility measurements, then asks the configured analyst model to explain
 * the deterministic metrics. Nothing here is wired into the production page.
 */
#[Signature('greplio:local-visibility:step31a
    {--tenant-id=2 : Tenant to analyse}
    {--label=greplio-local-visibility-step31a : Artifact directory name}
    {--measure : Run the existing approved local visibility measurements first}
    {--term-limit=3 : Tracked searches per location for the refresh (hard cap 5)}
    {--geo-experiment : Run the bounded multi-point experiment for one location}
    {--geo-location-id=12 : Location for the geo experiment}
    {--geo-term= : Tracked term for the geo experiment (defaults to the first active term)}
    {--refresh : Force a paid analysis even when the fingerprint is unchanged}
    {--no-ai : Skip the analyst model entirely (deterministic metrics only)}')]
#[Description('Step 31A — run the shadow all-location Local Visibility analysis and write the artifact.')]
class GreplioLocalVisibilityStep31aCommand extends Command
{
    public function handle(
        LocalVisibilityMetricsService $metrics,
        LocalVisibilityIntelligenceEngine $engine,
        LocalVisibilityPlaybook $playbook,
    ): int {
        $tenant = Tenant::query()->find((int) $this->option('tenant-id'));

        if ($tenant === null) {
            $this->error('--tenant-id must exist.');

            return self::FAILURE;
        }

        $label = (string) $this->option('label');
        $base = storage_path('app/greplio/local-visibility/'.$label);

        foreach (['current', 'measurements', 'playbook', 'prompt', 'vnext', 'analysis'] as $directory) {
            File::ensureDirectoryExists($base.'/'.$directory);
        }

        $locations = Location::query()->where('tenant_id', $tenant->id)->orderBy('id')->get();
        $run = ['provider_calls' => 0, 'provider_cost' => 0.0, 'ai_calls' => 0, 'reused' => 0, 'failures' => []];

        if ((bool) $this->option('measure')) {
            $run = array_merge($run, $this->refreshMeasurements($tenant, $locations));
        }

        $geoExperiment = (bool) $this->option('geo-experiment')
            ? $this->geoExperiment($tenant, $locations, $run)
            : null;

        $analyses = [];

        foreach ($locations as $location) {
            $locationMetrics = $metrics->forLocation($location);
            $fingerprint = $engine->fingerprint($locationMetrics);
            $entry = [
                'location' => $location,
                'metrics' => $locationMetrics,
                'fingerprint' => $fingerprint,
                'status' => 'ok',
                'payload' => null,
                'meta' => ['prompt_version' => LocalVisibilityIntelligenceEngine::PROMPT_VERSION],
                'reused' => false,
            ];

            if ((bool) $this->option('no-ai')) {
                $analyses[] = $entry;

                continue;
            }

            if (! (bool) $this->option('refresh') && $engine->storedIsCurrent($location, $fingerprint)) {
                $stored = $engine->storedFor($location);
                $entry['payload'] = $stored?->payload;
                $entry['status'] = $stored?->status ?? 'ok';
                $entry['meta'] = [
                    'prompt_version' => $stored?->prompt_version,
                    'provider' => $stored?->provider,
                    'model' => $stored?->model,
                    'input_tokens' => $stored?->input_tokens,
                    'output_tokens' => $stored?->output_tokens,
                    'latency_ms' => $stored?->latency_ms,
                ];
                $entry['reused'] = true;
                $run['reused']++;
                $analyses[] = $entry;

                continue;
            }

            $result = $engine->analyze($location, $locationMetrics, true);
            $entry['status'] = $result['status'];
            $entry['payload'] = $result['payload'];
            $entry['meta'] = $result['meta'];

            if ($result['status'] === LocalVisibilityIntelligenceEngine::STATUS_FAILED) {
                $run['failures'][] = ['location_id' => (int) $location->id, 'reason' => $result['failure_reason']];
                /* Last good analysis stays authoritative. */
                $stored = $engine->storedFor($location);
                $entry['payload'] = $stored?->payload ?? $engine->insufficientPayload($locationMetrics['data_state']);
            } elseif (($result['meta']['skipped_provider_call'] ?? false) !== true) {
                $run['ai_calls']++;
            }

            $analyses[] = $entry;
        }

        $portfolio = array_map(fn (array $entry): array => $metrics->portfolioRow($entry['metrics']) + [
            'next_step' => $entry['payload']['recommended_next_step']['title'] ?? null,
        ], $analyses);

        $this->writeArtifact($base, $tenant, $analyses, $portfolio, $geoExperiment, $playbook, $engine, $run);

        $summary = $this->summary($analyses);
        $this->line('artifact_dir: '.$base);
        $this->line('artifact_zip: '.$base.'.zip');
        $this->line('artifact_sha256: '.hash_file('sha256', $base.'.zip'));
        $this->line('provider_calls: '.$run['provider_calls'].' provider_cost_usd: '.round($run['provider_cost'], 4));
        $this->line('ai_calls: '.$run['ai_calls'].' reused: '.$run['reused'].' failures: '.count($run['failures']));
        $this->line('data_states: '.json_encode($summary['data_states']));
        $this->line('visibility_states: '.json_encode($summary['visibility_states']));

        return self::SUCCESS;
    }

    /**
     * Refresh comparable measurements through the existing approved scan for
     * every location that has grounded tracked searches available.
     *
     * @param  Collection<int, Location>  $locations
     * @return array<string, mixed>
     */
    private function refreshMeasurements(Tenant $tenant, $locations): array
    {
        $scan = app(LocalVisibilityScanService::class);
        $marketReference = app(LocalVisibilityMarketReferenceService::class);
        $limit = max(1, min(5, (int) $this->option('term-limit')));
        $calls = 0;
        $cost = 0.0;
        $results = [];

        foreach ($locations as $location) {
            foreach ([
                'near-premises' => LocalVisibilityOrigin::nearPremises(
                    (float) $location->latitude,
                    (float) $location->longitude,
                    (string) config('services.greplio.local_visibility.maps_live_zoom', '14z'),
                ),
                'market-reference' => $marketReference->resolveFor($location),
            ] as $role => $origin) {
                if ($origin === null) {
                    continue;
                }

                $before = LocationVisibilitySnapshot::query()->max('id') ?? 0;

                try {
                    $result = $scan->scan($tenant, $location, [], $limit, false, $origin);
                } catch (\Throwable $exception) {
                    $results[] = [
                        'location_id' => (int) $location->id,
                        'origin' => $role,
                        'status' => 'failed',
                        'error' => $exception->getMessage(),
                    ];

                    continue;
                }

                $created = LocationVisibilitySnapshot::query()
                    ->where('location_id', $location->id)
                    ->where('id', '>', $before)
                    ->get();

                $calls += $created->count();
                $cost += (float) $created->sum('provider_cost');
                $results[] = [
                    'location_id' => (int) $location->id,
                    'origin' => $role,
                    'status' => (string) ($result['status'] ?? 'ok'),
                    'snapshots' => $created->count(),
                    'found' => $created->where('target_found', true)->count(),
                ];
            }
        }

        return ['provider_calls' => $calls, 'provider_cost' => $cost, 'measurement_results' => $results];
    }

    /**
     * Bounded multi-point shadow experiment: the same search measured from the
     * premises plus a small set of surrounding points, compared with the
     * existing single-origin view. Never written into production config.
     *
     * @param  Collection<int, Location>  $locations
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>|null
     */
    private function geoExperiment(Tenant $tenant, $locations, array &$run): ?array
    {
        $location = $locations->firstWhere('id', (int) $this->option('geo-location-id'));

        if ($location === null) {
            return null;
        }

        $term = trim((string) $this->option('geo-term'));
        $scan = app(LocalVisibilityScanService::class);

        $points = $this->samplePoints((float) $location->latitude, (float) $location->longitude);
        $observations = [];

        foreach ($points as $name => [$latitude, $longitude]) {
            /*
             * The scan service accepts only the two production origin roles, so
             * the experiment keeps the honest coordinate role and distinguishes
             * its points with an explicit experiment label.
             */
            $origin = new LocalVisibilityOrigin(
                role: LocalVisibilityOrigin::ROLE_NEAR_PREMISES,
                type: LocalVisibilityOrigin::TYPE_COORDINATE,
                latitude: $latitude,
                longitude: $longitude,
                zoom: (string) config('services.greplio.local_visibility.maps_live_zoom', '14z'),
                label: 'geo_experiment:'.$name,
            );

            try {
                $result = $scan->scan($tenant, $location, $term === '' ? [] : [$term], 1, false, $origin);
            } catch (\Throwable $exception) {
                $observations[] = ['point' => $name, 'status' => 'failed', 'error' => $exception->getMessage()];

                continue;
            }

            $snapshot = LocationVisibilitySnapshot::query()
                ->where('location_id', $location->id)
                ->where('search_origin_label', 'geo_experiment:'.$name)
                ->latest('id')
                ->first();

            $observations[] = [
                'point' => $name,
                'latitude' => $latitude,
                'longitude' => $longitude,
                'status' => 'ok',
                'term' => $snapshot?->tracked_term_id !== null
                    ? (string) optional($snapshot->trackedTerm)->term
                    : $term,
                'target_found' => $snapshot?->target_found,
                'observed_position' => $snapshot?->target_position,
                'result_count' => $snapshot?->result_count,
                'provider_cost' => (float) ($snapshot?->provider_cost ?? 0),
            ];
        }

        $run['provider_calls'] += count($observations);
        $run['provider_cost'] += (float) array_sum(array_map(fn (array $row): float => (float) ($row['provider_cost'] ?? 0), $observations));

        $found = array_values(array_filter($observations, fn (array $row): bool => ($row['target_found'] ?? false) === true));

        return [
            'location_id' => (int) $location->id,
            'location' => (string) $location->name,
            'term' => $term !== '' ? $term : ($observations[0]['term'] ?? null),
            'points' => $observations,
            'multi_point_view' => [
                'points_measured' => count($observations),
                'points_found' => count($found),
                'best_observed_position' => $found === [] ? null : min(array_map(fn (array $row): int => (int) $row['observed_position'], $found)),
                'positions' => array_map(fn (array $row): ?int => $row['observed_position'] === null ? null : (int) $row['observed_position'], $found),
            ],
        ];
    }

    /**
     * A bounded, deterministic 5-point sample (~600 m ring + premises).
     *
     * @return array<string, array{0: float, 1: float}>
     */
    private function samplePoints(float $latitude, float $longitude): array
    {
        $delta = 0.0055; // ≈600 m

        return [
            'premises' => [$latitude, $longitude],
            'north' => [$latitude + $delta, $longitude],
            'south' => [$latitude - $delta, $longitude],
            'east' => [$latitude, $longitude + $delta],
            'west' => [$latitude, $longitude - $delta],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $analyses
     * @param  array<int, array<string, mixed>>  $portfolio
     * @param  array<string, mixed>|null  $geoExperiment
     * @param  array<string, mixed>  $run
     */
    private function writeArtifact(
        string $base,
        Tenant $tenant,
        array $analyses,
        array $portfolio,
        ?array $geoExperiment,
        LocalVisibilityPlaybook $playbook,
        LocalVisibilityIntelligenceEngine $engine,
        array $run,
    ): void {
        $metrics = app(LocalVisibilityMetricsService::class);

        File::put($base.'/current/current-system-map.md', $this->systemMap());
        File::put($base.'/current/current-ui-data-contract.md', $this->uiContract());
        File::put($base.'/current/current-location-coverage.json', $this->pretty([
            'generated_at' => now()->toIso8601String(),
            'tenant_id' => (int) $tenant->id,
            'locations' => array_map(fn (array $entry): array => Arr::except($entry['metrics'], ['searches', 'competitors']), $analyses),
        ]));

        File::put($base.'/measurements/measurements-by-location.json', $this->pretty([
            'generated_at' => now()->toIso8601String(),
            'locations' => array_map(fn (array $entry): array => [
                'location_id' => $entry['metrics']['location_id'],
                'location' => $entry['metrics']['location'],
                'data_state' => $entry['metrics']['data_state'],
                'last_measured_at' => $entry['metrics']['last_measured_at'],
                'observations' => $entry['metrics']['observations_count'],
                'found_observations' => $entry['metrics']['found_observations'],
                'top_3_observations' => $entry['metrics']['top_3_observations'],
                'top_10_observations' => $entry['metrics']['top_10_observations'],
                'near_business' => $entry['metrics']['near_business'],
                'broader_area' => $entry['metrics']['broader_area'],
                'searches' => $entry['metrics']['searches'],
            ], $analyses),
        ]));
        File::put($base.'/measurements/competitor-recurrence.json', $this->pretty([
            'generated_at' => now()->toIso8601String(),
            'locations' => array_map(fn (array $entry): array => [
                'location_id' => $entry['metrics']['location_id'],
                'location' => $entry['metrics']['location'],
                'competitors' => $entry['metrics']['competitors'],
            ], $analyses),
        ]));
        File::put($base.'/measurements/history.json', $this->pretty($this->history($analyses)));
        File::put($base.'/measurements/sampling-method-audit.md', $this->samplingAudit());

        if ($geoExperiment !== null) {
            File::put($base.'/measurements/geo-sampling-experiment.json', $this->pretty([
                'generated_at' => now()->toIso8601String(),
                'note' => 'Bounded shadow experiment. Production measurement configuration is unchanged.',
            ] + $geoExperiment));
        }

        File::put($base.'/playbook/local-visibility-playbook.json', $this->pretty($playbook->guidance() + ['hash' => $playbook->hash()]));
        File::put($base.'/playbook/source-manifest.json', $this->pretty([
            'generated_at' => now()->toIso8601String(),
            'version' => LocalVisibilityPlaybook::VERSION,
            'sources' => [
                ['authority' => 'primary', 'source' => 'Google Business Profile local ranking guidance (relevance, distance, prominence)'],
                ['authority' => 'measurement', 'source' => 'Greplio dataforseo Google Maps SERP live advanced adapter (local result window, rank_absolute)'],
                ['authority' => 'measurement', 'source' => 'Greplio two-origin sampling record (near your business, across your area)'],
            ],
        ]));

        $contract = $engine->promptForArtifact();
        File::put($base.'/prompt/role.md', "# Exact role\n\n".$engine->systemPrompt()."\n");
        File::put($base.'/prompt/prompt.txt', $engine->systemPrompt()."\n");
        File::put($base.'/prompt/output-schema.json', $this->pretty($contract['output_schema']));
        File::put($base.'/prompt/provider-routing.json', $this->pretty($contract['provider_routing']));

        File::put($base.'/vnext/raw-outputs.json', $this->pretty([
            'generated_at' => now()->toIso8601String(),
            'prompt_version' => LocalVisibilityIntelligenceEngine::PROMPT_VERSION,
            'locations' => array_map(fn (array $entry): array => [
                'location_id' => $entry['metrics']['location_id'],
                'location' => $entry['metrics']['location'],
                'status' => $entry['status'],
                'reused_previous_result' => $entry['reused'],
                'provider' => $entry['meta']['provider'] ?? null,
                'model' => $entry['meta']['model'] ?? null,
                'raw_structured_output' => $entry['payload'],
            ], $analyses),
        ]));
        File::put($base.'/vnext/parsed-intelligence.json', $this->pretty([
            'generated_at' => now()->toIso8601String(),
            'prompt_version' => LocalVisibilityIntelligenceEngine::PROMPT_VERSION,
            'portfolio' => $portfolio,
            'locations' => array_map(fn (array $entry): array => [
                'location_id' => $entry['metrics']['location_id'],
                'location' => $entry['metrics']['location'],
                'data_state' => $entry['metrics']['data_state'],
                'payload' => $entry['payload'],
            ], $analyses),
        ]));
        File::put($base.'/vnext/all-location-report.md', $this->report($analyses, $portfolio));

        File::put($base.'/analysis/measurement-truth-audit.md', $this->measurementTruthAudit($analyses, $metrics));
        File::put($base.'/analysis/causation-audit.md', $this->causationAudit($analyses));
        File::put($base.'/analysis/current-vs-vnext.md', $this->currentVsVnext($analyses));
        File::put($base.'/analysis/projected-all-location-ux-contract.md', $this->projectedContract());
        File::put($base.'/analysis/provider-cost-cadence-analysis.md', $this->costAnalysis($analyses, $run));

        File::put($base.'/run-metrics.json', $this->pretty($run + $this->summary($analyses)));
        File::put($base.'/README.md', $this->readme($run, $this->summary($analyses)));

        $secretScan = $this->secretScan(File::allFiles($base));
        File::put($base.'/secret-scan.json', $this->pretty($secretScan));
        File::put($base.'/MANIFEST.json', $this->pretty($this->manifest($base, $run)));

        $sums = [];

        foreach (File::allFiles($base) as $file) {
            if ($file->getFilename() === 'SHA256SUMS') {
                continue;
            }

            $sums[] = hash_file('sha256', $file->getPathname()).'  '.str_replace($base.'/', '', $file->getPathname());
        }

        sort($sums);
        File::put($base.'/SHA256SUMS', implode("\n", $sums)."\n");

        $zip = new ZipArchive;

        if ($zip->open($base.'.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
            foreach (File::allFiles($base) as $file) {
                $zip->addFile($file->getPathname(), basename($base).'/'.str_replace($base.'/', '', $file->getPathname()));
            }

            $zip->close();
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $analyses
     * @return array<string, mixed>
     */
    private function summary(array $analyses): array
    {
        $evidence = app(LocalVisibilityMetricsService::class);
        $dataStates = [];
        $visibilityStates = [];
        $trends = [];
        $competitors = 0;
        $tracked = 0;
        $observations = 0;
        $top3 = 0;
        $top10 = 0;

        foreach ($analyses as $entry) {
            $data = $entry['metrics']['data_state'];
            $visibility = $evidence->visibilityState($entry['metrics']);
            $dataStates[$data] = ($dataStates[$data] ?? 0) + 1;
            $visibilityStates[$visibility] = ($visibilityStates[$visibility] ?? 0) + 1;
            $trend = $evidence->trendLabel($entry['metrics']['trend']['state'] ?? '');
            $trends[$trend] = ($trends[$trend] ?? 0) + 1;
            $competitors += count($entry['payload']['competitors_to_watch'] ?? []);
            $tracked += (int) $entry['metrics']['tracked_searches'];
            $observations += (int) $entry['metrics']['observations_count'];
            $top3 += (int) $entry['metrics']['top_3_observations'];
            $top10 += (int) $entry['metrics']['top_10_observations'];
        }

        return [
            'locations_total' => count($analyses),
            'data_states' => $dataStates,
            'visibility_states' => $visibilityStates,
            'trends' => $trends,
            'tracked_searches_total' => $tracked,
            'observations_total' => $observations,
            'top_3_observations' => $top3,
            'top_10_observations' => $top10,
            'competitors_surfaced' => $competitors,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $analyses
     * @return array<int, array<string, mixed>>
     */
    private function history(array $analyses): array
    {
        return array_map(function (array $entry): array {
            $locationId = (int) $entry['metrics']['location_id'];
            $terms = LocationVisibilityTerm::query()
                ->where('location_id', $locationId)
                ->pluck('term', 'id');

            $snapshots = LocationVisibilitySnapshot::query()
                ->where('location_id', $locationId)
                ->orderBy('searched_at')
                ->get()
                ->map(fn (LocationVisibilitySnapshot $snapshot): array => [
                    'searched_at' => $snapshot->searched_at !== null
                        ? Carbon::parse((string) $snapshot->searched_at)->toIso8601String()
                        : null,
                    'term' => (string) ($terms[$snapshot->tracked_term_id] ?? ''),
                    'origin' => (string) $snapshot->search_origin_label,
                    'target_found' => (bool) $snapshot->target_found,
                    'observed_position' => $snapshot->target_position,
                    'result_count' => (int) $snapshot->result_count,
                ])
                ->all();

            return [
                'location_id' => $locationId,
                'location' => $entry['metrics']['location'],
                'snapshots' => $snapshots,
            ];
        }, $analyses);
    }

    /**
     * @param  array<int, array<string, mixed>>  $analyses
     * @param  array<int, array<string, mixed>>  $portfolio
     */
    private function report(array $analyses, array $portfolio): string
    {
        $lines = [
            '# Local Visibility vNext — all locations (shadow)',
            '',
            'Deterministic measurement owns every fact; the analyst only explains and prioritises.',
            'Prompt version '.LocalVisibilityIntelligenceEngine::PROMPT_VERSION.'.',
            '',
            '## Portfolio',
            '',
            '| Location | Visibility | Trend | Last checked | Biggest opportunity | Next step |',
            '| --- | --- | --- | --- | --- | --- |',
        ];

        foreach ($portfolio as $row) {
            $lines[] = sprintf(
                '| %s | %s | %s | %s | %s | %s |',
                $row['location'],
                $row['visibility_state'],
                $row['trend'],
                $row['last_checked'] !== null ? substr((string) $row['last_checked'], 0, 10) : 'never',
                $row['biggest_opportunity'] ?? '—',
                $row['next_step'] ?? '—',
            );
        }

        foreach ($analyses as $entry) {
            $payload = $entry['payload'] ?? [];
            $lines[] = '';
            $lines[] = '## '.$entry['metrics']['location'];
            $lines[] = '';
            $lines[] = '- Data state: '.$entry['metrics']['data_state'];
            $lines[] = '- Visibility state: '.app(LocalVisibilityMetricsService::class)->visibilityState($entry['metrics']);
            $lines[] = '- Trend: '.app(LocalVisibilityMetricsService::class)->trendLabel($entry['metrics']['trend']['state'] ?? '');
            $lines[] = '- Last checked: '.($entry['metrics']['last_measured_at'] ?? 'never');
            $lines[] = '- Headline: '.(string) ($payload['headline'] ?? '—');

            foreach ((array) ($payload['what_i_found'] ?? []) as $fact) {
                $lines[] = '  - '.(string) $fact;
            }

            $lines[] = '- What it means: '.(string) ($payload['what_it_means'] ?? '—');
            $lines[] = '- Biggest opportunity: '.(string) ($payload['biggest_opportunity'] ?? '—');

            $step = $payload['recommended_next_step'] ?? null;

            if (is_array($step)) {
                $lines[] = '- Next step: '.(string) ($step['title'] ?? '').' ('.$step['action_type'].')';
            }

            foreach ((array) ($payload['competitors_to_watch'] ?? []) as $competitor) {
                $lines[] = '  - Competitor: '.($competitor['name'] ?? '').' — seen '.($competitor['recurrence'] ?? 0).'×, best observed #'.($competitor['best_observed_position'] ?? '—');
            }
        }

        return implode("\n", $lines)."\n";
    }

    private function systemMap(): string
    {
        return "# Current Local Visibility system map\n\n"
            ."- Provider: DataForSEO Google Maps SERP live advanced (one synchronous call per tracked search per origin).\n"
            ."- Tracked searches: location_visibility_terms (grounded from verified profile categories/services, hard cap 5).\n"
            ."- Evidence: location_visibility_snapshots (append-only observation per search+origin) and location_visibility_results (the observed result window).\n"
            ."- Origins: near_premises (the business coordinate) and market_reference (provider location name/code). No geo-grid.\n"
            ."- Cadence: weekly schedule command behind services.greplio.local_visibility.enabled (currently disabled for this workspace); manual scan command per location.\n"
            ."- AI: LocalVisibilityManagerAnalysisService (single-location manager reasoning) and this Step 31A shadow analyst.\n";
    }

    private function uiContract(): string
    {
        return "# Current UI data contract (before Step 31B)\n\n"
            ."The production page renders one dense report: totals, per-location tables and, for a single location, the manager analysis.\n\n"
            ."Internal vocabulary currently exposed: near_premises, market_reference, generic_market, distinctive_name_overlap, insufficient data.\n\n"
            ."This step proposes replacing that with: visibility state (Strong / Mixed / Needs attention / Needs refresh / Not enough data), trend, biggest opportunity, next step, last checked.\n";
    }

    private function samplingAudit(): string
    {
        return "# Sampling-method audit\n\n"
            ."- Each tracked search is measured from exactly one origin at a time: the business coordinate (near your business) or a provider market reference (across your area).\n"
            ."- The provider returns a single Google Maps local result window (up to 100 results) for that keyword and origin; Greplio records the observed position inside that window.\n"
            ."- This is NOT a geo-grid: no grid, no per-point aggregation, no Local Finder ranking.\n"
            ."- Absence from the window is recorded as not found. No position is estimated.\n"
            ."- Whether a bounded multi-point sample is practical is measured by the optional Step 31A geo experiment (see measurements/geo-sampling-experiment.json).\n";
    }

    /**
     * @param  array<int, array<string, mixed>>  $analyses
     */
    private function measurementTruthAudit(array $analyses, LocalVisibilityMetricsService $metrics): string
    {
        $lines = [
            '# Measurement truth audit',
            '',
            'Deterministic classification rules (implemented in LocalVisibilityMetricsService):',
            '',
            '- NOT_ENOUGH_DATA: fewer than '.LocalVisibilityMetricsService::MIN_OBSERVATIONS_FOR_JUDGEMENT.' successful observations.',
            '- NEEDS_REFRESH: enough observations, but the newest is older than twice the refresh cadence.',
            '- NEEDS_ATTENTION: the business was found in fewer than half of the observations, or never inside the top 10.',
            '- STRONG: found in at least 70% of observations with at least one top-3 placement.',
            '- MIXED: everything else with enough data.',
            '',
            '| Location | Data state | Observations | Found | Top 3 | Top 10 | Last measured |',
            '| --- | --- | --- | --- | --- | --- | --- |',
        ];

        foreach ($analyses as $entry) {
            $m = $entry['metrics'];
            $lines[] = sprintf(
                '| %s | %s | %d | %d | %d | %d | %s |',
                $m['location'],
                $m['data_state'],
                $m['observations_count'],
                $m['found_observations'],
                $m['top_3_observations'],
                $m['top_10_observations'],
                $m['last_measured_at'] ?? 'never',
            );
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<int, array<string, mixed>>  $analyses
     */
    private function causationAudit(array $analyses): string
    {
        $lines = [
            '# Causation audit',
            '',
            'Patterns searched for in the generated text: "because", "caused", "will improve", "will rank", "guarantee", "due to Google".',
            '',
        ];

        $pattern = '/(because|caused|causes|will improve|will rank|guarantee|guaranteed|due to google)/i';
        $flagged = 0;

        foreach ($analyses as $entry) {
            $text = json_encode($entry['payload'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '';

            if (preg_match_all($pattern, $text, $matches) > 0) {
                $flagged++;
                $lines[] = '- '.$entry['metrics']['location'].': matched '.implode(', ', array_unique($matches[0]));
            }
        }

        $lines[] = '';
        $lines[] = $flagged === 0
            ? 'No causation or ranking-guarantee language found in the analysed output.'
            : $flagged.' location(s) need human review of the quoted phrases.';

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<int, array<string, mixed>>  $analyses
     */
    private function currentVsVnext(array $analyses): string
    {
        $lines = [
            '# Current vs vNext',
            '',
            'Current: one dense single-location report; raw origin concepts (near_premises / market_reference) and "insufficient data" reach the customer.',
            '',
            'vNext: an all-location portfolio contract (visibility state, trend, biggest opportunity, next step, last checked) plus a per-location summary that never exposes origin slugs.',
            '',
        ];

        foreach ($analyses as $entry) {
            $lines[] = '- '.$entry['metrics']['location'].': '.$entry['metrics']['data_state']
                .' → headline "'.(string) ($entry['payload']['headline'] ?? '—').'"';
        }

        return implode("\n", $lines)."\n";
    }

    private function projectedContract(): string
    {
        return "# Projected all-location UX contract\n\n"
            ."Portfolio row: LOCATION | VISIBILITY (Strong/Mixed/Needs attention/Needs refresh/Not enough data) | TREND (Improving/Stable/Declining/Not enough history) | BIGGEST OPPORTUNITY | NEXT STEP | LAST CHECKED. No coordinates, no origin slugs, no raw query classifications.\n\n"
            ."Location detail: VISIBILITY SUMMARY · WHAT GREPLIO FOUND (max 3) · BIGGEST OPPORTUNITY · WHAT TO DO NEXT · STRONGEST / WEAKEST SEARCHES · COMPETITORS TO WATCH · TREND · MEASUREMENT DETAILS (collapsed).\n";
    }

    /**
     * @param  array<int, array<string, mixed>>  $analyses
     * @param  array<string, mixed>  $run
     */
    private function costAnalysis(array $analyses, array $run): string
    {
        $locations = count($analyses);
        $termsPerLocation = 3;
        $origins = 2;
        $perCall = 0.002;
        $perRun = $locations * $termsPerLocation * $origins * $perCall;

        return "# Provider cost and cadence analysis\n\n"
            .'Measured price per observation in this workspace: about $'.number_format($perCall, 4)." (DataForSEO Maps live advanced, one call per search+origin).\n\n"
            .'- This run: '.$run['provider_calls'].' provider calls, $'.number_format((float) $run['provider_cost'], 4).".\n"
            ."- All-location refresh at {$termsPerLocation} searches × {$origins} origins × {$locations} locations ≈ \$".number_format($perRun, 4)." per full run.\n"
            .'- Weekly cadence ≈ $'.number_format($perRun * 4.33, 2).' per month; twice weekly ≈ $'.number_format($perRun * 8.66, 2)."\n"
            .'- A bounded 5-point geo sample per search would multiply the per-search cost by 5: all locations ≈ $'.number_format($perRun * 5, 2)." per run, so it stays an opt-in calibration, not the default cadence.\n\n"
            ."Recommended production cadence: weekly for all locations (current config default), refreshed on demand when a location's data is older than twice the cadence.\n";
    }

    /**
     * @param  array<string, mixed>  $run
     * @param  array<string, mixed>  $summary
     */
    private function readme(array $run, array $summary): string
    {
        return "# Step 31A — Local Visibility vNext (shadow)\n\n"
            ."Deterministic measurements own every fact; the configured analyst model explains and prioritises them. The production page is unchanged.\n\n"
            .'- Locations analysed: '.$summary['locations_total']."\n"
            .'- Provider calls: '.$run['provider_calls'].' ($'.number_format((float) $run['provider_cost'], 4).")\n"
            .'- AI calls: '.$run['ai_calls'].' · reused: '.$run['reused'].' · failures: '.count($run['failures'])."\n"
            .'- Data states: '.json_encode($summary['data_states'])."\n"
            .'- Visibility states: '.json_encode($summary['visibility_states'])."\n\n"
            ."Folders: current/, measurements/, playbook/, prompt/, vnext/, analysis/ plus MANIFEST.json, SHA256SUMS and secret-scan.json.\n";
    }

    /**
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    private function manifest(string $base, array $run): array
    {
        $files = [];

        foreach (File::allFiles($base) as $file) {
            $relative = str_replace($base.'/', '', $file->getPathname());

            if (in_array($relative, ['MANIFEST.json', 'SHA256SUMS'], true)) {
                continue;
            }

            $files[$relative] = ['bytes' => $file->getSize(), 'sha256' => hash_file('sha256', $file->getPathname())];
        }

        ksort($files);

        return [
            'label' => basename($base),
            'generated_at' => now()->toIso8601String(),
            'git_head' => trim((string) @shell_exec('git rev-parse HEAD')),
            'prompt_version' => LocalVisibilityIntelligenceEngine::PROMPT_VERSION,
            'playbook_version' => LocalVisibilityPlaybook::VERSION,
            'ai_task' => GreplioAiTask::LOCAL_VISIBILITY_INTELLIGENCE,
            'run' => $run,
            'files' => $files,
        ];
    }

    /**
     * @param  iterable<SplFileInfo>  $files
     * @return array{passed: bool, matches: array<int, string>}
     */
    private function secretScan(iterable $files): array
    {
        $pattern = '/(sk-[a-z0-9]{16,}|api[_-]?key\s*[:=]|authorization:\s*bearer|password\s*[:=])/i';
        $matches = [];

        foreach ($files as $file) {
            if (preg_match_all($pattern, (string) File::get($file->getPathname()), $found) > 0) {
                $matches[] = basename($file->getPathname()).': '.implode(', ', array_slice($found[0], 0, 3));
            }
        }

        return ['passed' => $matches === [], 'matches' => $matches];
    }

    private function pretty(mixed $value): string
    {
        return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
