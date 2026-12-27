<?php

namespace App\Services\ProfileOptimization\Score\Assessment;

use App\Services\ProfileOptimization\Score\ProfileScoreEvidence;

/**
 * Turns retained evidence, fresh public collection and the 1.3 results into
 * observations. A null or empty provider field is never recorded as missing.
 */
class ProfileObservationCollector
{
    /** 1.3 result => 1.4 check, where both ask the same question. */
    private const CARRIED = [
        'categories.primary_accurate' => 'categories.primary_accurate', 'categories.specificity' => 'categories.specificity',
        'categories.secondary_coverage' => 'categories.additional_coverage', 'categories.no_irrelevant' => 'categories.no_irrelevant',
        'categories.consistency' => 'categories.offering_consistency',
        'services.core_coverage' => 'services.core_coverage', 'services.commercial_coverage' => 'services.commercial_coverage',
        'products.coverage' => 'products.coverage',
        'keywords.intent_mapping' => 'keywords.intent_alignment', 'keywords.local_relevance' => 'keywords.geographic',
        'keywords.natural_language' => 'keywords.natural', 'keywords.website_relevance' => 'keywords.website_content',
        'description.core_business' => 'description.offering_clear', 'description.offerings' => 'description.confirmed_offerings',
        'description.local_context' => 'description.location_context', 'description.customer_language' => 'description.readable',
        'description.accuracy_compliance' => 'description.compliant_content',
        'reviews.reply_quality' => 'reviews.reply_quality', 'reviews.count' => 'reviews.count', 'reviews.rating' => 'reviews.rating',
        'photos.quantity' => 'photos.quantity', 'photos.variety' => 'photos.category_coverage', 'photos.quality' => 'photos.sharpness',
        'photos.authenticity' => 'photos.real_business',
    ];

    public function __construct(private readonly ProfileScoreEvidence $evidence, private readonly ProfileAssessment $assessment) {}

