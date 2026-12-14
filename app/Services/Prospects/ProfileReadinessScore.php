<?php

namespace App\Services\Prospects;

use App\Models\ProspectReport;
use App\Services\ProfileOptimization\DescriptionPreparationService;

/**
 * Deterministic, explainable Google Business Profile health score.
 *
 * This is Greplio's assessment, never an official Google ranking score.
 * Unknown information is neutral rather than penalised, and insufficient
 * evidence is reported honestly instead of producing a fabricated number.
 */
class ProfileReadinessScore
{
    public const METHODOLOGY_VERSION = 8;

    /**
     * @return array<string, mixed>
     */
    public function compute(ProspectReport $report): array
    {
        $snapshot = is_array($report->business_snapshot) ? $report->business_snapshot : [];
        $profile = is_array($report->profile_snapshot) ? $report->profile_snapshot : [];
        $source = $report->audit_mode === 'connected' ? $profile : $snapshot;
        $nullMeansEmpty = $report->audit_mode === 'connected';
        $components = [
            $this->component('identity', 'Business identity', $this->identityScore($source), 12, 'A complete, accurate identity helps customers recognise and contact the business.'),
            $this->component('offerings', 'Services and offerings', $this->offeringsScore($source, $nullMeansEmpty), 20, 'Specific services or products help customers understand what the business offers. Not scored when the listing does not expose them.'),
            $this->component('description', 'Description', $this->descriptionScore($source, $nullMeansEmpty), 12, 'A useful description explains the business and its value to prospective customers.'),
            $this->component('contact', $nullMeansEmpty ? 'Contact details' : 'Contact details customers can see', $this->contactScore($source, $nullMeansEmpty || filled(data_get($source, 'address'))), 12, 'Visible phone, website and accurate hours make it easy to get in touch.'),
            $this->component('visuals', 'Photos', $this->visualScore($source), 12, 'Photos help customers know what to expect. Presence and coverage are scored from the public count; photo authenticity and quality are not assumed from a count, and posting activity is reported separately.'),
            $this->component('reputation', 'Reviews and reputation', $this->reputationScore($report), 16, 'A healthy review presence builds trust with nearby customers.'),
        ];

        $assessed = $this->sumAssessed($components);
        $insufficientEvidence = $this->insufficientEvidence($components);
        $score = ($assessed === 0 || $insufficientEvidence) ? null : (int) round($this->weightedScore($components));

        return [
            'methodology_version' => self::METHODOLOGY_VERSION,
            'score' => $score,
            'band' => $this->band($score),
            'evidence_coverage' => $this->sumAssessed($components) / max(1, count($components)),
            'label' => $this->label($score),
            'insufficient_evidence' => $insufficientEvidence,
            'explanation' => $this->explanation($score, $components),
            'components' => $components,
            'methodology' => $this->methodology($report, $components, $score),
            'disclaimer' => 'This is Greplio’s assessment of your Google Business Profile from the evidence collected. It is not an official Google score and does not predict rankings.',
        ];
    }

