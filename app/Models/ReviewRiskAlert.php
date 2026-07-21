<?php

namespace App\Models;

use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewRiskCategory;
use App\Constants\ReviewRiskSeverity;
use Database\Factories\ReviewRiskAlertFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ReviewRiskAlert extends Model
{
    /** @use HasFactory<ReviewRiskAlertFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'review_id',
        'review_analysis_result_id',
        'category',
        'alert_key',
        'matched_keyword',
        'status',
        'severity',
        'risk_score',
        'risk_level',
        'sentiment',
        'topics',
        'complaint_categories',
        'recommended_action',
        'summary',
        'detected_at',
        'resolved_at',
        'metadata',
    ];

    protected $attributes = [
        'status' => 'open',
        'risk_score' => 0,
    ];

    protected function casts(): array
    {
        return [
            'topics' => 'array',
            'complaint_categories' => 'array',
            'detected_at' => 'datetime',
            'resolved_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ReviewRiskAlert $reviewRiskAlert) {
            if ($reviewRiskAlert->review_id !== null) {
                $review = Review::query()->find($reviewRiskAlert->review_id);

                if ($review !== null) {
                    $reviewRiskAlert->tenant_id = $review->tenant_id;
                    $reviewRiskAlert->location_id = $review->location_id;
                }
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class);
    }

    public function analysisResult(): BelongsTo
    {
        return $this->belongsTo(ReviewAnalysisResult::class, 'review_analysis_result_id');
    }

    // ─── Grouped alert accessors ──────────────────────────────────────

    /**
     * All sibling alerts (same review_id, open status) for grouping.
     *
     * @return Collection<int, ReviewRiskAlert>
     */
    public function getSiblingAlertsAttribute(): Collection
    {
        if (! $this->relationLoaded('review') || $this->review === null) {
            return collect([$this]);
        }

        return $this->review->riskAlerts()
            ->where('status', ReviewRiskAlertStatus::OPEN)
            ->get();
    }

    /**
     * Risk signal labels derived from all sibling alerts.
     *
     * @return array<int, string>
     */
    public function getRiskSignalsAttribute(): array
    {
        $siblings = $this->getSiblingAlertsAttribute();

        $signals = [];

        foreach ($siblings as $alert) {
            $label = $this->categoryToSignalLabel((string) $alert->category);

            if ($label !== null && ! in_array($label, $signals, true)) {
                $signals[] = $label;
            }
        }

        // Also pull from complaint_categories and metadata
        foreach ($siblings as $alert) {
            $meta = $alert->metadata ?? [];

            if (($meta['source'] ?? '') === 'incident_pattern' && isset($meta['incident_label'])) {
                $label = 'Incident: '.$meta['incident_label'];

                if (! in_array($label, $signals, true)) {
                    $signals[] = $label;
                }
            }
        }

        return $signals;
    }

    /**
     * Composite severity: the highest severity across all sibling alerts.
     */
    public function getCompositeSeverityAttribute(): string
    {
        $siblings = $this->getSiblingAlertsAttribute();

        $order = [
            ReviewRiskSeverity::LOW => 1,
            ReviewRiskSeverity::MEDIUM => 2,
            ReviewRiskSeverity::HIGH => 3,
            ReviewRiskSeverity::CRITICAL => 4,
        ];

        $max = ReviewRiskSeverity::LOW;

        foreach ($siblings as $alert) {
            $currentOrder = $order[(string) $alert->severity] ?? 0;
            $maxOrder = $order[$max] ?? 0;

            if ($currentOrder > $maxOrder) {
                $max = (string) $alert->severity;
            }
        }

        return $max;
    }

    /**
     * Compute a recommended next step from the review text and risk signals.
     */
    public function getRecommendedNextStepAttribute(): string
    {
        $review = $this->review;
        $text = $review === null ? '' : Str::of((string) $review->review_text)->lower()->toString();
        $isRatingOnly = $review !== null && blank($review->review_text);
        $severity = $this->getCompositeSeverityAttribute();
        $siblings = $this->getSiblingAlertsAttribute();

        // Rating-only → Reply publicly
        if ($isRatingOnly) {
            return 'Reply publicly';
        }

        // Check for incident patterns
        $hasIncident = $siblings->contains(fn ($a) => ($a->metadata['source'] ?? '') === 'incident_pattern');

        // Scam / fraud / payment dispute → Service recovery
        $criticalMatches = $this->matchesKeywords($text, ['scam', 'fraud', 'lawsuit', 'attorney', 'legal action', 'false advertising', 'bait and switch', 'rip off', 'rip-off', 'ripoff']);
        $paymentMatches = $this->matchesKeywords($text, ['refund', 'overcharge', 'overcharged', 'billing']);

        if ($criticalMatches !== []) {
            return 'Service recovery / refund review';
        }

        if ($paymentMatches !== []) {
            return 'Service recovery / refund review';
        }

        // Safety / compliance → Compliance review
        $safetyMatches = $this->matchesKeywords($text, ['unsafe', 'dangerous', 'injury', 'injured', 'sick', 'poisoning', 'discrimination', 'racist', 'harassment', 'police', 'health department']);

        if ($safetyMatches !== []) {
            return 'Compliance review';
        }

        // Operational failure (overbooking, reservation, cancellation)
        $opMatches = $this->matchesKeywords($text, ['overbook', 'overbooked', 'reservation', 'cancelled', 'canceled', 'did not honor', "didn't honor"]);

        if ($opMatches !== []) {
            return 'Check event operations';
        }

        // Repeated incident pattern
        if ($hasIncident) {
            return 'Watch repeated complaint';
        }

        // High severity with text → Manager follow-up
        if (in_array($severity, [ReviewRiskSeverity::HIGH, ReviewRiskSeverity::CRITICAL], true)) {
            return 'Manager follow-up';
        }

        // Medium with detailed text
        if ($severity === ReviewRiskSeverity::MEDIUM && mb_strlen($text) >= 50) {
            return 'Reply publicly';
        }

        // Low or rating-only
        return 'Reply publicly';
    }

    /**
     * Short evidence explanation for why this alert exists.
     */
    public function getEvidenceAttribute(): string
    {
        $review = $this->review;
        $text = $review === null ? '' : Str::of((string) $review->review_text)->lower()->toString();
        $isRatingOnly = $review !== null && blank($review->review_text);

        if ($isRatingOnly) {
            return 'Rating-only review; low urgency unless repeated.';
        }

        // Incident pattern
        $siblings = $this->getSiblingAlertsAttribute();
        $incident = $siblings->first(fn ($a) => ($a->metadata['source'] ?? '') === 'incident_pattern');

        if ($incident !== null) {
            $label = $incident->metadata['incident_label'] ?? 'known incident';

            return "Repeated complaint pattern around {$label}.";
        }

        // Critical keywords
        $criticalMatches = $this->matchesKeywords($text, ['scam', 'fraud', 'lawsuit', 'attorney', 'legal action', 'discrimination', 'racist']);

        if ($criticalMatches !== []) {
            return 'Contains '.implode('/', $criticalMatches).'-style wording.';
        }

        // Safety
        $safetyMatches = $this->matchesKeywords($text, ['unsafe', 'dangerous', 'injury', 'injured', 'sick', 'poisoning']);

        if ($safetyMatches !== []) {
            return 'Contains safety/health concern wording.';
        }

        // Payment
        $paymentMatches = $this->matchesKeywords($text, ['refund', 'overcharge', 'overcharged', 'billing', 'false advertising']);

        if ($paymentMatches !== []) {
            return 'Mentions refund/billing/reservation failure.';
        }

        // Operational
        $opMatches = $this->matchesKeywords($text, ['overbook', 'reservation', 'cancelled']);

        if ($opMatches !== []) {
            return 'Mentions overbooking/reservation failure.';
        }

        // General: text length and rating
        $rating = $review?->rating ?? 0;
        $textLength = mb_strlen(trim((string) $review?->review_text));

        if ($rating <= 2 && $textLength >= 50) {
            return 'Low rating with detailed service complaint.';
        }

        if ($rating <= 2) {
            return 'Low rating with short complaint.';
        }

        return 'Review flagged by risk analysis.';
    }

    // ─── Helpers ──────────────────────────────────────────────────────

    private function categoryToSignalLabel(string $category): ?string
    {
        return match ($category) {
            ReviewRiskCategory::LOW_RATING => 'Low rating',
            ReviewRiskCategory::RISKY_KEYWORD => 'Keyword match',
            ReviewRiskCategory::UNANSWERED_NEGATIVE => 'Escalation needed',
            ReviewRiskCategory::INDUSTRY_KEYWORD => 'Compliance concern',
            ReviewRiskCategory::REVIEW_INTELLIGENCE => 'Brand risk',
            default => null,
        };
    }

    /**
     * @param  array<int, string>  $keywords
     * @return array<int, string>
     */
    private function matchesKeywords(string $text, array $keywords): array
    {
        return collect($keywords)
            ->filter(fn (string $kw): bool => Str::contains($text, mb_strtolower($kw)))
            ->values()
            ->all();
    }
}
