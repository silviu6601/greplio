<?php

use App\Models\ProspectReport;
use App\Services\ProfileOptimization\Score\Assessment\GrowthPriorities;
use App\Services\ProfileOptimization\Score\Assessment\OperatingStatus;
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessment;
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessmentAi;
// FINAL-CANDIDATE-02.3.2: assess the six validation businesses. Run: php artisan tinker scripts/assess-design-candidate.php
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessmentPresentation;
use App\Services\ProfileOptimization\Score\Assessment\ProfileObservationCollector;
use App\Services\ProfileOptimization\Score\Assessment\RelatedListings;
use App\Services\ProfileOptimization\Score\Assessment\ReviewIntelligence;
use App\Services\ProfileOptimization\Score\Assessment\SearchDemand;
use App\Services\ProfileOptimization\Score\Assessment\ServiceExtraction;
use App\Services\ProfileOptimization\Score\Assessment\WebsiteIdentity;
use App\Services\ProfileOptimization\Score\ProfileScoreEvidence;

$ids = ['handyman' => 668, 'plumber' => 659, 'dental' => 629, 'restaurant' => 660, 'retail' => 614, 'hotel' => 615];
$dir = storage_path('app/private/profile-score/');
$read = fn (string $f): array => is_file($dir.$f) ? json_decode(file_get_contents($dir.$f), true) : [];
$evidence = app(ProfileScoreEvidence::class);
$assessment = app(ProfileAssessment::class);
$collector = app(ProfileObservationCollector::class);
$present = app(ProfileAssessmentPresentation::class);
$web = $read('web023.json');

