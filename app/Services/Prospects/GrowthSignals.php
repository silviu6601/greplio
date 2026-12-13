<?php

namespace App\Services\Prospects;

use App\Models\ProspectReport;
use Illuminate\Support\Carbon;

/**
 * The closed list of findings Business Growth Intelligence may reason about.
 * Everything here is measured or read from stored evidence and worded by code;
 * no AI is involved, so no fact, number or certainty can be invented later.
 *
 * Certainty: observed (public data shows it), not_shown (public data did not
 * return it, which is not proof it is missing on Google), conflicting (two
 * sources disagree) and measured (our own sampled measurement).
 */
class GrowthSignals
{
    /** Complaints older than this are history to check, not a current problem. */
    public const RECENT_COMPLAINT_MONTHS = 12;

    /** Product heuristics, not Google rules. See the research note. */
    private const FEW_PHOTOS = 5;

    private const RATING_GAP = 0.3;

    private const FEW_RECENT_REVIEWS = 3;

    private const LOW_TOP_THREE_SHARE = 0.25;

    /** Fewer observations than these are too thin to say anything from. */
    private const MIN_REVIEWS_READ = 5;

    private const MIN_PEERS = 3;

    private const MIN_MAP_POINTS = 9;

    private const MAX_FACT_LENGTH = 200;

    /** Default order when no judgement is available. Higher comes first. */
    private const WEIGHTS = [
        'unclaimed' => 100, 'contact_conflict' => 95, 'hours' => 85, 'contact' => 80, 'recent_complaint' => 75,
        'unanswered_reviews' => 70, 'rating_gap' => 65, 'services' => 55, 'review_momentum' => 50,
        'visibility' => 45, 'photos' => 40, 'description' => 35, 'other' => 30,
    ];

    /**
     * @return array{findings: array<int, array<string, mixed>>, strengths: array<int, array{id: string, text: string}>, older_complaints: array<int, array{theme: string, last_written: string}>}
     */
    public function collect(ProspectReport $report): array
    {
        $business = (array) $report->business_snapshot;
        $asOf = $report->observed_at ?? $report->created_at ?? now();
        $visibility = app(LocalVisibilityService::class)->computeForReport($report);
        $findings = [];
        $strengths = [];
        $add = function (string $id, string $topic, string $value, string $certainty, string $title, string $fact, string $why, array $evidence) use (&$findings): void {
            $findings[] = [
                'id' => $id, 'topic' => $topic, 'value' => $value, 'certainty' => $certainty, 'title' => $title,
                'fact' => $fact, 'why' => $why, 'evidence_keys' => $evidence,
                'weight' => self::WEIGHTS[$topic] ?? self::WEIGHTS['other'],
            ];
        };
        $strength = function (string $id, string $text) use (&$strengths): void {
            $strengths[] = ['id' => $id, 'text' => $text];
        };

        if (($business['is_claimed'] ?? null) === false) {
            $add('unclaimed', 'unclaimed', 'protection', 'observed', 'Claim your Google profile',
                'Public data marks this profile as not claimed.',
                'If that is right, you cannot keep the details correct or answer reviews until the profile is claimed.',
                ['public_observation.is_claimed']);
        }

        $conflict = $this->phoneConflict($report);
        if ($conflict !== null) {
            $add('contact_conflict', 'contact_conflict', 'accuracy', 'conflicting', 'Check which phone number customers should call',
                'Google shows '.$conflict['listing'].', which I did not find on the website pages I read; they show '.implode(' and ', $conflict['website']).'. One may be a tracking number.',
                'A customer who finds two different numbers may not know which one reaches you.',
                ['public_observation.phone', 'website_evidence.pages']);
        }

        $hours = filled($business['work_hours'] ?? null);
        if (! $hours) {
            $add('hours', 'hours', 'decision', 'not_shown', 'Make your opening hours easy to see',
                'The public data I collected shows no opening hours.',
                'Someone deciding whether to visit or call wants to know if you are open.',
                ['public_observation.work_hours']);
        }

        $missingContact = array_keys(array_filter(['phone number' => blank($business['phone'] ?? null), 'website' => blank($business['website'] ?? null)]));
        if ($missingContact !== []) {
            $add('contact', 'contact', 'contact', 'not_shown', 'Give customers a way to reach you',
                'The public data I collected shows no '.implode(' or ', $missingContact).'.',
                'A customer with a question before visiting may have no easy way to ask it.',
                ['public_observation.phone', 'public_observation.website']);
        } elseif ($hours && $conflict === null) {
            $strength('contact_complete', 'Customers can see your opening hours, phone number and website.');
        }

        $this->reviewSignals($report, $business, Carbon::parse($asOf), $add, $strength);

        $rating = is_numeric($business['rating'] ?? null) ? (float) $business['rating'] : null;
        $count = (int) ($business['review_count'] ?? 0);
        $peers = collect((array) data_get($report->competitor_comparison, 'competitors', []))
            ->filter(fn (mixed $peer): bool => is_numeric(data_get($peer, 'rating')));

        if ($rating !== null && $rating >= 4.5 && $count >= 10) {
            $strength('rating', 'You are rated '.number_format($rating, 1).' out of 5 from '.number_format($count).' Google reviews.');
        }

        if ($rating !== null && $peers->count() >= self::MIN_PEERS) {
            $median = (float) $peers->median(fn (mixed $peer): float => (float) data_get($peer, 'rating'));

            if (round($median - $rating, 2) >= self::RATING_GAP) {
                $add('rating_gap', 'rating_gap', 'reputation', 'observed', 'Build up your Google rating honestly',
                    'You are rated '.number_format($rating, 1).'; the '.$peers->count().' same-category businesses I saw in these searches have a middle rating of '.number_format($median, 1).'. I have not checked whether they compete with you directly.',
                    'People comparing places nearby can see both ratings side by side.',
                    ['public_observation.rating', 'deterministic_comparison.competitors']);
            }
        }

        $valid = (int) ($visibility['valid_observations'] ?? 0);
        if ($valid >= self::MIN_MAP_POINTS) {
            $top = (int) ($visibility['top_three_observations'] ?? 0);

            if ($top / $valid < self::LOW_TOP_THREE_SHARE) {
                $add('visibility', 'visibility', 'discoverability', 'measured', 'Be easier to find on Google Maps',
                    'In the searches I measured, you were in the top three at '.$top.' of '.$valid.' map points I checked.',
                    'People searching nearby usually see a few places first.',
                    ['search_visibility.measured']);
            } elseif ($top / $valid >= 0.5) {
                $strength('visibility', 'In the searches I measured, you were in the top three at '.$top.' of '.$valid.' map points.');
            }
        }

        $photos = $business['total_photos'] ?? null;
        if (is_numeric($photos) && (int) $photos < self::FEW_PHOTOS) {
            $add('photos', 'photos', 'decision', 'observed', 'Show customers what to expect',
                'I saw '.(int) $photos.' public '.((int) $photos === 1 ? 'photo' : 'photos').' on your listing.',
                'Photos help someone who has never visited judge the place before going.',
                ['public_observation.total_photos']);
        } elseif (is_numeric($photos) && (int) $photos >= 20) {
            $strength('photos', 'Your listing has '.number_format((int) $photos).' public photos.');
        }

        $this->auditSignals($report, $business, $findings, $add);

        return [
            'findings' => collect($findings)->sortByDesc('weight')->values()->all(),
            'strengths' => $strengths,
            'older_complaints' => $this->themes($business, Carbon::parse($asOf))['older'],
        ];
    }

