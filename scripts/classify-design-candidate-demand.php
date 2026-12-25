<?php

// FINAL-CANDIDATE-02.3.3: intent and relevance for the measured searches, using the existing versioned classification task.
// Run: php artisan tinker scripts/classify-design-candidate-demand.php
use App\Models\ProspectReport;
use App\Services\Prospects\KeywordIntelligenceService;

$ids = ['handyman' => 668, 'plumber' => 659, 'dental' => 629, 'restaurant' => 660, 'retail' => 614, 'hotel' => 615];
$dir = storage_path('app/private/profile-score/');

foreach ($ids as $type => $id) {
    if (is_file($dir."intent0233-{$type}.json")) {
        continue;
    }
    $r = ProspectReport::findOrFail($id);
    $demand = json_decode(file_get_contents($dir."demand0233-{$type}.json"), true);
    $rows = array_map(fn (array $i): array => ['keyword' => $i['keyword'], 'search_volume_local' => $i['search_volume'] ?? null], $demand['items']);
    $result = app(KeywordIntelligenceService::class)->reclassify(['acquisition_keywords' => $rows], (array) $r->business_snapshot, $demand['city'], 'United States', 'en');
    file_put_contents($dir."intent0233-{$type}.json", json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    $i = $result['intelligence'] ?? [];
    echo $type, ' mode=', $i['mode'] ?? '-', ' v', $i['prompt_version'] ?? '-', ' ', $i['provider'] ?? '', ' $', $i['estimated_cost'] ?? '-', PHP_EOL;
    foreach (['acquisition_keywords', 'informational_topics', 'candidate_services', 'own_brand_keywords', 'competitor_brand_keywords', 'rejected_candidates'] as $g) {
        echo '  ', $g, ': ', implode('; ', array_column((array) ($result[$g] ?? []), 'keyword')), PHP_EOL;
    }
}