foreach ($ids as $type => $id) {
    $r = ProspectReport::findOrFail($id);
    $f = $evidence->factsFromReport($r);
    if ($type === 'handyman') {
        $f = [...$f, ...$read('vlad-supplement.json')['facts']];
    }
    $c = $read("c022-{$type}.json");
    $w = $web[$type] ?? [];
    if (empty($f['website_pages'])) {
        $f['website_pages'] = $w['pages'] ?? [];
    }
    $info = data_get($c, 'info.items.0.items.0', []);

    // Listing photos are not downloaded or analysed: Google Maps Platform terms 3.2.3 do not permit it.
    $rv = data_get($c, 'reviews.items.0', []);
    if (isset($info['rating']['value'])) {
        $f = [...$f, 'rating' => $info['rating']['value'], 'review_count' => $info['rating']['votes_count']];
    }
    // Services the business's own website names; they make a list applicable, never confirmed.
    $vertical = $assessment->vertical($f['category']);
    $f['website_services'] = app(ServiceExtraction::class)->fromWebsite((array) $f['website_pages'], $vertical);
    if ($evidence->offers($f, 'services') === false && array_intersect(['Instrument repairs', 'Buying and trade-ins'], array_column($f['website_services'], 'name')) !== []) {
        $f['offering_type'] = 'both';
    }

    $searches = [];
    if ($type === 'handyman') {
        // Every handyman search is measured in grid0232; nothing is carried over from an earlier page.
    } else {
        foreach ($read("grid023-{$type}.json") as $keyword => $scan) {
            $searches[$keyword] = array_column($scan['points'], 'position');
        }
    }
    foreach ($read("grid0232-{$type}.json") as $keyword => $scan) {
        $searches[$keyword] = array_column($scan['points'], 'position');
    }
    $visibility = [];
    foreach ($searches as $keyword => $positions) {
        $visibility[] = ['keyword' => $keyword, 'total' => count($positions), 'found' => count(array_filter($positions, fn ($p) => $p !== null)), 'top3' => count(array_filter($positions, fn ($p) => $p !== null && $p <= 3))];
    }

    // Listings sharing this address or website are reported separately from competitors.
    $scans = [...($type === 'handyman' ? [] : $read("grid023-{$type}.json")), ...$read("grid0232-{$type}.json")];
    $related = [];
    $target = ['name' => $r->business_name, 'place_id' => $r->place_id, 'address' => $f['address'], 'website' => $f['website'] ?? null];
    foreach ($visibility as &$v) {
        $split = (new RelatedListings)->split($target, $scans[$v['keyword']]['competitors'] ?? []);
        foreach ($split['related'] as $x) {
            $related[$x['place_id'] ?? $x['name']] ??= ['name' => $x['name'], 'address' => $x['address'] ?? null, 'shares' => $x['shares'], 'rating' => $x['rating'] ?? null, 'reviews' => $x['review_count'] ?? null, 'top3' => []];
            $related[$x['place_id'] ?? $x['name']]['top3'][$v['keyword']] = $x['top_three_cells'];
            if ($x['shares'] === 'address') {
                $v['related_top3'] = max($v['related_top3'] ?? 0, $x['top_three_cells']);
            }
        }
    }
    unset($v);
    $demandData = $read("demand0233-{$type}.json");

    $previous = [];
    if ($type === 'handyman') {
        foreach ($read('vlad.json')['records'] as $x) {
            $previous["{$x['category_id']}.{$x['check_id']}"] = ['state' => $x['state'], 'explanation' => $x['explanation'], 'evidence' => $x['source_evidence'],
                'source' => $x['ai_execution_id'] || str_starts_with($x['basis'], 'ai') ? 'ai' : 'deterministic',
                ...($x['maximum_assessed_points'] > 0 ? ['ratio' => $x['earned_points'] / $x['maximum_assessed_points']] : [])];
        }
        // Retained 1.3 judgements that looked at listing photos are not reused.
        unset($previous['photos.variety'], $previous['photos.quality'], $previous['photos.authenticity']);
        // Recompute measured checks on the current review snapshot.
        $previous = [...$previous, ...array_intersect_key($evidence->results($f), array_flip(['reviews.count', 'reviews.rating']))];
    }
    $previous = $previous ?: $evidence->requireConfirmation($evidence->results($f), $f);

    $business = ['report_id' => $r->uuid, 'place_id' => $r->place_id, 'cid' => $r->cid, 'address' => $f['address'], 'category' => $f['category'], 'vertical' => $assessment->vertical($f['category']), 'website' => (string) ($f['website'] ?? '')];
    $collected = [...$c, 'web' => $w];
    $now = now()->toIso8601String();
    $base = $assessment->assess($business, $collector->collect($f, $previous, $collected), $now, 'public');

    $e = ['listing.name' => (string) $f['name'], 'listing.category' => (string) $f['category'], 'listing.description' => (string) ($info['description'] ?? $f['description'] ?? ''), 'listing.phone' => 'ends '.substr(preg_replace('/\D/', '', (string) $f['phone']), -4), 'listing.hours' => json_encode($f['work_hours']), 'listing.address' => (string) $f['address'], 'search.keywords' => implode('; ', (array) $f['keywords'])];
    $e['search.rankings'] = implode(' | ', array_map(fn ($s) => "{$s['keyword']}: found at {$s['found']} of {$s['total']} sampled locations, in the first three at {$s['top3']}", $visibility));
    if (! empty($info['services'])) {
        $e['listing.services'] = mb_substr(json_encode($info['services']), 0, 1500);
    }
    foreach (array_slice((array) $f['website_pages'], 0, 4) as $i => $p) {
        $e['website.p'.($i + 1)] = mb_substr($p['url'].' | title: '.$p['title'].' | '.$p['text'], 0, 8000);
    }
    foreach (array_slice(data_get($c, 'reviews.items.0.items', []), 0, 8) as $i => $v) {
        $e['reviews.r'.($i + 1)] = mb_substr('Review: '.($v['review_text'] ?? '').' | Owner reply: '.($v['owner_answer'] ?? '(none)'), 0, 800);
    }
    foreach (array_slice(data_get($c, 'posts.items.0.items', []), 0, 6) as $i => $v) {
        $e['posts.p'.($i + 1)] = mb_substr(($v['post_date'] ?? $v['timestamp'] ?? '').' | '.($v['post_text'] ?? $v['snippet'] ?? ''), 0, 600);
    }
    $e['features.list'] = implode(', ', config('profile_assessment.verticals.'.$business['vertical'].'.features', []));
    $e['flags.list'] = implode(' | ', array_map(fn ($x) => $x['label'].': '.$x['explanation'], $base['alerts']));
    $e['findings.list'] = implode(' | ', array_map(fn ($x) => $x['label'].': '.$x['state'].' - '.$x['explanation'], array_filter($base['records'], fn ($x) => in_array($x['state'], ['PASS', 'PARTIAL', 'FAIL'], true) && $x['weight'] > 0)));

    // Only searches that count as customer demand are used to judge the website.
    $demandData = $read("demand0233-{$type}.json");
    $intent = $read("intent0233-{$type}.json")['groups'] ?? $read("intent0233-{$type}.json");
    $offerings = [(string) $f['category'], ...array_map(strval(...), (array) ($info['additional_categories'] ?? [])), ...array_column($f['website_services'], 'name'),
        ...array_map(strval(...), array_column((array) ($info['services'] ?? []), 'title')), (string) ($f['address'] ?? ''), (string) data_get($w, 'pages.0.title', '')];
    $customer = array_column(array_filter(app(SearchDemand::class)->rows($demandData['items'] ?? [], $intent, $visibility, $offerings, array_column($f['website_services'], 'name'), (string) $f['category']),
        fn (array $row): bool => $row['group'] === 'customer'), 'keyword');
    $counted = array_filter($visibility, fn (array $s): bool => in_array($s['keyword'], $customer, true));
    $e['search.keywords'] = implode('; ', array_column($counted, 'keyword'));
    $e['search.rankings'] = implode(' | ', array_map(fn ($s) => "{$s['keyword']}: found at {$s['found']} of {$s['total']} sampled locations, in the first three at {$s['top3']}", $counted));

    $items = (array) data_get($rv, 'items', []);
    $operating = app(OperatingStatus::class)->assess(data_get($info, 'work_time.work_hours.current_status'), $items);
    $intelligence = app(ReviewIntelligence::class)->analyze($items, data_get($c, 'reviews.collected_at'), config('profile_assessment.reply_grace_days'));
    $target = app(ReviewIntelligence::class)->replyCandidate($items);
    if ($target !== null) {
        $e['target.review'] = $target['rating']['value'].' stars: '.mb_substr((string) $target['review_text'], 0, 900);
    }

    $ai = ($read("ai0232-{$type}.json") ?: $read("ai0231-{$type}.json"))['tasks'] ?? [];
    foreach (array_keys(config('profile_assessment_ai.tasks')) as $task) {
        if (in_array($ai[$task]['status'] ?? null, ['success', 'not_run'], true)) {
            continue;
        }
        // Nothing promotional is drafted while the operating status is in doubt.
        if ($task === 'deliverables' && ! $operating['eligible']) {
            $ai[$task] = ['task' => $task, 'status' => 'not_run', 'reason' => 'Operating status is unconfirmed.'];

            continue;
        }
        try {
            $ai[$task] = app(ProfileAssessmentAi::class)->run($task, $e, $r->uuid);
        } catch (Throwable $x) {
            $ai[$task] = ['task' => $task, 'status' => 'failed', 'reason' => class_basename($x).': '.mb_substr($x->getMessage(), 0, 150)];
        }
        file_put_contents($dir."ai0232-{$type}.json", json_encode(['evidence' => $e, 'tasks' => $ai], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    file_put_contents($dir."ai0232-{$type}.json", json_encode(['evidence' => $e, 'tasks' => $ai], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

    foreach ($ai as &$task) {
        foreach ($task['findings'] ?? [] as $id => $finding) {
            $task['findings'][$id] = app(ProfileAssessmentAi::class)->settle($id, $finding, $assessment->vertical($f['category']));
        }
    }
    unset($task);
    $obs = $collector->collect($f, $previous, $collected, $ai);
    $result = $assessment->assess($business, $obs, $now, 'public');
    $result['operating'] = $operating;
    $result['review_intelligence'] = $intelligence;
    $result['listing_name'] = (string) ($info['title'] ?? '');
    $result['additional_categories'] = array_values(array_map(strval(...), (array) ($info['additional_categories'] ?? [])));
    $result['rows'] = $present->rows($result);
    $sample = (array) data_get($rv, 'items', []);
    $due = array_filter($sample, fn ($x) => filled($x['owner_answer'] ?? null) || strtotime((string) ($x['timestamp'] ?? '')) <= strtotime((string) data_get($c, 'reviews.collected_at')) - config('profile_assessment.reply_grace_days') * 86400);
    $replies = ['seen' => count(array_filter($sample, fn ($x) => filled($x['owner_answer'] ?? null))), 'due' => count($due), 'inspected' => count($sample)];
    $records = array_column($result['records'], null, 'check');
    preg_match('/median of (\d+) comparable listings is ([\d.]+)/', (string) ($records['reviews.count']['explanation'] ?? ''), $median);
    $context = ['name' => $r->business_name, 'listing_name' => $result['listing_name'], 'category' => $f['category'], 'rating' => $f['rating'], 'reviews' => $f['review_count'], 'median_reviews' => isset($median[2]) ? (float) $median[2] : null,
        'replies' => $replies, 'visibility' => $visibility, 'booking_links' => $w['booking_links'] ?? []];
    $context['operating'] = $operating;
    $context['review_intelligence'] = $intelligence;
    $context['reply_target'] = $target === null ? null : ['stars' => $target['rating']['value'], 'text' => $target['review_text'], 'date' => $target['timestamp']];
    $context['journey_notes'] = app(WebsiteIdentity::class)->journeyIssues($w);
    $context['website_numbers'] = app(WebsiteIdentity::class)->numbers((array) ($w['pages'] ?? []), (string) $f['name']);
    $context['website_services'] = $f['website_services'];
    // Words that describe what this business offers and where, used to judge whether a search fits it.
    $context['offerings'] = $offerings;
    $context['unclaimed'] = ($info['is_claimed'] ?? true) === false;
    $newest = array_map(fn ($p) => strtotime((string) ($p['timestamp'] ?? $p['post_date'] ?? '')), data_get($c, 'posts.items.0.items', []) ?? []);
    $context['post_age_days'] = $newest === [] ? null : (int) floor((strtotime((string) data_get($c, 'posts.collected_at')) - max($newest)) / 86400);
    $context['city'] = $demandData['city'] ?? null;
    $context['demand'] = app(SearchDemand::class)->rows($demandData['items'] ?? [], $intent, $visibility, $offerings, array_column($f['website_services'], 'name'), (string) $f['category']);
    $result['related_listings'] = array_values($related);
    $context['website_street'] = app(WebsiteIdentity::class)->otherStreet((string) $f['address'], (array) ($w['pages'] ?? []));
    // The website shows another street, and a listing there uses the same website with many more reviews.
    $number = strtok((string) $context['website_street'], ' ');
    $main = $context['website_street'] === null ? [] : array_filter($result['related_listings'], fn (array $x): bool => $x['shares'] === 'website'
        && str_starts_with((string) ($x['address'] ?? ''), $number.' ') && (int) ($x['reviews'] ?? 0) > 5 * max(1, (int) $f['review_count']));
    $context['main_listing_question'] = $main === [] ? null : ['street' => $context['website_street'], 'reviews' => (int) reset($main)['reviews'], 'top3' => reset($main)['top3']];
    $result['context'] = $context;
    $result['growth'] = app(GrowthPriorities::class)->build($result, $context);
    file_put_contents($dir."r0232-{$type}.json", json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    $o = $result['overall'];
    echo $type, ' score=', $o['display'], ' cov=', round($o['coverage']), ' full=', round($result['full_availability']), ' ai=', json_encode(array_count_values(array_column($ai, 'status'))), ' ', implode(',', array_column($result['growth']['priorities'], 'key')), PHP_EOL, '   ', $result['growth']['headline'], PHP_EOL;
}
