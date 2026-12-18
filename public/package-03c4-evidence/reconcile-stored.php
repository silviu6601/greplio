<?php

use App\Models\ProspectReport;
use App\Services\Prospects\CompetitorIntelligenceService;
use App\Services\Prospects\LocalVisibilityService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$reportIds = [632, 633, 634, 635, 636, 637, 638, 639, 640, 641, 642, 643, 644, 645, 646, 647, 648, 548, 546, 549, 551, 458];
$service = app(CompetitorIntelligenceService::class);
$visibility = app(LocalVisibilityService::class);

foreach ($reportIds as $id) {
    $report = ProspectReport::query()->findOrFail($id);
    $offerings = collect((array) ($visibility->offeringRanking($report)['offerings'] ?? []))->pluck('offering')->all();
    $reconciled = $service->reconcileIntelligence(
        (array) $report->competitor_intelligence,
        $offerings,
        (string) $report->business_name,
    );
    $report->forceFill(['competitor_intelligence' => $reconciled])->save();

    echo $report->id."\t".$report->business_name."\tD=".count($reconciled['direct']).' S='.count($reconciled['service_specific']).' SR='.count($reconciled['search_result'])."\n";
}

echo "reconciled stored intelligence\n";
