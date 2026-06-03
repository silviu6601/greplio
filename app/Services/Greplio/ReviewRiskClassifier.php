<?php

namespace App\Services\Greplio;

use App\Constants\ReviewRiskCategory;
use App\Constants\ReviewRiskSeverity;
use App\Models\Review;
use App\Models\ReviewRiskAlert;
use Illuminate\Support\Str;

class ReviewRiskClassifier
{
    /**
     * @var array<int, string>
     */
    private array $defaultRiskyKeywords = [
        'scam',
        'fraud',
        'lawsuit',
        'lawyer',
        'attorney',
        'unsafe',
        'dangerous',
        'injury',
        'injured',
        'sick',
        'poisoning',
        'discrimination',
        'racist',
        'harassment',
        'threat',
        'police',
        'health department',
    ];

    /**
     * @param  array<int, string>  $industryKeywords
     */
    public function classify(Review $review, array $industryKeywords = []): void
    {
        $matches = $this->matches($review, $industryKeywords);
        $riskScore = min(100, array_sum(array_column($matches, 'risk_score')));

        $review->forceFill([
            'is_risky' => $matches !== [],
            'risk_score' => $matches === [] ? null : $riskScore,
        ])->save();

        foreach ($matches as $match) {
            ReviewRiskAlert::query()->firstOrCreate([
                'tenant_id' => $review->tenant_id,
                'review_id' => $review->id,
                'alert_key' => $match['alert_key'],
            ], [
                'location_id' => $review->location_id,
                'category' => $match['category'],
                'matched_keyword' => $match['matched_keyword'],
                'severity' => $match['severity'],
                'risk_score' => $match['risk_score'],
                'metadata' => $match['metadata'],
            ]);
        }
    }

    /**
     * @param  array<int, string>  $industryKeywords
     * @return array<int, array<string, mixed>>
     */
    private function matches(Review $review, array $industryKeywords): array
    {
        $matches = [];

        if ($review->rating <= 2) {
            $matches[] = [
                'category' => ReviewRiskCategory::LOW_RATING,
                'alert_key' => ReviewRiskCategory::LOW_RATING,
                'matched_keyword' => null,
                'severity' => ReviewRiskSeverity::HIGH,
                'risk_score' => 40,
                'metadata' => [
                    'rating' => $review->rating,
                ],
            ];
        }

        foreach ($this->matchedKeywords($review, $this->defaultRiskyKeywords) as $keyword) {
            $matches[] = [
                'category' => ReviewRiskCategory::RISKY_KEYWORD,
                'alert_key' => ReviewRiskCategory::RISKY_KEYWORD.':'.Str::slug($keyword),
                'matched_keyword' => $keyword,
                'severity' => ReviewRiskSeverity::HIGH,
                'risk_score' => 35,
                'metadata' => [
                    'source' => 'default',
                ],
            ];
        }

        if ($review->rating <= 3 && ! $review->is_answered) {
            $matches[] = [
                'category' => ReviewRiskCategory::UNANSWERED_NEGATIVE,
                'alert_key' => ReviewRiskCategory::UNANSWERED_NEGATIVE,
                'matched_keyword' => null,
                'severity' => ReviewRiskSeverity::MEDIUM,
                'risk_score' => 25,
                'metadata' => [
                    'rating' => $review->rating,
                    'is_answered' => false,
                ],
            ];
        }

        foreach ($this->matchedKeywords($review, $industryKeywords) as $keyword) {
            $matches[] = [
                'category' => ReviewRiskCategory::INDUSTRY_KEYWORD,
                'alert_key' => ReviewRiskCategory::INDUSTRY_KEYWORD.':'.Str::slug($keyword),
                'matched_keyword' => $keyword,
                'severity' => ReviewRiskSeverity::MEDIUM,
                'risk_score' => 25,
                'metadata' => [
                    'source' => 'industry',
                ],
            ];
        }

        return $matches;
    }

    /**
     * @param  array<int, string>  $keywords
     * @return array<int, string>
     */
    private function matchedKeywords(Review $review, array $keywords): array
    {
        $reviewText = Str::of((string) $review->review_text)
            ->lower()
            ->toString();

        return collect($keywords)
            ->filter(fn (string $keyword): bool => filled($keyword))
            ->map(fn (string $keyword): string => Str::of($keyword)->lower()->trim()->toString())
            ->unique()
            ->filter(fn (string $keyword): bool => Str::contains($reviewText, $keyword))
            ->values()
            ->all();
    }
}