    /**
     * @param  array<string, mixed>  $f  facts from ProfileScoreEvidence
     * @param  array<string, array<string, mixed>>  $previous  1.3 results keyed "category.check"
     * @param  array<string, mixed>  $collected  info, posts and reviews responses
     * @param  array<string, mixed>  $ai  validated task outputs; they only fill checks with no other evidence
     * @return array<string, array<string, mixed>>
     */
    public function collect(array $f, array $previous, array $collected = [], array $ai = []): array
    {
        $o = [];
        $observedAt = $f['observed_at'] ?? null;
        $see = function (string $id, mixed $value, string $ref, string $scope = 'PUBLIC_PROVIDER', array $more = []) use (&$o, $observedAt): void {
            $o[$id] = ['status' => 'observed', 'value' => $value, 'ref' => $ref, 'scope' => $scope, 'source' => strtolower($scope), 'observed_at' => $observedAt, ...$more];
        };
        $mark = function (string $id, string $status, string $note) use (&$o): void {
            $o[$id] = ['status' => $status, 'note' => $note];
        };
        $connected = ($f['mode'] ?? 'public') === 'connected';
        $listingScope = $connected ? 'CONNECTED_GOOGLE' : 'PUBLIC_PROVIDER';

        foreach (self::CARRIED as $old => $new) {
            $result = $previous[$old] ?? null;
            if ($result === null || ! in_array($result['state'], ['PASS', 'PARTIAL', 'FAIL', 'NOT_APPLICABLE'], true)) {
                continue;
            }
            if ($result['state'] === 'NOT_APPLICABLE') {
                $mark($new, 'not_applicable', $result['explanation'] ?? '');

                continue;
            }
            $rule = $this->assessment->catalogue()[$new]['rule'];
            $see($new, $rule === 'ratio' ? (float) ($result['ratio'] ?? config("profile_score.points.{$result['state']}")) : $result['state'], implode(',', $result['evidence'] ?? []),
                ($result['source'] ?? null) === 'ai' ? 'AI_DERIVED_FROM_VERIFIED_EVIDENCE' : $listingScope,
                ['note' => $result['explanation'] ?? null, ...(isset($result['benchmark']) ? ['benchmark' => $result['benchmark']['median']] : [])]);
        }

        // The listing name is judged under identity; this check counts website wording only.
        if (isset($o['keywords.natural'])) {
            $o['keywords.natural'] = [...$o['keywords.natural'], 'ref' => 'website.titles', 'scope' => 'PUBLIC_WEBSITE', 'note' => 'Judged on website wording; the listing name is assessed under identity.'];
        }

        $item = fn (string $key): array => (array) data_get($collected, "{$key}.items.0", []);
        $info = (array) data_get($item('info'), 'items.0', []);
        $collectedAt = data_get($collected, 'info.collected_at', $observedAt);
        $vertical = $this->assessment->vertical($f['category'] ?? null);
        $web = (array) ($collected['web'] ?? []);
        $pages = (array) (($f['website_pages'] ?? []) ?: ($web['pages'] ?? []));
        $text = mb_strtolower(implode(' ', array_column($pages, 'text')).' '.implode(' ', array_column($pages, 'title')));
        $plain = fn (string $value): string => preg_replace('/[^a-z0-9]+/', '', mb_strtolower($value));

        // Identity.
        $name = trim((string) ($f['name'] ?? ''));
        if ($name !== '') {
            $see('identity.name_exists', true, 'listing.name', $listingScope);
            $list = str_contains($name, '|') && substr_count($name, '&') >= 2;
            $simple = preg_match('/[|]/', $name) !== 1 && str_word_count($name) <= 6;
            foreach (['identity.no_service_list', 'identity.no_keywords'] as $id) {
                if ($list || $simple) {
                    $see($id, ! $list, 'listing.name', $listingScope);
                }
            }
            $see('identity.no_promotion', preg_match('/\b(best|cheap(est)?|#1|no\.? ?1|top rated|free|discount|24\/7)\b/i', $name) !== 1, 'listing.name', $listingScope);
            $see('identity.no_contact_details', preg_match('/(\d{3}\D?\d{3}\D?\d{4}|https?:|www\.|\.(com|nyc|net)\b)/i', $name) !== 1, 'listing.name', $listingScope);
            if (preg_match('/\bin [A-Z][A-Za-z]+$/', $name) === 1) {
                $see('identity.no_location_padding', false, 'listing.name', $listingScope);
            } elseif (preg_match('/( - | in |\|)/i', $name) !== 1) {
                $see('identity.no_location_padding', true, 'listing.name', $listingScope);
            }
            $trading = trim((string) preg_replace('/ in [A-Z]+$/i', '', str_contains($name, '|') ? substr($name, strrpos($name, '|') + 1) : $name));
            if ($text !== '' && $plain($trading) !== '' && str_contains($plain($text), $plain($trading))) {
                foreach (['identity.identity_agreement', 'identity.public_consistency'] as $id) {
                    $see($id, str_contains($plain($text), $plain($name)) ? true : 'partial', 'website.title', 'PUBLIC_WEBSITE', ['note' => "The website uses the name {$trading}."]);
                }
            }
        }

        // Categories and services.
        if (filled($f['category'] ?? null)) {
            $see('categories.primary_exists', true, 'listing.category', $listingScope);
        }
        $services = $info['services'] ?? ($f['services'] ?? null);
        if ($this->evidence->offers($f, 'services') === false) {
            foreach (array_keys($this->assessment->catalogue()) as $id) {
                if (str_starts_with($id, 'services.')) {
                    $mark($id, 'not_applicable', 'A service list does not apply to this kind of business.');
                }
            }
        } elseif (is_array($services) && $services !== []) {
            $names = array_map(fn (mixed $s): string => trim((string) (is_array($s) ? ($s['title'] ?? $s['name'] ?? '') : $s)), $services);
            $see('services.exists', true, 'listing.services', $listingScope, ['observed_at' => $collectedAt]);
            $see('services.listed_count', count($names), 'listing.services');
            $o['services.exists']['note'] = 'Your listing shows '.count($names).' '.(count($names) === 1 ? 'service' : 'services').', for example '.collect($names)->take(3)->join(', ', ' and ').'.';
            // "Plumbing Repair Work" and "Any Plumbing Repairs" are one service; "Plumbing Plumbing" is a broken entry.
            $trade = preg_split('/\W+/', mb_strtolower((string) ($f['category'] ?? '')));
            $words = fn (string $name): array => preg_split('/\W+/', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY);
            $keys = array_map(function (string $name) use ($words, $trade, $plain): string {
                $kept = array_map(fn (string $w): string => rtrim($w, 's'), array_diff($words($name), $trade, ['any', 'work', 'and']));
                sort($kept);

                return $kept === [] ? $plain($name) : implode(' ', $kept);
            }, $names);
            $repeated = array_filter($names, fn (string $name): bool => count($words($name)) !== count(array_unique($words($name))));
            $twice = array_values(array_filter($names, fn (string $name, int $i): bool => count(array_keys($keys, $keys[$i], true)) > 1, ARRAY_FILTER_USE_BOTH));
            $doubtful = array_slice(array_values(array_unique([...array_values($repeated), ...$twice])), 0, 4);
            $see('services.no_duplicates', $doubtful === [], 'listing.services', $listingScope, $doubtful === [] ? [] : ['note' => 'Entries in your service list that look repeated: “'.implode('”, “', $doubtful).'”.']);
            $see('services.compliant', preg_match('/(\$\s?\d|\d{3}\D?\d{3}\D?\d{4})/', implode(' | ', $names)) !== 1, 'listing.services');
        }
        if ($this->evidence->offers($f, 'products') === false) {
            foreach (array_keys($this->assessment->catalogue()) as $id) {
                if (str_starts_with($id, 'products.')) {
                    $mark($id, 'not_applicable', 'A product catalogue does not apply to this kind of business.');
                }
            }
        }

        // Website-advertised services are a separate class of evidence, never an owner-confirmed list.
        $advertised = (array) ($f['advertised_services'] ?? []);
        if ($advertised !== [] && ! isset($o['services.exists'])) {
            $mark('services.exists', 'unavailable', 'Your website advertises '.collect($advertised)->join(', ', ' and ').'.');
        }

        // Description.
        $description = (string) ($info['description'] ?? $f['description'] ?? '');
        if ($description !== '') {
            $see('description.exists', true, 'listing.description', $listingScope);
            $see('description.length', mb_strlen($description) <= 750, 'listing.description', $listingScope, ['note' => mb_strlen($description).' characters.']);
            $see('description.no_links', preg_match('/(https?:\/\/|www\.|<[a-z\/])/i', $description) !== 1, 'listing.description', $listingScope);
            $see('description.no_superlatives', preg_match('/\b(best|#1|number one|unbeatable|cheapest|guaranteed)\b/i', $description) === 1 ? 'PARTIAL' : 'PASS', 'listing.description', $listingScope);
        }

        $unsupported = (new WebsiteIdentity)->descriptionConflicts($description, $pages);
        if ($unsupported !== []) {
            $mark('identity.public_consistency', 'conflict', 'Your listing description mentions '.implode(' and ', $unsupported).'; the website pages we opened do not. Check the description is current.');
        }

        $this->reviews($collected, $see, $mark);
        $this->posts($collected, $see, $mark);

        // Contact, address and website.
        $phone = (string) ($f['phone'] ?? '');
        if ($phone !== '' || filled($f['website'] ?? null)) {
            $see('phone.primary_method', true, 'listing.contact', $listingScope);
        }
        if ($phone !== '') {
            $see('phone.primary_phone', true, 'listing.phone', $listingScope);
            $see('phone.format', preg_match('/^\+?1?\D?\d{3}\D?\d{3}\D?\d{4}$/', $phone) === 1, 'listing.phone', $listingScope);
        }
        $match = $previous['contact.consistency'] ?? null;
        if (in_array($match['state'] ?? null, ['PARTIAL', 'FAIL'], true)) {
            $mark('phone.website_match', 'conflict', $match['explanation'].' Different numbers can be correct, so please confirm which to use.');
            $mark('phone.no_conflicts', 'conflict', $match['explanation']);
        } elseif (($match['state'] ?? null) === 'PASS') {
            $see('phone.website_match', $match['state'], 'listing.phone,website.phone', 'PUBLIC_WEBSITE', ['note' => $match['explanation']]);
            $see('phone.no_conflicts', $match['state'] === 'PASS', 'listing.phone,website.phone', 'PUBLIC_WEBSITE', ['note' => $match['explanation']]);
        }

        $address = (string) ($f['address'] ?? '');
        if ($address !== '') {
            // Only a business customers visit is expected to show one; a hidden address is never a deficiency.
            if (in_array($vertical, ['restaurant', 'hotel', 'retail', 'dental_health', 'veterinary', 'beauty', 'automotive'], true)) {
                $see('address.address_available', true, 'listing.address', $listingScope);
            }
            $storefront = in_array($vertical, ['restaurant', 'hotel', 'retail', 'dental_health', 'veterinary', 'beauty', 'automotive'], true);
            if (! $storefront && preg_match('/^\s*\d/', $address) !== 1) {
                // A business that travels to customers may rightly show no street address.
                $mark('address.complete', 'not_applicable', 'No street address is shown, which is right for a business that travels to customers.');
            } else {
                $see('address.complete', preg_match('/\d+.*,.*\b[A-Z]{2} \d{5}/', $address) === 1, 'listing.address', $listingScope);
            }
            if ((new WebsiteIdentity)->showsStreet($address, $pages)) {
                $see('address.website_match', true, 'website.address', 'PUBLIC_WEBSITE');
            }
        }
        if (($f['related_listings'] ?? []) !== []) {
            $mark('address.no_conflicts', 'conflict', 'A second address or listing is unresolved.');
        }
        if (filled($f['listing_id'] ?? null)) {
            $see('address.listing_identity', true, 'listing.place_id', $listingScope);
        }

        $website = (string) ($f['website'] ?? '');
        if ($website !== '') {
            $see('website.exists', true, 'listing.website', $listingScope);
        } else {
            $mark('website.exists', 'unavailable', 'No website was listed in the public data we retrieved.');
        }
        if ($pages !== []) {
            $see('website.loads', true, 'website.p1', 'PUBLIC_WEBSITE');
            $digits = substr(preg_replace('/\D/', '', $phone), -10);
            if ($digits !== '' && str_contains(preg_replace('/\D/', '', $text), $digits)) {
                $see('website.owned', true, 'website.phone', 'PUBLIC_WEBSITE');
                $see('website.contact_visible', true, 'website.phone', 'PUBLIC_WEBSITE');
            }
            if (str_starts_with((string) ($pages[0]['url'] ?? ''), 'https://')) {
                $see('website.https', true, 'website.p1', 'PUBLIC_WEBSITE');
            }
        }

        $this->website($web, $f, $vertical, $see, $mark);

        $named = array_column((array) ($f['website_services'] ?? []), 'name');
        if ($named !== [] && ! isset($o['services.exists']) && $this->evidence->offers($f, 'services') !== false) {
            $mark('services.exists', 'unavailable', 'Your website names '.collect($named)->take(5)->join(', ', ' and ').'. None is confirmed as a Google service.');
        }

        // Booking and actions.
        foreach (['actions.action_available' => 'booking.action_available', 'actions.links_work' => 'booking.accessible'] as $old => $new) {
            if (in_array($previous[$old]['state'] ?? null, ['PASS', 'PARTIAL', 'FAIL'], true)) {
                $see($new, ['PASS' => true, 'PARTIAL' => 'partial', 'FAIL' => false][$previous[$old]['state']], implode(',', $previous[$old]['evidence'] ?? []), $listingScope);
            }
        }

        // Hours.
        $hours = $info['work_time']['work_hours']['timetable'] ?? $f['work_hours'] ?? null;
        $schedule = (new HoursSchedule)->read($hours, $collectedAt);
        if ($schedule['known']) {
            $holiday = $schedule['holiday'] === null ? '' : " Checked in the week of {$schedule['holiday']}, so holiday hours may be showing.";
            $stated = (new HoursSchedule)->websiteStatement(implode(' ', array_column($pages, 'text')));
            if ($stated !== null) {
                $holiday = " Your website states: “{$stated}”.".($schedule['holiday'] === null ? '' : " Your listing was read in the week of {$schedule['holiday']}, so the listed times may be holiday hours.");
            }
            $see('hours.regular', true, 'listing.hours', $listingScope, ['note' => "Listed hours: {$schedule['summary']}.{$holiday}"]);
            // A closed day is stated hours; only a day the source did not return is missing.
            $see('hours.all_days', $schedule['stated'] >= 7 ? 'PASS' : 'PARTIAL', 'listing.hours', $listingScope, ['note' => "{$schedule['stated']} of 7 days stated."]);
            if ($schedule['open_days'] < 7 && $schedule['holiday'] === null && preg_match('/open (7|seven) days/', $text) === 1) {
                $mark('hours.all_days', 'conflict', "Your website says you are open 7 days a week, while your listing showed opening times for {$schedule['open_days']} days. Please confirm.");
            }
            $allDay = count(array_filter($schedule['days'], fn (array $d): bool => $d['state'] === 'open_24')) === 7;
            if ($allDay && str_contains($text, 'emergency')) {
                $mark('hours.emergency', 'conflict', 'Your listing shows open 24 hours every day. Your website advertises emergency service.');
            }
        } else {
            $mark('hours.regular', 'unavailable', 'Your listing showed no opening hours when checked.');
        }

        // Photos and integrity.
        if (isset($info['total_photos']) || isset($f['photo_count'])) {
            $count = (int) ($info['total_photos'] ?? $f['photo_count']);
            $target = config('profile_assessment.photo_targets.'.($vertical ?? 'default')) ?? config('profile_assessment.photo_targets.default');
            $see('photos.total_count', $count, 'listing.total_photos');
            // Competitor counts stay context; the measure is Google's suggestion of three per relevant kind.
            $see('photos.quantity', min(1, $count / $target), 'listing.total_photos', $listingScope, ['observed_at' => $collectedAt,
                'note' => number_format($count).' public '.($count === 1 ? 'photo is' : 'photos are').' listed'.($count < $target ? "; we suggest at least {$target} for your kind of business" : '').'. Their content and dates were not assessed. Videos: none can be seen in public data, which does not show there are none.', 'benchmark' => $o['photos.quantity']['benchmark'] ?? null]);
        }
        if (isset($info['is_claimed'])) {
            $see('integrity.verification', $info['is_claimed'] ? 'claimed (public flag, not proof of verification)' : 'public source shows it as unclaimed; needs owner confirmation', 'listing.is_claimed', 'PUBLIC_PROVIDER', ['concern' => ! $info['is_claimed']]);
        }
        if (($f['related_listings'] ?? []) !== []) {
            $see('integrity.possible_duplicate', count($f['related_listings']), 'website.contact', 'PUBLIC_PROVIDER', ['concern' => true]);
        }
        if ($vertical !== null) {
            $see('category_features.vertical', $vertical, 'listing.category');
        }

        if ($this->evidence->offers($f, 'products') !== false && preg_grep('#/(products?|collections|shop)/#i', array_column($pages, 'url'))) {
            $mark('products.names', 'unavailable', 'Your website shows a product catalog. That does not show these products are on your Google profile.');
        }
        $mentioned = array_slice(array_column((array) ($ai['service_opportunities']['items'] ?? []), 'title'), 0, 4);
        if (! isset($o['services.exists']) && $mentioned !== [] && $this->evidence->offers($f, 'services') !== false) {
            $mark('services.exists', 'unavailable', 'Your website or listing appears to mention '.collect($mentioned)->map(fn (string $s): string => (ctype_upper(substr($s, 1, 1)) ? $s : lcfirst($s)))->join(', ', ' and ').'. None is confirmed as a Google service.');
        }

        $catalogue = $this->assessment->catalogue();
        foreach ($ai as $task) {
            foreach ($task['findings'] ?? [] as $id => $finding) {
                if (! isset($o[$id]) && ($catalogue[$id]['rule'] ?? null) === 'state' && $finding['state'] !== 'UNKNOWN') {
                    $see($id, $finding['state'], implode(',', $finding['evidence']), 'AI_DERIVED_FROM_VERIFIED_EVIDENCE',
                        ['note' => $finding['explanation'], 'confidence' => $finding['confidence']]);
                }
            }
        }

        return $o;
    }