    /**
     * Plain-language, deterministic account of exactly how the score was built.
     *
     * @param  array<int, array<string, mixed>>  $components
     * @return array<string, mixed>
     */
    private function methodology(ProspectReport $report, array $components, ?int $score): array
    {
        $assessed = array_values(array_filter($components, fn (array $component): bool => $component['score'] !== null));
        $assessedWeight = array_sum(array_column($assessed, 'weight'));
        $rating = data_get($report->business_snapshot, 'rating');
        $reviews = data_get($report->business_snapshot, 'review_count');
        $median = data_get($report->competitor_comparison, 'review_count.competitor_median');
        $photos = data_get($report->business_snapshot, 'total_photos');

        $rows = array_map(function (array $component) use ($report, $assessedWeight, $rating, $reviews, $median, $photos): array {
            $share = ($component['score'] !== null && $assessedWeight > 0) ? (int) round($component['weight'] / $assessedWeight * 100) : null;
            $basis = match ($component['key']) {
                'visuals' => $component['score'] === null
                    ? 'Photo count was not available.'
                    : 'Coverage signal: '.(int) $photos.' public photos '.((int) $photos > 0 ? 'scores '.round((float) $component['score']).' of 100 for coverage, not photo quality.' : 'scores 0').'. Authenticity and quality are not judged from a count.',
                'reputation' => $component['score'] === null
                    ? 'Rating and review count were not available.'
                    : 'Rating '.(is_numeric($rating) ? number_format((float) $rating, 1) : 'n/a').' of 5 counts for 60% and review count against the compared businesses’ median ('.(is_numeric($reviews) ? number_format((int) $reviews) : 'n/a').' vs '.(is_numeric($median) ? number_format((int) $median) : 'n/a').', capped at 100%) counts for 40%.',
                'contact' => $component['score'] === null
                    ? 'Not scored because the evidence was not observable.'
                    : ($report->audit_mode === 'connected'
                        ? 'Telephone, website and opening hours in your connected profile.'
                        : 'Telephone, website and opening hours that customers can see on your public listing. The public source returns these when a listing shows them, so a blank counts as not visible to customers. It does not prove the field is empty on Google; connecting your profile confirms that and the score is recalculated.'),
                'description', 'offerings' => $component['score'] === null
                    ? 'Not scored: the public source does not reliably return this even when it is filled in on Google.'
                    : $component['explanation'],
                default => $component['score'] === null ? 'Not scored because the evidence was not observable.' : $component['explanation'],
            };

            return [
                'label' => $component['label'],
                'weight' => $component['weight'],
                'assessed' => $component['score'] !== null,
                'score' => $component['score'],
                'weight_share_percent' => $share,
                'basis' => $basis,
            ];
        }, $components);

        $total = count($components);
        $count = count($assessed);

        return [
            'version' => self::METHODOLOGY_VERSION,
            'rows' => $rows,
            'aggregation' => 'Each assessed dimension is multiplied by its weight, the results are added and divided by the combined weight of the assessed dimensions. A dimension that cannot be observed is left out instead of being counted as zero.',
            'rounding' => 'The result is rounded to the nearest whole number.',
            'coverage' => $count.' of '.$total.' dimensions could be assessed from the evidence ('.(int) round($count / max(1, $total) * 100).'% evidence coverage). Coverage describes how much of the profile could be seen, not how good it is. A score needs at least 3 assessed dimensions and 60% coverage.',
            'version_note' => 'This is scoring method version '.self::METHODOLOGY_VERSION.'. Scores calculated with different versions are not directly comparable, so a change between versions reflects the scoring rules and not a change in how your business is performing.',
            'assessed_weight' => $assessedWeight,
            'score' => $score,
        ];
    }

    /**
     * Reference implementation of methodology v2 used to compare against the
     * current methodology during Admin AI Brain evaluation. It intentionally
     * keeps the previous arbitrary photo tiers and flat description fallback.
     *
     * @return array<string, mixed>
     */
    public function computeLegacyV2(ProspectReport $report): array
    {
        $snapshot = is_array($report->business_snapshot) ? $report->business_snapshot : [];
        $profile = is_array($report->profile_snapshot) ? $report->profile_snapshot : [];
        $source = $report->audit_mode === 'connected' ? $profile : $snapshot;
        $components = [
            $this->component('identity', 'Business identity', $this->identityScore($source), 12, ''),
            $this->component('offerings', 'Offerings', $this->legacyOfferings($source), 20, ''),
            $this->component('description', 'Description', $this->legacyDescription($source), 12, ''),
            $this->component('contact', 'Contact readiness', $this->contactScore($source), 12, ''),
            $this->component('visuals', 'Photos and content', $this->legacyVisual($source), 12, ''),
            $this->component('reputation', 'Reviews and reputation', $this->reputationScore($report), 16, ''),
            $this->component('visibility', 'Local visibility', $this->visibilityScore($report), 16, ''),
        ];
        $assessed = $this->sumAssessed($components);
        $score = $assessed === 0 ? null : (int) round($this->weightedScore($components));

        return [
            'methodology_version' => 2,
            'score' => $score,
            'insufficient_evidence' => $assessed < 3,
            'components' => $components,
        ];
    }

    private function legacyOfferings(array $source): ?float
    {
        $category = data_get($source, 'primary_category.displayName', data_get($source, 'primary_category.name', data_get($source, 'category')));
        $services = data_get($source, 'service_items', data_get($source, 'services'));
        $serviceCount = is_array($services) ? count(array_filter($services)) : 0;

        if ($category === null && $services === null) {
            return null;
        }

        return (filled($category) ? 0.6 : 0.0) * 100 + ($serviceCount > 0 ? 40.0 : 0.0);
    }

