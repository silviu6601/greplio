<?php

// Renders the Package 1 report from stored data + retained 10x10 scans. Everything is rolled back.
use App\Models\ProspectReport;
use App\Services\Prospects\ProspectReportPresentation;
use Illuminate\Support\Facades\DB;

$out = getenv('OUT') ?: storage_path('app/report-design-review');
is_dir($out) || mkdir($out, 0755, true);
DB::beginTransaction();
try {
    $render = fn (ProspectReport $r) => view('prospects.report', ['report' => $r, 'token' => null, 'detailed' => false])->render();
    file_put_contents("$out/p1-original.html", $render(ProspectReport::find(668)));
    $r = ProspectReport::find(665);
    $v = (array) $r->search_visibility;
    $v['geographic'] = []; // only the retained 10x10 scans, same scope as V2.2.3
    foreach (['services', 'plumber', 'rates'] as $k) {
        $v['geographic'][] = json_decode(file_get_contents(base_path("public/design-v2-2-3-vlad-growth-report/evidence/scans/scan-handyman-$k.json")), true);
    }
    $r->search_visibility = $v; // dirty => composed fresh, never stored
    file_put_contents("$out/p1-same-data.html", $render($r));
    $p = app(ProspectReportPresentation::class)->forReport($r);
    echo json_encode(['competitors' => $p['competitors'], 'vis' => $p['local_visibility'], 'opp' => $p['opportunities'], 'h' => $p['v3_headline'], 'factors' => $p['customer_decision_factors'], 'rep' => $p['reputation']['review_count'] ?? null, 'method' => $p['methodology']], JSON_PRETTY_PRINT);
} finally {
    DB::rollBack();
}
