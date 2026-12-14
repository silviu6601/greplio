<?php

namespace App\Services\Prospects;

use App\Models\AiExecution;
use App\Models\ProspectReport;
use Illuminate\Support\Carbon;

/**
 * Statements about the report's own evidence: when it was observed, what was
 * and was not checked, and what has really been prepared. Everything here is
 * derived from stored records, never from AI wording.
 */
class ReportEvidence
{
    private const LANGUAGES = ['en' => 'English', 'ro' => 'Romanian', 'es' => 'Spanish', 'de' => 'German', 'fr' => 'French', 'it' => 'Italian', 'pt' => 'Portuguese', 'nl' => 'Dutch', 'pl' => 'Polish'];

    public function languageName(?string $code): string
    {
        return self::LANGUAGES[strtolower((string) $code)] ?? strtoupper((string) $code);
    }

    /**
     * Each timestamp keeps its own meaning; opening or exporting the report
     * never makes older evidence look new.
     *
     * @return array{created_on: string, shown_on: string, evidence_range: string, rows: array<int, array{label: string, value: string}>, reuse_note: string|null}
     */
    public function freshness(ProspectReport $report): array
    {
        $snapshot = (array) $report->business_snapshot;
        $visibility = (array) $report->search_visibility;
        $observed = [
            'Public Google listing' => data_get($snapshot, 'observed_at') ?? $report->observed_at,
            'Single-point Google Maps checks' => collect((array) data_get($visibility, 'queries', []))->pluck('observed_at')->filter()->min(),
            'Geographic map scan' => collect((array) data_get($visibility, 'geographic', []))->pluck('observed_at')->filter()->min(),
            'Customer reviews' => data_get($snapshot, 'reviews_activity.retrieval.retrieved_at'),
            'Keyword research and demand' => data_get($report->search_demand, 'research.observed_at'),
        ];
        $dates = collect($observed)->filter()->map(fn (mixed $value): Carbon => Carbon::parse($value));
        $rows = $dates->map(fn (Carbon $date, string $label): array => ['label' => $label, 'value' => $this->day($date)])->values()->all();

        if (! isset($dates['Keyword research and demand']) && filled($report->search_demand)) {
            $rows[] = ['label' => 'Keyword research and demand', 'value' => 'Exact date not recorded for this report'];
        }

        $analysed = $report->ai_execution_id ? AiExecution::query()->whereKey($report->ai_execution_id)->value('created_at') : null;

        if ($analysed !== null) {
            $rows[] = ['label' => 'AI analysis written', 'value' => $this->day(Carbon::parse($analysed))];
        }

        $created = $report->created_at ?? $report->observed_at ?? now();
        $rows[] = ['label' => 'This report was built', 'value' => $this->day(Carbon::parse($created))];
        $first = $dates->min();
        $last = $dates->max();
        $reused = filled(data_get($report->source_metadata, 'cache_reused_from_report_uuid'))
            || filled(data_get($report->source_metadata, 'replay_of_report_uuid'))
            || in_array($report->cost_basis, ['cached_permitted_reuse', 'replay_of_retained_evidence'], true);

        return [
            'created_on' => $this->day(Carbon::parse($created)),
            'shown_on' => $this->day(now()),
            'evidence_range' => match (true) {
                $first === null => 'date not recorded',
                $first->isSameDay($last) => $this->day($first),
                default => $this->day($first).' to '.$this->day($last),
            },
            'rows' => $rows,
            'reuse_note' => match (true) {
                (bool) data_get($report->source_metadata, 'intelligence_outdated') => 'This report shows my previous validated analysis. It was produced with an earlier version of my method and has not been analysed again.',
                $reused => 'This report reuses evidence collected on the dates above. Opening or downloading it does not collect anything new.',
                default => null,
            },
        ];
    }