    /**
     * @param  array<string, mixed>  $business
     */
    private function reviewSignals(ProspectReport $report, array $business, Carbon $asOf, \Closure $add, \Closure $strength): void
    {
        // Only reviews that were actually retrieved count. Stored counters with
        // no review behind them say nothing about replies or recency.
        $sample = collect((array) data_get($business, 'reviews_activity.sample', []))
            ->filter(fn (mixed $review): bool => is_array($review) && filled($review['date'] ?? null));
        $read = $sample->count();

        if ($read >= self::MIN_REVIEWS_READ) {
            $unanswered = $sample->where('has_owner_reply', false)->count();

            if ($unanswered / $read >= 0.5) {
                $add('unanswered_reviews', 'unanswered_reviews', 'trust', 'observed', 'Answer your reviews',
                    $unanswered.' of the '.$read.' reviews I read show no reply from you.',
                    'People reading reviews can see whether the business answers.',
                    ['reviews_activity.sample']);
            } else {
                $strength('replies', 'You reply to most of the reviews I read.');
            }

            $recent = $sample->filter(fn (array $review): bool => Carbon::parse($review['date'])->gte($asOf->copy()->subDays(90)))->count();

            if ($recent < self::FEW_RECENT_REVIEWS) {
                $add('review_momentum', 'review_momentum', 'reputation', 'observed', 'Earn more recent reviews',
                    'Of the reviews I read, '.($recent === 0 ? 'none is' : $recent.' '.($recent === 1 ? 'is' : 'are')).' from the last 90 days.',
                    'Recent reviews tell a new customer what the experience is like now.',
                    ['reviews_activity.sample']);
            }
        }

        $themes = $this->themes($business, $asOf);

        foreach (array_slice($themes['recent'], 0, 2) as $index => $theme) {
            $add('recent_complaint_'.($index + 1), 'recent_complaint', 'reputation', 'observed', 'Look into a recent complaint: '.mb_strtolower($theme['theme']),
                'Written reviews mention '.mb_strtolower($theme['theme']).', most recently in '.$theme['last_written'].'.',
                'Other customers can read it. Check whether it still happens before answering it.',
                ['reviews_activity.themes']);
        }

        foreach (array_slice($themes['positive'], 0, 2) as $index => $theme) {
            $strength('praise_'.($index + 1), 'Reviewers praise the '.mb_strtolower($theme['theme']).' (last written '.$theme['last_written'].').');
        }
    }

