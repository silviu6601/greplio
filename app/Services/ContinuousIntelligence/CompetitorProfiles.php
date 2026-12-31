<?php

namespace App\Services\ContinuousIntelligence;

use Illuminate\Support\Str;

/**
 * What is known about each comparable business, field by field. A field that was never observed
 * stays null, and every observed field records when and from where.
 */
class CompetitorProfiles
{
    public const FIELDS = ['categories', 'category_ids', 'services', 'products', 'hours', 'posts', 'website_info'];

    /**
     * Profiles built from the map measurements, keeping anything collected earlier.
     *
     * @param  array<string, mixed>  $observation
     * @return array<string, array<string, mixed>> keyed by place id, most visible first
     */
    public function refresh(array $observation, bool $simulated = false): array
    {
        $held = (array) ($observation['competitors'] ?? []);
        // Test values live only inside a designated simulated scenario.
        $held = $simulated ? $held : $this->genuine($held);
        // Provider-observed competitors are usable before any map scan finishes. A later scan
        // only adds measured visibility; it never deletes the profiles already held.
        $profiles = $held;
        $own = $this->categoryTokens([
            ...(array) data_get($observation, 'business.categories', []),
            ...(array) data_get($observation, 'business.direct_categories', []),
        ]);

        foreach ($observation['ranking'] as $keyword => $scan) {
            foreach ($scan['competitors'] as $c) {
                $id = $this->identity($c);
                $existing = $id === '' ? null : $this->sameProfile($profiles, $c);
                if ($existing !== null) {
                    // The scan supplies the authoritative place id for a profile previously keyed
                    // only by its Google client id, or vice versa; one identity, never two.
                    $id = $existing;
                }
                if ($id === '' && $existing === null) {
                    continue;
                }
                $profile = $profiles[$id] ?? [
                    'place_id' => $c['place_id'] ?? null, 'name' => $c['name'], 'cid' => $c['cid'] ?? null, 'website' => $c['website'] ?? null,
                    ...array_fill_keys(self::FIELDS, null),
                    'rating' => $c['rating'] ?? null, 'reviews' => $c['review_count'] ?? null, 'visibility' => [], 'sources' => [], 'comparable' => null,
                ];
                if ($profile['place_id'] === null && filled($c['place_id'] ?? null)) {
                    $profile['place_id'] = $c['place_id'];
                }
                if ($profile['cid'] === null && filled($c['cid'] ?? null)) {
                    $profile['cid'] = $c['cid'];
                }
                $profile['visibility'][$keyword] = $c['top3'];
                $profile['comparable'] = (bool) ($c['comparable'] ?? $c['direct'] ?? true);
                $at = $scan['observed_at'] ?? now()->toIso8601String();

                // A valid Maps reading fills a missing field or a newer one; a listing without a
                // rating never erases a previously observed valid rating.
                foreach (['rating', 'reviews'] as $field) {
                    $value = $field === 'rating' ? ($c['rating'] ?? null) : ($c['review_count'] ?? null);
                    $numeric = is_numeric($value);
                    $heldAt = (string) ($profile['sources'][$field]['at'] ?? '');
                    if ($numeric && (($profile[$field] ?? null) === null || (string) $at > $heldAt)) {
                        $profile[$field] = $field === 'rating' ? (float) $value : (int) $value;
                        $profile['sources'][$field] = ['at' => $at, 'source' => 'maps'];
                    }
                }

                $seenCategories = array_values(array_filter([$c['category'] ?? null, ...(array) ($c['additional_categories'] ?? [])], fn (mixed $v): bool => is_string($v) && $v !== ''));
                if ($seenCategories !== []) {
                    $profile['categories'] = array_values(array_unique([
                        ...(array) ($profile['categories'] ?? []),
                        ...$seenCategories,
                    ]));
                    $profile['sources']['categories'] = ['at' => $at, 'source' => 'maps'];
                }
                if (filled($c['category_ids'] ?? null)) {
                    $profile['category_ids'] = array_values(array_unique([
                        ...(array) ($profile['category_ids'] ?? []),
                        ...array_values(array_filter(array_map('strval', (array) $c['category_ids']))),
                    ]));
                    $profile['sources']['category_ids'] = ['at' => $at, 'source' => 'maps'];
                }
                if (filled($c['website'] ?? null) && blank($profile['website'] ?? null)) {
                    $profile['website'] = $c['website'];
                }
                foreach (['domain', 'address', 'latitude', 'longitude'] as $field) {
                    if (filled($c[$field] ?? null) && blank($profile[$field] ?? null)) {
                        $profile[$field] = $c[$field];
                    }
                }
                if ($profile['comparable'] === null && $profile['categories'] !== null) {
                    $profile['comparable'] = array_intersect($this->categoryTokens($profile['categories']), $own) !== [];
                }
                $profiles[$id] = $profile;
            }
        }

        foreach ($profiles as $id => $profile) {
            if (! array_key_exists('comparable', $profile) || $profile['comparable'] === null) {
                $profiles[$id]['comparable'] = ($profile['categories'] ?? null) !== null
                    ? array_intersect($this->categoryTokens((array) $profile['categories']), $own) !== []
                    : null;
            }
            foreach ((array) ($held[$id]['sources'] ?? []) as $field => $source) {
                if ($source['source'] !== 'retained') {
                    // A newer valid observation wins; a missing one never overwrites a value the
                    // scan just observed.
                    $heldAt = (string) ($profiles[$id]['sources'][$field]['at'] ?? '');
                    if ($heldAt === '' || (string) ($source['at'] ?? '') > $heldAt) {
                        $profiles[$id][$field] = $held[$id][$field] ?? null;
                        $profiles[$id]['sources'][$field] = $source;
                    }
                }
            }
        }

        return $this->ranked($profiles);
    }

