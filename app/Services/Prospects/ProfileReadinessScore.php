<?php

namespace App\Services\Prospects;

use App\Models\ProspectReport;
use App\Services\ProfileOptimization\DescriptionPreparationService;

/**
 * Deterministic, explainable Greplio Profile Readiness Score.
 *
 * This is a product-readiness summary, never an official Google ranking score.
 * Unknown information is neutral rather than penalised, and insufficient
 * evidence is reported honestly instead of producing a fabricated number.
 */
class ProfileReadinessScore
{
    public const METHODOLOGY_VERSION = 2;

    /**
     * @return array<string, mixed>
     */
    public function compute(ProspectReport $report): array
    {
        $snapshot = is_array($report->business_snapshot) ? $report->business_snapshot : [];
        $profile = is_array($report->profile_snapshot) ? $report->profile_snapshot : [];
        $source = $report->audit_mode === 'connected' ? $profile : $snapshot;
        $components = [
            $this->component('identity', 'Business identity', $this->identityScore($source), 12, 'A complete, accurate identity helps customers recognise and contact the business.'),
            $this->component('offerings', 'Offerings', $this->offeringsScore($source), 20, 'A clear category and relevant services help customers understand what the business offers.'),
            $this->component('description', 'Description', $this->descriptionScore($source), 12, 'A useful description explains the business and its value to prospective customers.'),
            $this->component('contact', 'Contact readiness', $this->contactScore($source), 12, 'Visible phone, website and accurate hours make it easy to get in touch.'),
            $this->component('visuals', 'Photos and content', $this->visualScore($source), 12, 'Authentic, current photos help customers know what to expect.'),
            $this->component('reputation', 'Reviews and reputation', $this->reputationScore($report), 16, 'A healthy review presence builds trust with nearby customers.'),
            $this->component('visibility', 'Local visibility', $this->visibilityScore($report), 16, 'Sampled Maps observations show how discoverable the business is for relevant searches.'),
        ];

        $assessed = $this->sumAssessed($components);
        $score = $assessed === 0 ? null : (int) round($this->weightedScore($components));
        $visibility = collect($components)->firstWhere('key', 'visibility');

        return [
            'methodology_version' => self::METHODOLOGY_VERSION,
            'score' => $score,
            'visibility_score' => $visibility['score'] ?? null,
            'evidence_coverage' => $this->sumAssessed($components) / max(1, count($components)),
            'label' => $this->label($score),
            'insufficient_evidence' => $this->insufficientEvidence($components),
            'explanation' => $this->explanation($score, $components),
            'components' => $components,
            'disclaimer' => 'This is a Greplio product-readiness summary based on the evidence collected, not an official Google ranking score.',
        ];
    }

    private function component(string $key, string $label, ?float $score, int $weight, string $explanation): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'score' => $score,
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

    private function offeringsScore(array $source): ?float
    {
        $category = data_get($source, 'primary_category.displayName', data_get($source, 'primary_category.name', data_get($source, 'category')));
        $services = data_get($source, 'service_items', data_get($source, 'services'));
        $serviceCount = is_array($services) ? count(array_filter($services)) : 0;

        if ($category === null && $services === null) {
            return null;
        }

        $points = filled($category) ? 0.6 : 0.0;
        $points += $serviceCount > 0 ? 0.4 : 0.0;

        return $points * 100;
    }

    private function descriptionScore(array $source): ?float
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
            'medium' => 65.0,
            default => 30.0,
        };
    }

    private function contactScore(array $source): ?float
    {
        $points = 0.0;
        $checked = 0;

        foreach (['primary_phone' => 'phone', 'website' => 'website', 'regular_hours' => 'work_hours'] as $target => $fallback) {
            $value = data_get($source, $target, data_get($source, $fallback));

            if ($value !== null) {
                $checked++;
                $points += filled($value) ? 1.0 : 0.0;
            }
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
            $count <= 3 => 50.0,
            $count <= 8 => 80.0,
            default => 90.0,
        };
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
            $score >= 80 => 'Strong',
            $score >= 55 => 'Developing',
            $score >= 30 => 'Needs attention',
            default => 'Getting started',
        };
    }

    private function explanation(?int $score, array $components): string
    {
        if ($score === null) {
            return 'We do not have enough verified information to calculate a meaningful readiness score. The available observations are shown below without penalty for what is still unknown.';
        }

        $weakest = collect($components)
            ->filter(fn (array $component): bool => $component['score'] !== null && $component['score'] < 60)
            ->sortBy('score')
            ->first();

        $sentence = "The profile readiness score is {$score} out of 100.";

        if (is_array($weakest)) {
            $sentence .= " The clearest area to strengthen is {$weakest['label']}.";
        }

        return $sentence;
    }
}
