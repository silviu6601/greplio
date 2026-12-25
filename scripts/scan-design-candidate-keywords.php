<?php

// FINAL-CANDIDATE-02.3.2: canonical 10x10 scans for searches chosen from each business's evidenced offerings.
// Run: php artisan tinker scripts/scan-design-candidate-keywords.php
use App\Models\ProspectReport;
use App\Services\Prospects\GeographicRankingScanService;
use App\Services\Prospects\SearchIntelligenceService;

$targets = [
    'handyman' => [668, 5000, ['tv mounting near me', 'handyman near me', 'handyman services', 'handyman plumber']],
    'dental' => [629, 1000, ['cosmetic dentist near me']],
    'restaurant' => [660, 1000, ['bbq catering near me']],
    'retail' => [614, 1000, ['guitar store near me', 'guitar repair near me']],
    'hotel' => [615, 3000, ['boutique hotel river north', 'hotel with rooftop bar near me']],
];
$search = app(SearchIntelligenceService::class);
$scan = app(GeographicRankingScanService::class);
foreach ($targets as $type => [$id, $radius, $keywords]) {
    $report = ProspectReport::findOrFail($id);
    $business = (array) $report->business_snapshot;
    $file = storage_path("app/private/profile-score/grid0232-{$type}.json");
    $out = is_file($file) ? json_decode(file_get_contents($file), true) : [];
    foreach ($keywords as $keyword) {
        if (($out[$keyword]['radius_meters'] ?? null) === $radius) {
            continue;
        }
        $lat = (float) data_get($business, 'location.latitude');
        $lng = (float) data_get($business, 'location.longitude');
        $context = $search->resolveContext($business['country_code'] ?? null, null, (string) $business['address'], (string) $business['address'], $lat, $lng);
        try {
            $out[$keyword] = $scan->scan($keyword, (string) $business['address'], [$lat, $lng], $business, $context['language'], $radius, internalValidation: true,
                reference: "geo-scan:fc0232-{$id}-".md5($keyword.$radius), country: $context['country'], gridColumns: 10, gridRows: 10);
        } catch (Throwable $error) {
            echo $type, ' ', $keyword, ' ERROR ', class_basename($error), ' ', mb_substr($error->getMessage(), 0, 200), PHP_EOL;

            continue;
        }
        file_put_contents($file, json_encode($out, JSON_UNESCAPED_SLASHES));
        $points = collect($out[$keyword]['points']);
        echo $type, ' | ', $keyword, ' | found ', $points->whereNotNull('position')->count(), '/', $points->count(), ' top3 ', $points->whereNotNull('position')->where('position', '<=', 3)->count(),
        ' failed ', $points->where('status', 'provider_failure')->count(), ' $', $out[$keyword]['cost_usd'], PHP_EOL;
    }
}