    /** One authoritative identity per listing: place id first, then the Google client id. */
    private function identity(array $listing): string
    {
        $placeId = trim((string) ($listing['place_id'] ?? ''));
        if ($placeId !== '') {
            return $placeId;
        }
        $cid = trim((string) ($listing['cid'] ?? ''));

        return $cid === '' ? '' : 'cid:'.$cid;
    }

    /**
     * The same business stored under another identity: the scan's place id matches an existing
     * profile's place id, or its client id matches an existing profile's client id.
     */
    private function sameProfile(array $profiles, array $listing): ?string
    {
        $placeId = trim((string) ($listing['place_id'] ?? ''));
        $cid = trim((string) ($listing['cid'] ?? ''));

        foreach ($profiles as $id => $profile) {
            if ($placeId !== '' && trim((string) ($profile['place_id'] ?? '')) === $placeId) {
                return (string) $id;
            }
            if ($cid !== '' && trim((string) ($profile['cid'] ?? '')) === $cid) {
                return (string) $id;
            }
        }

        return null;
    }

    /**
     * Folded category identities for comparison: localized labels and canonical Google slugs.
     *
     * @param  array<int, mixed>  $categories
     * @return array<int, string>
     */
    private function categoryTokens(array $categories): array
    {
        $tokens = [];
        foreach ($categories as $category) {
            $value = trim((string) $category);
            if ($value === '') {
                continue;
            }
            $folded = mb_strtolower(Str::ascii($value));
            $tokens[] = $folded;
            if (preg_match('/gcid:([a-z0-9_]+)/i', $folded, $matches) === 1) {
                $tokens[] = $matches[1];
            }
        }

        return array_values(array_unique(array_filter($tokens)));
    }

    public function holdsSimulated(array $profiles): bool
    {
        return collect($profiles)->contains(fn (array $p): bool => in_array('simulated', array_column((array) ($p['sources'] ?? []), 'source'), true));
    }

    /** The same profiles with every simulated value removed: not observed, rather than invented. */
    public function genuine(array $profiles): array
    {
        foreach ($profiles as $id => $profile) {
            foreach ((array) ($profile['sources'] ?? []) as $field => $source) {
                if (($source['source'] ?? null) === 'simulated') {
                    $profiles[$id][$field] = null;
                    unset($profiles[$id]['sources'][$field]);
                }
            }
        }

        return $profiles;
    }

    /** Most visible first. A stored JSON object does not keep its order, so readers sort again. */
    public function ranked(array $profiles): array
    {
        uasort($profiles, fn (array $a, array $b): int => [
            (int) ($b['comparable'] ?? false), array_sum((array) $b['visibility']), (int) ($b['reviews'] ?? 0), $a['name'],
        ] <=> [
            (int) ($a['comparable'] ?? false), array_sum((array) $a['visibility']), (int) ($a['reviews'] ?? 0), $b['name'],
        ]);

        return $profiles;
    }

    public function record(array $profile, string $field, mixed $value, string $source): array
    {
        $profile[$field] = $value;
        $profile['sources'][$field] = ['at' => now()->toIso8601String(), 'source' => $source];

        return $profile;
    }

