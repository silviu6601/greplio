<?php

namespace App\Services\ProfileOptimization\Score;

use App\Models\ProspectReport;

/**
 * Turns retained listing evidence into atomic check results without AI.
 * Public sources cannot distinguish empty from unavailable for services,
 * additional categories, attributes, links and posts, so those are UNKNOWN.
 */
class ProfileScoreEvidence
{
    /** @return array<string, mixed> */
    public function factsFromReport(ProspectReport $report): array
    {
        $connected = $report->audit_mode === 'connected';
        $source = (array) ($connected ? $report->profile_snapshot : $report->business_snapshot);
        $public = (array) $report->business_snapshot;
        $list = fn (string $key): mixed => $connected ? ($source[$key] ?? null) : (empty($source[$key]) ? null : $source[$key]);

        return [
            'report_id' => $report->uuid, 'listing_id' => $report->place_id, 'mode' => $connected ? 'connected' : 'public',
            'observed_at' => $public['observed_at'] ?? $report->observed_at?->toIso8601String(),
            'category_id' => data_get($public, 'category_ids.0'),
            'book_online_url' => $source['book_online_url'] ?? null,
            'name' => $source['business_name'] ?? $report->business_name, 'category' => $source['category'] ?? $report->category,
            'phone' => $source['phone'] ?? null, 'website' => $source['website'] ?? null, 'address' => $source['address'] ?? null,
            'latitude' => data_get($public, 'location.latitude'), 'longitude' => data_get($public, 'location.longitude'),
            'work_hours' => $source['work_hours'] ?? null, 'description' => $source['description'] ?? null,
            'services' => $list('services'), 'additional_categories' => $list('additional_categories'),
            'attributes' => $list('current_attributes'), 'products' => $connected ? ($source['products'] ?? null) : null,
            'posts' => data_get($public, 'post_activity.observed') ? data_get($public, 'post_activity.recent') : null,
            'photo_count' => $source['total_photos'] ?? null,
            'rating' => $public['rating'] ?? null, 'review_count' => $public['review_count'] ?? null,
            'reviews' => data_get($public, 'reviews_activity.recent'),
            'competitors' => data_get($report->competitor_intelligence, 'direct', []),
            'website_pages' => array_values(array_map(fn (array $page): array => ['url' => $page['url'] ?? '', 'title' => $page['title'] ?? '', 'text' => $page['text'] ?? ''], (array) data_get($report->website_evidence, 'pages', []))),
            'keywords' => array_values(array_column(array_filter((array) data_get($report->search_demand, 'keywords', []), fn (array $keyword): bool => ($keyword['relevance'] ?? null) === 'relevant'), 'keyword')),
            'service_area_business' => null, 'confirmed_offerings' => null, 'related_listings' => [], 'booking_applicable' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array<string, array<string, mixed>>
     */
    public function results(array $f): array
    {
        $formulas = config('profile_score.formulas');
        $connected = ($f['mode'] ?? 'public') === 'connected';
        $r = [];
        $set = function (string $id, string $state, string $note, array $refs = [], array $more = []) use (&$r): void {
            $r[$id] = ['state' => $state, 'explanation' => $note, 'evidence' => $refs, 'source' => 'deterministic', 'owner_confirmation' => false, ...$more];
        };
        $unknown = fn (string $id, string $note, bool $owner = false) => $set($id, 'UNKNOWN', $note, [], ['owner_confirmation' => $owner]);
        $pages = (array) ($f['website_pages'] ?? []);
        $text = implode(' ', array_column($pages, 'text'));

        filled($f['category'] ?? null)
            ? $set('categories.primary_exists', 'PASS', 'Primary category: '.$f['category'].(filled($f['category_id'] ?? null) ? ' (Google identifier '.$f['category_id'].').' : ' (the source returned no category identifier).'), ['listing.category'])
            : $unknown('categories.primary_exists', 'The category was not available.');
        $unknown('categories.secondary_coverage', 'Additional categories were not returned by the source.', true);
        $unknown('categories.no_irrelevant', 'Additional categories were not returned by the source.');
        if (($f['additional_categories'] ?? null) === []) {
            $set('categories.no_irrelevant', 'PASS', 'No additional categories are set.', ['listing.additional_categories']);
        }

        $services = $f['services'] ?? null;
        foreach (['services' => 'service', 'products' => 'product'] as $category => $noun) {
            $offered = $this->offers($f, $category);
            foreach (array_keys(config("profile_score.categories.{$category}.checks")) as $key) {
                $offered === false
                    ? $set("{$category}.{$key}", 'NOT_APPLICABLE', "A {$noun} list does not apply to this kind of business.")
                    : $unknown("{$category}.{$key}", "The source does not show whether {$noun}s are listed.", true);
            }
        }

        $names = function (array $items): array {
            $names = array_map(fn (mixed $item): string => mb_strtolower(trim((string) (is_array($item) ? ($item['name'] ?? '') : $item))), $items);

            return array_values(array_unique(array_filter($names)));
        };

        if ($this->offers($f, 'services') !== false && is_array($services)) {
            $listed = $names($services);
            $set('services.exists', $listed === [] ? 'FAIL' : 'PASS', count($listed).' distinct services listed.', ['listing.services']);
            $confirmed = $f['confirmed_offerings'] ?? null;
            if (is_array($confirmed) && $confirmed !== []) {
                foreach (['core_coverage' => 'core', 'commercial_coverage' => 'commercial'] as $check => $group) {
                    $wanted = array_map('mb_strtolower', (array) ($confirmed[$group] ?? []));
                    if ($wanted !== []) {
                        $ratio = count(array_intersect($wanted, $listed)) / count($wanted);
                        $set("services.{$check}", $this->stateFor($ratio), 'Confirmed services listed: '.round($ratio * 100).'%.', ['listing.services', 'owner.offerings'], ['ratio' => $ratio]);
                    }
                }
            }
        }

        $products = $f['products'] ?? null;
        if ($this->offers($f, 'products') !== false && is_array($products)) {
            $listed = $names($products);
            $set('products.exists', $listed === [] ? 'FAIL' : 'PASS', count($listed).' distinct products listed.', ['listing.products']);
            $items = array_values(array_filter($products, is_array(...)));
            if ($items !== []) {
                foreach (['names_descriptions' => 'description', 'images' => 'image', 'purchase_info' => 'url'] as $check => $field) {
                    $ratio = count(array_filter($items, fn (array $item): bool => filled($item[$field] ?? null))) / count($items);
                    $set("products.{$check}", $this->stateFor($ratio), 'Products with this information: '.round($ratio * 100).'%.', ['listing.products'], ['ratio' => $ratio]);
                }
            }
            $wanted = array_map('mb_strtolower', (array) data_get($f, 'confirmed_offerings.products', []));
            if ($wanted !== []) {
                $ratio = count(array_intersect($wanted, $listed)) / count($wanted);
                $set('products.coverage', $this->stateFor($ratio), 'Confirmed products listed: '.round($ratio * 100).'%.', ['listing.products', 'owner.offerings'], ['ratio' => $ratio]);
            }
        }

        $description = $f['description'] ?? null;
        filled($description)
            ? $set('description.exists', 'PASS', 'A description is published.', ['listing.description'])
            : ($connected && $description === '' ? $set('description.exists', 'FAIL', 'The connected profile has no description.', ['listing.description']) : $unknown('description.exists', 'The description was not available.'));

        $digits = fn (?string $phone): string => substr((string) preg_replace('/\D/', '', (string) $phone), -10);
        preg_match_all('/(?<!\d)(?:\+?1[\s.\-]?)?\(?\d{3}\)?[\s.\-]\d{3}[\s.\-]\d{4}(?!\d)/u', $text, $found);
        $sitePhones = array_values(array_unique(array_map($digits, $found[0])));
        $listingPhone = $digits($f['phone'] ?? null);

        filled($f['phone'] ?? null) || filled($f['website'] ?? null)
            ? $set('contact.primary_contact', 'PASS', 'A phone number or website is shown.', ['listing.phone', 'listing.website'])
            : ($connected ? $set('contact.primary_contact', 'FAIL', 'No contact method.') : $unknown('contact.primary_contact', 'No contact method was visible.', true));

        if ($listingPhone === '' || $sitePhones === []) {
            $unknown('contact.consistency', 'Two sources were not available to compare.', true);
        } else {
            $state = $sitePhones === [$listingPhone] ? 'PASS' : (in_array($listingPhone, $sitePhones, true) ? 'PARTIAL' : 'FAIL');
            $set('contact.consistency', $state, "Your Google listing shows a phone number ending {$this->tail($listingPhone)}; your website shows ".implode(', ', array_map($this->tail(...), $sitePhones)).'.', ['listing.phone', 'website.phone'], ['owner_confirmation' => $state !== 'PASS']);
        }

        ($f['service_area_business'] ?? null) === true && ($f['address_hidden'] ?? false)
            ? $set('contact.address_suitability', 'PASS', 'Service-area business with a hidden address.', ['listing.address'])
            : $unknown('contact.address_suitability', 'It is not known whether customers are served at the listed address.', true);
        filled($f['website'] ?? null)
            ? $set('contact.destination', 'PASS', 'A website is linked.', ['listing.website'])
            : $unknown('contact.destination', 'No website was visible.', true);
        if (blank($f['listing_id'] ?? null)) {
            $set('contact.identity', 'FAIL', 'The listing is not identified.');
        } elseif (($f['related_listings'] ?? []) !== []) {
            $unknown('contact.identity', 'A related listing or second address is unresolved until the owner confirms it.', true);
        } else {
            $set('contact.identity', 'PASS', 'Listing identified by its Google place ID.', ['listing.place_id']);
        }
        $pages !== []
            ? $set('contact.functional', 'PASS', 'The website loaded when checked.', ['website.p1'])
            : $unknown('contact.functional', 'The website was not checked.');

        $hours = $f['work_hours'] ?? null;
        if (($f['hours_applicable'] ?? true) === false || in_array($f['category'] ?? null, config('profile_score.applicability.no_regular_hours_categories'), true)) {
            foreach (['regular', 'complete', 'consistency', 'special_hours', 'availability'] as $key) {
                $set("hours.{$key}", 'NOT_APPLICABLE', 'Regular hours do not apply to this business.');
            }
        } else {
            if (is_array($hours) && $hours !== []) {
                $set('hours.regular', 'PASS', 'Regular hours are shown.', ['listing.hours']);
                $set('hours.complete', count($hours) >= 7 ? 'PASS' : 'PARTIAL', count($hours).' of 7 days stated.', ['listing.hours']);
                $unknown('hours.consistency', 'No published weekly schedule or owner confirmation to compare with.', true);
            } else {
                $unknown('hours.regular', 'Hours were not visible.', true);
                $unknown('hours.complete', 'Hours were not visible.');
                $unknown('hours.consistency', 'Hours were not visible.');
            }
            $unknown('hours.special_hours', 'Holiday hours cannot be inspected publicly.');
            $unknown('hours.availability', 'Only the owner can confirm real availability.', true);
        }

        $count = $f['review_count'] ?? null;
        $rating = $f['rating'] ?? null;
        $peers = $this->competitors($f);
        $median = count($peers) >= $formulas['review_count_min_competitors'] ? $this->median(array_column($peers, 'review_count')) : null;

        if (is_numeric($count) && $median !== null && $median > 0) {
            $ratio = min(1, $count / $median);
            $set('reviews.count', $ratio >= 1 ? 'PASS' : ($ratio <= 0 ? 'FAIL' : 'PARTIAL'), "{$count} public reviews; median of ".count($peers)." comparable listings is {$median}.", ['listing.reviews', 'competitors'], ['ratio' => $ratio, 'benchmark' => ['median' => $median, 'sample' => $peers]]);
        } else {
            $unknown('reviews.count', 'No reliable competitor benchmark or review count.');
        }

        if (is_numeric($rating) && is_numeric($count) && $count > 0) {
            $adjusted = ($count * $rating + $formulas['rating_prior_weight'] * $formulas['rating_prior_mean']) / ($count + $formulas['rating_prior_weight']);
            $ratio = max(0, min(1, ($adjusted - $formulas['rating_floor']) / (5 - $formulas['rating_floor'])));
            $set('reviews.rating', $ratio >= 1 ? 'PASS' : ($ratio <= 0 ? 'FAIL' : 'PARTIAL'), number_format((float) $rating, 1)." stars from {$count}; adjusted for sample size: ".number_format($adjusted, 2).'.', ['listing.reviews'], ['ratio' => $ratio]);
        } else {
            $unknown('reviews.rating', 'No rating to assess.');
        }

        $reviews = $f['reviews'] ?? null;
        $dates = array_filter(array_map(fn (array $review): int|false => strtotime((string) ($review['date'] ?? '')), (array) $reviews));
        if ($dates !== [] && ($observed = strtotime((string) ($f['observed_at'] ?? ''))) !== false) {
            $age = (int) floor(($observed - max($dates)) / 86400);
            $set('reviews.recency', $age <= $formulas['recency_pass_days'] ? 'PASS' : ($age <= $formulas['recency_partial_days'] ? 'PARTIAL' : 'FAIL'), "Newest accessible review was {$age} days old when observed.", ['listing.reviews']);
        } else {
            $unknown('reviews.recency', 'Review dates were not accessible.');
        }

        if (is_array($reviews) && $reviews !== []) {
            $replied = count(array_filter($reviews, fn (array $review): bool => (bool) ($review['has_owner_reply'] ?? false)));
            $ratio = $replied / count($reviews);
            $scope = is_numeric($count) && count($reviews) >= $count ? 'complete' : 'sample';
            $set('reviews.response_coverage', $ratio >= 1 ? 'PASS' : ($ratio <= 0 ? 'FAIL' : 'PARTIAL'), "{$replied} of ".count($reviews)." accessible reviews have a reply ({$scope}).", ['listing.reviews'], ['ratio' => $ratio, 'scope' => $scope]);
        } else {
            $unknown('reviews.response_coverage', 'Review replies were not accessible.');
        }
        // A business with no reviews yet has nothing to be recent or to reply to.
        if ($count === 0) {
            foreach (['recency', 'response_coverage', 'reply_quality'] as $key) {
                $set("reviews.{$key}", 'NOT_APPLICABLE', 'There are no reviews yet.');
            }
        }
        $unknown('reviews.themes', is_numeric($count) && $count < $formulas['themes_min_reviews'] ? 'Too few reviews to identify recurring feedback.' : 'Recurring feedback was not assessed.');

        $this->photoResults($f, $set, $unknown);
        $this->postResults($f, $set, $unknown);

        $needsBooking = in_array($f['category'] ?? null, config('profile_score.applicability.booking_categories'), true);
        $booking = $f['book_online_url'] ?? null;

        if ($needsBooking && filled($booking)) {
            $set('actions.action_available', 'PASS', 'Customers can book online.', ['listing.booking']);
        } elseif ($needsBooking && ! ($connected && $booking === '')) {
            $unknown('actions.action_available', 'Customers of this kind of business expect to book or order, and no such link was returned.', true);
        } elseif (filled($f['phone'] ?? null) || filled($f['website'] ?? null)) {
            $set('actions.action_available', $needsBooking ? 'PARTIAL' : 'PASS', $needsBooking ? 'Customers can call or visit the website, but there is no booking or ordering link.' : 'Customers can call or visit the website.', ['listing.phone', 'listing.website']);
        } else {
            $unknown('actions.action_available', 'No action was visible.', true);
        }
        $pages !== []
            ? $set('actions.links_work', 'PASS', 'The website destination loaded. No forms were submitted.', ['website.p1'])
            : $unknown('actions.links_work', 'Destinations were not tested.');
        $unknown('actions.attributes', 'Attributes were not returned by the source.', true);

        return $r;
    }

    /**
     * Whether this business has services or products to list. Null when it cannot be told.
     *
     * @param  array<string, mixed>  $f
     */
    public function offers(array $f, string $kind): ?bool
    {
        if (isset($f['offering_type'])) {
            return in_array($f['offering_type'], [$kind, 'both'], true);
        }

        $category = mb_strtolower((string) ($f['category'] ?? ''));
        $rules = config('profile_score.applicability');
        $matches = fn (string $group): bool => collect($rules[$group])->contains(fn (string $word): bool => preg_match('/\b'.preg_quote($word, '/').'\b/', $category) === 1);

        return match (true) {
            $matches('both') => true,
            $matches('no_catalogue') => $kind === 'services' ? null : false,
            $matches('service_only') => $kind === 'services',
            $matches('product_only') => $kind === 'products',
            default => null,
        };
    }

    private function stateFor(float $ratio): string
    {
        return $ratio >= 1 ? 'PASS' : ($ratio <= 0 ? 'FAIL' : 'PARTIAL');
    }

    private function ageInDays(?string $date, ?string $observedAt): ?int
    {
        $then = strtotime((string) $date);
        $now = strtotime((string) $observedAt);

        return $then === false || $now === false ? null : max(0, (int) floor(($now - $then) / 86400));
    }

    private function recencyShare(int $age, string $kind): float
    {
        foreach (config("profile_score.recency_steps.{$kind}") as $days => $share) {
            if ($age <= $days) {
                return $share;
            }
        }

        return 0.0;
    }

    /**
     * Customer photos never count as the business maintaining its profile.
     *
     * @param  array<string, mixed>  $f
     */
    private function photoResults(array $f, callable $set, callable $unknown): void
    {
        foreach (array_keys(config('profile_score.categories.photos.checks')) as $key) {
            $unknown("photos.{$key}", 'The images or their dates were not available.');
        }
        $count = $f['photo_count'] ?? null;

        if (is_numeric($count) && (int) $count === 0) {
            foreach (array_keys(config('profile_score.categories.photos.checks')) as $key) {
                $set("photos.{$key}", 'FAIL', 'The listing has no photos.', ['listing.photo_count']);
            }

            return;
        }

        $peers = array_values(array_filter(array_column($this->competitors($f), 'photos'), is_numeric(...)));
        if (is_numeric($count) && count($peers) >= config('profile_score.photo_benchmark_min_competitors') && ($median = $this->median($peers)) > 0) {
            $ratio = min(1, $count / $median);
            $set('photos.quantity', $this->stateFor($ratio), "{$count} public photos; median of ".count($peers)." comparable listings is {$median}.", ['listing.photo_count', 'competitors'], ['ratio' => $ratio, 'median' => $median, 'sample_size' => count($peers)]);
        }

        $age = $this->ageInDays($f['latest_owner_photo_date'] ?? null, $f['observed_at'] ?? null);
        if ($age !== null) {
            $share = $this->recencyShare($age, 'photos');
            $set('photos.recency', $this->stateFor($share), "Newest business photo was {$age} days old.", ['listing.photos'], ['ratio' => $share]);
        } elseif (($f['owner_photo_history_complete'] ?? false) && ($f['owner_photo_count'] ?? null) === 0) {
            $set('photos.recency', 'FAIL', 'The business has never added a photo.', ['listing.photos']);
        }

        if (($f['has_logo'] ?? null) !== null && ($f['has_cover'] ?? null) !== null) {
            $share = ((int) $f['has_logo'] + (int) $f['has_cover']) / 2;
            $set('photos.identity', $this->stateFor($share), 'Logo and cover photo checked.', ['listing.photos']);
        }
    }

    /**
     * An empty public answer is not proof that a business never posts.
     *
     * @param  array<string, mixed>  $f
     */
    private function postResults(array $f, callable $set, callable $unknown): void
    {
        $checks = array_keys(config('profile_score.categories.posts.checks'));
        foreach ($checks as $key) {
            $unknown("posts.{$key}", 'No posts were returned; that does not prove none exist.');
        }
        $posts = $f['posts'] ?? null;

        if ($posts === [] && ($f['mode'] ?? 'public') === 'connected') {
            foreach ($checks as $key) {
                $set("posts.{$key}", 'FAIL', 'The connected profile has no posts.', ['listing.posts']);
            }

            return;
        }

        $ages = array_values(array_filter(array_map(fn (array $post): ?int => $this->ageInDays($post['date'] ?? null, $f['observed_at'] ?? null), (array) $posts), fn (?int $age): bool => $age !== null));

        if ($ages === []) {
            return;
        }

        $latest = min($ages);
        $share = $this->recencyShare($latest, 'posts');
        $set('posts.recency', $this->stateFor($share), "Newest accessible post was {$latest} days old.", ['listing.posts'], ['ratio' => $share]);

        $recent = count(array_filter($ages, fn (int $age): bool => $age <= 90));
        $ratio = min(1, $recent / config('profile_score.posts_target_per_90_days'));
        $set('posts.activity_90', $this->stateFor($ratio), "{$recent} accessible posts in the last 90 days.", ['listing.posts'], ['ratio' => $ratio]);

        $periods = count(array_unique(array_map(fn (int $age): int => intdiv($age, 30), array_filter($ages, fn (int $age): bool => $age < 90))));
        $set('posts.consistency', $this->stateFor($periods / 3), "Posts in {$periods} of the last three 30-day periods.", ['listing.posts'], ['ratio' => $periods / 3]);

        $withAction = count(array_filter((array) $posts, fn (array $post): bool => filled($post['link'] ?? $post['links'] ?? null)));
        $ratio = $withAction / count($posts);
        $set('posts.actions', $this->stateFor($ratio), "{$withAction} of ".count($posts).' accessible posts offer a next step.', ['listing.posts'], ['ratio' => $ratio]);
    }

    /**
     * Same category, independent, relevant and within the local market.
     *
     * @param  array<string, mixed>  $f
     * @return array<int, array{name: string, review_count: int}>
     */
    public function competitors(array $f): array
    {
        $formulas = config('profile_score.formulas');
        $rows = [];

        $host = fn (?string $url): string => preg_replace('/^www\./', '', mb_strtolower((string) (parse_url((string) $url, PHP_URL_HOST) ?: $url)));
        $plain = fn (?string $text): string => preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $text));
        $seen = [];
        $related = array_map(fn (array $listing): string => $plain($listing['address'] ?? ''), (array) ($f['related_listings'] ?? []));

        foreach ((array) ($f['competitors'] ?? []) as $row) {
            $identity = $host($row['website'] ?? $row['domain'] ?? '') ?: (string) ($row['place_id'] ?? '');

            // No identity, the audited business, a possible duplicate of it, or a repeat.
            if (blank($row['place_id'] ?? null) || isset($seen[$identity]) || in_array($plain($row['address'] ?? ''), array_filter($related), true)
                || (filled($f['website'] ?? null) && $identity === $host($f['website']))
                || $plain($row['name'] ?? '') === $plain($f['name'] ?? '')) {
                continue;
            }
            if (($row['ownership'] ?? null) !== 'independent' || ! is_numeric($row['review_count'] ?? null)
                || ($row['category'] ?? null) !== ($f['category'] ?? null) || ($row['place_id'] ?? null) === ($f['listing_id'] ?? null)
                || (float) ($row['relevance_confidence'] ?? 0) < $formulas['competitor_min_relevance']) {
                continue;
            }

            $km = isset($row['latitude'], $row['longitude'], $f['latitude'], $f['longitude'])
                ? 111.2 * hypot($row['latitude'] - $f['latitude'], ($row['longitude'] - $f['longitude']) * cos(deg2rad((float) $f['latitude'])))
                : null;

            if ($km === null || $km > $formulas['competitor_max_distance_km']) {
                continue;
            }

            $seen[$identity] = true;
            $rows[] = ['name' => (string) $row['name'], 'review_count' => (int) $row['review_count'], 'photos' => $row['total_photos'] ?? null, 'km' => round($km, 1)];
        }

        return $rows;
    }