    /** Read-only visit of the listed website: what a visitor on a phone meets. */
    private function website(array $web, array $f, ?string $vertical, callable $see, callable $mark): void
    {
        if ($web === []) {
            return;
        }
        $more = ['observed_at' => $web['collected_at'] ?? null];
        $site = fn (string $id, mixed $value, string $note = '') => $see($id, $value, 'website.visit', 'PUBLIC_WEBSITE', $note === '' ? $more : [...$more, 'note' => $note]);
        if (isset($web['error']) || ! isset($web['status']) || in_array($web['status'], [401, 403, 429], true)) {
            $mark('website.loads', 'provider_error', 'The website could not be checked.');

            return;
        }
        $site('website.loads', $web['status'] < 400);
        if ($web['status'] >= 400) {
            return;
        }
        $site('website.https', (bool) $web['https']);
        $fits = $web['overflow'] <= 1;
        $site('website.mobile_usable', $web['viewport_meta'] && $fits ? 'PASS' : ($web['viewport_meta'] || $fits ? 'PARTIAL' : 'FAIL'));
        $site('website.readable', $web['small_text'] <= 0.1 ? 'PASS' : ($web['small_text'] <= 0.3 ? 'PARTIAL' : 'FAIL'));
        if ($web['menu']) {
            $site('website.mobile_navigation', 'PASS');
        }
        // A timeout proves nothing; only an error page counts as broken.
        $answered = array_filter((array) $web['links'], fn (array $l): bool => $l['status'] > 0);
        if ($answered !== []) {
            $site('website.no_broken_pages', array_filter($answered, fn (array $l): bool => $l['status'] >= 400) === []);
        }
        $site('website.performance', $web['load_ms'] <= 2500 ? 'PASS' : ($web['load_ms'] <= 5000 ? 'PARTIAL' : 'FAIL'), 'Single load test on a phone-sized screen.');

        // Links can be URL-encoded; decode first so an encoded space never becomes digits.
        $ten = fn (string $value): string => substr(preg_replace('/\D/', '', rawurldecode($value)), -10);
        $listed = $ten((string) ($f['phone'] ?? ''));
        $dialable = array_values(array_unique(array_filter(array_map($ten, (array) ($web['tel_links'] ?? [])))));
        // Numbers the site labels as another branch do not belong to this listing.
        $branches = (new WebsiteIdentity)->numbers((array) $web['pages'], (string) ($f['name'] ?? ''));
        $here = array_values(array_diff($dialable, array_map('strval', array_keys($branches['other_branch']))));
        // Whether a number can be tapped is separate from whether it is the listing's number.
        $broken = (new WebsiteIdentity)->badTelLink($web);
        $site('phone.click_to_call', $dialable === [] ? false : ($broken === null ? true : 'partial'), $broken ?? '');
        if ($listed !== '') {
            $onPage = str_contains(preg_replace('/\D/', '', implode(' ', array_column((array) $web['pages'], 'text'))), $listed);
            if (in_array($listed, $dialable, true) || $onPage) {
                $see('phone.website_match', 'PASS', 'listing.phone,website.phone', 'PUBLIC_WEBSITE',
                    [...$more, 'note' => count($here) > 1 ? 'Your listing number appears on your website, along with other numbers for this location.' : 'Your website shows the same phone number as your listing.']);
                $see('phone.no_conflicts', true, 'listing.phone,website.phone', 'PUBLIC_WEBSITE', $more);
                $site('website.owned', true);
            } elseif ($here !== []) {
                $excluded = $branches['other_branch'] === [] ? '' : ' Numbers your website labels '.implode(', ', array_unique($branches['other_branch'])).' were left out.';
                // A site that prints another street address is not describing this listing's location.
                $elsewhere = (new WebsiteIdentity)->otherStreet((string) ($f['address'] ?? ''), (array) $web['pages']);
                $where = $elsewhere === null ? 'for this location the website pages we opened show ' : "your website, which gives a different address ({$elsewhere}), shows ";
                $mark('phone.website_match', 'conflict', 'Your Google listing shows a phone number ending '.substr($listed, -4).'; '.$where.collect($here)->map(fn (string $n): string => 'one ending '.substr($n, -4))->join(', ', ' and ').'.'.$excluded.' A different number can be correct (departments or call tracking), so please confirm.');
                $mark('phone.no_conflicts', 'conflict', 'Different numbers were seen.');
            }
        }

        if (($web['tel_links'] ?? []) !== [] || ($web['forms'] ?? 0) > 0 || ($web['booking_links'] ?? []) !== []) {
            $site('booking.action_available', true);
        }
        if (($web['booking_links'] ?? []) !== []) {
            // A booking or ordering link is itself a way to enquire.
            $site('website.enquiry_path', 'PASS');
            $site('website.booking_link', true);
        } elseif (in_array($vertical, ['restaurant', 'hotel', 'dental_health', 'veterinary', 'beauty'], true)) {
            $site('website.booking_link', 'partial', 'No booking or ordering link was found on the pages opened.');
        }

        $names = fn (array $links): string => collect($links)->map(fn (array $l): string => match (true) {
            str_contains($l['url'], 'facebook') => 'Facebook', str_contains($l['url'], 'instagram') => 'Instagram', str_contains($l['url'], 'youtube') => 'YouTube',
            str_contains($l['url'], 'tiktok') => 'TikTok', str_contains($l['url'], 'linkedin') => 'LinkedIn', str_contains($l['url'], 'pinterest') => 'Pinterest', default => 'X',
        })->unique()->values()->join(', ', ' and ');
        $social = (array) ($web['social'] ?? []);
        $mark('social.profile_links', 'unavailable', $social === [] ? 'Your website pages we opened link to no social accounts.' : 'Your website links to '.$names($social).'.');
        // Social networks often refuse automated visits, so only a clear answer counts.
        $dead = array_filter($social, fn (array $l): bool => in_array($l['status'], [404, 410], true));
        $live = array_filter($social, fn (array $l): bool => $l['status'] >= 200 && $l['status'] < 400);
        if ($dead !== [] || $live !== []) {
            $site('social.accessible', $dead === []);
        }
    }