    private function legacyDescription(array $source): ?float
    {
        if (! array_key_exists('description', $source)) {
            return null;
        }

        $description = (string) data_get($source, 'description');

        if (trim($description) === '') {
            return 0.0;
        }

        $quality = app(DescriptionPreparationService::class)->assessQuality(
            $description,
            ['business_name' => data_get($source, 'business_name'), 'category' => data_get($source, 'category'), 'services' => []],
        )['status'];

        return match ($quality) {
            'strong' => 100.0,
            'medium' => 65.0,
            default => 30.0,
        };
    }

    private function legacyVisual(array $source): ?float
    {
        $photos = data_get($source, 'media_count', data_get($source, 'total_photos'));

        if ($photos === null) {
            return null;
        }

        return match (true) {
            (int) $photos <= 0 => 0.0,
            (int) $photos <= 3 => 50.0,
            (int) $photos <= 8 => 80.0,
            default => 90.0,
        };
    }

    private function component(string $key, string $label, ?float $score, int $weight, string $explanation): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'score' => $score === null ? null : round($score),
            'weight' => $weight,
            'explanation' => $explanation,
        ];
    }

    private function identityScore(array $source): ?float
    {
        $points = 0.0;
        $checked = 0;

        foreach (['business_name', 'address', 'category'] as $field) {
            $value = data_get($source, $field);

            if ($value !== null) {
                $checked++;
                $points += filled($value) ? 1.0 : 0.0;
            }
        }

        return $checked === 0 ? null : ($points / $checked) * 100;
    }

    private function offeringsScore(array $source, bool $authorized = false): ?float
    {
        $services = data_get($source, 'service_items', data_get($source, 'services'));

        if (! is_array($services)) {
            return null;
        }

        $eligibleServices = collect($services)
            ->map(fn ($item): string => is_array($item)
                ? (string) ($item['name'] ?? $item['title'] ?? $item['description'] ?? '')
                : (string) $item)
            ->filter(fn (string $service): bool => $this->isEligibleService($service))
            ->count();

        if ($eligibleServices > 0) {
            return 100.0;
        }

        // A public listing rarely exposes services, so an empty public list is
        // unobserved rather than a confirmed absence in the authorized profile.
        return $authorized ? 0.0 : null;
    }

    private function descriptionScore(array $source, bool $authorized = false): ?float
    {
        // Public data often omits a description that is set on Google, so only
        // the authorized profile can establish that it is empty.
        if (! array_key_exists('description', $source) || (! $authorized && blank($source['description']))) {
            return null;
        }

        $description = (string) data_get($source, 'description');

        if (trim($description) === '') {
            return 0.0;
        }

        $quality = app(DescriptionPreparationService::class)->assessQuality(
            $description,
            [
                'business_name' => data_get($source, 'business_name'),
                'category' => data_get($source, 'primary_category.displayName', data_get($source, 'primary_category.name', data_get($source, 'category'))),
                'services' => collect((array) data_get($source, 'service_items', data_get($source, 'services', [])))
                    ->map(fn (mixed $service): string => is_array($service) ? (string) ($service['name'] ?? '') : (string) $service)
                    ->filter()
                    ->values()
                    ->all(),
            ],
        )['status'];

        return match ($quality) {
            'strong' => 100.0,
            'acceptable', 'medium' => 65.0,
            'too_long' => 50.0,
            'weak' => 35.0,
            'missing' => 0.0,
            default => 35.0,
        };
    }

    private function contactScore(array $source, bool $nullMeansEmpty = false): ?float
    {
        $points = 0.0;
        $checked = 0;

        foreach (['primary_phone' => 'phone', 'website' => 'website', 'regular_hours' => 'work_hours'] as $target => $fallback) {
            $value = data_get($source, $target, data_get($source, $fallback));
            // A field the source never returned is unknown, not blank.
            $returned = array_key_exists($target, $source) || array_key_exists($fallback, $source);

            if ($value === null && (! $nullMeansEmpty || ! $returned)) {
                continue;
            }

            $checked++;
            $points += filled($value) ? 1.0 : 0.0;
        }

        return $checked === 0 ? null : ($points / $checked) * 100;
    }

    private function visualScore(array $source): ?float
    {
        $photos = data_get($source, 'media_count', data_get($source, 'total_photos'));

        if ($photos === null) {
            return null;
        }

        $count = max(0, (int) $photos);

        return match (true) {
            $count <= 0 => 0.0,
            $count <= 5 => 40.0,
            $count <= 15 => 65.0,
            $count <= 50 => 85.0,
            default => 100.0,
        };
    }

    private function isEligibleService(string $service): bool
    {
        $value = mb_strtolower(trim((string) preg_replace('/[^a-z\s-]/i', ' ', $service)));
        $attributeTerms = [
            'appointment', 'appointments', 'book', 'booking', 'reservation', 'reservations', 'order online',
            'wifi', 'wi-fi', 'parking', 'free parking', 'patio', 'outdoor seating', 'wheelchair', 'accessible',
            'restroom', 'restrooms', 'credit cards', 'debit cards', 'contactless', 'delivery', 'takeout',
            'takeaway', 'pickup', 'curbside', 'dine-in', 'dine in', 'languages', 'breakfast', 'lunch',
            'dinner', 'happy hour', 'gift cards', 'loyalty', 'drive-thru', 'drive thru', 'tv', 'seating',
            'pet-friendly', 'dogs allowed', 'accepts new patients',
        ];

        if ($value === '' || in_array($value, $attributeTerms, true)) {
            return false;
        }

        return ! collect($attributeTerms)->contains(fn (string $term): bool => str_contains($value, $term));
    }

    private function reputationScore(ProspectReport $report): ?float
    {
        $rating = data_get($report->business_snapshot, 'rating');
        $reviews = data_get($report->business_snapshot, 'review_count');
        $competitorMedian = data_get($report->competitor_comparison, 'review_count.competitor_median');

        if ($rating === null && $reviews === null) {
            return null;
        }

        $ratingScore = is_numeric($rating) ? min(1.0, ((float) $rating) / 5) : 0.5;
        $reviewScore = 0.5;

        if (is_numeric($reviews) && is_numeric($competitorMedian) && (int) $competitorMedian > 0) {
            $reviewScore = min(1.0, ((int) $reviews) / ((int) $competitorMedian));
        }

        return (($ratingScore * 0.6) + ($reviewScore * 0.4)) * 100;
    }

    private function visibilityScore(ProspectReport $report): ?float
    {
        $queries = (array) data_get($report->search_visibility, 'queries', []);

        if ($queries === []) {
            return null;
        }

        $observed = 0;
        $checked = 0;

        foreach ($queries as $query) {
            if (($query['status'] ?? null) === 'provider_failure') {
                continue;
            }

            $checked++;

            if (is_numeric($query['position'] ?? null)) {
                $position = (int) $query['position'];
                $observed += $position <= 3 ? 1.0 : ($position <= 10 ? 0.5 : 0.0);
            }
        }

        return $checked === 0 ? null : ($observed / $checked) * 100;
    }

    private function weightedScore(array $components): float
    {
        $totalWeight = 0.0;
        $weighted = 0.0;

        foreach ($components as $component) {
            if ($component['score'] === null) {
                continue;
            }

            $totalWeight += $component['weight'];
            $weighted += ((float) $component['score']) * $component['weight'];
        }

        return $totalWeight === 0.0 ? 0.0 : $weighted / $totalWeight;
    }

    private function sumAssessed(array $components): int
    {
        return collect($components)->filter(fn (array $component): bool => $component['score'] !== null)->count();
    }

    private function insufficientEvidence(array $components): bool
    {
        $assessed = $this->sumAssessed($components);

        return $assessed < 3 || ($assessed / count($components)) < 0.6;
    }

    private function label(?int $score): string
    {
        if ($score === null) {
            return 'Not enough evidence yet';
        }

        return match (true) {
            $score >= 90 => 'Excellent profile health',
            $score >= 80 => 'Well optimized',
            $score >= 60 => 'Good foundation',
            $score >= 40 => 'Needs improvement',
            default => 'Critical improvements needed',
        };
    }

    /**
     * Colour band: green well optimized or better, amber improvement
     * opportunity, red confirmed issues needing attention, grey unknown.
     */
    private function band(?int $score): string
    {
        return match (true) {
            $score === null => 'unknown',
            $score >= 80 => 'good',
            $score >= 40 => 'opportunity',
            default => 'critical',
        };
    }

    private function explanation(?int $score, array $components): string
    {
        if ($score === null) {
            return 'We do not have enough verified information to calculate a meaningful health score. The available observations are shown below without penalty for what is still unknown.';
        }

        $weakest = collect($components)
            ->filter(fn (array $component): bool => $component['score'] !== null && $component['score'] < 60)
            ->sortBy('score')
            ->first();

        $sentence = "Your Google Business Profile health score is {$score} out of 100.";

        if (is_array($weakest)) {
            $sentence .= " The clearest area to strengthen is {$weakest['label']}.";
        }

        return $sentence;
    }
}
