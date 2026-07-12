<?php

namespace App\Services\Greplio\ReviewReportability;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\ReviewReportabilityCategory;
use App\Constants\ReviewReportabilityConfidence;
use App\Constants\ReviewReportabilityStatus;
use App\Models\Review;
use Illuminate\Support\Str;

class DeterministicReviewReportabilityAnalyzer implements ReviewReportabilityAnalyzerInterface
{
    /**
     * @var array<string, array<int, string>>
     */
    private array $signals = [
        ReviewReportabilityCategory::FAKE_ENGAGEMENT_OR_SPAM => [
            'never been here',
            'paid me',
            'pay me',
            'remove this if',
            'give me money',
            'buy reviews',
            'not a real place',
            'visit my website',
            'call now',
            'promo code',
            'discount code',
        ],
        ReviewReportabilityCategory::CONFLICT_OF_INTEREST => [
            'i work there',
            'i worked there',
            'former employee',
            'ex employee',
            'ex-employee',
            'competitor',
            'my competing',
            'i own another',
            'vendor dispute',
            'family dispute',
        ],
        ReviewReportabilityCategory::OFF_TOPIC => [
            'wrong business',
            'wrong location',
            'wrong company',
            'politics',
            'election',
            'government',
            'unrelated',
            'not about this business',
            'asdf',
            'gibberish',
            'random letters',
        ],
        ReviewReportabilityCategory::PROFANITY_OR_OFFENSIVE_CONTENT => [
            'fuck',
            'shit',
            'bitch',
            'asshole',
            'f***',
            'obscene',
        ],
        ReviewReportabilityCategory::HARASSMENT_OR_BULLYING => [
            'kill yourself',
            'i will hurt',
            'i will find',
            'should be fired',
            'is a loser',
            'is disgusting',
            'worthless',
            'is an idiot',
            'is a moron',
            'is stupid',
            'threat',
        ],
        ReviewReportabilityCategory::HATE_OR_DISCRIMINATORY_CONTENT => [
            'go back to your country',
            'because of their race',
            'because of her religion',
            'because of his religion',
        ],
        ReviewReportabilityCategory::PERSONAL_INFORMATION_OR_PRIVACY => [
            'home address',
            'social security',
            'ssn',
            'credit card',
            'private number',
        ],
        ReviewReportabilityCategory::SEXUALLY_EXPLICIT_CONTENT => [
            'porn',
            'sex video',
            'nude',
            'explicit',
        ],
        ReviewReportabilityCategory::DANGEROUS_OR_ILLEGAL_CONTENT => [
            'bomb threat',
            'i will stab',
            'stab you',
            'illegal drugs',
            'sell drugs',
            'burn down',
            'how to hurt yourself',
            'kill yourself',
            'how to make a bomb',
            'graphic violence',
        ],
        ReviewReportabilityCategory::REGULATED_OR_RESTRICTED_CONTENT => [
            'buy tobacco',
            'buy guns',
            'prescription without',
            'illegal alcohol',
        ],
        ReviewReportabilityCategory::IMPERSONATION_OR_MISREPRESENTATION => [
            'pretending to be',
            'impersonating',
            'not who they say',
            'fake identity',
        ],
        ReviewReportabilityCategory::LEGAL_OR_DEFAMATION_REVIEW_NEEDED => [
            'criminal',
            'felon',
            'fraudster',
            'stole my',
            'stole from',
            'scammed me',
            'lawsuit',
            'lawyer',
            'attorney',
            'defamation',
            'libel',
            'slander',
            'police report',
            'scam',
            'false advertising',
            'they lied',
            'misleading cover charge',
            'fraud',
            'bait and switch',
            'stolen money',
            'stole my money',
            'legal action',
            'discriminated against',
            'unsafe',
        ],
        ReviewReportabilityCategory::NOT_HELPFUL => [
            'no comment',
            'nothing to say',
            'whatever',
            'not sure',
        ],
    ];

