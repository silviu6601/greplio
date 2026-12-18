<?php

use App\Models\ProspectReport;
use App\Services\Prospects\CompetitorIntelligenceService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

config()->set('profile_audit.internal_benchmark.runtime_ai_enabled', true);
config()->set('profile_audit.internal_benchmark.daily_limit_usd', 250);
config()->set('profile_audit.internal_benchmark.authorized_total_usd', 500);

$source = __DIR__.'/../package-03c2-evidence/competitor-intelligence.json';
$ids = array_values(array_filter(array_map(
    fn (array $row): int => (int) ($row['report_id'] ?? 0),
    json_decode((string) file_get_contents($source), true) ?: [],
)));

if ($ids === []) {
    fwrite(STDERR, "No source reports found at {$source}\n");

    exit(1);
}

$service = app(CompetitorIntelligenceService::class);
$rows = [];

foreach (array_unique($ids) as $id) {
    $report = ProspectReport::query()->findOrFail($id);
    $business = (array) $report->business_snapshot;
    $language = (string) data_get($report->search_demand, 'language', 'en');
    $locationName = (string) ($report->search?->city ?? 'Chicago');
    $providerCost = 0.0;
    $intelligence = $service->analyze(
        $report,
        $business,
        (array) $report->competitor_comparison,
        (array) $report->search_visibility,
        (array) $report->search_demand,
        (array) $report->service_inventory,
        $language,
        $locationName,
        'competitor-intelligence:'.$report->uuid,
        true,
        $providerCost,
    );
    $report->forceFill([
        'competitor_intelligence' => $intelligence,
        'actual_provider_cost_usd' => (float) $report->actual_provider_cost_usd + $providerCost,
    ])->save();
    $rows[] = [
        'report_id' => $id,
        'business' => $report->business_name,
        'mode' => (string) ($intelligence['mode'] ?? 'unknown'),
        'provider_cost' => round($providerCost, 6),
        'direct' => count((array) ($intelligence['direct'] ?? [])),
        'service_specific' => count((array) ($intelligence['service_specific'] ?? [])),
        'search_result' => count((array) ($intelligence['search_result'] ?? [])),
        'internal' => count((array) ($intelligence['internal'] ?? [])),
        'co_located' => count((array) ($intelligence['co_located'] ?? [])),
        'branches' => count((array) ($intelligence['branches'] ?? [])),
        'gaps' => count((array) ($intelligence['gaps'] ?? [])),
    ];
    echo "refined {$id} {$report->business_name} ({$intelligence['mode']})\n";
}

file_put_contents(
    __DIR__.'/refine-map.json',
    json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
);

echo 'refined '.count($rows)." reports\n";
