<?php

namespace App\Models;

use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewRiskCategory;
use App\Constants\ReviewRiskSeverity;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Services\Greplio\ReviewRiskTriageService;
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
        // Prefer saved triage
        $saved = $this->getSavedTriageAttribute();
        if ($saved !== null && isset($saved['secondary_signals'])) {
            return (array) $saved['secondary_signals'];
        }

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
    /**
     * Read saved triage with sanitization. Stale/old versions are treated as missing.
     * Rating-only reviews are force-corrected. Severity/action contradictions are repaired.
     */
    public function getSavedTriageAttribute(): ?array
    {
        $triage = $this->metadata['risk_alert_triage'] ?? null;

        if ($triage === null) {
            return null;
        }

        // Ignore stale versions
        $version = $triage['version'] ?? 'v0';
        if ($version !== ReviewRiskTriageService::TRIAGE_VERSION) {
            return null;
        }

        $review = $this->review;
        $text = $review === null ? '' : (string) $review->review_text;
        $isRatingOnly = $review !== null && blank($review->review_text);
        $textLength = mb_strlen(trim($text));
        $needsRepair = false;

        // Hard invariant: rating-only / empty reviews
        if ($isRatingOnly || $textLength < 10) {
            if (($triage['biggest_risk_label'] ?? '') !== 'Low rating') {
                $triage['biggest_risk_label'] = 'Low rating';
                $needsRepair = true;
            }
            if (($triage['severity'] ?? '') !== 'low') {
                $triage['severity'] = 'low';
                $needsRepair = true;
            }
            if (! str_contains($triage['recommended_next_step'] ?? '', 'Monitor')) {
                $triage['recommended_next_step'] = 'Monitor only; low urgency.';
                $needsRepair = true;
            }
            if (! str_contains($triage['why_this_alert_exists'] ?? '', 'Rating-only')) {
                $triage['why_this_alert_exists'] = 'Rating-only review without visible details.';
                $needsRepair = true;
            }
        }

        // Hard invariant: low-urgency action cannot have HIGH/CRITICAL severity
        $action = $triage['recommended_next_step'] ?? '';
        $severity = $triage['severity'] ?? '';
        $isLowUrgency = stripos($action, 'monitor') !== false ||
                        stripos($action, 'low urgency') !== false ||
                        stripos($action, 'dismiss') !== false;

        if ($isLowUrgency && in_array($severity, ['high', 'critical'], true)) {
            $triage['severity'] = 'medium';
            $needsRepair = true;
        }

        // Hard invariant: low-urgency action cannot have Reputation risk
        $risk = $triage['biggest_risk_label'] ?? '';
        if ($isLowUrgency && $risk === 'Reputation risk') {
            $triage['biggest_risk_label'] = 'Low urgency';
            $needsRepair = true;
        }

        // Hard invariant: Low urgency risk cannot have HIGH/CRITICAL severity
        if ($risk === 'Low urgency' && in_array($severity, ['high', 'critical'], true)) {
            $triage['severity'] = 'low';
            $needsRepair = true;
        }

        if ($needsRepair) {
            $triage['quality_flags'][] = 'sanitized_on_read';
        }

        return $triage;
    }

    public function getBiggestRiskAttribute(): string
    {
        // Prefer saved triage
        $saved = $this->getSavedTriageAttribute();
        if ($saved !== null && isset($saved['biggest_risk_label'])) {
            return (string) $saved['biggest_risk_label'];
        }

        $review = $this->review;
        $text = $review === null ? '' : Str::of((string) $review->review_text)->lower()->toString();
        $isRatingOnly = $review !== null && blank($review->review_text);
        $textLength = mb_strlen(trim((string) $review->review_text));

        // Hard invariant: rating-only / empty reviews are never above Low rating/Low urgency
        if ($isRatingOnly) {
            return 'Low rating';
        }

        // Very short text (<10 chars) is essentially rating-only
        if ($textLength < 10) {
            return 'Low rating';
        }
        $siblings = $this->getSiblingAlertsAttribute();
        $signals = $this->getRiskSignalsAttribute();

        // 1. Service recovery risk — scam, fraud, refund, payment disputes
        $svcKeywords = $this->matchesKeywords($text, ['scam', 'fraud', 'lawsuit', 'attorney', 'legal action',
            'false advertising', 'bait and switch', 'rip off', 'rip-off', 'ripoff', 'refund', 'overcharge',
            'overcharged', 'billing']);
        if ($svcKeywords !== []) {
            return 'Service recovery risk';
        }

        // 2. Event operations risk
        $eventKeywords = $this->matchesKeywords($text, ['reserv', 'overbook', 'overbooked',
            'cancelled', 'canceled', 'did not honor', "didn't honor", 'double booked',
            'waited', 'waiting', 'firework', 'admission']);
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

        // 4. Staff/service risk
        $staffKeywords = $this->matchesKeywords($text, ['staff', 'waiter', 'waitress',
            'bartender', 'rude', 'manager', 'hospitality', 'unprofessional',
            'employee']);
        if ($staffKeywords !== []) {
            return 'Staff/service risk';
        }

        // 5. Food/service risk
        $foodKeywords = $this->matchesKeywords($text, ['food', 'drink', 'kitchen', 'frozen',
            'greasy', 'meal', 'wings', 'dinner', 'lunch', 'breakfast']);
        if ($foodKeywords !== []) {
            return 'Food/service risk';
        }

        // 6. Reputation risk — only on specific viral/social/repeated-pattern keywords
        $repKeywords = $this->matchesKeywords($text, ['yolkis', 'cabrera', 'viral',
            'social', 'pile-on', 'social proof']);
        if ($repKeywords !== []) {
            return 'Reputation risk';
        }

        // 7. Escalation + Brand risk → Reputation risk (signal fallback)
        if (in_array('Escalation needed', $signals, true)
            && in_array('Brand risk', $signals, true)) {
            return 'Reputation risk';
        }

        // 8. Escalation needed → Staff/service risk or Low urgency
        if (in_array('Escalation needed', $signals, true)) {
            if ($textLength < 50) {
                return 'Low urgency';
            }

            return 'Staff/service risk';
        }

        // 9. Brand risk signal → Reputation risk (generic fallback)
        if (in_array('Brand risk', $signals, true)) {
            return 'Reputation risk';
        }

        // 10. Low rating
        if ($isRatingOnly || in_array('Low rating', $signals, true)) {
            return 'Low rating';
        }

        // 11. Keyword match
        if (in_array('Keyword match', $signals, true)) {
            return 'Keyword match';
        }

        // 12. Low urgency
        if ($textLength < 50) {
            return 'Low urgency';
        }

        return 'Low rating';
    }

    /**
     * Composite severity: the highest severity across all sibling alerts,
     * capped for rating-only and low-urgency contexts.
     */
    public function getCompositeSeverityAttribute(): string
    {
        // Prefer saved triage
        $saved = $this->getSavedTriageAttribute();
        if ($saved !== null && isset($saved['severity'])) {
            return (string) $saved['severity'];
        }

        $siblings = $this->getSiblingAlertsAttribute();
        $review = $this->review;
        $text = $review === null ? '' : Str::of((string) $review->review_text)->lower()->toString();
        $isRatingOnly = $review !== null && blank($review->review_text);
        $textLength = mb_strlen(trim((string) $review->review_text));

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

        // Cap severity for contexts that should never be HIGH/CRITICAL
        $hasSevereKeywords = $this->matchesKeywords($text, [
            'scam', 'fraud', 'lawsuit', 'attorney', 'legal action',
            'discrimination', 'racist', 'harassment', 'unsafe', 'dangerous',
            'injury', 'injured', 'sick', 'poisoning', 'police', 'health department',
            'refund', 'overcharge', 'overcharged',
        ]);

        // Rating-only → never above MEDIUM
        if ($isRatingOnly && $order[$max] > $order[ReviewRiskSeverity::MEDIUM]) {
            return ReviewRiskSeverity::MEDIUM;
        }

        // Very short mild text without severe keywords → cap at HIGH
        if ($textLength < 30 && ! $hasSevereKeywords && $order[$max] > $order[ReviewRiskSeverity::HIGH]) {
            return ReviewRiskSeverity::HIGH;
        }

        // Short text (30-80 chars) without severe keywords → cap at HIGH
        if ($textLength < 80 && ! $hasSevereKeywords && $order[$max] > $order[ReviewRiskSeverity::HIGH]) {
            return ReviewRiskSeverity::HIGH;
        }

        // Normal food/staff/service complaints without multi-signal → never critical
        $isFoodOrStaff = $this->matchesKeywords($text, [
            'food', 'drink', 'kitchen', 'meal', 'dinner', 'lunch', 'breakfast',
            'staff', 'waiter', 'waitress', 'bartender', 'rude', 'service',
            'slow', 'poor', 'disappointed',
        ]) !== [];
        $hasEscalationSignal = $this->matchesKeywords($text, [
            'scam', 'fraud', 'lawsuit', 'attorney', 'legal',
            'discrimination', 'racist', 'harassment', 'unsafe', 'dangerous',
            'injury', 'injured', 'sick', 'poisoning', 'police',
            'refund', 'overcharge', 'overcharged', 'billing',
            'reservation', 'overbook', 'cancelled', 'did not honor',
            'viral', 'yolkis', 'cabrera', 'social', 'pile-on',
        ]) !== [];

        if ($isFoodOrStaff && ! $hasEscalationSignal && $order[$max] > $order[ReviewRiskSeverity::HIGH]) {
            return ReviewRiskSeverity::HIGH;
        }

        return $max;
    }

    /**
     * Compute a specific recommended next step from the review text and risk signals.
     * Produces concise, action-oriented phrases suitable for a manager triage inbox.
     * Invariant: HIGH/CRITICAL severity never returns dismiss/monitor/low-urgency.
     */
    public function getRecommendedNextStepAttribute(): string
    {
        // Prefer saved triage
        $saved = $this->getSavedTriageAttribute();
        if ($saved !== null && isset($saved['recommended_next_step'])) {
            return (string) $saved['recommended_next_step'];
        }

        $review = $this->review;
        $text = $review === null ? '' : Str::of((string) $review->review_text)->lower()->toString();
        $isRatingOnly = $review !== null && blank($review->review_text);
        $severity = $this->getCompositeSeverityAttribute();
        $siblings = $this->getSiblingAlertsAttribute();
        $textLength = mb_strlen($text);

        // Guard: HIGH/CRITICAL severity must never get dismiss/monitor
        $isHighSeverity = in_array($severity, [ReviewRiskSeverity::HIGH, ReviewRiskSeverity::CRITICAL], true);

        // Rating-only → low urgency only, but never contradict high severity
        if ($isRatingOnly) {
            if ($isHighSeverity) {
                return 'Reply publicly to acknowledge the review.';
            }

            return 'Monitor only; low urgency.';
        }

        // Incident patterns — specific event name
        $hasIncident = $siblings->contains(fn ($a) => ($a->metadata['source'] ?? '') === 'incident_pattern');
        if ($hasIncident) {
            $incident = $siblings->first(fn ($a) => ($a->metadata['source'] ?? '') === 'incident_pattern');
            $label = $incident->metadata['incident_label'] ?? 'this incident';

            return "Review {$label} event operations.";
        }

        // Service recovery — scam, fraud, payment
        $svcKeywords = $this->matchesKeywords($text, ['scam', 'fraud', 'lawsuit', 'attorney', 'legal action',
            'false advertising', 'bait and switch', 'rip off', 'rip-off', 'ripoff']);
        $paymentKeywords = $this->matchesKeywords($text, ['refund', 'overcharge', 'overcharged', 'billing']);

        if ($svcKeywords !== [] || $paymentKeywords !== []) {
            return 'Check refund or service recovery options.';
        }

        // Safety / compliance
        $safetyKeywords = $this->matchesKeywords($text, ['unsafe', 'dangerous', 'injury', 'injured',
            'sick', 'poisoning', 'discrimination', 'racist', 'harassment', 'police', 'health department']);
        if ($safetyKeywords !== []) {
            return 'Compliance review: safety or policy concern.';
        }

        // Event operations
        $eventKeywords = $this->matchesKeywords($text, ['reserv', 'overbook', 'overbooked',
            'cancelled', 'canceled', 'did not honor', "didn't honor", 'double booked',
            'waited', 'waiting']);
        if ($eventKeywords !== []) {
            return 'Review reservation handling before replying.';
        }

        // Unanswered negative with staff/service text
        if (Str::contains($text, 'staff') || Str::contains($text, 'rude') ||
            Str::contains($text, 'waiter') || Str::contains($text, 'waitress') ||
            Str::contains($text, 'bartender') ||
            Str::contains($text, 'hospitality') || Str::contains($text, 'unprofessional') ||
            Str::contains($text, 'employee')) {
            return 'Manager should review staff/service complaint.';
        }

        // Reputation risk — Yolkis/social/viral (before severity fallbacks)
        if (Str::contains($text, 'yolkis') || Str::contains($text, 'viral') ||
            Str::contains($text, 'social') || Str::contains($text, 'pile-on') ||
            Str::contains($text, 'cabrera') || Str::contains($text, 'social proof')) {
            return 'Watch the repeated Yolkis/social complaint pattern before replying.';
        }

        // Food/drink complaint (before severity fallbacks)
        if (Str::contains($text, 'food') || Str::contains($text, 'drink') ||
            Str::contains($text, 'kitchen') || Str::contains($text, 'meal') ||
            Str::contains($text, 'dinner') || Str::contains($text, 'lunch') ||
            Str::contains($text, 'breakfast')) {
            return 'Review the food or drink complaint, then reply publicly.';
        }

        // Medium severity — reply with specifics
        if ($severity === ReviewRiskSeverity::MEDIUM && $textLength >= 50) {
            if (Str::contains($text, 'food') || Str::contains($text, 'meal') ||
                Str::contains($text, 'dinner') || Str::contains($text, 'lunch') ||
                Str::contains($text, 'breakfast')) {
                return 'Reply publicly and acknowledge the food complaint.';
            }
            if (Str::contains($text, 'service')) {
                return 'Reply publicly and acknowledge the service complaint.';
            }

            return 'Reply publicly to address the complaint.';
        }

        // Low severity with text
        if ($severity === ReviewRiskSeverity::LOW && $textLength >= 30) {
            return 'Reply publicly to address the complaint.';
        }

        // Low severity, short text
        if ($severity === ReviewRiskSeverity::LOW) {
            return 'Monitor only; low urgency.';
        }

        // High/Critical severity — specific action based on text content
        if ($isHighSeverity) {
            if (Str::contains($text, 'food') || Str::contains($text, 'drink') ||
                Str::contains($text, 'meal') || Str::contains($text, 'kitchen') ||
                Str::contains($text, 'quality') || Str::contains($text, 'taste') ||
                Str::contains($text, 'cold') || Str::contains($text, 'mediocre')) {
                return 'Review the food or drink complaint, then reply publicly.';
            }
            if (Str::contains($text, 'staff') || Str::contains($text, 'rude') ||
                Str::contains($text, 'waiter') || Str::contains($text, 'waitress') ||
                Str::contains($text, 'bartender')) {
                return 'Manager should review the staff/service complaint before replying.';
            }
            if (Str::contains($text, 'yolkis') || Str::contains($text, 'viral') ||
                Str::contains($text, 'social') || Str::contains($text, 'pile-on') ||
                Str::contains($text, 'cabrera')) {
                return 'Watch the repeated Yolkis/social complaint pattern before replying.';
            }
            if (Str::contains($text, 'reservation') || Str::contains($text, 'wait') ||
                Str::contains($text, 'table') || Str::contains($text, 'overbook') ||
                Str::contains($text, 'event') || Str::contains($text, 'firework') ||
                Str::contains($text, 'crowd') || Str::contains($text, 'line') ||
                Str::contains($text, 'hour')) {
                return 'Review reservation or event handling before replying.';
            }
            if (Str::contains($text, 'scam') || Str::contains($text, 'fraud') ||
                Str::contains($text, 'refund') || Str::contains($text, 'payment') ||
                Str::contains($text, 'paid') || Str::contains($text, 'charged') ||
                Str::contains($text, 'advertising') || Str::contains($text, 'price')) {
                return 'Check refund or service recovery options before replying.';
            }

            return 'Reply publicly and acknowledge the service complaint.';
        }

        return 'Reply publicly to address the complaint.';
    }

    /**
     * Short evidence explanation for why this alert exists.
     */
    public function getEvidenceAttribute(): string
    {
        // Prefer saved triage
        $saved = $this->getSavedTriageAttribute();
        if ($saved !== null && isset($saved['why_this_alert_exists'])) {
            return (string) $saved['why_this_alert_exists'];
        }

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
     * Urgency — how quickly a manager should act.
     */
    public function getUrgencyAttribute(): string
    {
        $saved = $this->getSavedTriageAttribute();

        return $saved['urgency'] ?? 'unknown';
    }

    /**
     * Confidence — how reliable the risk classification is.
     */
    public function getConfidenceAttribute(): string
    {
        $saved = $this->getSavedTriageAttribute();

        return $saved['confidence'] ?? 'unknown';
    }

    /**
     * Incident cluster name from triage metadata.
     */
    public function getIncidentClusterNameAttribute(): ?string
    {
        $saved = $this->getSavedTriageAttribute();

        return $saved['incident_cluster']['name'] ?? null;
    }

    /**
     * Manager playbook data from triage metadata.
     *
     * @return array<string, mixed>|null
     */
    public function getManagerPlaybookAttribute(): ?array
    {
        $saved = $this->getSavedTriageAttribute();

        return $saved['manager_playbook'] ?? null;
    }

    // ─── Owner-facing enriched accessors ──────────────────────────────

    /**
     * Concise manager summary — what happened.
     */
    public function getManagerSummaryAttribute(): string
    {
        $saved = $this->getSavedTriageAttribute();
        $playbook = $saved['manager_playbook'] ?? null;

        if (is_array($playbook) && filled($playbook['what_happened'] ?? null)) {
            return (string) $playbook['what_happened'];
        }

        $review = $this->review;
        $text = $review === null ? '' : (string) $review->review_text;

        if (blank($text)) {
            return __('Rating-only review.');
        }

        return Str::limit(Str::squish($text), 160);
    }

    /**
     * Why this matters for the business.
     */
    public function getBusinessImpactAttribute(): string
    {
        $saved = $this->getSavedTriageAttribute();
        $playbook = $saved['manager_playbook'] ?? null;

        if (is_array($playbook) && filled($playbook['why_it_matters'] ?? null)) {
            return (string) $playbook['why_it_matters'];
        }

        return (string) ($saved['why_this_alert_exists'] ?? $this->getEvidenceAttribute());
    }

    /**
     * Recommended owner action as a short label.
     */
    public function getOwnerActionLabelAttribute(): string
    {
        $saved = $this->getSavedTriageAttribute();
        $playbook = $saved['manager_playbook'] ?? null;
        $action = $playbook['recommended_owner_action'] ?? null;

        if ($action === null) {
            return $this->getRecommendedNextStepAttribute();
        }

        return match ($action) {
            'legal_or_compliance_review' => __('Legal/compliance review'),
            'escalate_to_hq' => __('Escalate to HQ'),
            'investigate_with_manager' => __('Investigate with manager'),
            'gather_staff_context' => __('Gather staff context'),
            'monitor_only' => __('Monitor only'),
            'public_reply_recommended' => __('Public reply recommended'),
            // Keep AI-specific action text as-is when not a known enum
            default => $action,
        };
    }

    /**
     * Internal next steps as a normalized array.
     *
     * @return array<int, string>
     */
    public function getInternalNextStepsAttribute(): array
    {
        $saved = $this->getSavedTriageAttribute();
        $playbook = $saved['manager_playbook'] ?? null;
        $steps = $playbook['immediate_next_steps'] ?? null;

        if (is_array($steps)) {
            return $steps;
        }

        return [$this->getRecommendedNextStepAttribute()];
    }

    /**
     * Evidence to collect as a normalized array.
     *
     * @return array<int, string>
     */
    public function getEvidenceToCollectAttribute(): array
    {
        $saved = $this->getSavedTriageAttribute();
        $playbook = $saved['manager_playbook'] ?? null;
        $evidence = $playbook['evidence_to_collect'] ?? null;

        return is_array($evidence) ? $evidence : [];
    }

    /**
     * Public reply guidance — what to say publicly.
     */
    public function getPublicReplyGuidanceAttribute(): string
    {
        $saved = $this->getSavedTriageAttribute();
        $playbook = $saved['manager_playbook'] ?? null;

        if (is_array($playbook) && filled($playbook['public_reply_guidance'] ?? null)) {
            return (string) $playbook['public_reply_guidance'];
        }

        return $this->getRecommendedNextStepAttribute();
    }

    /**
     * What NOT to do — guard rails.
     *
     * @return array<int, string>
     */
    public function getAvoidDoingAttribute(): array
    {
        $saved = $this->getSavedTriageAttribute();
        $playbook = $saved['manager_playbook'] ?? null;
        $avoid = $playbook['do_not_do'] ?? null;

        return is_array($avoid) ? $avoid : [];
    }

    /**
     * Due / SLA label.
     */
    public function getDueLabelAttribute(): string
    {
        $saved = $this->getSavedTriageAttribute();
        $playbook = $saved['manager_playbook'] ?? null;

        if (is_array($playbook) && filled($playbook['sla'] ?? null)) {
            return (string) $playbook['sla'];
        }

        return $this->getUrgencyAttribute();
    }

    /**
     * Suggested team/person to handle this.
     */
    public function getAssignedTeamLabelAttribute(): string
    {
        $saved = $this->getSavedTriageAttribute();
        $playbook = $saved['manager_playbook'] ?? null;

        if (is_array($playbook) && filled($playbook['assigned_team_hint'] ?? null)) {
            return (string) $playbook['assigned_team_hint'];
        }

        // Infer from risk type
        $risk = $this->getBiggestRiskAttribute();
        $review = $this->review;
        $text = $review === null ? '' : Str::lower((string) $review->review_text);

        if (Str::contains($text, 'reservation') || Str::contains($text, 'event') || Str::contains($text, 'book') || $risk === 'Event operations risk') {
            return __('Operations / Events');
        }
        if (Str::contains($text, 'staff') || Str::contains($text, 'waiter') || Str::contains($text, 'rude') || $risk === 'Staff/service risk') {
            return __('Manager / Front of house');
        }
        if (Str::contains($text, 'food') || Str::contains($text, 'drink') || Str::contains($text, 'kitchen') || $risk === 'Food/service risk') {
            return __('Kitchen / Bar');
        }
        if ($risk === 'Reputation risk' || Str::contains($text, 'viral') || Str::contains($text, 'yolkis') || Str::contains($text, 'social')) {
            return __('General manager / Marketing');
        }
        if ($risk === 'Service recovery risk') {
            return __('General Manager');
        }
        if ($risk === 'Low rating' || $risk === 'Low urgency') {
            return __('Owner / Review manager');
        }

        return __('General Manager');
    }

    /**
     * Triage quality — where the guidance came from.
     */
    public function getTriageQualityLabelAttribute(): string
    {
        $saved = $this->getSavedTriageAttribute();
        $source = $saved['source'] ?? 'deterministic';
        $providerSucceeded = (bool) ($saved['provider_succeeded'] ?? false);
        $fallbackUsed = (bool) ($saved['fallback_used'] ?? false);

        if ($source === 'ai' && $providerSucceeded) {
            return __('AI guidance');
        }
        if ($fallbackUsed) {
            return __('Fallback guidance');
        }

        return __('Rule-based guidance');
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

    public function getCopyReplyLabelAttribute(): string
    {
        if ($this->review === null) {
            return __('Copy reply guidance');
        }

        return ReviewResource::hasSuggestedReply($this->review)
            ? __('Copy suggested reply')
            : __('Copy reply guidance');
    }

    public function getCopyReplyTextAttribute(): string
    {
        if ($this->review === null) {
            return $this->getPublicReplyGuidanceAttribute();
        }

        $draftText = ReviewResource::suggestedReplyText($this->review);

        return $draftText !== '-'
            ? $draftText
            : $this->getPublicReplyGuidanceAttribute();
    }

    public function getSuggestedReplyDisplayAttribute(): string
    {
        if ($this->review === null) {
            return $this->getPublicReplyGuidanceAttribute();
        }

        return ReviewResource::suggestedReplyText($this->review);
    }

    public function getHasSuggestedReplyAttribute(): bool
    {
        if ($this->review === null) {
            return false;
        }

        return ReviewResource::hasSuggestedReply($this->review);
    }

    public function getCopyActionPlanTextAttribute(): string
    {
        $lines = [];
        $lines[] = 'What happened: '.$this->getManagerSummaryAttribute();
        $lines[] = '';
        $lines[] = 'Why it matters: '.$this->getBusinessImpactAttribute();
        $lines[] = '';
        $lines[] = 'Owner action: '.$this->getOwnerActionLabelAttribute();
        $lines[] = '';

        $steps = $this->getInternalNextStepsAttribute();
        if ($steps !== []) {
            $lines[] = 'Immediate next steps:';
            foreach ($steps as $s) {
                $lines[] = '- '.$s;
            }
            $lines[] = '';
        }

        $evidence = $this->getEvidenceToCollectAttribute();
        if ($evidence !== []) {
            $lines[] = 'Evidence to collect:';
            foreach ($evidence as $e) {
                $lines[] = '- '.$e;
            }
            $lines[] = '';
        }

        $avoid = $this->getAvoidDoingAttribute();
        if ($avoid !== []) {
            $lines[] = 'Do not do:';
            foreach ($avoid as $a) {
                $lines[] = '- '.$a;
            }
        }

        return implode('
', $lines);
    }
}