    /** Fields read from a public listing answer. An absent field stays unobserved. */
    public function fromListing(array $profile, array $info): array
    {
        $categories = array_values(array_filter([$info['category'] ?? null, ...(array) ($info['additional_categories'] ?? [])]));
        if ($categories !== []) {
            $profile = $this->record($profile, 'categories', $categories, 'provider');
        }
        $categoryIds = array_values(array_filter(array_map('strval', (array) ($info['category_ids'] ?? []))));
        if ($categoryIds !== []) {
            $profile = $this->record($profile, 'category_ids', $categoryIds, 'provider');
        }
        $services = array_values(array_filter(array_column((array) ($info['services'] ?? []), 'title')));
        if ($services !== []) {
            $profile = $this->record($profile, 'services', $services, 'provider');
        }
        if ($hours = $this->hours(data_get($info, 'work_time.work_hours.timetable'))) {
            $profile = $this->record($profile, 'hours', $hours, 'provider');
        }
        $profile['rating'] = data_get($info, 'rating.value', $profile['rating']);
        $profile['reviews'] = data_get($info, 'rating.votes_count', $profile['reviews']);

        return $profile;
    }

    public function fromPosts(array $profile, array $posts): array
    {
        $dates = array_filter(array_map(fn (array $p): int => (int) strtotime((string) ($p['timestamp'] ?? $p['post_date'] ?? '')), $posts));

        return $this->record($profile, 'posts', ['count' => count($posts), 'latest_at' => $dates === [] ? null : date(DATE_ATOM, max($dates))], 'provider');
    }

    public function fromWebsite(array $profile, array $website): array
    {
        if (($website['status'] ?? null) !== 'available') {
            return $profile;
        }

        return $this->record($profile, 'website_info', [
            'pages' => (int) $website['page_count'],
            'titles' => array_values(array_unique(array_filter(array_column($website['pages'], 'title')))),
        ], 'website');
    }

    /** @return ?array<string, string> */
    public function hours(mixed $timetable): ?array
    {
        if (! is_array($timetable) || $timetable === []) {
            return null;
        }
        $time = fn (array $t): string => sprintf('%02d:%02d', $t['hour'] ?? 0, $t['minute'] ?? 0);
        $days = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
            $slots = (array) ($timetable[$day] ?? []);
            $days[$day] = $slots === [] ? 'closed' : implode(', ', array_map(fn (array $s): string => $time($s['open']).'-'.$time($s['close']), $slots));
        }

        return $days;
    }

    /**
     * Only a field observed both times is compared. A first observation is said to be one.
     *
     * @return array<int, array{kind: string, text: string}>
     */
    public function changes(array $before, array $after): array
    {
        $items = [];
        foreach ($after as $id => $now) {
            $then = $before[$id] ?? null;
            if ($then === null) {
                continue;
            }
            $add = function (string $field, string $text) use (&$items, $now): void {
                $note = ($now['sources'][$field]['source'] ?? null) === 'simulated' ? ' (simulated test data)' : '';
                $items[] = ['kind' => 'competitor', 'text' => "{$now['name']}: {$text}{$note}"];
            };
            foreach (['categories' => 'category', 'services' => 'service', 'products' => 'product'] as $field => $word) {
                if ($then[$field] !== null && $now[$field] !== null) {
                    foreach (array_diff($now[$field], $then[$field]) as $value) {
                        $add($field, "now lists the {$word} “{$value}”.");
                    }
                    foreach (array_diff($then[$field], $now[$field]) as $value) {
                        $add($field, "no longer lists the {$word} “{$value}”.");
                    }
                }
            }
            if ($then['hours'] !== null && $now['hours'] !== null) {
                foreach (array_diff_assoc($now['hours'], $then['hours']) as $day => $hours) {
                    $add('hours', ucfirst($day)." hours changed from {$then['hours'][$day]} to {$hours}.");
                }
            }
            if ($then['posts'] !== null && $now['posts'] !== null && $now['posts']['latest_at'] > $then['posts']['latest_at']) {
                $add('posts', 'published a new post.');
            }
            if ($then['website_info'] !== null && $now['website_info'] !== null) {
                foreach (array_slice(array_diff($now['website_info']['titles'], $then['website_info']['titles']), 0, 3) as $title) {
                    $add('website_info', "has a new website page: “{$title}”.");
                }
            }
            if ($then['reviews'] !== null && $now['reviews'] !== null && $then['reviews'] !== $now['reviews']) {
                $items[] = ['kind' => 'competitor', 'text' => "{$now['name']}: {$now['reviews']} reviews, previously {$then['reviews']}."];
            }
        }

        return $items;
    }
}
