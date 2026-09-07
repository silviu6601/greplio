<?php

namespace App\Services\Greplio;

use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 20N.1 — evidence-first content-family diversity.
 *
 * Evolves the existing deterministic topic-selection layer: every candidate
 * maps to a broad CONTENT_FAMILY, each location keeps RECENT_FAMILY_MEMORY,
 * and family diversity acts only as a tie-breaker/penalty AFTER factual
 * evidence, usefulness, timeliness and non-duplication. No random rotation,
 * no fixed templates, no quotas. Review signals remain strong evidence and
 * may still win when they are the best grounded candidate.
 */
final class GreplioContentFamilyDiversityService
{
    public const FAMILY_REPUTATION_FEEDBACK = 'REPUTATION / CUSTOMER_FEEDBACK';

    public const FAMILY_SERVICE_EDUCATION = 'SERVICE_EDUCATION';

    public const FAMILY_BUSINESS_INFORMATION = 'BUSINESS_INFORMATION';

    public const FAMILY_VISIT_PLANNING = 'VISIT_PLANNING';

    public const FAMILY_FAQ_GUIDANCE = 'FAQ / CUSTOMER_GUIDANCE';

    public const FAMILY_SEASONAL_TIMELY = 'SEASONAL / TIMELY';

    public const FAMILY_PRODUCT_HIGHLIGHT = 'PRODUCT_OR_SERVICE_HIGHLIGHT';

    public const FAMILY_COMMUNITY_LOCAL = 'COMMUNITY / LOCAL';

    public const FAMILY_EXPERTISE_EDUCATIONAL = 'EXPERTISE / EDUCATIONAL';

    public const FAMILY_BUSINESS_STORY = 'BUSINESS_STORY / DIFFERENTIATOR';

    public const FAMILY_PROFILE_UPDATE = 'PROFILE_UPDATE';

    public const FAMILY_EVENT_OFFER = 'EVENT / OFFER';

    public const FAMILY_SERVICE_HIGHLIGHT = 'SERVICE_HIGHLIGHT';

    private const RECENT_LIMIT = 6;

    /**
     * Family keyword cues (English + Romanian). Ordered: earlier families in
     * this array win on ties so a review-driven experience post is not
     * mislabeled as generic.
     *
     * @var array<string, array<int, string>>
     */
    private const FAMILY_CUES = [
        self::FAMILY_EVENT_OFFER => ['event', 'offer', 'promotion', 'discount', 'eveniment', 'ofertă', 'reducere'],
        self::FAMILY_EXPERTISE_EDUCATIONAL => ['educational', 'learn', 'myths', 'facts', 'explain', 'guide', 'tips', 'întrebări', 'întrebările', 'educational', 'sănătate dentară'],
        self::FAMILY_FAQ_GUIDANCE => ['faq', 'questions', 'question', 'explica', 'understand', 'know what', 'ce înseamnă', 'ghid'],
        self::FAMILY_VISIT_PLANNING => ['visit', 'planning', 'plan', 'book', 'booking', 'expectations', 'wait-time', 'wait time', 'arrival', 'planific', 'vizit', 'programare', 'așteptare', 'aşteptare'],
        self::FAMILY_SEASONAL_TIMELY => ['coffee day', 'world food day', 'seasonal', 'summer', 'winter', 'autumn', 'fall', 'holiday', 'weekend', 'septembrie', 'august', 'sezonier', 'cafelei', 'alimentației', 'alimentaţiei', 'back to school'],
        self::FAMILY_REPUTATION_FEEDBACK => ['feedback', 'review', 'reviews', 'recenzii', 'mulțumim', 'mulţumim', 'mulțumesc', 'mulţumesc', 'thank', 'appreciat', 'aprecier', 'rating', 'oaspeți', 'oaspeti', 'clienți', 'clienti', 'feedback-ul', 'experiența', 'experienta', 'experienţă'],
        self::FAMILY_SERVICE_HIGHLIGHT => ['highlight', 'feature', 'spotlight', 'praise', 'punctele forte'],
        self::FAMILY_PRODUCT_HIGHLIGHT => ['menu', 'dish', 'food', 'drink', 'cocktail', 'preparate', 'mâncare', 'mancare', 'servire', 'băuturi', 'bauturi'],
        self::FAMILY_BUSINESS_INFORMATION => ['hours', 'program', 'contact', 'address', 'adresă', 'profil', 'profile', 'local information', 'mesaj de profil', 'informații', 'informaţii', 'test posts', 'postările de test'],
        self::FAMILY_SERVICE_EDUCATION => ['service', 'serviciu', 'serviciile', 'servici', 'how we', 'what to expect', 'process'],
        self::FAMILY_BUSINESS_STORY => ['rooftop', 'skyline', 'story', 'venue', 'atmosphere', 'distinct', 'contemporary', 'glass roof', 'locatar', 'istor'],
        self::FAMILY_COMMUNITY_LOCAL => ['community', 'local', 'neighborhood', 'cartier', 'jersey city', 'new york', 'iași', 'iasi', 'comunitate'],
        self::FAMILY_PROFILE_UPDATE => ['first post', 'primul', 'prima', 'first', 'profile update', 'cadence', 'relans', 'lans', 'intro', 'bun venit', 'welcome', 'revenire', 'actualizare'],
    ];

