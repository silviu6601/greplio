<?php

use App\Models\ProspectReport;
use App\Services\Prospects\LocalVisibilityService;
use App\Services\Prospects\StandaloneReportHtml;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$detailed = [632, 633, 644, 643, 648, 646];
$all = [632, 633, 634, 635, 636, 637, 638, 639, 640, 641, 642, 643, 644, 645, 646, 647, 648];
$standalone = app(StandaloneReportHtml::class);
$visibility = app(LocalVisibilityService::class);
$results = [];

foreach ($all as $id) {
    $report = ProspectReport::query()->findOrFail($id);
    $html = $standalone->render($report);
    $ci = (array) $report->competitor_intelligence;
    $directNames = array_column($ci['direct'] ?? [], 'name');
    $serviceNames = array_column($ci['service_specific'] ?? [], 'name');
    $searchNames = array_column($ci['search_result'] ?? [], 'name');
    $contradictions = array_intersect($directNames, $serviceNames);

    $rankings = $visibility->perKeywordRankings((array) $report->search_visibility);
    $valid = collect($rankings)->sum('valid_points');
    $topThree = collect($rankings)->sum('top_three');
    $topTen = collect($rankings)->sum('top_ten');

    $results[] = [
        'business' => $report->business_name,
        'report_id' => $report->id,
        'detailed_review' => in_array($id, $detailed, true),
        'valid_observations' => $valid,
        'top_three' => $topThree,
        'top_ten' => $topTen,
        'direct_count' => count($ci['direct'] ?? []),
        'service_specific_count' => count($ci['service_specific'] ?? []),
        'search_result_count' => count($ci['search_result'] ?? []),
        'classification_conflicts' => array_values($contradictions),
        'owner_classification_burden_removed' => ! str_contains($html, 'Mark which of the'),
        'optional_correction_notice_present' => str_contains($html, 'You do not need to classify them'),
        'summary' => (string) ($ci['summary'] ?? ''),
        'unsupported_reason_rows' => collect([...($ci['direct'] ?? []), ...($ci['service_specific'] ?? [])])
            ->filter(fn (array $row): bool => blank($row['relevance_reason'] ?? null) || ($row['abstained'] ?? false))
            ->pluck('name')
            ->values()
            ->all(),
    ];
}

file_put_contents(
    __DIR__.'/html-review.json',
    json_encode(['generated_at' => now()->toIso8601String(), 'results' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
);

echo 'wrote html-review.json for '.count($results)." reports\n";
