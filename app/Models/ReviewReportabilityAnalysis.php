<?php

namespace App\Models;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewReportStatus;
use App\Constants\ReviewReportSuccessChance;
use Database\Factories\ReviewReportabilityAnalysisFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReviewReportabilityAnalysis extends Model
{
    /** @use HasFactory<ReviewReportabilityAnalysisFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'review_id',
        'review_analysis_result_id',
        'analysis_version',
        'policy_source_version',
        'rating',
        'status',
        'recommended_policy_category',
        'confidence_score',
        'confidence_level',
        'evidence_snippets',
        'matched_signals',
        'missing_evidence',
        'recommended_google_reason',
        'suggested_report_note',
        'suggested_public_response',
        'owner_action_checklist',
        'disclaimer',
        'report_url',
        'original_review_url_present',
        'manually_reported_at',
        'manually_reported_by',
        'report_status',
        'metadata',
    ];

    protected $attributes = [
        'analysis_version' => 'v1',
        'status' => ReviewReportabilityStatus::NOT_CHECKED,
        'confidence_score' => 0,
        'original_review_url_present' => false,
        'report_status' => ReviewReportStatus::NOT_REPORTED,
    ];

    public const FALLBACK_EVIDENCE = 'No clear Google policy evidence found.';

    public const REPORT_NOTE_FINAL_DECISION = 'Google makes the final removal decision.';

    public const REPORT_NOTE_LOW_CONFIDENCE_CAVEAT = 'This is a low-confidence report candidate because the review also appears to describe a customer experience. Google may decline removal.';

    private const INTERNAL_EVIDENCE_VALUES = [
        'repeated_generic_text',
        'suspected_spam',
        'service',
        'wait_time',
        'staff',
        'fake_engagement_or_spam',
        'dangerous_or_illegal_content',
        'rating_manipulation',
        'misrepresentation',
        'conflict_of_interest',
        'off_topic',
        'legal_or_defamation_review_needed',
        'not_reportable_negative_experience',
    ];

    private const STOP_WORDS = [
        'a', 'an', 'the', 'and', 'or', 'but', 'in', 'on', 'at', 'to', 'for',
        'of', 'with', 'from', 'by', 'as', 'is', 'are', 'was', 'were', 'be',
        'been', 'being', 'have', 'has', 'had', 'do', 'does', 'did', 'will',
        'would', 'could', 'should', 'may', 'might', 'can', 'shall', 'you',
        'your', 'yours', 'we', 'our', 'ours', 'they', 'them', 'their', 'it',
        'its', 'he', 'she', 'him', 'her', 'his', 'hers', 'me', 'my', 'mine',
        'us', 'i', 'not', 'no', 'so', 'if', 'than', 'then', 'also', 'very',
        'just', 'now', 'here', 'there', 'when', 'where', 'how', 'all', 'this',
        'that', 'these', 'those', 'am', 'too', 'up', 'down', 'out', 'off',
        'over', 'about', 'into', 'some', 'any', 'each', 'every',
    ];

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'confidence_score' => 'integer',
            'evidence_snippets' => 'array',
            'matched_signals' => 'array',
            'missing_evidence' => 'array',
            'owner_action_checklist' => 'array',
            'original_review_url_present' => 'boolean',
            'manually_reported_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ReviewReportabilityAnalysis $analysis) {
            if ($analysis->review_id !== null) {
                $review = Review::query()->find($analysis->review_id);

                if ($review !== null) {
                    $analysis->tenant_id = $review->tenant_id;
                    $analysis->location_id = $review->location_id;
                    $analysis->rating = (int) $review->rating;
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

    public function reviewAnalysisResult(): BelongsTo
    {
        return $this->belongsTo(ReviewAnalysisResult::class, 'review_analysis_result_id');
    }

    public function manuallyReportedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manually_reported_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(ReviewReportabilityEvent::class);
    }

    public function validGoogleReportCategory(): ?string
    {
        return GoogleReviewReportCategory::validValue($this->recommended_policy_category);
    }

    public function googleReportCategoryLabel(): string
    {
        return GoogleReviewReportCategory::label($this->validGoogleReportCategory());
    }

    public function googleReportCategoryDescription(): string
    {
        return GoogleReviewReportCategory::description($this->validGoogleReportCategory());
    }

    public function reportSuccessChance(): string
    {
        $gateRejected = (bool) ($this->metadata['category_gate_rejected'] ?? false);
        $gatePassed = (bool) ($this->metadata['category_gate_passed'] ?? false);

        // Gate-rejected with low score: force VERY_LOW regardless of stored chance
        if ($gateRejected && ! $gatePassed) {
            $storedScore = $this->metadata['report_chance_score'] ?? null;
            if (is_int($storedScore) && $storedScore <= 15) {
                return ReviewReportSuccessChance::VERY_LOW;
            }
        }

        $storedChance = $this->metadata['report_success_chance'] ?? null;

        if (is_string($storedChance) && array_key_exists($storedChance, ReviewReportSuccessChance::options())) {
            return $storedChance;
        }

        $hasCategory = $this->validGoogleReportCategory() !== null;
        $hasEvidence = $this->firstCustomerEvidenceSnippet() !== self::FALLBACK_EVIDENCE;
        $hasReportNote = filled($this->suggested_report_note);

        if (! $hasCategory || ! $gatePassed || ! $hasEvidence || ! $hasReportNote) {
            if ($gateRejected && ! $gatePassed) {
                return ReviewReportSuccessChance::LOW;
            }

            return ReviewReportSuccessChance::VERY_LOW;
        }

        return match ($this->status) {
            ReviewReportabilityStatus::LIKELY_REPORTABLE => ReviewReportSuccessChance::HIGH,
            ReviewReportabilityStatus::POSSIBLY_REPORTABLE, ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW => ReviewReportSuccessChance::MEDIUM,
            default => ReviewReportSuccessChance::LOW,
        };
    }

    public function reportSuccessChanceLabel(): string
    {
        return ReviewReportSuccessChance::customerLabel($this->reportSuccessChance());
    }

    /**
     * Customer-facing label — never returns None.
     */
    public function reportChanceLabel(): string
    {
        return ReviewReportSuccessChance::customerLabel($this->reportSuccessChance());
    }

    /**
     * Customer-facing score (1–100).
     */
    public function reportChanceScore(): int
    {
        $stored = $this->metadata['report_chance_score'] ?? null;

        if (is_int($stored) && $stored >= 1 && $stored <= 100) {
            return $stored;
        }

        return ReviewReportSuccessChance::customerScore(
            $this->reportSuccessChance(),
            $this->confidence_score
        );
    }

    /**
     * Customer-facing recommendation.
     */
    public function reportRecommendation(): string
    {
        $queue = $this->visibleQueue();
        $chance = $this->reportSuccessChance();

        // When queue says unlikely, override the recommendation wording
        if ($queue === 'unlikely' && $chance === ReviewReportSuccessChance::LOW) {
            $score = $this->reportChanceScore();
            if ($score <= 15) {
                return 'Unlikely — public reply recommended';
            }
        }

        return ReviewReportSuccessChance::customerRecommendation($chance);
    }

    /**
     * Which queue/tab this analysis falls into for customer display.
     * Returns 'best_candidates', 'possible', 'unlikely', or 'manual'.
     */
    public function visibleQueue(): string
    {
        if ($this->manually_reported_at !== null || $this->report_status === ReviewReportStatus::REPORTED_MANUALLY) {
            return 'reported_manually';
        }

        if (in_array($this->report_status, [ReviewReportStatus::REMOVED, ReviewReportStatus::NO_ACTION], true)) {
            return 'resolved_dismissed';
        }

        // Gate-rejected: the AI suggestion was explicitly rejected — not a real candidate
        if ((bool) ($this->metadata['category_gate_rejected'] ?? false)) {
            return 'unlikely';
        }

        $chance = $this->reportSuccessChance();

        if (in_array($chance, [ReviewReportSuccessChance::HIGH, ReviewReportSuccessChance::MEDIUM], true)) {
            return 'best_candidates';
        }

        if ($chance === ReviewReportSuccessChance::LOW) {
            return 'possible';
        }

        return 'unlikely';
    }

    /**
     * Whether this analysis should appear in the default (first) tab.
     */
    public function shouldShowInDefaultQueue(): bool
    {
        // Exclude reviews rated above the reportability threshold
        $threshold = $this->metadata['reportability_rating_threshold'] ?? 3;
        if ((int) $this->rating > $threshold) {
            return false;
        }

        return in_array($this->visibleQueue(), ['best_candidates', 'possible', 'unlikely'], true);
    }

    /**
     * One-line evidence summary for export/audit.
     */
    public function evidenceSummary(): string
    {
        $snippet = $this->firstCustomerEvidenceSnippet();

        if ($snippet === self::FALLBACK_EVIDENCE) {
            return $this->inferredEvidenceSummary();
        }

        return str($snippet)->limit(120)->toString();
    }

    /**
     * Best-fit suggested Google report category to inspect, even when not confirmed.
     */
    public function suggestedReportCategory(): ?string  // kept for backward compat
    {
        return $this->bestMatchingGoogleCategory();
    }

    /**
     * Always returns one of the 7 exact Google report categories.
     * Never returns null — falls back to 'not_helpful'.
     */
    public function bestMatchingGoogleCategory(): string
    {
        if ($this->validGoogleReportCategory() !== null && (bool) ($this->metadata['category_gate_passed'] ?? false)) {
            return $this->validGoogleReportCategory();
        }

        $rejected = $this->metadata['rejected_category'] ?? null;
        if (is_string($rejected) && $rejected !== '') {
            // Gate-rejected low quality and personal info: let stored best match or fallback heuristic decide
            if ($rejected !== GoogleReviewReportCategory::LOW_QUALITY_INFORMATION
                && $rejected !== GoogleReviewReportCategory::PERSONAL_INFORMATION
            ) {
                return $rejected;
            }
        }

        // Use stored best match from analysis if available
        $stored = $this->metadata['best_matching_google_category'] ?? null;
        if (is_string($stored) && GoogleReviewReportCategory::isValid($stored)) {
            return $stored;
        }

        // Fallback heuristic based on review text
        $text = str((string) ($this->review?->review_text ?: ''))->lower()->toString();

        return $this->inferBestCategory($text);
    }

    /**
     * Match strength: 'strong', 'moderate', 'weak', 'very_weak'.
     */
    public function categoryMatchStrength(): string
    {
        $stored = $this->metadata['category_match_strength'] ?? null;
        if (is_string($stored) && in_array($stored, ['strong', 'moderate', 'weak', 'very_weak'], true)) {
            return $stored;
        }

        $confirmed = $this->validGoogleReportCategory() !== null && (bool) ($this->metadata['category_gate_passed'] ?? false);
        $gateRejected = (bool) ($this->metadata['category_gate_rejected'] ?? false);

        if ($confirmed) {
            return 'strong';
        }

        if ($gateRejected) {
            return 'weak';
        }

        return 'very_weak';
    }

    private function inferBestCategory(string $text): string
    {
        if ($text === '') {
            return GoogleReviewReportCategory::NOT_HELPFUL;
        }

        // Personal information
        if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text) === 1
            || preg_match('/(?:\+?\d[\s().-]*){10,}/', $text) === 1
            || preg_match('/\b\d{13,19}\b/', $text) === 1) {
            return GoogleReviewReportCategory::PERSONAL_INFORMATION;
        }

        // Profanity
        if (preg_match('/\b(?:fuck|shit|bitch|asshole|cunt|motherfucker|porn|sexually explicit|nude|dick|bastard)\b/i', $text) === 1) {
            return GoogleReviewReportCategory::PROFANITY;
        }

        // Harmful
        if (preg_match('/\b(?:kill yourself|how to make a bomb|graphic violence|burn down|hurt yourself|dangerous drug|illegal drug)\b/i', $text) === 1) {
            return GoogleReviewReportCategory::HARMFUL;
        }

        // Bullying or harassment (personal attack on identifiable person)
        if (preg_match('/\b(?:idiot|moron|loser|worthless|disgusting|stupid|should be fired)\b.{0,50}\b(?:manager|owner|employee|staff|waiter|waitress|doorman)\b|\b(?:manager|owner|employee|staff|waiter|waitress|doorman)\b.{0,50}\b(?:idiot|moron|loser|worthless|disgusting|stupid|should be fired)\b/i', $text) === 1) {
            return GoogleReviewReportCategory::BULLYING_OR_HARASSMENT;
        }

        // Discrimination or hate speech
        if (preg_match('/\b(?:go back to your country|race|racist|ethnicity|gay slur|transphobic|homophobic|xenophobic)\b.{0,80}\b(?:hate|inferior|disgusting|not welcome)\b|\b(?:hate|inferior|disgusting|not welcome)\b.{0,80}\b(?:race|racist|ethnicity|gay|trans|religion)\b/i', $text) === 1) {
            return GoogleReviewReportCategory::DISCRIMINATION_OR_HATE_SPEECH;
        }

        // Low quality information (off-topic, ads, gibberish, repetitive)
        if (preg_match('/\b(?:visit my website|promo code|discount code|buy now|advertisement|unrelated rant|wrong business|wrong location)\b/i', $text) === 1
            || (preg_match('/\b(?:asdf|qwerty|gibberish)\b/i', $text) === 1)
            || $this->looksRepeated($text)) {
            // Do not classify genuine customer experience reviews as low-quality.
            // Only skip low-quality when the text looks like a real experience (>= 3 distinct
            // meaningful words), not pure repetition spam.
            $distinctMeaningful = count(array_unique(str_word_count($text, 1)));
            if (! ($this->containsServiceComplaint($text) || $this->containsReservationDispute($text))
                || $distinctMeaningful < 3) {
                return GoogleReviewReportCategory::LOW_QUALITY_INFORMATION;
            }
        }

        // Default: Not helpful (covers rating-only, vague, service/food complaints, normal disputes)
        return GoogleReviewReportCategory::NOT_HELPFUL;
    }

    private function looksRepeated(string $text): bool
    {
        $words = str_word_count($text, 1);

        $meaningful = array_filter($words, function (string $word): bool {
            return ! in_array(strtolower($word), self::STOP_WORDS, true) && strlen($word) > 1;
        });

        if (count($meaningful) < 4) {
            return false;
        }

        // For short texts (< 12 meaningful words), use original simple threshold:
        // any non-stop word appearing 4+ times is suspicious.
        if (count($meaningful) < 12) {
            return max(array_count_values($meaningful)) >= 4;
        }

        // For longer texts, check for consecutive repetition of the same word
        // to avoid false positives from natural word frequency in detailed reviews.
        $consecutive = 1;
        $maxConsecutive = 1;
        $prev = null;
        foreach ($words as $word) {
            $low = strtolower($word);
            if (in_array($low, self::STOP_WORDS, true) || strlen($word) <= 1) {
                $prev = null;

                continue;
            }
            if ($low === $prev) {
                $consecutive++;
                $maxConsecutive = max($maxConsecutive, $consecutive);
            } else {
                $consecutive = 1;
            }
            $prev = $low;
        }

        return $maxConsecutive >= 4;
    }

    /**
     * Customer-facing suggested category label.
     */
    public function suggestedReportCategoryLabel(): string  // kept for backward compat
    {
        return $this->bestMatchingGoogleCategoryLabel();
    }

    /**
     * Customer-facing best matching Google category label — always one of the 7.
     */
    public function bestMatchingGoogleCategoryLabel(): string
    {
        return GoogleReviewReportCategory::label($this->bestMatchingGoogleCategory());
    }

    /**
     * Customer-facing match strength label.
     */
    public function categoryMatchStrengthLabel(): string
    {
        return match ($this->categoryMatchStrength()) {
            'strong' => __('Strong'),
            'moderate' => __('Moderate'),
            'weak' => __('Weak'),
            'very_weak' => __('Very weak'),
            default => __('Very weak'),
        };
    }

    /**
     * Match strength badge color.
     */
    public function categoryMatchStrengthColor(): string
    {
        return match ($this->categoryMatchStrength()) {
            'strong' => 'success',
            'moderate' => 'warning',
            'weak' => 'gray',
            'very_weak' => 'gray',
            default => 'gray',
        };
    }

    /**
     * Suggested category confidence: 'confirmed', 'weak', or null.
     */
    public function suggestedReportCategoryConfidence(): ?string
    {
        return $this->categoryMatchStrength();
    }

    /**
     * Confirmed (gate-passed) Google report category label, or null.
     */
    public function confirmedGoogleReportCategoryLabel(): ?string
    {
        if ($this->categoryMatchStrength() === 'strong') {
            return GoogleReviewReportCategory::label($this->bestMatchingGoogleCategory());
        }

        return null;
    }

    private function inferredEvidenceSummary(): string
    {
        $text = str((string) ($this->review?->review_text ?: ''))->lower()->toString();

        if ($text === '') {
            return __('Rating-only review; no visible text showing a Google policy violation.');
        }

        if ($this->containsServiceComplaint($text)) {
            return __('Mostly a customer experience complaint about food/service. Google usually does not remove reviews only because the business disputes the experience.');
        }

        if ($this->containsReservationDispute($text)) {
            return __('Mostly a reservation or wait-time dispute. Inspect only if the review contains false, off-topic, abusive, or private information.');
        }

        $isDispute = (bool) ($this->metadata['category_gate_rejected'] ?? false)
            && in_array($this->metadata['rejected_category'] ?? null, ['bullying_or_harassment', 'discrimination_or_hate_speech', 'harmful'], true);

        if ($isDispute || ($this->metadata['reportability_guardrail_reason'] ?? '') === 'Serious allegation, but no clear Google report category.') {
            return __('Serious allegation, but the visible text does not clearly match a Google report category. Inspect before reporting.');
        }

        if ((int) $this->rating >= 4) {
            return __('Positive or mostly positive review. Reporting is usually not appropriate unless hidden policy-violating content is present.');
        }

        return __('No clear Google policy evidence found. Inspect before reporting or consider a public reply.');
    }

    private function containsServiceComplaint(string $text): bool
    {
        return (bool) preg_match('/\b(?:food|service|staff|waiter|waitress|manager|rude|cold|slow|disorganized|dirty|terrible|awful|worst)\b/i', $text);
    }

    private function containsReservationDispute(string $text): bool
    {
        return (bool) preg_match('/\b(?:reservation|booking|wait|line|queue|overbook|ticket|event access)\b/i', $text);
    }

    /**
     * Policy source label for export/audit.
     */
    public function policySource(): string
    {
        return (string) ($this->metadata['policy_source_status'] ?? 'unknown');
    }

    /**
     * Policy cache status for export/audit.
     */
    public function policyCacheStatus(): string
    {
        $status = (string) ($this->metadata['policy_source_status'] ?? 'unknown');

        return $status === 'static_fallback' ? 'Fallback pack' : 'Live cached';
    }

    public function reportChanceGuardrail(): string
    {
        $chance = $this->reportSuccessChance();

        return match ($chance) {
            ReviewReportSuccessChance::HIGH, ReviewReportSuccessChance::MEDIUM => __('Google still makes the final decision.'),
            ReviewReportSuccessChance::LOW, ReviewReportSuccessChance::VERY_LOW => __('Google may decline removal because this review also appears to describe a customer experience.'),
            default => __('No clear Google report path was found.'),
        };
    }

    public function augmentedReportNote(): ?string
    {
        if (! filled($this->suggested_report_note)) {
            return null;
        }

        $chance = $this->reportSuccessChance();

        if ($chance === ReviewReportSuccessChance::NONE) {
            return null;
        }

        $note = (string) $this->suggested_report_note;

        if (! str_ends_with($note, self::REPORT_NOTE_FINAL_DECISION)) {
            $note .= ' '.self::REPORT_NOTE_FINAL_DECISION;
        }

        if ($chance === ReviewReportSuccessChance::VERY_LOW && ! str_contains($note, self::REPORT_NOTE_LOW_CONFIDENCE_CAVEAT)) {
            $note .= ' '.self::REPORT_NOTE_LOW_CONFIDENCE_CAVEAT;
        }

        return $note;
    }

    public function canCopyReportNote(): bool
    {
        return filled($this->suggested_report_note)
            && $this->validGoogleReportCategory() !== null
            && (bool) ($this->metadata['category_gate_passed'] ?? false)
            && in_array($this->status, [
                ReviewReportabilityStatus::LIKELY_REPORTABLE,
                ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
            ], true);
    }

    /**
     * @return array<int, string>
     */
    public function customerEvidenceSnippets(): array
    {
        $snippets = collect($this->evidence_snippets ?? [])
            ->filter(fn (mixed $snippet): bool => is_scalar($snippet) && filled((string) $snippet))
            ->map(fn (mixed $snippet): string => str((string) $snippet)->squish()->toString())
            ->reject(fn (string $snippet): bool => self::isInternalEvidenceSnippet($snippet))
            ->values()
            ->all();

        return $snippets === [] ? [self::FALLBACK_EVIDENCE] : $snippets;
    }

    public function firstCustomerEvidenceSnippet(): string
    {
        return $this->customerEvidenceSnippets()[0] ?? self::FALLBACK_EVIDENCE;
    }

    public static function isInternalEvidenceSnippet(string $snippet): bool
    {
        $normalized = str($snippet)
            ->lower()
            ->squish()
            ->replace(['-', '/', ','], '_')
            ->toString();

        if ($normalized === str(self::FALLBACK_EVIDENCE)->lower()->toString()) {
            return false;
        }

        if (str_contains($normalized, ':')) {
            $prefix = explode(':', $normalized, 2)[0];

            if (in_array($prefix, self::INTERNAL_EVIDENCE_VALUES, true)) {
                return true;
            }
        }

        $tokens = collect(preg_split('/\s+/', $normalized) ?: [])
            ->filter()
            ->values();

        if ($tokens->isNotEmpty() && $tokens->every(fn (string $token): bool => in_array($token, self::INTERNAL_EVIDENCE_VALUES, true))) {
            return true;
        }

        return in_array($normalized, self::INTERNAL_EVIDENCE_VALUES, true);
    }
}
