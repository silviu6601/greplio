<?php

namespace App\Services\GrowthReport;

use App\Models\ProspectReport;
use App\Services\ProfileOptimization\Score\Assessment\GrowthPriorities;
use App\Services\ProfileOptimization\Score\Assessment\OperatingStatus;
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessment;
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessmentAi;
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessmentPresentation;
use App\Services\ProfileOptimization\Score\Assessment\ProfileObservationCollector;
use App\Services\ProfileOptimization\Score\Assessment\RelatedListings;
use App\Services\ProfileOptimization\Score\Assessment\ReviewIntelligence;
use App\Services\ProfileOptimization\Score\Assessment\SearchDemand;
use App\Services\ProfileOptimization\Score\Assessment\ServiceExtraction;
use App\Services\ProfileOptimization\Score\Assessment\WebsiteIdentity;
use App\Services\ProfileOptimization\Score\ProfileScoreEvidence;
use Throwable;

/** Scores one report's collected evidence against the assessment standard. No provider data is bought here. */
class GrowthReportAssessor
{
    /**
     * @param  array<string, mixed>  $evidence
     * @param  \Closure(array<string, mixed>): void  $save  keeps each finished AI task
     * @return array{result: array<string, mixed>, ai: array<string, mixed>}
     */
    public function assess(ProspectReport $r, array $evidence, \Closure $save): array
    {
        $scores = app(ProfileScoreEvidence::class);
        $assessment = app(ProfileAssessment::class);
        $collector = app(ProfileObservationCollector::class);
        $present = app(ProfileAssessmentPresentation::class);
        $f = $scores->factsFromReport($r);
        $c = $evidence;
        $w = (array) ($evidence['web'] ?? []);
        // The pages read for this report are the ones every check and task sees.
        if (! empty($w['pages'])) {
            $f['website_pages'] = $w['pages'];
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
        if ($scores->offers($f, 'services') === false && array_intersect(['Instrument repairs', 'Buying and trade-ins'], array_column($f['website_services'], 'name')) !== []) {
            $f['offering_type'] = 'both';
        }

        $scans = (array) ($evidence['scans'] ?? []);
        // A place that could not be checked is not a place where the business is missing.
        $searches = array_map(fn (array $scan): array => array_column(array_filter($scan['points'], fn (array $p): bool => ($p['status'] ?? null) !== 'provider_failure'), 'position'), $scans);
        $visibility = [];
        foreach ($searches as $keyword => $positions) {
            // A search that is not from a customer drives no finding or priority.
            if (GrowthReportCollector::notCustomer((string) $keyword)) {
                continue;
            }
            $visibility[] = ['keyword' => $keyword, 'total' => count($positions), 'found' => count(array_filter($positions, fn ($p) => $p !== null)), 'top3' => count(array_filter($positions, fn ($p) => $p !== null && $p <= 3))];
        }

        // Listings sharing this address or website are reported separately from competitors.
        $related = [];
        $target = ['name' => $r->business_name, 'place_id' => $r->place_id, 'address' => $f['address'], 'website' => $f['website'] ?? null];
        foreach ($visibility as &$v) {
            $split = (new RelatedListings)->split($target, $scans[$v['keyword']]['competitors'] ?? []);
            foreach ($split['related'] as $x) {
                $related[$x['place_id'] ?? $x['name']] ??= ['name' => $x['name'], 'address' => $x['address'] ?? null, 'shares' => $x['shares'], 'same_website' => $x['same_website'] ?? false, 'rating' => $x['rating'] ?? null, 'reviews' => $x['review_count'] ?? null, 'top3' => []];
                $related[$x['place_id'] ?? $x['name']]['top3'][$v['keyword']] = $x['top_three_cells'];
                if ($x['shares'] === 'address' && ! ($x['same_website'] ?? false)) {
                    $v['related_top3'] = max($v['related_top3'] ?? 0, $x['top_three_cells']);
                }
            }
        }
        unset($v);
        $demandData = ($evidence['demand'] ?? []);

        $previous = $scores->requireConfirmation($scores->results($f), $f);

        $business = ['report_id' => $r->uuid, 'place_id' => $r->place_id, 'cid' => $r->cid, 'address' => $f['address'], 'category' => $f['category'], 'vertical' => $assessment->vertical($f['category']), 'website' => (string) ($f['website'] ?? '')];
        $collected = [...$c, 'web' => $w];
        $now = now()->toIso8601String();
        $base = $assessment->assess($business, $collector->collect($f, $previous, $collected), $now, 'public');

        $e = ['listing.name' => (string) $f['name'], 'listing.category' => (string) $f['category'], 'listing.description' => (string) ($info['description'] ?? $f['description'] ?? ''), 'listing.phone' => 'ends '.substr(preg_replace('/\D/', '', (string) $f['phone']), -4), 'listing.hours' => json_encode(data_get($info, 'work_time.work_hours.timetable') ?? $f['work_hours']), 'listing.address' => (string) $f['address'], 'search.keywords' => implode('; ', (array) $f['keywords'])];
        $e['search.rankings'] = implode(' | ', array_map(fn ($s) => "{$s['keyword']}: found at {$s['found']} of {$s['total']} sampled locations, in the first three at {$s['top3']}", $visibility));
        if (! empty($info['services'])) {
            $e['listing.services'] = mb_substr(json_encode($info['services']), 0, 1500);
        }
        foreach (array_slice((array) $f['website_pages'], 0, 4) as $i => $p) {
            $e['website.p'.($i + 1)] = mb_substr($p['url'].' | title: '.$p['title'].' | '.$p['text'], 0, 8000);
        }
        foreach (array_slice((array) data_get($c, 'reviews.items.0.items', []), 0, 8) as $i => $v) {
            $e['reviews.r'.($i + 1)] = mb_substr('Review: '.($v['review_text'] ?? '').' | Owner reply: '.($v['owner_answer'] ?? '(none)'), 0, 800);
        }
        foreach (array_slice((array) data_get($c, 'posts.items.0.items', []), 0, 6) as $i => $v) {
            $e['posts.p'.($i + 1)] = mb_substr(($v['post_date'] ?? $v['timestamp'] ?? '').' | '.($v['post_text'] ?? $v['snippet'] ?? ''), 0, 600);
        }
        $e['features.list'] = implode(', ', config('profile_assessment.verticals.'.$business['vertical'].'.features', []));
        $e['flags.list'] = implode(' | ', array_map(fn ($x) => $x['label'].': '.$x['explanation'], $base['alerts']));
        $e['findings.list'] = implode(' | ', array_map(fn ($x) => $x['label'].': '.$x['state'].' - '.$x['explanation'], array_filter($base['records'], fn ($x) => in_array($x['state'], ['PASS', 'PARTIAL', 'FAIL'], true) && $x['weight'] > 0)));

        // Only searches that count as customer demand are used to judge the website.
        $demandData = ($evidence['demand'] ?? []);
        $intent = (array) ($evidence['intent'] ?? []);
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

        $ai = (array) ($evidence['ai'] ?? []);
        foreach (array_keys(config('profile_assessment_ai.tasks')) as $task) {
            // A stored judgment made from other ranking figures is asked again, never repeated.
            $basis = in_array('search', (array) config("profile_assessment_ai.tasks.{$task}.evidence"), true) ? hash('sha256', $e['search.rankings']) : null;
            if (in_array($ai[$task]['status'] ?? null, ['success', 'not_run'], true) && ($basis === null || ($ai[$task]['search_basis'] ?? null) === $basis)) {
                continue;
            }
            // Nothing promotional is drafted while the operating status is in doubt.
            if ($task === 'deliverables' && ! $operating['eligible']) {
                $ai[$task] = ['task' => $task, 'status' => 'not_run', 'reason' => 'Operating status is unconfirmed.'];

                continue;
            }
            try {
                $ai[$task] = app(ProfileAssessmentAi::class)->run($task, $e, $r->uuid);
                if ($basis !== null) {
                    $ai[$task]['search_basis'] = $basis;
                }
            } catch (Throwable $x) {
                $ai[$task] = ['task' => $task, 'status' => 'failed', 'reason' => class_basename($x).': '.mb_substr($x->getMessage(), 0, 150)];
            }
            $save($ai);
        }

        foreach ($ai as &$task) {
            foreach ($task['findings'] ?? [] as $id => $finding) {
                $task['findings'][$id] = app(ProfileAssessmentAi::class)->settle($id, $finding, $assessment->vertical($f['category']));
            }
        }
        unset($task);
        $listed = array_values(array_map(strval(...), (array) ($info['additional_categories'] ?? [])));
        if (self::namedCategoryListed((string) $r->business_name, (string) $f['category'], $listed)) {
            foreach ($ai['categories']['findings'] ?? [] as $id => $finding) {
                // Only a shortfall that is about the part the name adds.
                $named = array_diff(GrowthReportCollector::stems((string) $r->business_name), GrowthReportCollector::stems((string) $f['category']));
                if (($finding['state'] ?? null) === 'PARTIAL' && array_intersect($named, GrowthReportCollector::stems((string) ($finding['explanation'] ?? ''))) !== []) {
                    $ai['categories']['findings'][$id] = [...$finding, 'state' => 'UNKNOWN', 'explanation' => ''];
                }
            }
        }
        $obs = $collector->collect($f, $previous, $collected, $ai);
        $result = $assessment->assess($business, $obs, $now, 'public');
        $result['operating'] = $operating;
        $result['review_intelligence'] = $intelligence;
        $result['listing_name'] = (string) ($info['title'] ?? '');
        $result['additional_categories'] = array_values(array_map(strval(...), (array) ($info['additional_categories'] ?? [])));
        $result['rows'] = $this->products($present->rows($result), [(string) $f['category'], ...$result['additional_categories']], (array) ($w['pages'] ?? []));
        $sample = (array) data_get($rv, 'items', []);
        $due = array_filter($sample, fn ($x) => filled($x['owner_answer'] ?? null) || strtotime((string) ($x['timestamp'] ?? '')) <= strtotime((string) data_get($c, 'reviews.collected_at')) - config('profile_assessment.reply_grace_days') * 86400);
        $replies = ['seen' => count(array_filter($sample, fn ($x) => filled($x['owner_answer'] ?? null))), 'due' => count($due), 'inspected' => count($sample)];
        $records = array_column($result['records'], null, 'check');
        preg_match('/median of (\d+) comparable listings is ([\d.]+)/', (string) ($records['reviews.count']['explanation'] ?? ''), $median);
        $context = ['name' => app(WebsiteIdentity::class)->friendlyName((string) $r->business_name, (array) ($w['pages'] ?? [])), 'listing_name' => $result['listing_name'], 'category' => $f['category'], 'rating' => $f['rating'], 'reviews' => $f['review_count'], 'median_reviews' => isset($median[2]) ? (float) $median[2] : null,
            'replies' => $replies, 'visibility' => $visibility, 'booking_links' => $w['booking_links'] ?? []];
        $context['operating'] = $operating;
        $context['website_read'] = ($w['pages'] ?? []) !== [];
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
        $context['demand'] = GrowthReportCollector::unconfirmed($context['demand'], $evidence);
        $result['related_listings'] = array_values($related);
        $context['website_street'] = app(WebsiteIdentity::class)->otherStreet((string) $f['address'], (array) ($w['pages'] ?? []));
        // The website shows another street, and a listing there uses the same website with many more reviews.
        $number = strtok((string) $context['website_street'], ' ');
        $main = $context['website_street'] === null ? [] : array_filter($result['related_listings'], fn (array $x): bool => $x['shares'] === 'website'
            && str_starts_with((string) ($x['address'] ?? ''), $number.' ') && (int) ($x['reviews'] ?? 0) > 5 * max(1, (int) $f['review_count']));
        // Or a listing at this very address, on the same website, holds most of the reviews.
        $twin = $main !== [] ? [] : array_filter($result['related_listings'], fn (array $x): bool => ($x['same_website'] ?? false)
            && (int) ($x['reviews'] ?? 0) > 5 * max(1, (int) $f['review_count']));
        $found = $main ?: $twin;
        $context['main_listing_question'] = $found === [] ? null : ['street' => $context['website_street'], 'same_address' => $main === [], 'reviews' => (int) reset($found)['reviews'], 'top3' => reset($found)['top3']];
        $result['context'] = $context;
        $result['growth'] = app(GrowthPriorities::class)->build($result, $context);

        return ['result' => $result, 'ai' => $ai];
    }

    /**
     * Public data never returns Google's product list, so its absence is not "no products". The row
     * says what the website or the category suggests, for the owner to confirm.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, string>  $categories
     * @param  array<int, array{text?: string}>  $pages
     * @return array<int, array<string, mixed>>
     */
    private function products(array $rows, array $categories, array $pages): array
    {
        $text = implode(' ', array_column($pages, 'text'));
        foreach (config('profile_assessment.product_terms') as $trade => $terms) {
            if (preg_match("/{$trade}/i", implode(' ', $categories)) !== 1) {
                continue;
            }
            $named = array_slice(array_keys(array_filter($terms, fn (string $pattern): bool => preg_match("/{$pattern}/i", $text) === 1)), 0, 4);
            $said = $named !== []
                ? 'Your website mentions '.mb_strtolower(implode(', ', $named)).'. These are suggested product categories until you confirm them.'
                : 'Your business category suggests '.mb_strtolower(implode(', ', array_slice(array_keys($terms), 0, 2))).'. These are suggestions only; we found no product names on your website pages we opened.';

            return array_map(fn (array $row): array => $row['key'] !== 'products' || in_array($row['status'], ['scored', 'not_applicable'], true) ? $row
                : [...$row, 'found' => 'Google’s product list is not available from public data, so we cannot say what it holds. '.$said,
                    'action' => 'Confirm which of these you sell, so a product list can be prepared. Checking the list on Google needs your connected profile.'], $rows);
        }

        return $rows;
    }

    /**
     * The part of the business its name adds to the main category is already listed as a category, so
     * a valid main category is not marked down for leaving it out.
     *
     * @param  array<int, string>  $additional
     */
    public static function namedCategoryListed(string $name, string $primary, array $additional): bool
    {
        $named = array_diff(GrowthReportCollector::stems($name), GrowthReportCollector::stems($primary));

        return array_filter($additional, fn (string $category): bool => array_intersect($named, GrowthReportCollector::stems($category)) !== []) !== [];
    }
}
