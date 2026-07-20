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
        $storedChance = $this->metadata['report_success_chance'] ?? null;

        if (is_string($storedChance) && array_key_exists($storedChance, ReviewReportSuccessChance::options())) {
            return $storedChance;
        }

        $hasCategory = $this->validGoogleReportCategory() !== null;
        $gatePassed = (bool) ($this->metadata['category_gate_passed'] ?? false);
        $gateRejected = (bool) ($this->metadata['category_gate_rejected'] ?? false);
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
        return ReviewReportSuccessChance::customerRecommendation($this->reportSuccessChance());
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
        return in_array($this->visibleQueue(), ['best_candidates', 'possible', 'unlikely'], true);
    }

    /**
     * One-line evidence summary for export/audit.
     */
    public function evidenceSummary(): string
    {
        return str($this->firstCustomerEvidenceSnippet())->limit(120)->toString();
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
