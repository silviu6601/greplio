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
     * Keywords that indicate a severe reputational or safety threat.
     *
     * @var array<int, string>
     */
    private array $criticalKeywords = [
        'scam',
        'fraud',
        'lawsuit',
        'lawyer',
        'attorney',
        'sue',
        'legal action',
        'discrimination',
        'racist',
        'harassment',
        'police',
        'health department',
        'poisoning',
        'food poisoning',
    ];

    /**
     * Keywords that indicate a safety or operational concern.
     *
     * @var array<int, string>
     */
    private array $highKeywords = [
        'unsafe',
        'dangerous',
        'injury',
        'injured',
        'sick',
        'threat',
        'refund',
        'overcharge',
        'overcharged',
        'false advertising',
        'bait and switch',
        'rip off',
        'rip-off',
        'ripoff',
    ];

    /**
     * Keywords for operational / service failure.
     *
     * @var array<int, string>
     */
    private array $operationalKeywords = [
        'overbook',
        'overbooked',
        'reservation',
        'didn\'t honor',
        'did not honor',
        'no show',
        'cancelled',
        'canceled',
        'double booked',
    ];

    /**
     * Known repeat-incident patterns (lowercase).
     *
     * @var array<string, string>
     */
    private array $incidentPatterns = [
        'july 4' => 'July 4 event',
        'fireworks' => 'Fireworks event',
        'yolkis' => 'Yolkis Cabrera',
        'cabrera' => 'Yolkis Cabrera',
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
        $text = Str::of((string) $review->review_text)->lower()->toString();
        $hasText = filled($review->review_text);
        $isRatingOnly = ! $hasText;
        $textLength = mb_strlen(trim((string) $review->review_text));

        // --- 1. Low rating signal ---
        if ($review->rating <= 2) {
            $severity = $this->ratingSeverity($review, $text, $textLength);

            $matches[] = [
                'category' => ReviewRiskCategory::LOW_RATING,
                'alert_key' => ReviewRiskCategory::LOW_RATING,
                'matched_keyword' => null,
                'severity' => $severity,
                'risk_score' => $severity === ReviewRiskSeverity::LOW ? 15 : ($severity === ReviewRiskSeverity::MEDIUM ? 25 : 40),
                'metadata' => [
                    'rating' => $review->rating,
                    'rating_only' => $isRatingOnly,
                    'text_length' => $textLength,
                ],
            ];
        }

        // --- 2. Critical keyword match ---
        foreach ($this->matchedKeywords($text, $this->criticalKeywords) as $keyword) {
            $matches[] = [
                'category' => ReviewRiskCategory::RISKY_KEYWORD,
                'alert_key' => ReviewRiskCategory::RISKY_KEYWORD.':'.Str::slug($keyword),
                'matched_keyword' => $keyword,
                'severity' => ReviewRiskSeverity::HIGH,
                'risk_score' => 55,
                'metadata' => [
                    'source' => 'critical',
                ],
            ];
        }

        // --- 3. High keyword match ---
        foreach ($this->matchedKeywords($text, $this->highKeywords) as $keyword) {
            $matches[] = [
                'category' => ReviewRiskCategory::RISKY_KEYWORD,
                'alert_key' => ReviewRiskCategory::RISKY_KEYWORD.':'.Str::slug($keyword),
                'matched_keyword' => $keyword,
                'severity' => ReviewRiskSeverity::HIGH,
                'risk_score' => 45,
                'metadata' => [
                    'source' => 'high',
                ],
            ];
        }

        // --- 4. Operational failure keyword match ---
        foreach ($this->matchedKeywords($text, $this->operationalKeywords) as $keyword) {
            $matches[] = [
                'category' => ReviewRiskCategory::RISKY_KEYWORD,
                'alert_key' => ReviewRiskCategory::RISKY_KEYWORD.':'.Str::slug($keyword),
                'matched_keyword' => $keyword,
                'severity' => ReviewRiskSeverity::MEDIUM,
                'risk_score' => 30,
                'metadata' => [
                    'source' => 'operational',
                ],
            ];
        }

        // --- 5. Unanswered negative ---
        // Only flag as a signal when there is actual text to act on
        if ($review->rating <= 3 && ! $review->is_answered && $hasText && $textLength >= 10) {
            $matches[] = [
                'category' => ReviewRiskCategory::UNANSWERED_NEGATIVE,
                'alert_key' => ReviewRiskCategory::UNANSWERED_NEGATIVE,
                'matched_keyword' => null,
                'severity' => ReviewRiskSeverity::MEDIUM,
                'risk_score' => 20,
                'metadata' => [
                    'rating' => $review->rating,
                    'is_answered' => false,
                    'text_length' => $textLength,
                ],
            ];
        }

        // --- 6. Industry keyword match ---
        foreach ($this->matchedKeywords($text, $industryKeywords) as $keyword) {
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

        // --- 7. Repeated incident pattern detection ---
        foreach ($this->incidentPatterns as $pattern => $label) {
            if (Str::contains($text, $pattern)) {
                $matches[] = [
                    'category' => ReviewRiskCategory::RISKY_KEYWORD,
                    'alert_key' => 'incident:'.Str::slug($label),
                    'matched_keyword' => $label,
                    'severity' => ReviewRiskSeverity::HIGH,
                    'risk_score' => 50,
                    'metadata' => [
                        'source' => 'incident_pattern',
                        'incident_label' => $label,
                    ],
                ];

                break; // One incident match per review
            }
        }

        return $matches;
    }

    /**
     * Determine severity for a low-rating signal based on content, not just the number.
     */
    private function ratingSeverity(Review $review, string $text, int $textLength): string
    {
        // Rating-only review (no text) → LOW
        if (! filled($review->review_text)) {
            return ReviewRiskSeverity::LOW;
        }

        // Short, mild complaints → LOW
        if ($textLength < 30) {
            return ReviewRiskSeverity::LOW;
        }

        // Check for critical keywords in the text
        $hasCritical = $this->matchedKeywords($text, $this->criticalKeywords) !== [];
        $hasHigh = $this->matchedKeywords($text, $this->highKeywords) !== [];
        $hasOperational = $this->matchedKeywords($text, $this->operationalKeywords) !== [];

        if ($hasCritical) {
            return ReviewRiskSeverity::HIGH;
        }

        if ($hasHigh) {
            return ReviewRiskSeverity::HIGH;
        }

        // Detailed text with operational failures → MEDIUM
        if ($hasOperational || $textLength >= 100) {
            return ReviewRiskSeverity::MEDIUM;
        }

        // Moderate-length complaint without severe keywords → MEDIUM
        if ($textLength >= 50) {
            return ReviewRiskSeverity::MEDIUM;
        }

        // Short but not rating-only → LOW
        return ReviewRiskSeverity::LOW;
    }

    /**
     * @param  array<int, string>  $keywords
     * @return array<int, string>
     */
    private function matchedKeywords(string $text, array $keywords): array
    {
        return collect($keywords)
            ->filter(fn (string $keyword): bool => filled($keyword))
            ->map(fn (string $keyword): string => Str::of($keyword)->lower()->trim()->toString())
            ->unique()
            ->filter(fn (string $keyword): bool => Str::contains($text, $keyword))
            ->values()
            ->all();
    }
}
