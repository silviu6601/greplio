<?php

use App\Models\ProspectReport;
use App\Services\Prospects\CompetitorIntelligenceService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$established = [632, 633, 634, 635, 636, 637, 638, 639, 640, 641, 642, 643, 644, 645, 646, 647, 648];
$holdout = [548, 546, 549, 551, 458];
$reportIds = [...$established, ...$holdout];

$service = app(CompetitorIntelligenceService::class);
$rows = [];

foreach ($reportIds as $id) {
    $report = ProspectReport::query()->findOrFail($id);
    $providerCost = 0.0;
    $prior = (array) $report->competitor_intelligence;

    $output = $service->analyze(
        $report,
        (array) $report->business_snapshot,
        (array) $report->competitor_comparison,
        (array) $report->search_visibility,
        (array) $report->search_demand,
        (array) ($report->service_inventory ?? []),
        (string) data_get($report->search_visibility, 'geographic.0.language_code', 'en'),
        (string) ($report->address ?? data_get($report->business_snapshot, 'address', '')),
        'recompute-03c4:'.$report->uuid,
        false,
        $providerCost,
        false,
        $prior,
    );

    $report->forceFill(['competitor_intelligence' => $output])->save();

    $rows[] = [
        'id' => $report->id,
        'business' => $report->business_name,
        'mode' => $output['mode'],
        'prompt_version' => $output['prompt_version'] ?? null,
        'direct' => count($output['direct']),
        'service_specific' => count($output['service_specific']),
        'search_result' => count($output['search_result']),
    ];

    echo $report->id."\t".$report->business_name."\tmode={$output['mode']} v=".($output['prompt_version'] ?? '-')."\tD=".count($output['direct']).' S='.count($output['service_specific']).' SR='.count($output['search_result'])."\n";
}

file_put_contents(
    __DIR__.'/recompute-summary.json',
    json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
);

echo 'recomputed '.count($rows)." reports\n";