    /** @param array<int, int> $values */
    private function median(array $values): float
    {
        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 ? (float) $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }

    private function tail(string $phone): string
    {
        return substr($phone, -4);
    }

    /** @param array<string, mixed> $f */
    public function displayName(array $f): string
    {
        $name = (string) ($f['display_name'] ?? $f['name'] ?? 'our business');

        return str_contains($name, '|') ? trim(substr($name, strrpos($name, '|') + 1)) : $name;
    }

    /**
     * Keeps checks that depend on confirmed offerings UNKNOWN until there are any.
     *
     * @param  array<string, array<string, mixed>>  $results
     * @param  array<string, mixed>  $f
     * @return array<string, array<string, mixed>>
     */
    public function requireConfirmation(array $results, array $f): array
    {
        if (empty($f['confirmed_offerings'])) {
            foreach (config('profile_score.requires_confirmed_offerings') as $id) {
                $results[$id] = [...($results[$id] ?? []), 'state' => 'UNKNOWN', 'explanation' => 'Needs the owner to confirm which services are offered.', 'owner_confirmation' => true];
            }
        }

        return $results;
    }

    /**
     * Up to three opportunities for this business, each from a verified observation,
     * ordered by category weight x customer value x share of points not earned.
     *
     * @param  array<string, mixed>  $f
     * @param  array<string, array<string, mixed>>  $results
     * @param  array<string, mixed>  $score
     * @return array<int, array<string, mixed>>
     */
    public function opportunities(array $f, array $results, array $score): array
    {
        $found = [];
        $add = function (string $key, string $category, string $title, string $observation, string $why, ?float $lost = null) use (&$found, $score): void {
            $data = $score['categories'][$category];
            $lost ??= $data['provisional_internal'] === null ? config('profile_score.unverified_gap_share') : (100 - $data['provisional_internal']) / 100;
            $value = $data['weight'] * config("profile_score.priority.{$category}.customer_value") * $lost;
            $found[] = compact('key', 'category', 'title', 'observation', 'why', 'value');
        };

        $count = $f['review_count'] ?? null;
        $benchmark = $results['reviews.count']['benchmark'] ?? null;
        if (is_numeric($count) && $benchmark !== null && $count < $benchmark['median']) {
            $add('trust', 'reviews', 'Build customer trust', "You have {$count} public ".($count === 1 ? 'review' : 'reviews').'. The median for '.count($benchmark['sample'])." comparable listings is {$benchmark['median']}.", 'Customers comparing businesses have less feedback about you to go on.');
        }

        if (in_array($results['contact.consistency']['state'] ?? null, ['FAIL', 'PARTIAL'], true)) {
            $add('reach', 'contact', 'Make it easier for customers to reach you', $results['contact.consistency']['explanation'], 'A customer who sees two numbers may not know which one to call.');
        } elseif (blank($f['phone'] ?? null) && blank($f['website'] ?? null)) {
            $add('reach', 'contact', 'Make it easier for customers to reach you', 'No phone number or website is visible on the listing.', 'A customer who cannot see how to contact you may choose someone else.', 1.0);
        }

        $advertised = (array) ($f['advertised_services'] ?? []);
        if ($advertised !== [] && empty($f['services'])) {
            $add('services', 'services', 'Help customers discover more of your services', 'Your website advertises '.collect($advertised)->join(', ', ' and ').'. No service list is visible for your Google listing.', 'Customers looking for one of these jobs may not realize you do it.');
        } elseif (($results['services.exists']['state'] ?? null) === 'FAIL') {
            $add('services', 'services', 'Show customers what you offer', 'Your profile lists no services.', 'Customers cannot check that you do the job they need.', 1.0);
        }

        if (($f['photo_count'] ?? null) === 0) {
            $add('photos', 'photos', 'Show customers your work', 'Your listing has no photos.', 'Customers cannot see the standard of your work before contacting you.', 1.0);
        } elseif (in_array($results['photos.authenticity']['state'] ?? null, ['PARTIAL', 'FAIL'], true)) {
            $add('photos', 'photos', 'Show customers your real work', $results['photos.authenticity']['explanation'], 'Customers cannot judge your work from pictures that may not be yours.');
        }
        if (($results['description.exists']['state'] ?? null) === 'FAIL') {
            $add('description', 'description', 'Tell customers what you do', 'Your listing has no description.', 'Customers have to guess whether you suit their job.', 1.0);
        }

        usort($found, fn (array $a, array $b): int => $b['value'] <=> $a['value']);

        return array_slice($found, 0, 3);
    }