    /**
     * @return array{family: string, signals: array<int, string>}
     */
    public function classify(LocationSeoSuggestion $suggestion): array
    {
        // CONTENT_FAMILY describes what the customer-facing topic is ABOUT.
        // The candidate SOURCE TYPE never influences the family label.
        $title = trim((string) $suggestion->title);
        $text = $title;
        $lower = mb_strtolower($text);
        $signals = [];

        $family = $this->matchFamily($lower, $signals);
        if ($signals === [] && $title !== '') {
            $summaryText = implode(' ', array_values(array_filter([
                (string) $suggestion->summary,
                (string) $suggestion->reason,
                is_array($suggestion->evidence) ? (string) json_encode($suggestion->evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            ], fn (mixed $value): bool => is_string($value) && filled($value))));
            if (trim($summaryText) !== '') {
                $text = $title.' '.$summaryText;
                $lower = mb_strtolower($text);
                $family = $this->matchFamily($lower, $signals);
            }
        }
        $reviewCues = ['feedback', 'review', 'recenzii', 'feedback-ul', 'mulțumim', 'mulţumim', 'aprecier'];
        if ($suggestion->suggestion_type === 'review_driven_content'
            && $this->hasAnyCue($lower, $reviewCues)
            && ! $this->hasAnyCue($lower, self::FAMILY_CUES[self::FAMILY_VISIT_PLANNING])) {
            $family = self::FAMILY_REPUTATION_FEEDBACK;
        }

        return ['family' => $family, 'signals' => array_values(array_unique($signals))];
    }

    /**
     * Deterministic first-match family from topic semantics.
     *
     * @param  array<int, string>  $signals
     */
    private function matchFamily(string $lower, array &$signals): string
    {
        foreach (self::FAMILY_CUES as $candidateFamily => $cues) {
            if ($this->hasAnyCue($lower, $cues)) {
                foreach ($cues as $cue) {
                    if (str_contains($lower, $cue)) {
                        $signals[] = $cue;

                        break;
                    }
                }

                return $candidateFamily;
            }
        }

        return self::FAMILY_BUSINESS_INFORMATION;
    }

    /**
     * Location-level recent family memory (published/scheduled/active drafts).
     *
     * @param  array<int, int>  $excludePostIds
     * @return array<int, string>
     */
    public function recentFamilies(Location $location, int $limit = self::RECENT_LIMIT, array $excludePostIds = []): array
    {
        $rows = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('publish_status', [
                BundleGooglePostPublisher::STATUS_DRAFT,
                BundleGooglePostPublisher::STATUS_READY,
                BundleGooglePostPublisher::STATUS_SCHEDULED,
                BundleGooglePostPublisher::STATUS_SUBMITTED,
                BundleGooglePostPublisher::STATUS_PUBLISHED,
            ])
            ->whereNotIn('id', $excludePostIds)
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
        $families = [];
        foreach ($rows as $row) {
            $metadata = is_array($row->metadata) ? $row->metadata : [];
            $stored = (string) ($metadata['content_family'] ?? '');
            if ($stored !== '') {
                $families[] = $stored;

                continue;
            }
            $families[] = $this->classify($row)['family'];
        }

        return array_values(array_filter($families));
    }

    /**
     * Rank credible candidates for one location with evidence-first scoring
     * and a recent same-family penalty used only as a tie-breaker.
     *
     * @param  Collection<int, LocationSeoSuggestion>  $candidates
     * @return Collection<int, array{candidate: LocationSeoSuggestion, family: string, signals: array<int, string>, score: float, diversity_penalty: int, value_reason: string, why: string}>
     */
    public function rankCandidates(Location $location, Collection $candidates): Collection
    {
        $recent = $this->recentFamilies($location);
        $ranked = collect();
        foreach ($candidates as $index => $candidate) {
            $classification = $this->classify($candidate);
            $family = $classification['family'];
            $score = $this->evidenceScore($candidate);
            $penalty = $this->familyPenalty($family, $recent);
            $score += $penalty;
            $ranked->push([
                'candidate' => $candidate,
                'family' => $family,
                'signals' => $classification['signals'],
                'score' => round($score, 1),
                'diversity_penalty' => $penalty,
                'value_reason' => $this->valueReason($family),
                'why' => $this->why($candidate, $family, $score, $recent),
                'original_index' => $index,
            ]);
        }

        return $ranked->sortByDesc(fn (array $row): float => $row['score'] + ($row['original_index'] / 100000))->values();
    }

    /**
     * Portfolio-level selection for a multi-location batch. Diversity is
     * applied only when the batch is highly concentrated AND a similarly
     * strong alternate family exists for a location.
     *
     * @param  Collection<int, Location>|array<int, Location>  $locations
     * @param  array<int, Collection<int, LocationSeoSuggestion>>  $candidatesByLocation
     * @return array<string, mixed>
     */
    public function selectBatch(Collection|array $locations, array $candidatesByLocation): array
    {
        $selected = [];
        foreach ($locations as $location) {
            $ranked = $this->rankCandidates($location, $candidatesByLocation[$location->id] ?? collect());
            $row = $ranked->first();
            $selected[$location->id] = $row === null ? null : $row + ['location_id' => (int) $location->id];
        }

        $firstRoundFamilies = [];
        foreach ($selected as $row) {
            if ($row !== null) {
                $firstRoundFamilies[] = $row['family'];
            }
        }
        $concentration = $this->batchConcentration($firstRoundFamilies);

        if ($concentration['concentration'] === 'HIGH') {
            $familyCounts = array_count_values($firstRoundFamilies);
            foreach ($selected as $locationId => $row) {
                if ($row === null || $familyCounts[$row['family']] < 2) {
                    continue;
                }
                $locationObject = $locations instanceof Collection
                    ? $locations->firstWhere('id', $locationId)
                    : collect($locations)->firstWhere('id', $locationId);
                $locationObject ??= Location::query()->find($locationId);
                if ($locationObject === null) {
                    continue;
                }
                $alternates = ($this->rankCandidates($locationObject, $candidatesByLocation[$locationId] ?? collect()))
                    ->filter(fn (array $alt): bool => $alt['family'] !== $row['family'] && $alt['score'] >= $row['score'] - 15);
                $alternate = $alternates->first();
                if ($alternate !== null) {
                    $selected[$locationId] = $alternate + ['location_id' => $locationId];
                }
            }
        }

        $families = [];
        foreach ($selected as $row) {
            if ($row !== null) {
                $families[] = $row['family'];
            }
        }

        return [
            'selected' => $selected,
            'families' => $families,
            'concentration' => $this->batchConcentration($families),
        ];
    }

    /**
     * @param  array<int, string>  $families
     * @return array{concentration: string, dominant_family: ?string, dominant_count: int, unique_count: int}
     */
    public function batchConcentration(array $families): array
    {
        $count = count($families);
        if ($count === 0) {
            return ['concentration' => 'LOW', 'dominant_family' => null, 'dominant_count' => 0, 'unique_count' => 0];
        }
        $counts = array_count_values($families);
        arsort($counts);
        $dominantFamily = (string) array_key_first($counts);
        $dominant = (int) reset($counts);
        $unique = count($counts);
        $ratio = $dominant / $count;
        $concentration = $ratio >= 0.6 && $unique <= 3 ? 'HIGH' : ($ratio >= 0.4 && $unique <= 4 ? 'MEDIUM' : 'LOW');

        return [
            'concentration' => $concentration,
            'dominant_family' => $dominantFamily,
            'dominant_count' => $dominant,
            'unique_count' => $unique,
        ];
    }

    public function valueReason(string $family): string
    {
        return match ($family) {
            self::FAMILY_REPUTATION_FEEDBACK => 'see useful social proof / feel heard',
            self::FAMILY_SERVICE_EDUCATION => 'understand a service or what to expect',
            self::FAMILY_BUSINESS_INFORMATION => 'know a timely profile update',
            self::FAMILY_VISIT_PLANNING => 'plan a visit with clear expectations',
            self::FAMILY_FAQ_GUIDANCE => 'learn the answer to a common question',
            self::FAMILY_SEASONAL_TIMELY => 'know a timely seasonal update',
            self::FAMILY_PRODUCT_HIGHLIGHT => 'discover a service or offering',
            self::FAMILY_SERVICE_HIGHLIGHT => 'see a factual strength or what customers appreciate',
            self::FAMILY_COMMUNITY_LOCAL => 'connect with the local community',
            self::FAMILY_EXPERTISE_EDUCATIONAL => 'learn something useful',
            self::FAMILY_BUSINESS_STORY => 'understand what makes the business different',
            self::FAMILY_PROFILE_UPDATE => 'know the latest profile update',
            default => 'know a current, useful local update',
        };
    }

    /**
     * @param  array<int, string>  $recent
     */
    private function familyPenalty(string $family, array $recent): int
    {
        $position = array_search($family, $recent, true);
        if ($position === false) {
            return 0;
        }

        return match (true) {
            $position === 0 => -26,
            $position <= 2 => -16,
            default => -8,
        };
    }

    private function evidenceScore(LocationSeoSuggestion $candidate): float
    {
        $score = 90.0;
        $lower = mb_strtolower((string) $candidate->title.' '.(string) $candidate->summary.' '.(string) $candidate->reason);
        foreach (['conditional', 'condiționat', 'condiţionat', 'needs_verification', 'verify first', 'verificare'] as $marker) {
            if (str_contains($lower, $marker)) {
                $score -= 35;

                break;
            }
        }
        foreach (['primul', 'prima', 'first post', 'first google', 'cadence', 'restart', 'relans', 'inactive', 'revenire'] as $marker) {
            if (str_contains($lower, $marker)) {
                $score -= 20;

                break;
            }
        }
        if ($candidate->suggestion_type === 'local_event_content'
            && (blank($candidate->source_event_title) || str_contains($lower, 'plan content'))) {
            $score -= 40;
        }
        if ($candidate->suggestion_type === 'review_driven_content') {
            $score -= 5;
        }
        if (in_array($candidate->suggestion_type, ['local_event_content', 'offer', 'event'], true)
            && $candidate->source_event_date !== null
            && Carbon::parse((string) $candidate->source_event_date)->isFuture()) {
            $score += 4;
        }
        if ($candidate->suggested_posting_date !== null && Carbon::parse((string) $candidate->suggested_posting_date)->between(now(), now()->addDays(21))) {
            $score += 12;
        }

        return max(10, $score);
    }

    /**
     * @param  array<int, string>  $recent
     */
    private function why(LocationSeoSuggestion $candidate, string $family, float $score, array $recent): string
    {
        $parts = ['evidence_score_'.round($score, 1), 'family_'.str_replace(' / ', '_', $family)];
        $position = array_search($family, $recent, true);
        if ($position !== false) {
            $parts[] = 'recent_family_penalty_'.($position + 1);
        } else {
            $parts[] = 'diversity_bonus_unused_family';
        }

        return implode('+', $parts);
    }

    /**
     * @param  array<int, string>  $cues
     */
    private function hasAnyCue(string $lower, array $cues): bool
    {
        foreach ($cues as $cue) {
            if (str_contains($lower, $cue)) {
                return true;
            }
        }

        return false;
    }
}