    /**
     * What was actually checked for this report, stated from its evidence.
     *
     * @return array<int, string>
     */
    public function methodology(ProspectReport $report): array
    {
        $snapshot = (array) $report->business_snapshot;
        $reviews = (array) data_get($snapshot, 'reviews_activity', []);
        $retrieved = (int) ($reviews['sampled_count'] ?? 0);
        $written = data_get($reviews, 'themes.reviews_with_text');
        $connected = $report->audit_mode === 'connected';
        $lines = [
            $connected
                ? 'Profile details come from your authorized Google Business Profile, compared with the public listing.'
                : 'Profile details come from the public Google listing. Public data cannot confirm private profile settings or ownership.',
        ];

        foreach ((array) data_get($report->search_visibility, 'geographic', []) as $scan) {
            $points = count((array) ($scan['points'] ?? []));
            $lines[] = 'Map scan: “'.($scan['keyword'] ?? '').'” checked on Google Maps from '.$points.' points around your business, '
                .'desktop results in '.$this->languageName($scan['language_code'] ?? null).', down to position 20, using a wide city-level map view (zoom '.(int) data_get($scan, 'request.map_zoom', 10).'). '
                .(data_get($scan, 'request.measurement_version') === null ? 'Google numbers ads separately from ordinary results, so they do not move your position; this measurement did not label them, and they are left out of the business comparison.' : 'Paid ads are not counted.')
                .' Each point is one search, and Google can order results differently from one search to the next, so a single position is an observation rather than a fixed rank.'
                .' Measurements made with different map views or counting rules are not compared as a gain or a loss.';
        }

        $lines[] = 'Keyword demand is an estimate from Google keyword datasets, not your own impressions or clicks. Where no estimate exists, demand is unknown, not zero.';
        $lines[] = match (true) {
            $retrieved > 0 && $written !== null => 'Reviews: '.$retrieved.' individual reviews were retrieved, '.(int) $written.' with written text. AI grouped the written ones into themes; counts and dates are calculated by code.',
            $retrieved > 0 => 'Reviews: '.$retrieved.($retrieved === 1 ? ' individual review was retrieved. Its text was not grouped into themes.' : ' individual reviews were retrieved. Their text was not grouped into themes.'),
            default => 'Reviews: individual review text was not retrieved, so only the public rating and count are used.',
        };
        $lines[] = 'Photos: only the number of public photos was observed. Their content, quality and dates were not assessed.';
        $lines[] = data_get($snapshot, 'post_activity.observed')
            ? 'Posts: only recent public posts were observed.'
            : 'Posts: no public post was observed in the sampled window. That does not prove none was ever published.';

        if (blank($snapshot['website'] ?? null) && ! $connected) {
            $lines[] = 'Website: the listing shows none, so no website content was checked.';
        }

        if ((array) data_get($report->competitor_comparison, 'competitors', []) !== []) {
            $lines[] = 'Other businesses: names, categories, ratings and review counts come from the sampled results. Their offerings, hours, photos and posts were not collected.';
        }

        $lines[] = 'Map positions vary by location, language, device and time. A small sample does not establish a universal ranking.';

        return $lines;
    }

    /**
     * The limits a reader needs before trusting the headline numbers.
     *
     * @return array<int, string>
     */
    public function headlineLimits(ProspectReport $report): array
    {
        return array_values(array_filter([
            $report->audit_mode === 'connected' ? null : 'Based on public data, which cannot confirm private profile settings.',
            'Map positions are a sample and vary by location, language, device and time.',
        ]));
    }

    /**
     * Everything Greplio has really prepared, with its true state.
     *
     * @param  array<string, mixed>  $preparedWork
     * @param  array<int, array<string, mixed>>  $replyDrafts
     * @param  array<int, array{topic: string}>  $questions
     * @return array{ready: array<int, array{item: string, state: string}>, waiting: array<int, array{item: string, state: string}>}
     */
    public function preparedInventory(array $preparedWork, array $replyDrafts, array $questions, array $postDrafts = []): array
    {
        $states = app(PreparedWorkReadiness::class)->artifactStates($preparedWork);
        $ready = [];
        $waiting = [];
        $count = count($replyDrafts);

        if ($count > 0) {
            $ready[] = ['item' => $count.' review reply '.($count === 1 ? 'draft' : 'drafts'), 'state' => 'Waiting for your review; you publish on Google'];
        }

        if ($postDrafts !== []) {
            $ready[] = ['item' => count($postDrafts).' Google post '.(count($postDrafts) === 1 ? 'draft' : 'drafts'), 'state' => collect($postDrafts)->contains(fn (array $post): bool => filled($post['confirm'] ?? null))
                ? 'Needs your confirmation; then you publish on Google'
                : 'Waiting for your review; you publish on Google'];
        }

        if ($states['review_invitation']['state'] === 'awaiting_review_link') {
            $ready[] = ['item' => '1 neutral review invitation', 'state' => 'Needs your Google review link before sending'];
        }

        if ($states['photo_shot_list']['state'] === 'ready_for_owner') {
            $ready[] = ['item' => '1 photography shot list ('.count((array) $preparedWork['photo_shot_list']).' shots)', 'state' => 'Ready to use'];
        }

        foreach (['description' => 'Business description', 'services' => 'Service list', 'google_posts' => 'Google posts'] as $key => $label) {
            if ($key === 'google_posts' && $postDrafts !== []) {
                continue;
            }

            if (in_array($states[$key]['state'], ['information_needed'], true)) {
                $waiting[] = ['item' => $label, 'state' => 'Not prepared yet: I need facts from you'];
            } else {
                $ready[] = ['item' => $label, 'state' => $states[$key]['label']];
            }
        }

        foreach ($questions as $question) {
            if (in_array($question['topic'], ['Opening hours', 'Phone number', 'Website or social page'], true)) {
                $waiting[] = ['item' => $question['topic'], 'state' => 'Not prepared yet: I need this from you'];
            }
        }

        return ['ready' => $ready, 'waiting' => $waiting];
    }

