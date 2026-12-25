<?php

// FINAL-CANDIDATE-02.3.3: city-level search demand for the six validation businesses (one paid request each).
// Run: php artisan tinker scripts/collect-design-candidate-demand.php
use App\Models\ProspectReport;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\ProfileOptimization\Score\Assessment\ServiceExtraction;
use App\Services\ProfileOptimization\Score\ProfileScoreEvidence;

$ids = ['handyman' => 668, 'plumber' => 659, 'dental' => 629, 'restaurant' => 660, 'retail' => 614, 'hotel' => 615];
$cities = ['handyman' => 'New York', 'plumber' => 'Giddings', 'dental' => 'Chicago', 'restaurant' => 'Austin', 'retail' => 'Chicago', 'hotel' => 'Chicago'];
$dir = storage_path('app/private/profile-score/');
$read = fn (string $f): array => is_file($dir.$f) ? json_decode(file_get_contents($dir.$f), true) : [];
$client = app(DataForSeoClient::class);
$web = $read('web023.json');

foreach ($ids as $type => $id) {
    if (is_file($dir."demand0233-{$type}.json")) {
        continue;
    }
    $r = ProspectReport::findOrFail($id);
    $f = app(ProfileScoreEvidence::class)->factsFromReport($r);
    $mapped = [...array_keys($read("grid023-{$type}.json")), ...array_keys($read("grid0232-{$type}.json"))];
    if ($type === 'handyman') {
        $mapped = [...$mapped, 'handyman plumber', 'handyman services', 'handyman rates'];
    }
    $stored = array_column(array_slice((array) data_get($r->search_demand, 'acquisition_keywords', []), 0, 12), 'keyword');
    $advertised = array_column(app(ServiceExtraction::class)->fromWebsite((array) ($web[$type]['pages'] ?? []), $type === 'handyman' ? 'home_services' : null), 'name');
    $category = mb_strtolower(trim((string) $f['category']));
    $keywords = collect([...$mapped, ...$stored, "{$category} near me", ...array_map(fn (string $s): string => mb_strtolower($s).' near me', array_slice($advertised, 0, 10))])
        ->map(fn (string $k): string => trim(preg_replace('/[^\pL\pN\s\'&-]+/u', ' ', mb_strtolower($k))))
        ->filter()->unique()->values()->all();
    $response = $client->keywordSearchVolumeLive($keywords, $cities[$type], 'United States', 'en');
    file_put_contents($dir."demand0233-{$type}.json", json_encode([
        'source' => 'Google Ads keyword volume', 'endpoint' => 'keywords_data/google_ads/search_volume', 'collected_at' => now()->toIso8601String(),
        'city' => $cities[$type], 'country' => 'United States', 'location_code' => $client->resolveAdsLocationCode($cities[$type]), 'language' => 'en',
        'measurement' => 'Estimated average monthly searches by people in the city, last 12 months. Not map rankings and not customers.',
        'requested' => $keywords, 'cost_usd' => $response['cost_usd'], 'items' => $response['items'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    echo $type, ' ', count($keywords), ' requested, ', count($response['items']), ' returned, cost ', $response['cost_usd'], PHP_EOL;
}