    private function reviews(array $collected, callable $see, callable $mark): void
    {
        $result = (array) data_get($collected, 'reviews.items.0', []);
        $items = (array) ($result['items'] ?? []);
        $at = data_get($collected, 'reviews.collected_at');
        if (isset($collected['reviews']['error'])) {
            $mark('reviews.latest', 'provider_error', 'The review source could not be read.');
        }
        // A customer saying the business has closed outranks every growth suggestion, but stays an allegation.
        $status = (new OperatingStatus)->assess(null, $items);
        if ($status['reports'] > 0) {
            $see('integrity.closure', $status['reports'].' public reviews allege closure', 'reviews.closure', 'PUBLIC_PROVIDER', ['concern' => true, 'note' => $status['note'].' Please confirm you are open.']);
        }

        $rows = [];
        // Quality is read from the newest reviews only, and one or two replies are too few to judge a habit.
        $read = count(array_filter(array_slice($items, 0, 8), fn (array $row): bool => filled($row['owner_answer'] ?? null)));
        if ($items !== [] && $read < 3) {
            $answered = count(array_filter($items, fn (array $row): bool => filled($row['owner_answer'] ?? null)));
            $mark('reviews.reply_quality', 'unavailable', $answered === 0
                ? 'No owner replies were seen in the '.count($items).' '.(count($items) === 1 ? 'review' : 'reviews').' inspected.'
                : 'Too few replies among the newest reviews to judge how well they respond.');
        }
        foreach ($items as $row) {
            $time = strtotime((string) ($row['timestamp'] ?? ''));
            if ($time !== false) {
                $rows[] = ['time' => $time, 'reply' => filled($row['owner_answer'] ?? null), 'replied_at' => strtotime((string) ($row['owner_timestamp'] ?? '')) ?: null];
            }
        }
        if ($rows === [] || ($now = strtotime((string) $at)) === false) {
            return;
        }
        $more = ['observed_at' => $at];
        $see('reviews.latest', date('c', max(array_column($rows, 'time'))), 'reviews.newest', 'PUBLIC_PROVIDER', $more);

        // The sample is newest-first. A window is complete only if the sample reaches past it or holds every review.
        $complete = count($rows) >= (int) ($result['reviews_count'] ?? PHP_INT_MAX);
        $oldest = min(array_column($rows, 'time'));
        $within = fn (int $from, int $to): int => count(array_filter($rows, fn (array $r): bool => $r['time'] > $now - $to * 86400 && $r['time'] <= $now - $from * 86400));
        foreach ([30, 60, 90] as $days) {
            if ($complete || $oldest < $now - $days * 86400) {
                $count = $within(0, $days);
                $see("reviews.new_{$days}", $days === 90 ? min(1, $count / config('profile_assessment.review_activity_target_90_days')) : $count, 'reviews.sample', 'PUBLIC_PROVIDER', [...$more, 'note' => "{$count} new reviews in {$days} days."]);
            }
        }
        if ($complete || $oldest < $now - 90 * 86400) {
            $periods = count(array_filter([$within(0, 30), $within(30, 60), $within(60, 90)]));
            $see('reviews.consistency', $periods / 3, 'reviews.sample', 'PUBLIC_PROVIDER', [...$more, 'note' => "New reviews in {$periods} of the last 3 months."]);
        }

        $grace = $now - config('profile_assessment.reply_grace_days') * 86400;
        $due = array_filter($rows, fn (array $r): bool => $r['reply'] || $r['time'] <= $grace);
        if ($due !== []) {
            $replied = count(array_filter($due, fn (array $r): bool => $r['reply']));
            $note = "{$replied} of ".count($due).' inspected reviews that are more than a week old have a reply.';
            $see('reviews.reply_coverage', $replied / count($due), 'reviews.sample', 'PUBLIC_PROVIDER', [...$more, 'note' => $note]);
            $see('reviews.unanswered', count($due) - $replied, 'reviews.sample', 'PUBLIC_PROVIDER', $more);
        }
        if ($due === []) {
            $mark('reviews.reply_coverage', 'unavailable', 'None of the '.count($rows).' newest reviews has a reply yet. All are less than a week old, so none is overdue and this is not scored.');
        }
        // A reply dated before its review is not a usable response time.
        $timed = array_filter($rows, fn (array $r): bool => $r['reply'] && $r['replied_at'] !== null && $r['replied_at'] >= $r['time'] - 86400);
        if ($timed !== []) {
            $prompt = count(array_filter($timed, fn (array $r): bool => config('profile_assessment.reply_prompt_days') * 86400 >= $r['replied_at'] - $r['time']));
            $see('reviews.reply_timing', $prompt / count($timed), 'reviews.sample', 'PUBLIC_PROVIDER', [...$more, 'note' => "{$prompt} of ".count($timed).' dated replies arrived within a week.']);
        }
    }

