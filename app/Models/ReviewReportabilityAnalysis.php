<?php

namespace App\Models;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewReportStatus;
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

        if ($snippets === [] && $this->status === ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW) {
            $quote = $this->seriousAccusationQuote();

            if ($quote !== null) {
                return [$quote];
            }
        }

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
            return true;
        }

        $tokens = collect(preg_split('/\s+/', $normalized) ?: [])
            ->filter()
            ->values();

        if ($tokens->isNotEmpty() && $tokens->every(fn (string $token): bool => in_array($token, self::INTERNAL_EVIDENCE_VALUES, true))) {
            return true;
        }

        return in_array($normalized, self::INTERNAL_EVIDENCE_VALUES, true);
    }

    private function seriousAccusationQuote(): ?string
    {
        $text = (string) ($this->review?->review_text ?: $this->review?->original_review_text);

        if (blank($text)) {
            return null;
        }

        foreach (['scam', 'false advertising', 'lied', 'misleading', 'overbooking', 'overbooked'] as $needle) {
            $position = stripos($text, $needle);

            if ($position !== false) {
                return $this->sentenceAroundPosition($text, $position);
            }
        }

        return null;
    }

    private function sentenceAroundPosition(string $text, int $position): string
    {
        $start = max(
            strrpos(substr($text, 0, $position), '.') ?: 0,
            strrpos(substr($text, 0, $position), '!') ?: 0,
            strrpos(substr($text, 0, $position), '?') ?: 0,
            strrpos(substr($text, 0, $position), "\n") ?: 0,
        );

        if ($start > 0) {
            $start++;
        }

        $endPositions = array_filter([
            strpos($text, '.', $position),
            strpos($text, '!', $position),
            strpos($text, '?', $position),
            strpos($text, "\n", $position),
        ], fn (int|false $value): bool => $value !== false);

        $end = $endPositions === [] ? strlen($text) : min($endPositions) + 1;

        return str(substr($text, $start, $end - $start))
            ->squish()
            ->limit(220, '')
            ->toString();
    }
}
