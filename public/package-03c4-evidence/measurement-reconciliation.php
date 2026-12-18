<?php

use App\Models\ProspectReport;
use App\Services\Prospects\LocalVisibilityService;
use App\Services\Prospects\ProspectReportPresentation;
use App\Services\Prospects\StandaloneReportHtml;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$reportIds = [632, 633, 634, 635, 636, 637, 638, 639, 640, 641, 642, 643, 644, 645, 646, 647, 648];
$frozen = [
    632 => [147, 54, 75], 633 => [147, 22, 93], 634 => [147, 10, 41], 635 => [147, 0, 26],
    636 => [147, 10, 31], 637 => [147, 98, 98], 638 => [98, 1, 2], 639 => [147, 87, 134],
    640 => [147, 0, 4], 641 => [147, 147, 147], 642 => [147, 78, 146], 643 => [147, 147, 147],
    644 => [147, 12, 27], 645 => [98, 38, 98], 646 => [147, 98, 98], 647 => [147, 13, 70],
    648 => [147, 119, 147],
];

$visibility = app(LocalVisibilityService::class);
$presentation = app(ProspectReportPresentation::class);
$standalone = app(StandaloneReportHtml::class);
$rows = [];

foreach ($reportIds as $id) {
    $report = ProspectReport::query()->findOrFail($id);
    $rankings = $visibility->perKeywordRankings((array) $report->search_visibility);
    $valid = collect($rankings)->sum('valid_points');
    $topThree = collect($rankings)->sum('top_three');
    $topTen = collect($rankings)->sum('top_ten');

    $composed = $presentation->forReport($report);
    $subject = $composed['competitors'][0] ?? null;
    $displayedTopThree = (int) ($subject['top_three_cells'] ?? -1);
    $displayedTopTen = (int) ($subject['top_ten_cells'] ?? -1);

    $html = $standalone->render($report);
    $rendered = renderedSubjectCells($html);

    $frozenExpected = $frozen[$id] ?? null;
    $frozenReconciles = $frozenExpected !== null
        && $valid === $frozenExpected[0]
        && $topThree === $frozenExpected[1]
        && $topTen === $frozenExpected[2];

    $rows[] = [
        'business' => $report->business_name,
        'report_id' => $report->id,
        'valid_observations' => $valid,
        'expected_top_three' => $topThree,
        'displayed_top_three' => $displayedTopThree,
        'rendered_top_three' => $rendered[0],
        'expected_top_ten' => $topTen,
        'displayed_top_ten' => $displayedTopTen,
        'rendered_top_ten' => $rendered[1],
        'frozen_expected' => $frozenExpected,
        'frozen_reconciles' => $frozenReconciles,
        'measurement_reconciles' => $topThree === $displayedTopThree && $topTen === $displayedTopTen,
        'rendered_reconciles' => $topThree === $rendered[0] && $topTen === $rendered[1],
    ];
}

file_put_contents(
    __DIR__.'/measurement-reconciliation.json',
    json_encode(['generated_at' => now()->toIso8601String(), 'results' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
);

echo 'wrote measurement-reconciliation.json for '.count($rows)." reports\n";

function renderedSubjectCells(string $html): array
{
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);
    $row = $xpath->query("//*[@data-section='competitors']//details[contains(., 'Full business comparison')]//tbody/tr")->item(0);

    if (! $row instanceof DOMNode) {
        return [null, null];
    }

    $cells = [];

    foreach ($row->getElementsByTagName('td') as $cell) {
        $cells[] = trim($cell->textContent);
    }

    return [isset($cells[2]) ? (int) $cells[2] : null, isset($cells[3]) ? (int) $cells[3] : null];
}