    /**
     * Content opportunities taken from what reviewers actually praised. They
     * are topics, not written posts.
     *
     * @param  array<int, array<string, mixed>>  $positiveThemes
     * @return array<int, string>
     */
    public function contentIdeas(array $positiveThemes): array
    {
        return collect($positiveThemes)
            ->take(3)
            ->map(function (array $theme): string {
                $name = (string) $theme['theme'];
                $idea = match (true) {
                    (bool) preg_match('/atmosphere|cosy|cozy|ambien|decor|terrace/i', $name) => 'photograph the customer area as it looks today',
                    (bool) preg_match('/staff|service|team/i', $name) => 'introduce your team, only with their agreement',
                    (bool) preg_match('/price|value|beer|drink|food|dish|menu|coffee/i', $name) => 'show the items or price list you currently offer',
                    default => 'post about it, if you still offer it',
                };
                $old = ($theme['age_months'] ?? 0) > 24;

                return '“'.$name.'” ('.($theme['mentions'] ?? 1).' '.(($theme['mentions'] ?? 1) === 1 ? 'review' : 'reviews')
                    .(filled($theme['last_mentioned'] ?? null) ? ', last '.$theme['last_mentioned'] : '').'): '.($old ? 'confirm it is still true, then ' : '').$idea.'.';
            })
            ->values()
            ->all();
    }

