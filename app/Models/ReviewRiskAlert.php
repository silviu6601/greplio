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
     * Single biggest risk label for the main table.
     * Priority: Service recovery > Event ops > Compliance > Escalation > Reputation > Keyword > Low rating.
     */
    public function getBiggestRiskAttribute(): string
    {
        $review = $this->review;
        $text = $review === null ? '' : Str::of((string) $review->review_text)->lower()->toString();
        $siblings = $this->getSiblingAlertsAttribute();
        $signals = $this->getRiskSignalsAttribute();

        // 1. Service recovery risk — scam, fraud, refund, payment disputes
        $svcKeywords = $this->matchesKeywords($text, ['scam', 'fraud', 'lawsuit', 'attorney', 'legal action',
            'false advertising', 'bait and switch', 'rip off', 'rip-off', 'ripoff', 'refund', 'overcharge',
            'overcharged', 'billing']);
        if ($svcKeywords !== []) {
            return 'Service recovery risk';
        }

        // 2. Event operations risk — overbooking, reservation failures
        $eventKeywords = $this->matchesKeywords($text, ['overbook', 'overbooked', 'reservation',
            'cancelled', 'canceled', 'did not honor', "didn't honor", 'double booked']);
        if ($eventKeywords !== []) {
            return 'Event operations risk';
        }

        // 3. Compliance concern — safety, discrimination, legal
        $compKeywords = $this->matchesKeywords($text, ['unsafe', 'dangerous', 'injury', 'injured',
            'sick', 'poisoning', 'discrimination', 'racist', 'harassment', 'police',
            'health department']);
        if ($compKeywords !== []) {
            return 'Compliance concern';
        }

        // 4. Escalation needed
        if (in_array('Escalation needed', $signals, true)) {
            return 'Escalation needed';
        }

        // 5. Reputation risk
        if (in_array('Brand risk', $signals, true)) {
            return 'Reputation risk';
        }

        // 6. Keyword match
        if (in_array('Keyword match', $signals, true)) {
            return 'Keyword match';
        }

        // 7. Low rating
        if (in_array('Low rating', $signals, true)) {
            return 'Low rating';
        }

        return 'Low rating';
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
     * Compute a specific recommended next step from the review text and risk signals.
     * Produces concise, action-oriented phrases suitable for a manager triage inbox.
     */
    public function getRecommendedNextStepAttribute(): string
    {
        $review = $this->review;
        $text = $review === null ? '' : Str::of((string) $review->review_text)->lower()->toString();
        $isRatingOnly = $review !== null && blank($review->review_text);
        $severity = $this->getCompositeSeverityAttribute();
        $siblings = $this->getSiblingAlertsAttribute();

        // Rating-only → dismiss or monitor
        if ($isRatingOnly) {
            return 'Dismiss or monitor; low urgency.';
        }

        // Low severity, short text → dismiss or monitor
        if ($severity === ReviewRiskSeverity::LOW && mb_strlen($text) < 50) {
            return 'Dismiss or monitor; low urgency.';
        }

        // Incident patterns — specific event name
        $hasIncident = $siblings->contains(fn ($a) => ($a->metadata['source'] ?? '') === 'incident_pattern');
        if ($hasIncident) {
            $incident = $siblings->first(fn ($a) => ($a->metadata['source'] ?? '') === 'incident_pattern');
            $label = $incident->metadata['incident_label'] ?? 'this incident';

            return "Watch repeated {$label} complaint pattern.";
        }

        // Service recovery — scam, fraud, payment
        $svcKeywords = $this->matchesKeywords($text, ['scam', 'fraud', 'lawsuit', 'attorney', 'legal action',
            'false advertising', 'bait and switch', 'rip off', 'rip-off', 'ripoff']);
        $paymentKeywords = $this->matchesKeywords($text, ['refund', 'overcharge', 'overcharged', 'billing']);

        if ($svcKeywords !== []) {
            return 'Check refund/service recovery options.';
        }

        if ($paymentKeywords !== []) {
            return 'Check refund/service recovery options.';
        }

        // Safety / compliance
        $safetyKeywords = $this->matchesKeywords($text, ['unsafe', 'dangerous', 'injury', 'injured',
            'sick', 'poisoning', 'discrimination', 'racist', 'harassment', 'police', 'health department']);
        if ($safetyKeywords !== []) {
            return 'Compliance review: safety or policy concern.';
        }

        // Event operations
        $eventKeywords = $this->matchesKeywords($text, ['overbook', 'overbooked', 'reservation',
            'cancelled', 'canceled', 'did not honor', "didn't honor", 'double booked']);
        if ($eventKeywords !== []) {
            return 'Manager should review reservation handling.';
        }

        // Detailed negative complaint — reply publicly with specifics
        if ($severity === ReviewRiskSeverity::MEDIUM && mb_strlen($text) >= 50) {
            // Try to identify complaint topic briefly
            if (Str::contains($text, 'food') || Str::contains($text, 'meal') || Str::contains($text, 'dinner') || Str::contains($text, 'lunch') || Str::contains($text, 'breakfast')) {
                return 'Reply publicly and acknowledge the food complaint.';
            }
            if (Str::contains($text, 'service') || Str::contains($text, 'staff') || Str::contains($text, 'waiter') || Str::contains($text, 'waitress') || Str::contains($text, 'manager')) {
                return 'Reply publicly and acknowledge the service concern.';
            }

            return 'Reply publicly to address the complaint.';
        }

        // High severity
        if (in_array($severity, [ReviewRiskSeverity::HIGH, ReviewRiskSeverity::CRITICAL], true)) {
            return 'Manager follow-up required.';
        }

        return 'Reply publicly to address the complaint.';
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
