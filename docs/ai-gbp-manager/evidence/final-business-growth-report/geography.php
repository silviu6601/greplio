<?php
// Regenerate with: php artisan tinker --execute 'require base_path("docs/ai-gbp-manager/evidence/final-business-growth-report/geography.php");'
use App\Models\ProspectReport;
use App\Services\GrowthReport\GeographicScope;
use App\Services\GrowthReport\GrowthReportStore;

$store = app(GrowthReportStore::class);
$mi = fn (int $m): string => number_format($m * 0.000621371, 1);
$counts = function (?array $scan): string {
    if ($scan === null) {
        return 'not measured';
    }
    $ok = array_filter($scan['points'], fn (array $p): bool => ($p['status'] ?? null) !== 'provider_failure');
    $in = fn (int $top): int => count(array_filter($ok, fn (array $p): bool => isset($p['position']) && $p['position'] <= $top));

    return $ok === [] ? 'unavailable' : $in(3).' / '.$in(20).' of '.count($ok);
};
$out = "# Geographic measurement comparison\n\nRadius is the distance from the business to each edge of a square 10x10 grid: points are radius x 2/9 apart and the corners are radius x 1.41 away. Counts are places in the first three / first 20, of places measured. \"not measured\" means no data has been bought; nothing is estimated.\n";
foreach ([629, 670, 614, 672, 660, 673, 668, 659, 615, 671] as $id) {
    $r = ProspectReport::find($id);
    $e = $store->json($r, 'evidence.json') ?? [];
    $info = (array) data_get($e, 'info.items.0.items.0', []);
    $scope = GeographicScope::for((string) ($info['category'] ?? $r->category), (array) ($info['additional_categories'] ?? []), (string) $r->business_name);
    $out .= "\n## {$r->business_name}\n\n".($info === [] ? 'No measurement is held. ' : '')."Proposed permanent configuration: {$scope['radius']} m (about {$mi($scope['radius'])} miles) primary, {$scope['wider']} m wider check. {$scope['reason']}\n";
    if (($e['scans'] ?? []) === []) {
        continue;
    }
    $out .= "\n| Search | Current radius | Current area: top 3 / top 20 | Proposed primary | Wider area |\n|---|---|---|---|---|\n";
    foreach ($e['scans'] as $keyword => $scan) {
        $want = GeographicScope::forSearch($scope, (string) $keyword);
        $held = (int) ($scan['radius_meters'] ?? 0);
        $primary = $held === $want['radius'] ? $counts($scan) : "{$want['radius']} m: not measured";
        $wide = $e['scans_wider'][$keyword] ?? null;
        $out .= "| {$keyword} | {$held} m | {$counts($scan)} | {$primary} | {$want['wider']} m: {$counts($wide)} |\n";
    }
}
file_put_contents(__DIR__.'/geography.md', $out);
echo strlen($out), PHP_EOL;
