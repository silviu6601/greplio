<?php

namespace App\Console\Commands;

use App\Models\ProspectReport;
use App\Models\ProviderPurchase;
use App\Services\GrowthReport\GeographicScope;
use App\Services\Prospects\GeographicRankingScanService;
use App\Services\Prospects\SearchIntelligenceService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;

class ValidateProviderGrid extends Command
{
    protected $signature = 'dataforseo:validate-grid {report : Prospect report id} {keyword} {--authorized-usd=0 : The owner-approved ceiling for this paid test, at most 0.10}';

    protected $description = 'PAID: compare queued and live map measurement on one search and prove that expanding a grid buys only the new points.';

    public function handle(GeographicRankingScanService $scanner, SearchIntelligenceService $search): int
    {
        $ceiling = (float) $this->option('authorized-usd');
        if ($ceiling <= 0 || $ceiling > 0.10) {
            $this->error('Name the approved ceiling with --authorized-usd, at most 0.10. Nothing was sent.');

            return self::FAILURE;
        }
        $report = ProspectReport::query()->findOrFail($this->argument('report'));
        $keyword = (string) $this->argument('keyword');
        $reference = 'validation:'.$report->id;
        $spent = fn (): float => (float) ProviderPurchase::query()->where('reference', $reference)->sum(DB::raw('coalesce(cost_usd, estimated_usd)'));
        if ($spent() + 0.066 > $ceiling + 0.000001) {
            $this->warn(sprintf('%.4f USD already recorded for this test; a full run could pass the ceiling.', $spent()));
        }
        $today = (float) ProviderPurchase::query()->where('created_at', '>=', now()->startOfDay())->sum(DB::raw('coalesce(cost_usd, estimated_usd)'));
        // The emergency stop stays on for every other process; only this one may buy, up to the ceiling.
        config([
            'services.dataforseo.spending_paused' => false,
            'services.dataforseo.job_cap_usd' => $ceiling,
            'services.dataforseo.daily_cap_usd' => $today + $ceiling,
            'services.dataforseo.standard_wait_seconds' => 1200,
            'services.prospect_intelligence.geo_scan_cache_ttl_seconds' => 0,
        ]);
        Context::add('provider_reference', $reference);
        Context::add('provider_business', (string) $report->place_id);

        $business = (array) $report->business_snapshot;
        $lat = (float) data_get($business, 'location.latitude');
        $lng = (float) data_get($business, 'location.longitude');
        $context = $search->resolveContext($business['country_code'] ?? null, null, (string) $business['address'], (string) $business['address'], $lat, $lng);
        $radius = GeographicScope::forSearch(GeographicScope::for((string) ($business['category'] ?? $report->category), [], (string) $report->business_name), $keyword)['radius'];

        $runs = [];
        foreach ([['standard-3x3', 'standard', 3], ['standard-5x5', 'standard', 5], ['live-5x5', 'live', 5], ['standard-5x5-repeat', 'standard', 5]] as [$name, $mode, $size]) {
            Context::add('maps_mode', $mode);
            Context::add('provider_period', 'validation-'.$mode);
            $before = ProviderPurchase::query()->where('reference', $reference)->count();
            $cost = $spent();
            $started = microtime(true);
            $scan = $scanner->scan($keyword, (string) $business['address'], [$lat, $lng], $business, $context['language'], $radius,
                internalValidation: true, reference: "grid-validation:{$report->uuid}:{$name}:".now()->format('YmdHis'), country: $context['country'], gridColumns: $size, gridRows: $size);
            $runs[$name] = [
                'seconds' => round(microtime(true) - $started, 1),
                'new_purchases' => ProviderPurchase::query()->where('reference', $reference)->count() - $before,
                'charged_usd' => round($spent() - $cost, 5),
                'failed_points' => count(array_filter($scan['points'], fn (array $p): bool => $p['status'] === 'provider_failure')),
                'positions' => array_column(array_map(fn (array $p): array => ['at' => $p['lat'].','.$p['lng'], 'position' => $p['status'] === 'provider_failure' ? 'unavailable' : $p['position']], $scan['points']), 'position', 'at'),
                'competitors' => array_column(array_slice($scan['competitors'], 0, 10), 'top_three_cells', 'name'),
            ];
            $this->line(sprintf('%s: %d new, %.4f USD, %.1f s, %d failed', $name, $runs[$name]['new_purchases'], $runs[$name]['charged_usd'], $runs[$name]['seconds'], $runs[$name]['failed_points']));
        }
        $rows = ProviderPurchase::query()->where('reference', $reference)->orderBy('id')->get();
        $path = storage_path('app/private/dataforseo-forensics/grid-validation.json');
        file_put_contents($path, json_encode([
            'at' => now()->toIso8601String(), 'report' => $report->id, 'business' => $report->business_name, 'keyword' => $keyword, 'radius_meters' => $radius, 'ceiling_usd' => $ceiling,
            'total_charged_usd' => round($spent(), 5), 'runs' => $runs,
            'ledger' => $rows->map(fn (ProviderPurchase $r): array => ['id' => $r->id, 'endpoint' => $r->endpoint, 'period' => $r->period, 'status' => $r->status, 'task_id' => $r->task_id, 'estimated_usd' => (float) $r->estimated_usd, 'cost_usd' => (float) $r->cost_usd, 'attempts' => $r->attempts, 'reuses' => $r->reuses, 'seconds_to_result' => $r->fetched_at ? (int) $r->created_at->diffInSeconds($r->fetched_at) : null])->all(),
        ], JSON_PRETTY_PRINT));
        $this->info(sprintf('Total recorded for this test: %.4f USD of %.2f.', $spent(), $ceiling));

        return self::SUCCESS;
    }
}
