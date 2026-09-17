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
        'decision_engine',
        'vnext_state',
        'vnext_verdict',
        'vnext_policy_category',
        'vnext_recommended_action',
        'vnext_plain_reason',
        'vnext_customer_guidance',
        'vnext_evidence_from_review',
        'vnext_missing_evidence',
        'vnext_sensitive',
        'vnext_prompt_version',
        'vnext_policy_pack_version',
        'vnext_policy_pack_hash',
        'vnext_context_fingerprint',
        'vnext_provider',
        'vnext_model',
        'vnext_failure_reason',
        'vnext_analyzed_at',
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
            'vnext_evidence_from_review' => 'array',
            'vnext_missing_evidence' => 'array',
            'vnext_sensitive' => 'boolean',
            'vnext_analyzed_at' => 'datetime',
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

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * @return BelongsTo<Review, $this>
     */
    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class);
    }

    /**
     * @return BelongsTo<ReviewAnalysisResult, $this>
     */
    public function reviewAnalysisResult(): BelongsTo
    {
        return $this->belongsTo(ReviewAnalysisResult::class, 'review_analysis_result_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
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

    /**
     * Overall reportability verdict: report_candidate, longshot, insufficient_evidence, not_reportable, etc.
     */
    public function reportabilityVerdict(): string
    {
        $chance = $this->reportSuccessChance();
        $gateRejected = (bool) ($this->metadata['category_gate_rejected'] ?? false);
        $text = trim((string) ($this->review?->review_text ?? ''));
        $isRatingOnly = $text === '';

        if (in_array($this->report_status, ['removed', 'no_action'], true)) {
            return 'already_handled';
        }

        if (in_array($chance, ['High', 'Medium'], true) && ! $gateRejected) {
            return 'report_candidate';
        }

        if ($isRatingOnly) {
            return 'insufficient_evidence';
        }

        if ($chance === 'Low') {
            return 'longshot';
        }

        if ($this->status === 'needs_human_review' || $gateRejected) {
            return 'needs_manual_inspection';
        }

        return 'not_reportable';
    }

    /**
     * Verdict label for UI display.
     */
    public function reportabilityVerdictLabel(): string
    {
        return match ($this->reportabilityVerdict()) {
            'report_candidate' => __('Report candidate'),
            'longshot' => __('Longshot'),
            'insufficient_evidence' => __('Insufficient evidence'),
            'not_reportable' => __('Not reportable'),
            'already_handled' => __('Already handled'),
            'needs_manual_inspection' => __('Inspect manually'),
            default => __('Unknown'),
        };
    }

    /**
     * Verdict badge color.
     */
    public function reportabilityVerdictColor(): string
    {
        return match ($this->reportabilityVerdict()) {
            'report_candidate' => 'danger',
            'longshot' => 'warning',
            'not_reportable' => 'success',
            'insufficient_evidence' => 'gray',
            'already_handled' => 'info',
            'needs_manual_inspection' => 'warning',
            default => 'gray',
        };
    }

    /**
     * Classify the reviewer's experiential basis for this review.
     */
    public function experienceBasis(): string
    {
        $text = str((string) ($this->review?->review_text ?: ''))->lower()->toString();
        $isRatingOnly = $text === '';

        if ($isRatingOnly) {
            return 'rating_only';
        }

        // Direct first-person visit/transaction signals — always override hearsay/viral.
        // If the reviewer describes their own visit, it is direct experience regardless
        // of whether they also mention other people or social media.
        $hasDirectVisit = preg_match(
            '/\b(?:i (?:had been|went|came|visited|ordered|ate|drank|tried|got|received|experienced|was here|was there|actually|crossed over)|'
            .'we (?:had been|went|came|visited|ordered|ate|drank|tried|got|were here|were there|were charged|were told|were a group)|'
            .'my (?:visit|experience|meal|order|food|service|reservation|family and i|table|group|party)|'
            .'our (?:visit|experience|meal|order|table|reservation|group|party)|'
            .'staff told me|me and my|i have been|i had been|i brought my)\b/ui',
            $text
        ) === 1;

        if ($hasDirectVisit) {
            return 'direct_customer_experience';
        }

        // Third-party hearsay (only when no direct visit details above)
        if (preg_match('/\b(?:my (?:wife|husband|friend|cousin|brother|sister|son|daughter|mom|dad|partner|colleague|girlfriend|boyfriend)|they told me|i heard|i witnessed|i saw|the person i was with|someone i know|the other guest)\b/ui', $text) === 1) {
            return 'third_party_hearsay';
        }

        // Viral/social pile-on references
        // "instagram" alone is too broad — it must be paired with viral/video/pile-on signal words
        if (preg_match('/\b(?:yolkis|cabrera|viral|tiktok|social media|pile.on|everyone.s talking|all over social|influencer)\b/ui', $text) === 1
            || preg_match('/\binstagram\b.{0,60}\b(?:video|post|story|reel|went viral|pile.on|incident)\b/ui', $text) === 1) {
            return 'viral_or_social_pile_on';
        }

        // Competitor comparison
        if (preg_match('/\b(?:better than here|instead go to|instead of here|competitor|across the street|next door|their prices are|way cheaper|half the price)\b/ui', $text) === 1) {
            return 'competitor_or_comparison';
        }

        // Spam or off-topic
        if (preg_match('/\b(?:visit my website|promo code|discount code|buy now|advertisement|unrelated rant|wrong business|wrong location|asdf|qwerty|buy my)\b/ui', $text) === 1) {
            return 'spam_or_off_topic';
        }

        // Direct customer experience (default for most reviews)
        if (preg_match('/\b(?:i (?:had|came|went|visited|ordered|ate|tried|got|received|experienced)|we (?:had|came|went|visited|ordered|ate|tried|got)|my (?:visit|experience|meal|order|food|service)|our (?:visit|experience|meal|order))\b/ui', $text) === 1) {
            return 'direct_customer_experience';
        }
        if (mb_strlen($text) >= 30) {
            return 'direct_customer_experience';
        }

        return 'unclear';
    }

    /**
     * Experience basis label for UI.
     */
    public function experienceBasisLabel(): string
    {
        return match ($this->experienceBasis()) {
            'direct_customer_experience' => __('Direct experience'),
            'rating_only' => __('Rating only'),
            'third_party_hearsay' => __('Third party'),
            'viral_or_social_pile_on' => __('Viral/social'),
            'competitor_or_comparison' => __('Competitor'),
            'spam_or_off_topic' => __('Spam/off-topic'),
            default => __('Unclear'),
        };
    }

    /**
     * Best owner action — what the business should do.
     */
    public function bestOwnerAction(): string
    {
        $verdict = $this->reportabilityVerdict();
        $chance = $this->reportSuccessChance();
        $gateRejected = (bool) ($this->metadata['category_gate_rejected'] ?? false);
        $text = str((string) ($this->review?->review_text ?: ''))->lower()->toString();

        if ($verdict === 'report_candidate') {
            return 'report_review';
        }

        if ($verdict === 'longshot') {
            if ($gateRejected && $this->experienceBasis() === 'third_party_hearsay') {
                return 'public_reply_recommended';
            }

            if ($verdict === 'longshot' && $this->experienceBasis() === 'viral_or_social_pile_on') {
                return 'escalate_to_hq';
            }

            return 'inspect_manually';
        }

        if ($verdict === 'needs_manual_inspection') {
            return 'inspect_manually';
        }

        if ($verdict === 'insufficient_evidence') {
            return 'monitor_only';
        }

        if ($verdict === 'needs_manual_inspection') {
            return 'collect_more_evidence';
        }

        // Not reportable — suggest public reply for real complaints
        if ($this->experienceBasis() === 'direct_customer_experience' && (int) ($this->rating ?? 5) <= 3) {
            return 'public_reply_recommended';
        }

        if (preg_match('/\b(?:scam|fraud|refund|billing|overcharg)\b/ui', $text) === 1) {
            return 'internal_service_recovery';
        }

        if (preg_match('/\b(?:wrong.business|wrong.location|visit.my.website|discount.code|promo.code)\b/ui', $text) === 1) {
            return 'collect_more_evidence';
        }

        return 'do_not_report';
    }

    /**
     * Best owner action label.
     */
    public function bestOwnerActionLabel(): string
    {
        return match ($this->bestOwnerAction()) {
            'report_review' => __('Report review'),
            'inspect_manually' => __('Inspect manually'),
            'public_reply_recommended' => __('Reply publicly'),
            'internal_service_recovery' => __('Service recovery'),
            'monitor_only' => __('Monitor'),
            'do_not_report' => __('Do not report'),
            'collect_more_evidence' => __('Collect evidence'),
            'escalate_to_hq' => __('Escalate to HQ'),
            default => __('Review manually'),
        };
    }

    // ── Redesigned owner-facing accessors ────────────────────────────────────

    /**
     * Redesigned recommendation label for business owners.
     * Returns: Report now, Try reporting, Reply publicly, Monitor
     */
    public function reportRecommendationLabel(): string
    {
        $gatePassed = (bool) ($this->metadata['category_gate_passed'] ?? false);
        $gateRejected = (bool) ($this->metadata['category_gate_rejected'] ?? false);
        $chance = $this->reportSuccessChance();
        $basis = $this->experienceBasis();
        $text = trim((string) ($this->review?->review_text ?? ''));
        $isRatingOnly = $text === '';
        $status = $this->report_status;

        // Already handled
        if (in_array($status, ['removed', 'no_action'], true) || $this->manually_reported_at !== null) {
            return __('Already handled');
        }

        // Report now — strict gate passed with strong evidence
        if ($gatePassed && in_array($chance, [ReviewReportSuccessChance::HIGH, ReviewReportSuccessChance::MEDIUM], true)) {
            return __('Report now');
        }

        // Rating only — no text to evaluate
        if ($isRatingOnly) {
            return __('Monitor');
        }

        // Positive reviews — no action needed
        if ((int) ($this->rating ?? 5) >= 4) {
            // Unless there\'s a clear policy signal in a positive review
            if ($gatePassed || ($gateRejected && $this->plausibleCategoryForTryReporting() !== null)) {
                return __('Try reporting');
            }

            return __('Monitor');
        }

        // Try reporting — plausible category exists but gate didn\'t pass
        if ($this->warrantsTryReporting($basis, $gateRejected)) {
            return __('Try reporting');
        }

        // Direct customer experience complaints — reply publicly
        if ($basis === 'direct_customer_experience' && (int) ($this->rating ?? 5) <= 3) {
            return __('Reply publicly');
        }

        // Default for any text-based review with no clear signal
        return __('Reply publicly');
    }

    /**
     * Whether this review warrants a "Try reporting" recommendation despite gate failure.
     */
    private function warrantsTryReporting(string $basis, bool $gateRejected): bool
    {
        // Gate-passed with low chance still worth trying
        if ((bool) ($this->metadata['category_gate_passed'] ?? false)) {
            return true;
        }

        // Gate-rejected but there\'s a plausible non-trivial category
        if ($gateRejected && $this->plausibleCategoryForTryReporting() !== null) {
            return true;
        }

        // Viral/social pile-on or third-party hearsay
        if (in_array($basis, ['viral_or_social_pile_on', 'third_party_hearsay'], true)) {
            return true;
        }

        // Spam / off-topic / competitor comparison
        if (in_array($basis, ['spam_or_off_topic', 'competitor_or_comparison'], true)) {
            return true;
        }

        // Unclear basis but with some text — could be a borderline case
        if ($basis === 'unclear') {
            $text = trim((string) ($this->review?->review_text ?? ''));
            $wordCount = str_word_count($text);

            // Need at least 5 words to be a borderline policy case.
            // Very short texts like "Too few beer varieties." are preference
            // complaints, not policy signals.
            return $wordCount >= 5;
        }

        return false;
    }

    /**
     * Returns the most plausible Google category for "Try reporting" when gate rejected.
     * Returns null if no plausible category exists.
     */
    private function plausibleCategoryForTryReporting(): ?string
    {
        $rejected = $this->metadata['rejected_category'] ?? null;
        if (is_string($rejected) && $rejected !== '' && GoogleReviewReportCategory::isValid($rejected)) {
            // Non-trivial categories that are worth trying even when gate says no
            $tryCategories = [
                GoogleReviewReportCategory::LOW_QUALITY_INFORMATION,
                GoogleReviewReportCategory::PROFANITY,
                GoogleReviewReportCategory::BULLYING_OR_HARASSMENT,
                GoogleReviewReportCategory::HARMFUL,
                GoogleReviewReportCategory::DISCRIMINATION_OR_HATE_SPEECH,
                GoogleReviewReportCategory::PERSONAL_INFORMATION,
            ];
            if (in_array($rejected, $tryCategories, true)) {
                return $rejected;
            }
        }

        $analyzerSuggested = $this->metadata['analyzer_suggested_google_category'] ?? null;
        if (is_string($analyzerSuggested) && GoogleReviewReportCategory::isValid($analyzerSuggested)
            && $analyzerSuggested !== GoogleReviewReportCategory::NOT_HELPFUL) {
            return $analyzerSuggested;
        }

        return null;
    }

    /**
     * Recommendation tone: strong, possible, weak, none.
     */
    public function reportRecommendationTone(): string
    {
        $label = $this->reportRecommendationLabel();

        return match ($label) {
            'Report now' => 'strong',
            'Try reporting' => 'possible',
            'Reply publicly' => 'weak',
            'Monitor' => 'none',
            default => 'none',
        };
    }

    /**
     * Suggested Google category for the owner when choosing a report reason.
     * Shows the closest exact Google category, or "No clear policy category" if none.
     * This CAN surface categories even when the strict gate failed.
     */
    public function suggestedGoogleCategoryLabel(): string
    {
        $gatePassed = (bool) ($this->metadata['category_gate_passed'] ?? false);

        // If gate passed, use the confirmed category
        if ($gatePassed && $this->validGoogleReportCategory() !== null) {
            return GoogleReviewReportCategory::label($this->validGoogleReportCategory());
        }

        // If gate rejected but there\'s a plausible category, show it
        $plausible = $this->plausibleCategoryForTryReporting();
        if ($plausible !== null) {
            return GoogleReviewReportCategory::label($plausible);
        }

        // If there\'s an analyzer suggestion that\'s not helpful, still try heuristic
        $analyzerSuggested = $this->metadata['analyzer_suggested_google_category'] ?? null;
        if (is_string($analyzerSuggested) && GoogleReviewReportCategory::isValid($analyzerSuggested)
            && $analyzerSuggested !== GoogleReviewReportCategory::NOT_HELPFUL) {
            return GoogleReviewReportCategory::label($analyzerSuggested);
        }

        // For off-topic / spam / competitor — suggest Low quality information
        $basis = $this->experienceBasis();
        if (in_array($basis, ['spam_or_off_topic', 'competitor_or_comparison'], true)) {
            return GoogleReviewReportCategory::label(GoogleReviewReportCategory::LOW_QUALITY_INFORMATION);
        }

        // For viral/social pile-on or third-party hearsay — suggest Low quality information
        if (in_array($basis, ['viral_or_social_pile_on', 'third_party_hearsay'], true)) {
            return GoogleReviewReportCategory::label(GoogleReviewReportCategory::LOW_QUALITY_INFORMATION);
        }

        return __('No clear policy category');
    }

    /**
     * Category confidence: Strong match, Possible match, Weak match, No clear match.
     */
    public function categoryConfidenceLabel(): string
    {
        $gatePassed = (bool) ($this->metadata['category_gate_passed'] ?? false);
        $gateRejected = (bool) ($this->metadata['category_gate_rejected'] ?? false);

        if ($gatePassed) {
            return match ($this->confidence_level) {
                'high' => __('Strong match'),
                'medium' => __('Possible match'),
                default => __('Weak match'),
            };
        }

        if ($gateRejected && $this->plausibleCategoryForTryReporting() !== null) {
            return __('Weak match');
        }

        $basis = $this->experienceBasis();
        if (in_array($basis, ['viral_or_social_pile_on', 'third_party_hearsay', 'spam_or_off_topic', 'competitor_or_comparison'], true)) {
            return __('Weak match');
        }

        if ($this->suggestedGoogleCategoryLabel() !== __('No clear policy category')) {
            return __('Weak match');
        }

        return __('No clear match');
    }

    /**
     * Success estimate: Possible, Unlikely, Very unlikely.
     * Never shows "Likely" unless strict gate passes with strong evidence.
     */
    public function successEstimateLabel(): string
    {
        $gatePassed = (bool) ($this->metadata['category_gate_passed'] ?? false);

        if ($gatePassed && in_array($this->reportSuccessChance(), [ReviewReportSuccessChance::HIGH, ReviewReportSuccessChance::MEDIUM], true)) {
            return __('Possible');
        }

        $recommendation = $this->reportRecommendationLabel();
        if ($recommendation === __('Try reporting')) {
            return __('Unlikely');
        }

        if ($recommendation === __('Monitor') || $this->experienceBasis() === 'rating_only') {
            return __('Very unlikely');
        }

        return __('Very unlikely');
    }

    /**
     * One-sentence owner explanation: why this action is recommended.
     */
    public function ownerExplanation(): string
    {
        $label = $this->reportRecommendationLabel();
        $basis = $this->experienceBasis();
        $gatePassed = (bool) ($this->metadata['category_gate_passed'] ?? false);
        $text = trim((string) ($this->review?->review_text ?? ''));

        if ($label === __('Report now')) {
            return __('Strong evidence matches a Google report category. Reporting has a reasonable chance of success.');
        }

        if ($label === __('Already handled')) {
            return __('This review has already been handled or reported.');
        }

        if ($text === '') {
            return __('No written text to evaluate for a policy violation. Monitor for patterns or consider a short public reply.');
        }

        if ($label === __('Try reporting')) {
            if ($basis === 'viral_or_social_pile_on') {
                return __('This review references external social-media content rather than a direct experience. Google may consider it off-topic.');
            }
            if ($basis === 'third_party_hearsay') {
                return __('This review describes someone else\'s experience, not the reviewer\'s own. Google may consider it opinion.');
            }
            if ($basis === 'spam_or_off_topic' || $basis === 'competitor_or_comparison') {
                return __('This review appears off-topic or promotional. You can try reporting it as low-quality information.');
            }
            if ($gatePassed) {
                return __('The review matches a Google policy category, but the evidence is not strong enough to guarantee removal.');
            }

            return __('There is a possible policy signal, but the evidence is weak. You can try reporting with low expectations.');
        }

        if (in_array($basis, ['direct_customer_experience', 'unclear'], true)) {
            if ($this->containsServiceComplaint(strtolower($text))) {
                return __('This is mainly a customer experience complaint. Google usually does not remove reviews for food or service quality.');
            }
            if ($this->containsReservationDispute(strtolower($text))) {
                return __('This is a reservation or event dispute. Google does not adjudicate these as policy violations.');
            }
            if ($this->containsAdmissionDispute(strtolower($text))) {
                return __('This is mainly an admission or advertising-price complaint. Google typically treats these as customer disputes, not policy violations.');
            }

            return __('This review describes a normal customer experience without clear policy-violating content.');
        }

        return __('No clear Google policy evidence was found. A public reply is usually more effective.');
    }

    /**
     * Next step: actionable instruction for the business owner.
     */
    public function nextStepLabel(): string
    {
        $label = $this->reportRecommendationLabel();
        $category = $this->suggestedGoogleCategoryLabel();
        $hasCategory = $category !== __('No clear policy category');

        return match ($label) {
            'Report now' => $hasCategory
                ? __('Report this review under :category.', ['category' => $category])
                : __('Report this review.'),
            'Try reporting' => $hasCategory
                ? __('Try reporting under :category, but expect a low removal chance.', ['category' => $category])
                : __('Try reporting, but expect a low removal chance.'),
            'Reply publicly' => __('Reply publicly; this is mainly a customer experience complaint.'),
            'Monitor' => __('Monitor; there is no written text to evaluate.'),
            default => __('Review manually.'),
        };
    }

    /**
     * Strict policy verdict for internal/secondary display.
     * Reports the gate\'s objective assessment regardless of action recommendation.
     */
    public function strictPolicyVerdictLabel(): string
    {
        $gatePassed = (bool) ($this->metadata['category_gate_passed'] ?? false);
        $gateRejected = (bool) ($this->metadata['category_gate_rejected'] ?? false);
        $text = trim((string) ($this->review?->review_text ?? ''));

        if ($text === '') {
            return __('Insufficient evidence');
        }

        if ($gatePassed) {
            return __('Confirmed policy match');
        }

        if ($gateRejected) {
            return __('Possible policy signal');
        }

        return __('No clear policy evidence');
    }

    /**
     * Evidence pack — structured fields explaining the reportability analysis.
     *
     * @return array<string, string>
     */
    public function evidencePack(): array
    {
        $category = $this->bestMatchingGoogleCategory();
        $gateRejected = (bool) ($this->metadata['category_gate_rejected'] ?? false);
        $gatePassed = (bool) ($this->metadata['category_gate_passed'] ?? false);

        return [
            'matched_google_category' => $category,
            'evidence_quote' => $this->firstCustomerEvidenceSnippet(),
            'why_it_may_match' => $gatePassed
                ? __('This review contains text that matches the Google report category: :category.', ['category' => GoogleReviewReportCategory::label($category)])
                : ($gateRejected
                    ? __('A potential match was identified but the deterministic gate rejected it: :reason', ['reason' => $this->metadata['rejected_category_reason'] ?? 'unknown'])
                    : __('No clear Google policy evidence was found.')),
            'why_google_may_reject' => ! $gatePassed
                ? __('The category gate did not pass. Google will likely reject this report.')
                : ($this->confidence_score < 51
                    ? __('Low confidence. Google may reject this because the evidence is ambiguous.')
                    : __('Google may still decline removal because they make the final decision independently.')),
            'confidence_reason' => match ($this->confidence_level) {
                'high' => __('Multiple strong signals match the Google report category.'),
                'medium' => __('Some signals match, but the evidence is not conclusive.'),
                default => __('Evidence is weak or unclear.'),
            },
            'suggested_report_note' => $this->canCopyReportNote() ? ($this->augmentedReportNote() ?? '') : '',
            'owner_action_reason' => $this->bestOwnerActionReason(),
            'disclaimer' => __('Greplio estimates whether a review may match Google report categories. Google makes the final decision. Reporting does not guarantee removal.'),
        ];
    }

    private function bestOwnerActionReason(): string
    {
        return match ($this->bestOwnerAction()) {
            'report_review' => __('Strong evidence matches a Google report category. Reporting is likely to succeed.'),
            'inspect_manually' => __('Some signals are present but require human judgment before reporting.'),
            'public_reply_recommended' => __('A public reply is usually more effective than reporting for customer-experience disputes.'),
            'internal_service_recovery' => __('Address the billing/service issue internally before considering a public report or reply.'),
            'monitor_only' => __('No actionable evidence exists. Continue monitoring for patterns.'),
            'collect_more_evidence' => __('Gather more context or evidence before deciding whether to report.'),
            'escalate_to_hq' => __('Escalate to senior management or HQ for review before any public action.'),
            default => __('Review manually to decide the best course of action.'),
        };
    }

    /**
     * Why-not-reportable explanation — useful for non-reportable rows.
     *
     * @return array<string, string>
     */
    public function whyNotReportable(): array
    {
        $text = str((string) ($this->review?->review_text ?: ''))->lower()->toString();
        $isRatingOnly = $text === '';
        $basis = $this->experienceBasis();

        if ($isRatingOnly) {
            return [
                'why_not_reportable' => __('There is no review text to evaluate against a Google report category.'),
                'normal_feedback_reason' => __('Rating-only reviews lack the visible content needed for a policy report.'),
                'safer_owner_action' => __('Consider a short public reply thanking the customer for the rating.'),
                'suggested_public_reply_angle' => __('Thank the reviewer for the rating and invite them to share more detail if they had a specific concern.'),
                'avoid_reporting_because' => __('Google does not remove star ratings without accompanying policy-violating text.'),
            ];
        }

        if ($basis === 'third_party_hearsay') {
            return [
                'why_not_reportable' => __('This review describes someone else\'s experience, not the reviewer\'s own. Google may consider it opinion.'),
                'normal_feedback_reason' => __('Third-party accounts are not inherently policy violations.'),
                'safer_owner_action' => __('A professional public reply clarifying the situation may be more effective than reporting.'),
                'suggested_public_reply_angle' => __('Acknowledge the concern and invite the actual customer to contact you directly.'),
                'avoid_reporting_because' => __('Google usually does not remove third-party accounts unless they contain clear violations.'),
            ];
        }

        if ((int) ($this->rating ?? 5) >= 4) {
            return [
                'why_not_reportable' => __('This review is positive. Google does not remove positive reviews based on policy reports.'),
                'normal_feedback_reason' => __('The review expresses satisfaction rather than policy-violating content.'),
                'safer_owner_action' => __('A warm public thank-you reply is more appropriate than reporting.'),
                'suggested_public_reply_angle' => __('Thank the customer warmly and mention something specific they enjoyed.'),
                'avoid_reporting_because' => __('Reporting a positive review may damage customer goodwill without achieving removal.'),
            ];
        }

        if ($this->containsServiceComplaint($text)) {
            return [
                'why_not_reportable' => __('Google usually does not remove reviews simply because they describe poor service or a bad customer experience.'),
                'normal_feedback_reason' => __('Customer-experience complaints about food, service, or atmosphere are not policy violations.'),
                'safer_owner_action' => __('A thoughtful public reply and internal service recovery is more effective than reporting.'),
                'suggested_public_reply_angle' => __('Acknowledge the specific complaint, apologize sincerely, and invite a private follow-up.'),
                'avoid_reporting_because' => __('Google treats customer-experience reviews as protected opinion unless they contain separate policy violations.'),
            ];
        }

        if ($this->containsReservationDispute($text)) {
            return [
                'why_not_reportable' => __('This appears to be a reservation or wait-time dispute. Google does not adjudicate factual disputes between customers and businesses.'),
                'normal_feedback_reason' => __('Reservation and wait-time complaints are normal customer-experience feedback.'),
                'safer_owner_action' => __('Review your reservation/event operations and reply publicly with a factual, non-defensive explanation.'),
                'suggested_public_reply_angle' => __('Explain your booking policy briefly and invite the customer to contact you for a future visit.'),
                'avoid_reporting_because' => __('Google treats operational disputes as opinion, not policy violations.'),
            ];
        }

        // Generic customer experience not reportable
        return [
            'why_not_reportable' => __('No clear Google policy evidence was found in this review.'),
            'normal_feedback_reason' => __('The review appears to describe a normal customer experience without policy-violating content.'),
            'safer_owner_action' => __('A public reply is usually more effective than reporting for customer-experience feedback.'),
            'suggested_public_reply_angle' => __('Acknowledge the feedback professionally and invite the customer to share more detail.'),
            'avoid_reporting_because' => __('Google does not remove customer-experience reviews unless they contain specific policy violations.'),
        ];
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

    private function containsAdmissionDispute(string $text): bool
    {
        return (bool) preg_match('/\b(?:false advertising|admission|advertised|ad mismatch|free admission|cover charge)\b/ui', $text);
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