    private function posts(array $collected, callable $see, callable $mark): void
    {
        $items = (array) data_get($collected, 'posts.items.0.items', []);
        $at = data_get($collected, 'posts.collected_at');
        if (isset($collected['posts']['error'])) {
            $mark('posts.latest', 'provider_error', 'The post source could not be read.');

            return;
        }
        $now = strtotime((string) $at);
        $time = fn (array $p): int|false => strtotime((string) ($p['timestamp'] ?? $p['post_date'] ?? ''));
        // Only published content is live. Public records carry no status; connected ones do.
        $live = array_values(array_filter($items, fn (array $p): bool => in_array(strtolower((string) ($p['status'] ?? '')), ['', 'live', 'published'], true)
            && ($now === false || $time($p) === false || $time($p) <= $now + 86400)));
        $times = array_values(array_filter(array_map($time, $live)));
        if ($times === [] || $now === false) {
            $mark('posts.latest', 'unavailable', 'No posts were returned. That does not show the business has none.');

            return;
        }
        $more = ['observed_at' => $at];
        $within = fn (int $from, int $to): int => count(array_filter($times, fn (int $t): bool => $t > $now - $to * 86400 && $t <= $now - $from * 86400));
        $age = (int) floor(($now - max($times)) / 86400);
        $windows = [];
        foreach ([30, 60, 90] as $days) {
            if (count($items) < 20 || min($times) < $now - $days * 86400) {
                $windows[] = $within(0, $days)." in the last {$days} days";
            }
        }
        $see('posts.latest', date('c', max($times)), 'posts.newest', 'PUBLIC_PROVIDER', [...$more, 'note' => count($live).' posts returned by public data were inspected. The newest is dated '.date('F j, Y', max($times))." ({$age} days before this check)".($age > 90 ? ', so none of them is recent' : ($windows === [] ? '' : '; '.implode(', ', $windows))).'.']);
        // A newest-first sample that reaches past the window counts it completely.
        if (min($times) < $now - 90 * 86400 || count($items) < 20) {
            $count = $within(0, 90);
            $see('posts.activity_90', min(1, $count / config('profile_score.posts_target_per_90_days')), 'posts.sample', 'PUBLIC_PROVIDER', [...$more, 'note' => "{$count} posts in 90 days."]);
            $periods = count(array_filter([$within(0, 30), $within(30, 60), $within(60, 90)]));
            $see('posts.consistency', $periods / 3, 'posts.sample', 'PUBLIC_PROVIDER', $more);
        }
        $linked = count(array_filter($live, fn (array $p): bool => filled($p['links'] ?? null)));
        $see('posts.action_share', $linked / count($live), 'posts.sample', 'PUBLIC_PROVIDER', [...$more, 'note' => "{$linked} of ".count($live).' posts offer a next step.']);
        $ends = array_filter(array_map(fn (array $p): int|false => strtotime((string) ($p['ends_at'] ?? '')), $live));
        if ($ends !== []) {
            $expired = count(array_filter($ends, fn (int $end): bool => $end < $now));
            $see('posts.in_date', $expired === 0, 'posts.sample', 'PUBLIC_PROVIDER', [...$more, 'note' => "{$expired} of ".count($ends).' dated offers or events have ended but still show as live.']);
        }
    }
}