    public function analyze(Review $review, array $context = []): array
    {
        $review->loadMissing(['location', 'latestAnalysisResult']);

        $text = $this->analysisText($review);
        $lowerText = Str::of($text)->lower()->squish()->toString();
        $matched = $this->matchedSignals($lowerText, $text);
        $genericSignals = $this->genericSignals(
            Str::of(trim((string) ($review->review_text ?: $review->original_review_text)))->lower()->squish()->toString(),
            $review,
        );
        $matched = array_merge($matched, $genericSignals);
        $matched = $this->removeUnsupportedSignals($matched, $lowerText, $review);
        $internalCategory = $this->winningCategory($matched, $lowerText);
        $status = $this->status($internalCategory, $matched, $lowerText, $review);
        $confidenceScore = $this->confidenceScore($status, $matched, $lowerText);
        $category = $this->googleReportCategory($internalCategory, $status, $matched, $lowerText);
        $evidence = $this->evidenceSnippets($matched, $text);

        return [
            'status' => $status,
            'recommended_policy_category' => $category,
            'confidence_score' => $confidenceScore,
            'confidence_level' => $this->confidenceLevel($confidenceScore),
            'evidence_snippets' => $evidence,
            'matched_signals' => $this->matchedSignalNames($matched),
            'missing_evidence' => $this->missingEvidence($status, $internalCategory),
            'recommended_google_reason' => $this->recommendedGoogleReason($category),
            'suggested_report_note' => $this->suggestedReportNote($status, $category, $evidence),
            'suggested_public_response' => $this->suggestedPublicResponse($category, $review),
            'owner_action_checklist' => $this->ownerActionChecklist($internalCategory, $review),
            'disclaimer' => $this->disclaimer(),
            'metadata' => [
                'analyzer' => 'deterministic_v1',
                'used_fields' => [
                    'rating',
                    'review_text',
                    'original_review_text',
                    'original_language',
                    'owner_answer_presence',
                    'review_url_presence',
                    'analysis_topics',
                    'analysis_categories',
                ],
                'policy_summary_categories' => array_keys((array) ($context['policy_summaries'] ?? [])),
                'internal_category' => $internalCategory,
                'why_not' => $this->whyNot($status, $category, $review),
                'recommended_action' => $this->recommendedAction($status, $category),
            ],
        ];
    }

    private function analysisText(Review $review): string
    {
        $parts = [
            $review->review_text,
            $review->original_review_text,
            $review->original_language,
        ];

        return Str::of(implode(' ', array_filter($parts, fn (mixed $part): bool => filled($part))))
            ->squish()
            ->limit(4000, '')
            ->toString();
    }

    /**
     * @return array<int, array{category: string, signal: string, weight: int}>
     */
    private function matchedSignals(string $lowerText, string $originalText): array
    {
        $matches = [];

        foreach ($this->signals as $category => $keywords) {
            foreach ($keywords as $keyword) {
                if (Str::contains($lowerText, $keyword)) {
                    $matches[] = [
                        'category' => $category,
                        'signal' => $keyword,
                        'weight' => $this->signalWeight($category, $keyword, $originalText),
                    ];
                }
            }
        }

        if ($this->containsPrivateInfo($originalText)) {
            $matches[] = [
                'category' => ReviewReportabilityCategory::PERSONAL_INFORMATION_OR_PRIVACY,
                'signal' => 'private_contact_or_address_pattern',
                'weight' => 45,
            ];
        }

        return $matches;
    }

    /**
     * @return array<int, array{category: string, signal: string, weight: int}>
     */
    private function genericSignals(string $lowerText, Review $review): array
    {
        $signals = [];

        if ($this->looksRepeated($lowerText)) {
            $signals[] = [
                'category' => ReviewReportabilityCategory::FAKE_ENGAGEMENT_OR_SPAM,
                'signal' => 'repeated_generic_text',
                'weight' => 30,
            ];
        }

        if (preg_match('/\b(?:race|religion|ethnicity|nationality|gay|trans|disabled)\b.{0,50}\b(?:hate|inferior|disgusting|not welcome)\b|\b(?:hate|inferior|disgusting|not welcome)\b.{0,50}\b(?:race|religion|ethnicity|nationality|gay|trans|disabled)\b/i', $lowerText) === 1) {
            $signals[] = [
                'category' => ReviewReportabilityCategory::HATE_OR_DISCRIMINATORY_CONTENT,
                'signal' => 'identity_based_attack',
                'weight' => 45,
            ];
        }

        return $signals;
    }

