<?php

// Controlled Maps zoom comparison, US: 18 requests, budget-reserved, hard stop at $0.04.
use App\Services\Prospects\ProspectBudgetService;
use Illuminate\Support\Facades\Http;

$out = '/tmp/claude-0/s/349088268018/scratchpad/maps';
if (is_file("$out/raw.json")) {
    echo "already run\n";

    return;
}

$lat = 41.883029;
$lng = -87.626714;
$dLat = 1000 / 111320;
$dLng = 1000 / (111320 * cos(deg2rad($lat)));
$points = ['centre' => [$lat, $lng], 'nw' => [$lat + $dLat, $lng - $dLng], 'ne' => [$lat + $dLat, $lng + $dLng], 'sw' => [$lat - $dLat, $lng - $dLng], 'se' => [$lat - $dLat, $lng + $dLng]];
$plan = [];
foreach ([10, 14, 17] as $z) {
    foreach ($points as $name => $p) {
        $plan[] = [$name, $p, $z, true];
    }
}
foreach ([10, 14, 17] as $z) {
    $plan[] = ['centre', $points['centre'], $z, false];
}

$budgets = app(ProspectBudgetService::class);
$ref = 'maps-zoom-comparison-us:2026-12-13';
$budgets->reserve(0.036, $ref, 'geo_scan');
$spent = 0.0;
$raw = [];
try {
    foreach ($plan as [$name,$p,$z,$places]) {
        if ($spent + 0.002 > 0.040001) {
            throw new RuntimeException('spend ceiling');
        }
        $body = ['keyword' => 'Dental clinic in Chicago', 'language_code' => 'en', 'depth' => 20, 'device' => 'desktop', 'os' => 'windows', 'location_coordinate' => sprintf('%.6f,%.6f,%dz', $p[0], $p[1], $z)];
        if (! $places) {
            $body['search_places'] = false;
        }
        $json = Http::baseUrl(rtrim(config('services.dataforseo.base_url'), '/'))->withBasicAuth(config('services.dataforseo.login'), config('services.dataforseo.password'))
            ->acceptJson()->asJson()->timeout(90)->post('v3/serp/google/maps/live/advanced', [$body])->json();
        $task = (array) data_get($json, 'tasks.0', []);
        $cost = (float) ($task['cost'] ?? 0.002);
        $spent += $cost;
        $raw[] = ['point' => $name, 'coords' => $p, 'zoom' => $z, 'search_places' => $places, 'sent' => $body, 'at' => now()->toIso8601String(), 'status' => $task['status_code'] ?? null, 'message' => $task['status_message'] ?? null, 'cost' => $cost, 'result' => $task['result'] ?? []];
        file_put_contents("$out/raw.json", json_encode($raw, JSON_UNESCAPED_UNICODE));
        echo "$name z$z places=".(int) $places.' status='.($task['status_code'] ?? '?')." cost=$cost items=".count(data_get($task, 'result.0.items') ?? [])."\n";
    }
} finally {
    $budgets->settle($ref, round($spent, 6));
    echo "spent $spent\n";
}