    /**
     * @param  array<string, mixed>  $business
     * @return array{positive: array<int, array{theme: string, last_written: string}>, recent: array<int, array{theme: string, last_written: string}>, older: array<int, array{theme: string, last_written: string}>}
     */
    private function themes(array $business, Carbon $asOf): array
    {
        $themes = ['positive' => [], 'recent' => [], 'older' => []];
        $cutoff = $asOf->copy()->subMonths(self::RECENT_COMPLAINT_MONTHS);

        foreach (collect((array) data_get($business, 'reviews_activity.themes.themes', []))->sortByDesc('latest_date') as $theme) {
            if (blank($theme['theme'] ?? null) || blank($theme['latest_date'] ?? null)) {
                continue;
            }

            $latest = Carbon::parse($theme['latest_date']);
            $complaint = ($theme['sentiment'] ?? null) === 'complaint';

            if (! $complaint && ($theme['sentiment'] ?? null) !== 'positive') {
                continue;
            }

            // Praise that old no longer describes the business either.
            if (! $complaint && $latest->lt($cutoff)) {
                continue;
            }

            $themes[$complaint ? ($latest->lt($cutoff) ? 'older' : 'recent') : 'positive'][] = ['theme' => (string) $theme['theme'], 'last_written' => $latest->format('F Y')];
        }

        return $themes;
    }

    /**
     * Findings the profile audit already made about offerings and wording are
     * reused as they are, so nothing is analysed twice.
     *
     * @param  array<string, mixed>  $business
     * @param  array<int, array<string, mixed>>  $findings
     */
    private function auditSignals(ProspectReport $report, array $business, array $findings, \Closure $add): void
    {
        $used = [];

        foreach ((array) $report->opportunities as $opportunity) {
            $field = mb_strtolower((string) ($opportunity['field'] ?? ''));
            $topic = match (true) {
                str_contains($field, 'descri') => 'description',
                str_contains($field, 'service') => 'services',
                str_contains($field, 'categor'), str_contains($field, 'product'), str_contains($field, 'attribute'), str_contains($field, 'public_profile') => 'other',
                // Reviews, hours, contact and photos are measured above.
                default => null,
            };

            if ($topic === null || blank($opportunity['title'] ?? null)) {
                continue;
            }

            $id = $topic === 'other' ? 'profile_'.preg_replace('/[^a-z]+/', '_', $field) : $topic;

            if (isset($used[$id])) {
                continue;
            }

            $used[$id] = true;
            $blank = $topic === 'description' && blank($business['description'] ?? null);
            $add($id, $topic, 'decision', $blank || blank($business[$topic] ?? null) ? 'not_shown' : 'observed',
                match ($topic) {
                    'description' => $blank ? 'Tell customers what you offer' : 'Make your description say what you offer',
                    'services' => 'List the services you offer',
                    default => trim((string) preg_replace('/\s*\([^)]*\)/u', '', (string) $opportunity['title'])),
                },
                match (true) {
                    $blank => 'The public data I collected shows no business description.',
                    $topic === 'services' && blank($business['services'] ?? null) => 'The public data I collected lists no services.',
                    default => $this->shortObservation((string) ($opportunity['observed'] ?? '')),
                },
                (string) ($opportunity['why_it_matters'] ?? ''),
                array_values((array) ($opportunity['evidence_keys'] ?? [])));
        }

        if (! isset($used['description']) && blank($business['description'] ?? null) && ! collect($findings)->contains('id', 'description')) {
            $add('description', 'description', 'decision', 'not_shown', 'Tell customers what you offer',
                'The public data I collected shows no business description.',
                'A short factual description helps someone see whether you have what they want.',
                ['public_observation.description']);
        }
    }

    /**
     * A stored observation can quote a whole list; a long one is replaced
     * rather than cut in the middle.
     */
    private function shortObservation(string $observed): string
    {
        $observed = app(PreparedWorkReadiness::class)->evidenceWording(trim($observed));

        return $observed !== '' && mb_strlen($observed) <= self::MAX_FACT_LENGTH
            ? $observed
            : 'The profile audit found something here that is worth confirming.';
    }

    /**
     * US numbers only: a listing number that none of the website pages shows.
     *
     * @return array{listing: string, website: array<int, string>}|null
     */
    private function phoneConflict(ProspectReport $report): ?array
    {
        $normalizer = app(PhoneNormalizer::class);
        $listing = (string) data_get($report->business_snapshot, 'phone');
        $normalized = $normalizer->normalize($listing);

        if (! str_starts_with($normalized, '+1')) {
            return null;
        }

        $website = [];

        foreach ((array) data_get($report->website_evidence, 'pages', []) as $page) {
            preg_match_all('/(?<![\d-])(?:\+?1[\s.\-]?)?\(?\d{3}\)?[\s.\-]\d{3}[\s.\-]\d{4}(?![\d-])/', (string) data_get($page, 'text'), $matches);

            foreach ($matches[0] as $number) {
                $key = $normalizer->normalize($number);

                if (str_starts_with($key, '+1')) {
                    $website[$key] ??= trim($number);
                }
            }
        }

        if ($website === [] || isset($website[$normalized])) {
            return null;
        }

        return ['listing' => $listing, 'website' => array_slice(array_values($website), 0, 2)];
    }
}