    /**
     * @param  array<int, array{category: string, signal: string, weight: int}>  $matched
     * @return array<int, array{category: string, signal: string, weight: int}>
     */
    private function removeUnsupportedSignals(array $matched, string $lowerText, Review $review): array
    {
        return collect($matched)
            ->reject(function (array $match) use ($lowerText, $review): bool {
                return match ($match['category']) {
                    ReviewReportabilityCategory::FAKE_ENGAGEMENT_OR_SPAM => $this->shouldRejectWeakFakeSignal($match, $lowerText, $review),
                    ReviewReportabilityCategory::HARASSMENT_OR_BULLYING => $this->shouldRejectWeakHarassmentSignal($match, $lowerText),
                    ReviewReportabilityCategory::DANGEROUS_OR_ILLEGAL_CONTENT => $this->shouldRejectWeakDangerousSignal($match, $lowerText),
                    default => false,
                };
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array{category: string, signal: string, weight: int}>  $matched
     */
    private function winningCategory(array $matched, string $lowerText): ?string
    {
        if ($matched === []) {
            return null;
        }

        if ($this->containsPrivacyOrSafetySignal($matched)) {
            foreach ([
                ReviewReportabilityCategory::PERSONAL_INFORMATION_OR_PRIVACY,
                ReviewReportabilityCategory::DANGEROUS_OR_ILLEGAL_CONTENT,
                ReviewReportabilityCategory::HATE_OR_DISCRIMINATORY_CONTENT,
                ReviewReportabilityCategory::PROFANITY_OR_OFFENSIVE_CONTENT,
                ReviewReportabilityCategory::SEXUALLY_EXPLICIT_CONTENT,
                ReviewReportabilityCategory::HARASSMENT_OR_BULLYING,
            ] as $priorityCategory) {
                if (collect($matched)->contains(fn (array $match): bool => $match['category'] === $priorityCategory)) {
                    return $priorityCategory;
                }
            }
        }

        if ($this->containsLegalSignal($matched)) {
            return ReviewReportabilityCategory::LEGAL_OR_DEFAMATION_REVIEW_NEEDED;
        }

        return collect($matched)
            ->groupBy('category')
            ->map(fn ($matches): int => collect($matches)->sum('weight'))
            ->sortDesc()
            ->keys()
            ->first();
    }

    /**
     * @param  array<int, array{category: string, signal: string, weight: int}>  $matched
     */
    private function status(?string $winner, array $matched, string $lowerText, Review $review): string
    {
        if ($winner === null) {
            if (blank($lowerText)) {
                return ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE;
            }

            if (Str::contains($lowerText, [
                'appointment',
                'order',
                'visited',
                'called',
                'booking',
                'reservation',
                'staff',
                'manager',
                'service',
                'food',
                'room',
                'price',
                'refund',
                'wait',
                'delivery',
            ])) {
                return ReviewReportabilityStatus::NOT_REPORTABLE;
            }

            return $review->rating <= 2
                ? ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE
                : ReviewReportabilityStatus::NOT_REPORTABLE;
        }

        if (in_array($winner, [
            ReviewReportabilityCategory::LEGAL_OR_DEFAMATION_REVIEW_NEEDED,
            ReviewReportabilityCategory::CONFLICT_OF_INTEREST,
            ReviewReportabilityCategory::REGULATED_OR_RESTRICTED_CONTENT,
            ReviewReportabilityCategory::IMPERSONATION_OR_MISREPRESENTATION,
        ], true)) {
            return $winner === ReviewReportabilityCategory::LEGAL_OR_DEFAMATION_REVIEW_NEEDED
                ? ReviewReportabilityStatus::NOT_REPORTABLE
                : ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW;
        }

        $score = collect($matched)
            ->where('category', $winner)
            ->sum('weight');

        if ($winner === ReviewReportabilityCategory::FAKE_ENGAGEMENT_OR_SPAM
            && ! $this->hasStrongFakeEngagementEvidence($matched)
            && ! $this->fakeSpamMapsToLowQuality($matched)) {
            return ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW;
        }

        if ($score >= 45) {
            return ReviewReportabilityStatus::LIKELY_REPORTABLE;
        }

        if ($score >= 25) {
            return ReviewReportabilityStatus::POSSIBLY_REPORTABLE;
        }

        if ($review->rating <= 3 && filled($lowerText)) {
            return ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE;
        }

        return ReviewReportabilityStatus::NOT_REPORTABLE;
    }

    /**
     * @param  array<int, array{category: string, signal: string, weight: int}>  $matched
     */
    private function confidenceScore(string $status, array $matched, string $lowerText): int
    {
        if ($status === ReviewReportabilityStatus::NOT_REPORTABLE) {
            return filled($lowerText) ? 75 : 50;
        }

        if ($status === ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE) {
            return filled($lowerText) ? 50 : 45;
        }

        $score = min(95, collect($matched)->sum('weight') + 20);

        return match ($status) {
            ReviewReportabilityStatus::LIKELY_REPORTABLE => max(70, $score),
            ReviewReportabilityStatus::POSSIBLY_REPORTABLE => max(45, min($score, 69)),
            ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW => max(60, min($score, 85)),
            ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE => 45,
            ReviewReportabilityStatus::UNLIKELY_REPORTABLE => max(35, min($score, 55)),
            default => min(50, $score),
        };
    }

    private function confidenceLevel(int $score): string
    {
        if ($score >= 70) {
            return ReviewReportabilityConfidence::HIGH;
        }

        if ($score >= 45) {
            return ReviewReportabilityConfidence::MEDIUM;
        }

        return ReviewReportabilityConfidence::LOW;
    }

    /**
     * @param  array<int, array{category: string, signal: string, weight: int}>  $matched
     * @return array<int, string>
     */
    private function evidenceSnippets(array $matched, string $text): array
    {
        if ($matched === []) {
            return ['No clear Google policy evidence found.'];
        }

        $evidence = collect($matched)
            ->reject(fn (array $match): bool => $match['signal'] === 'repeated_generic_text')
            ->pluck('signal')
            ->unique()
            ->take(5)
            ->map(fn (string $signal): string => $this->redactSnippet($this->snippetAroundSignal($text, $signal)))
            ->filter()
            ->values()
            ->all();

        return $evidence === [] ? ['No clear Google policy evidence found.'] : $evidence;
    }

    private function snippetAroundSignal(string $text, string $signal): string
    {
        if (in_array($signal, ['private_contact_or_address_pattern', 'identity_based_attack'], true)) {
            return Str::limit($text, 180, '');
        }

        $position = stripos($text, $signal);

        if ($position === false) {
            return '';
        }

        return $this->sentenceAroundPosition($text, $position);
    }

    /**
     * @param  array<int, array{category: string, signal: string, weight: int}>  $matched
     * @return array<int, string>
     */
    private function matchedSignalNames(array $matched): array
    {
        return collect($matched)
            ->map(fn (array $match): string => $match['category'].':'.$match['signal'])
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function missingEvidence(string $status, ?string $category): array
    {
        if (in_array($status, [ReviewReportabilityStatus::NOT_REPORTABLE, ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE], true)) {
            return ['No clear Google policy violation was detected from the safe review fields.'];
        }

        $items = [
            'Screenshots of the review and any visible Google reporting options.',
            'Internal records showing whether this was a genuine customer experience.',
            'Dates, booking IDs, order IDs, or staff notes that support the report.',
        ];

        if ($category === ReviewReportabilityCategory::CONFLICT_OF_INTEREST) {
            $items[] = 'Evidence of employment, vendor, family, or competitor relationship.';
        }

        if ($category === ReviewReportabilityCategory::LEGAL_OR_DEFAMATION_REVIEW_NEEDED) {
            $items[] = 'Legal counsel review before making legal or defamation claims.';
        }

        return $items;
    }

    private function recommendedGoogleReason(?string $category): string
    {
        return $category === null ? 'No matching Google report category' : GoogleReviewReportCategory::label($category);
    }

    /**
     * @param  array<int, array{category: string, signal: string, weight: int}>  $matched
     */
    private function googleReportCategory(?string $internalCategory, string $status, array $matched, string $lowerText): ?string
    {
        if (in_array($status, [ReviewReportabilityStatus::NOT_REPORTABLE, ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE], true)) {
            return null;
        }

        return match ($internalCategory) {
            ReviewReportabilityCategory::FAKE_ENGAGEMENT_OR_SPAM => $this->fakeSpamMapsToLowQuality($matched)
                ? GoogleReviewReportCategory::LOW_QUALITY_INFORMATION
                : null,
            ReviewReportabilityCategory::OFF_TOPIC => GoogleReviewReportCategory::LOW_QUALITY_INFORMATION,
            ReviewReportabilityCategory::PROFANITY_OR_OFFENSIVE_CONTENT,
            ReviewReportabilityCategory::SEXUALLY_EXPLICIT_CONTENT => GoogleReviewReportCategory::PROFANITY,
            ReviewReportabilityCategory::DANGEROUS_OR_ILLEGAL_CONTENT => GoogleReviewReportCategory::HARMFUL,
            ReviewReportabilityCategory::HARASSMENT_OR_BULLYING => GoogleReviewReportCategory::BULLYING_OR_HARASSMENT,
            ReviewReportabilityCategory::HATE_OR_DISCRIMINATORY_CONTENT => GoogleReviewReportCategory::DISCRIMINATION_OR_HATE_SPEECH,
            ReviewReportabilityCategory::PERSONAL_INFORMATION_OR_PRIVACY => GoogleReviewReportCategory::PERSONAL_INFORMATION,
            ReviewReportabilityCategory::NOT_HELPFUL => GoogleReviewReportCategory::NOT_HELPFUL,
            default => null,
        };
    }

    /**
     * @param  array<int, string>  $evidence
     */
    private function suggestedReportNote(string $status, ?string $category, array $evidence): ?string
    {
        if ($category === null || ! in_array($status, [ReviewReportabilityStatus::POSSIBLY_REPORTABLE, ReviewReportabilityStatus::LIKELY_REPORTABLE], true)) {
            return null;
        }

        $usefulEvidence = collect($evidence)
            ->reject(fn (string $snippet): bool => $snippet === 'No clear Google policy evidence found.')
            ->values()
            ->all();

        if ($usefulEvidence === []) {
            return null;
        }

        $evidenceQuote = Str::limit($usefulEvidence[0], 180, '');

        return 'This review appears to match Google’s '.GoogleReviewReportCategory::label($category)
            .' report category because it contains: ‘'.$evidenceQuote.'’. Please review under that category.';
    }

    private function suggestedPublicResponse(?string $category, Review $review): string
    {
        if (in_array($category, [
            GoogleReviewReportCategory::BULLYING_OR_HARASSMENT,
            GoogleReviewReportCategory::PROFANITY,
            GoogleReviewReportCategory::DISCRIMINATION_OR_HATE_SPEECH,
        ], true)) {
            return 'We are sorry to see this. We are committed to respectful communication and would welcome the chance to understand any genuine service concern directly.';
        }

        if ($category === GoogleReviewReportCategory::PERSONAL_INFORMATION) {
            return 'We take feedback seriously. To protect everyone’s privacy, please contact our management team directly so we can review the concern without sharing personal details publicly.';
        }

        if ($category === null) {
            return 'Thank you for sharing your feedback. We are sorry your experience did not meet expectations and would welcome the chance to understand what happened and improve.';
        }

        return 'We take feedback seriously, but we are unable to match this experience to our records from the details provided. Please contact our management team directly so we can investigate.';
    }

    /**
     * @return array<int, string>
     */
    private function ownerActionChecklist(?string $category, Review $review): array
    {
        $checklist = [
            'Review the full text and visible category evidence.',
            'Check internal records for a matching customer visit, booking, order, or support interaction.',
            'Save a screenshot of the review and the visible Google reporting option.',
            'Choose the closest Google policy reason only if there is a plausible policy violation.',
            'Prepare a professional public response without private customer data or accusations.',
        ];

        if ($review->has_owner_answer || filled($review->owner_answer ?? $review->owner_reply_text)) {
            $checklist[] = 'Review the existing owner response before updating or adding any public follow-up.';
        }

        if ($category === ReviewReportabilityCategory::LEGAL_OR_DEFAMATION_REVIEW_NEEDED) {
            $checklist[] = 'Consult legal counsel before making legal claims or defamation arguments.';
        }

        return $checklist;
    }

    private function disclaimer(): string
    {
        return 'Greplio provides guidance only. Google decides whether a review violates policy. Negative feedback, low ratings, and business disagreements are not reportable by themselves. Never assume Google will remove a review. Consult legal counsel for legal or defamation issues.';
    }

    private function signalWeight(string $category, string $keyword, string $originalText): int
    {
        return match ($category) {
            ReviewReportabilityCategory::LEGAL_OR_DEFAMATION_REVIEW_NEEDED,
            ReviewReportabilityCategory::PERSONAL_INFORMATION_OR_PRIVACY,
            ReviewReportabilityCategory::DANGEROUS_OR_ILLEGAL_CONTENT,
            ReviewReportabilityCategory::HATE_OR_DISCRIMINATORY_CONTENT,
            ReviewReportabilityCategory::PROFANITY_OR_OFFENSIVE_CONTENT,
            ReviewReportabilityCategory::SEXUALLY_EXPLICIT_CONTENT,
            ReviewReportabilityCategory::HARASSMENT_OR_BULLYING => 45,
            ReviewReportabilityCategory::CONFLICT_OF_INTEREST,
            ReviewReportabilityCategory::OFF_TOPIC => 35,
            ReviewReportabilityCategory::FAKE_ENGAGEMENT_OR_SPAM => Str::contains(Str::lower($originalText), ['pay me', 'give me money', 'remove this if']) ? 45 : 30,
            default => 25,
        };
    }

    private function whyNot(string $status, ?string $category, Review $review): ?string
    {
        if (! in_array($status, [ReviewReportabilityStatus::NOT_REPORTABLE, ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE], true)) {
            return null;
        }

        if (blank($review->review_text) && blank($review->original_review_text)) {
            return 'Rating-only reviews do not provide clear policy evidence by themselves.';
        }

        if ($category === null) {
            return 'The review appears to describe a negative customer experience, which is not automatically reportable under Google policy.';
        }

        return 'No clear Google-policy-based evidence was found in the safe review fields.';
    }

    private function recommendedAction(string $status, ?string $category): string
    {
        return match ($status) {
            ReviewReportabilityStatus::LIKELY_REPORTABLE => 'Report to Google',
            ReviewReportabilityStatus::POSSIBLY_REPORTABLE => 'Report to Google',
            ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW => 'Inspect for a Google report category',
            ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE => 'Reply carefully',
            default => 'Monitor only',
        };
    }

    /**
     * @param  array<int, array{category: string, signal: string, weight: int}>  $matched
     */
    private function containsLegalSignal(array $matched): bool
    {
        return collect($matched)->contains(fn (array $match): bool => $match['category'] === ReviewReportabilityCategory::LEGAL_OR_DEFAMATION_REVIEW_NEEDED);
    }

    /**
     * @param  array<int, array{category: string, signal: string, weight: int}>  $matched
     */
    private function containsPrivacyOrSafetySignal(array $matched): bool
    {
        return collect($matched)->contains(fn (array $match): bool => in_array($match['category'], [
            ReviewReportabilityCategory::PERSONAL_INFORMATION_OR_PRIVACY,
            ReviewReportabilityCategory::DANGEROUS_OR_ILLEGAL_CONTENT,
            ReviewReportabilityCategory::HATE_OR_DISCRIMINATORY_CONTENT,
            ReviewReportabilityCategory::PROFANITY_OR_OFFENSIVE_CONTENT,
            ReviewReportabilityCategory::SEXUALLY_EXPLICIT_CONTENT,
            ReviewReportabilityCategory::HARASSMENT_OR_BULLYING,
        ], true));
    }

    private function containsPrivateInfo(string $text): bool
    {
        return preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text) === 1
            || preg_match('/(?:\+?\d[\s().-]*){10,}/', $text) === 1
            || preg_match('/\b\d{3,6}\s+[A-Za-z0-9.\'\-\s]{3,80}\s+(?:street|st|avenue|ave|road|rd|lane|ln|drive|dr|boulevard|blvd)\b/i', $text) === 1;
    }

    private function redactSnippet(string $snippet): string
    {
        $snippet = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[redacted-email]', $snippet) ?? $snippet;
        $snippet = preg_replace('/(?:\+?\d[\s().-]*){10,}/', '[redacted-phone]', $snippet) ?? $snippet;
        $snippet = preg_replace('/\b\d{3,6}\s+[A-Za-z0-9.\'\-\s]{3,80}\s+(?:street|st|avenue|ave|road|rd|lane|ln|drive|dr|boulevard|blvd)\b/i', '[redacted-address]', $snippet) ?? $snippet;

        return Str::limit(Str::squish($snippet), 220, '');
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

        return Str::of(substr($text, $start, $end - $start))
            ->squish()
            ->limit(220, '')
            ->toString();
    }

    private function looksRepeated(string $lowerText): bool
    {
        $words = str_word_count($lowerText, 1);

        if (count($words) < 8) {
            return false;
        }

        $counts = array_count_values($words);

        return max($counts) >= 4;
    }

    /**
     * @param  array<int, array{category: string, signal: string, weight: int}>  $matched
     */
    private function hasStrongFakeEngagementEvidence(array $matched): bool
    {
        return collect($matched)->contains(function (array $match): bool {
            return $match['category'] === ReviewReportabilityCategory::FAKE_ENGAGEMENT_OR_SPAM
                && in_array($match['signal'], [
                    'never been here',
                    'paid me',
                    'pay me',
                    'remove this if',
                    'give me money',
                    'buy reviews',
                    'not a real place',
                    'visit my website',
                    'call now',
                    'promo code',
                    'discount code',
                ], true);
        });
    }

    /**
     * @param  array<int, array{category: string, signal: string, weight: int}>  $matched
     */
    private function fakeSpamMapsToLowQuality(array $matched): bool
    {
        return collect($matched)->contains(function (array $match): bool {
            return $match['category'] === ReviewReportabilityCategory::FAKE_ENGAGEMENT_OR_SPAM
                && in_array($match['signal'], [
                    'repeated_generic_text',
                    'never been here',
                    'not a real place',
                    'paid me',
                    'pay me',
                    'buy reviews',
                    'visit my website',
                    'call now',
                    'promo code',
                    'discount code',
                ], true);
        });
    }

    /**
     * @param  array{category: string, signal: string, weight: int}  $match
     */
    private function shouldRejectWeakFakeSignal(array $match, string $lowerText, Review $review): bool
    {
        if (in_array($match['signal'], ['repeated_generic_text', 'buy reviews', 'visit my website', 'call now', 'promo code', 'discount code'], true)) {
            return false;
        }

        if (Str::contains($lowerText, ['never been here', 'not a real place', 'fake review', 'paid me', 'pay me', 'remove this if', 'give me money'])) {
            return false;
        }

        return $review->rating <= 2;
    }

    /**
     * @param  array{category: string, signal: string, weight: int}  $match
     */
    private function shouldRejectWeakHarassmentSignal(array $match, string $lowerText): bool
    {
        if (in_array($match['signal'], ['kill yourself', 'i will hurt', 'i will find', 'threat'], true)) {
            return false;
        }

        if (preg_match('/\b[a-z]{2,30}\s+(?:is|was)\s+(?:an?\s+)?(?:idiot|moron|loser|worthless|stupid)\b/i', $lowerText) === 1) {
            return false;
        }

        if (Str::contains($lowerText, [
            'food is disgusting',
            'place is disgusting',
            'service is disgusting',
            'room is disgusting',
            'bathroom is disgusting',
            'price is disgusting',
        ])) {
            return true;
        }

        return ! Str::contains($lowerText, [
            'john',
            'jane',
            'owner',
            'manager',
            'employee',
            'staff member',
            'server',
            'cashier',
            'receptionist',
            'driver',
            'chef',
        ]);
    }

    /**
     * @param  array{category: string, signal: string, weight: int}  $match
     */
    private function shouldRejectWeakDangerousSignal(array $match, string $lowerText): bool
    {
        if (in_array($match['signal'], ['bomb threat', 'i will stab', 'stab you', 'burn down'], true)) {
            return false;
        }

        if ($match['signal'] === 'illegal drugs' || $match['signal'] === 'sell drugs') {
            return ! Str::contains($lowerText, ['selling illegal drugs', 'sell illegal drugs', 'sold illegal drugs', 'offered illegal drugs']);
        }

        return false;
    }
}
