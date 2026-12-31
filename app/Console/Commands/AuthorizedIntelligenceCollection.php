<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Models\ProviderPurchase;
use App\Services\ContinuousIntelligence\CollectionAuthorization;
use App\Services\ContinuousIntelligence\CompetitorProfiles;
use App\Services\ContinuousIntelligence\ContinuousIntelligenceService;
use App\Services\ContinuousIntelligence\ObservationBuilder;
use App\Services\ContinuousIntelligence\ObservationMerge;
use App\Services\GrowthReport\GrowthReportStore;
use App\Services\WeeklyManager\WeeklyManagerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Context;

/**
 * Runs one owner-approved paid collection through the ordinary weekly cycle. Without --execute it
 * only prints the requests and their maximum cost. The pause in the environment is never edited:
 * it is lifted inside this process, under a ledger ceiling named for this run.
 */
class AuthorizedIntelligenceCollection extends Command
{
    protected $signature = 'greplio:authorized-collection {location : Location id} {--keyword=* : Searches to measure again}
        {--competitors=3} {--name= : Name of the approved run} {--max-usd= : Approved ceiling}
        {--lift-monthly-cap : Lift the per-location monthly cap for this process (the run keeps its own --max-usd ceiling)}
        {--execute}';

    protected $description = 'Plan or run one owner-approved intelligence collection';

    public function handle(ContinuousIntelligenceService $intelligence, WeeklyManagerService $weekly, CollectionAuthorization $authorization,
        GrowthReportStore $store, ObservationBuilder $observations, CompetitorProfiles $competitors): int
    {
        $location = Location::query()->findOrFail((int) $this->argument('location'));
        $report = $intelligence->sourceReport($location);
        $name = (string) $this->option('name');
        $ceiling = (float) $this->option('max-usd');

        if ($report === null || $name === '' || $ceiling <= 0 || $ceiling > 1) {
            $this->error('A linked report, --name and a --max-usd of at most 1.00 are required.');

            return self::FAILURE;
        }

        $held = app(ObservationMerge::class)->of($location->weeklyManagerCycles()->whereNotNull('summary->intelligence')->latest('id')->limit(6)->get()
            ->map(fn ($cycle): ?array => $cycle->summary['intelligence']['observation'] ?? null)->all())
            ?? $observations->fromReport($store->json($report, 'snapshot.json'), $store->json($report, 'evidence.json'));
        $since = ProviderPurchase::query()->where('reference', 'like', $name.':%')->orderBy('id')->first()?->created_at?->toIso8601String();
        $held['competitors'] = $competitors->refresh($held);
        $authorization->grant($held['business']['place_id'], (array) $this->option('keyword'), (int) $this->option('competitors'), $since);
        $items = $authorization->items($held);
        $estimated = round(array_sum(array_column($items, 'estimated_usd')), 5);

        foreach ($items as $item) {
            $this->line(sprintf('%-20s %-45s $%.5f', $item['kind'], $item['keyword'] ?? $item['name'] ?? $held['business']['name'], $item['estimated_usd']));
        }
        $this->line(sprintf('Estimated $%.5f; approved ceiling $%.2f.', $estimated, $ceiling));

        if ($estimated > $ceiling) {
            $this->error('The estimate exceeds the approved ceiling.');

            return self::FAILURE;
        }
        if (! $this->option('execute')) {
            return self::SUCCESS;
        }

        config([
            'services.dataforseo.spending_paused' => false,
            'services.dataforseo.execution' => $name,
            'services.dataforseo.execution_cap_usd' => $ceiling,
            'continuous_intelligence.paid_refresh_enabled' => true,
            // The owner authorized the cost of this named run; its explicit ceiling still caps it.
            'continuous_intelligence.monthly_cap_per_location_usd' => $this->option('lift-monthly-cap')
                ? PHP_FLOAT_MAX
                : config('continuous_intelligence.monthly_cap_per_location_usd'),
            // A measurement taken earlier must not be handed back as the new one.
            'services.prospect_intelligence.geo_scan_cache_ttl_seconds' => 0,
        ]);
        Context::add('provider_period', $name);
        // An approved run re-measures rather than returning the last cached answer.
        Context::add('provider_fresh', true);

        try {
            $cycle = $weekly->run($location, 'manual');
        } finally {
            $authorization->revoke();
            config(['services.dataforseo.spending_paused' => true]);
        }

        $section = (array) ($cycle->summary['intelligence'] ?? []);
        $rows = ProviderPurchase::query()->where('reference', 'like', $name.':%');
        $this->line('Cycle '.$cycle->id.' status '.($section['status'] ?? 'none').' blocked '.($section['plan']['blocked'] ?? 'no'));
        $this->line('Collected: '.implode('; ', $section['collected'] ?? []));
        $this->line('Failed: '.implode('; ', $section['failures'] ?? []));
        $this->line(sprintf('Ledger rows for this run: %d, charged $%.5f.', (clone $rows)->count(), (clone $rows)->sum('cost_usd')));

        return self::SUCCESS;
    }
}