    /**
     * A customer-facing post built from the listing and, where reviews from the
     * last year praise something, from that praise. Praise is not a verified
     * fact about today, so a post that uses it says what the owner must confirm.
     *
     * @param  array<string, mixed>  $preparedWork
     * @param  array<int, array<string, mixed>>  $positiveThemes
     * @return array<int, array{text: string, english: string|null, basis: string, confirm: string|null}>
     */
    public function postDrafts(ProspectReport $report, array $preparedWork, string $marketCode, array $positiveThemes = []): array
    {
        $name = trim((string) $report->business_name);
        $category = mb_strtolower(trim((string) $report->category));
        $segments = array_values(array_filter(array_map('trim', explode(',', (string) $report->address))));

        if ((array) ($preparedWork['google_posts'] ?? []) !== [] || $name === '' || $category === '' || count($segments) < 2) {
            return [];
        }

        $street = collect($segments)->first(fn (string $part): bool => preg_match('/\b(Bulevardul|Bd\.?|Strada|Str\.?|Calea|Șoseaua|Aleea|Street|St|Avenue|Ave|Road|Rd|Boulevard|Blvd|Drive|Dr)\b/iu', $part) === 1) ?? $segments[0];
        $romanian = $marketCode === 'RO';
        $city = app(QueryTaxonomy::class)->city((string) $report->address);
        $at = preg_match('/^\d/', $street) === 1 ? 'at' : 'on';
        $serviceAreaBusiness = preg_match('/\b(plumb|heating|cooling|hvac|electric|roof|landscap|clean|pest|locksmith|garage door|septic|solar|mov|appliance|mechanic|auto repair)\b/iu', $category) === 1;
        $recent = collect($positiveThemes)->filter(fn (array $theme): bool => ($theme['age_months'] ?? 99) <= 12);
        $praised = array_values(array_filter([
            'atmosphere' => $recent->first(fn (array $theme): bool => preg_match('/atmosphere|cosy|cozy|quiet|relax/i', (string) $theme['theme']) === 1),
            'staff' => $recent->first(fn (array $theme): bool => preg_match('/staff|team|service|welcom|friendly/i', (string) $theme['theme']) === 1),
        ]));
        $keys = array_keys(array_filter([
            'atmosphere' => $recent->contains(fn (array $theme): bool => preg_match('/atmosphere|cosy|cozy|quiet|relax/i', (string) $theme['theme']) === 1),
            'staff' => $recent->contains(fn (array $theme): bool => preg_match('/staff|team|service|welcom|friendly/i', (string) $theme['theme']) === 1),
        ]));
        $noun = ['bar' => 'bar', 'restaurant' => 'restaurant', 'coffee shop' => 'cafenea'][$category] ?? null;
        $offer = [
            'ro' => ['atmosphere' => 'o atmosferă plăcută', 'staff' => 'personal prietenos'],
            'en' => ['atmosphere' => 'a relaxed atmosphere', 'staff' => 'a friendly welcome'],
        ];
        $phrase = fn (string $language): string => implode($language === 'ro' ? ' și ' : ' and ', array_map(fn (string $key): string => $offer[$language][$key], $keys));

        $visitPhrase = $serviceAreaBusiness
            ? 'Call or book online for service, and tell us what you need.'
            : 'Drop in, and tell us what you enjoyed.';
        $english = $keys === []
            ? 'Looking for '.(preg_match('/^[aeiou]/', $category) === 1 ? 'an' : 'a')." {$category} {$at} {$street}? {$name} serves {$city}. {$visitPhrase}"
            : ucfirst($phrase('en'))." {$at} {$street}. If you are nearby in {$city}, ".($serviceAreaBusiness ? 'call or book online and tell us what you need.' : "drop into {$name} and tell us what you enjoyed.");
        $text = $english;

        if ($romanian) {
            $text = $keys === []
                ? 'Căutați '.($noun === null ? 'un serviciu de '.$category : ($noun === 'cafenea' ? 'o cafenea' : 'un '.$noun)).' pe '.$street.'? '.$name.' deservește '.$city.'. '.( $serviceAreaBusiness ? 'Sunați sau programați online pentru service.' : 'Treceți pe la noi și spuneți-ne ce v-a plăcut.')
                : ucfirst($phrase('ro')).' pe '.$street.'. Dacă sunteți prin '.$city.', '.( $serviceAreaBusiness ? 'sunați sau programați online și spuneți-ne ce aveți nevoie.' : 'treceți pe la '.$name.' și spuneți-ne ce v-a plăcut.');
        }

        $latest = collect($praised)->pluck('last_mentioned')->filter()->first();

        return [[
            'text' => $text,
            'english' => $romanian ? $english : null,
            'basis' => $keys === []
                ? 'Uses your name, category and address from the public listing.'
                : 'Uses your name and address, and what recent reviews praise'.($latest === null ? '' : ' (latest '.$latest.')').'.',
            'confirm' => $keys === [] ? null : 'Confirm before publishing: is “'.$phrase('en').'” still a fair description today?',
        ]];
    }

    /**
     * What is actually known about photos and posts.
     *
     * @return array<int, array{label: string, value: string}>
     */
    public function contentOverview(ProspectReport $report): array
    {
        $snapshot = (array) $report->business_snapshot;
        $posts = (array) ($snapshot['post_activity'] ?? []);

        return [
            ['label' => 'Public photos observed', 'value' => is_numeric($snapshot['total_photos'] ?? null) ? (string) (int) $snapshot['total_photos'] : 'Not observed'],
            ['label' => 'Photo dates and subjects', 'value' => 'Not collected, so I do not judge whether they are current'],
            ['label' => 'Google posts observed', 'value' => ($posts['observed'] ?? false) ? (string) (int) ($posts['sampled_count'] ?? 0) : 'None in the sampled window (this does not prove none was ever published)'],
        ];
    }

    /**
     * Columns that add up: every checked field is seen, not found, or not
     * readable.
     *
     * @param  array<int, array<string, mixed>>  $sections
     * @return array<int, array{section: string, checked: int, seen: int, not_found: int, not_readable: int}>
     */
    public function coverage(array $sections): array
    {
        return array_map(function (array $section): array {
            $checked = (int) ($section['assessed'] ?? 0);
            $seen = min($checked, (int) ($section['observed'] ?? 0));
            $notFound = min($checked - $seen, (int) ($section['explicit_empty'] ?? 0) + (int) ($section['not_set'] ?? 0));

            return ['section' => (string) ($section['section'] ?? ''), 'checked' => $checked, 'seen' => $seen, 'not_found' => $notFound, 'not_readable' => $checked - $seen - $notFound];
        }, array_values($sections));
    }

    private function day(Carbon $date): string
    {
        return $date->format('j F Y');
    }
}