    /**
     * Standard drafts for the owner to check; nothing is sent.
     *
     * @param  array<string, mixed>  $f
     * @return array{review_request: string, photo_checklist: array<int, string>}
     */
    public function prepared(array $f): array
    {
        $name = $this->displayName($f);
        $lists = config('profile_score.prepared.photo_checklists');

        return [
            'review_request' => str_replace(':business', $name, config('profile_score.prepared.review_request')),
            'photo_checklist' => $lists[$f['category'] ?? ''] ?? $lists['default'],
        ];
    }

    /**
     * Integrity concerns are reported beside the score; they deduct nothing.
     *
     * @param  array<string, mixed>  $f
     * @param  array<string, array<string, mixed>>  $results
     * @return array<int, array{key: string, title: string, detail: string}>
     */
    public function flags(array $f, array $results): array
    {
        $flags = [];
        $name = (string) ($f['name'] ?? '');

        if (str_contains($name, '|') && substr_count($name, '&') >= 2) {
            $flags[] = ['key' => 'possible_name_policy', 'title' => 'Your business name may break Google’s naming rules', 'detail' => 'The listing name includes a list of services. Google says names should match the real-world business name and that extra information can lead to suspension. This is a possible issue, not a confirmed violation.'];
        }
        if (in_array($results['contact.consistency']['state'] ?? null, ['FAIL', 'PARTIAL'], true)) {
            $flags[] = ['key' => 'contact_conflict', 'title' => 'Contact details differ', 'detail' => 'Your Google listing and website show different phone numbers.'];
        }
        if (($f['related_listings'] ?? []) !== []) {
            $flags[] = ['key' => 'unresolved_listing', 'title' => 'Another listing needs your confirmation', 'detail' => 'A second listing or address was observed. I have not assumed you own it.'];
        }

        return $flags;
    }
}
