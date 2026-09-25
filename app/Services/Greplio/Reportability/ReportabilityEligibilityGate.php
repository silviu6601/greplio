<?php

namespace App\Services\Greplio\Reportability;

use App\Constants\ReportabilityPolicyCategory;
use App\Constants\ReportabilityVerdict;
use App\Constants\ReviewReportabilityCategory;
use Illuminate\Support\Str;

/**
 * Step 39A — the deterministic, evidence-gated eligibility contract.
 *
 * Precision over recall. An AI candidate never becomes a customer case on its
 * own: the persisted evidence must satisfy the explicit per-category gate
 * below. Negative sentiment, a low star rating or an unpleasant tone are never
 * evidence of a Google policy issue.
 *
 * Categories Greplio can support from the evidence it actually persists are
 * listed in contract(); everything else stays unsupported and never becomes a
 * customer-visible case.
 */
class ReportabilityEligibilityGate
{
    public const SUFFICIENT_STRONG = 'STRONG';

    public const SUFFICIENT_POSSIBLE = 'POSSIBLE';

    public const SUFFICIENT_INSUFFICIENT = 'INSUFFICIENT';

    /** Google policy reference used for every supported category. */
    public const POLICY_REFERENCE = ReportabilityPolicyCategory::SOURCE_URL;

    public const POLICY_VERSION = 'google-ugc-2026-09';

    /**
     * @var array<int, string>
     */
    private const PROFANITY = [
        'fuck', 'fucking', 'shit', 'bullshit', 'asshole', 'bastard', 'bitch',
        'cunt', 'dickhead', 'prick', 'wanker', 'moron', 'idiot', 'scumbag',
    ];

    /**
     * @var array<int, string>
     */
    private const PRIVATE_DETAIL_SIGNALS = [
        'phone number', 'mobile number', 'address', 'home address', 'email',
        'medical', 'diagnosis', 'hospital', 'medication', 'salary', 'bank',
        'credit card', 'passport', 'id number', 'social security', 'ssn',
        'court', 'arrested', 'police report', 'affair', 'divorce', 'pregnant',
    ];

    /**
     * @var array<int, string>
     */
    private const THREAT_OR_HARASSMENT_SIGNALS = [
        'i will kill', 'kill you', 'you will pay', 'we will find you',
        'watch your back', 'stupid woman', 'stupid man', 'you people',
        'go back to your country',
    ];

    /**
     * @var array<int, string>
     */
    private const SOLICITATION_SIGNALS = [
        'visit my website', 'call now', 'promo code', 'discount code',
        'buy now', 'best prices', 'click here', 'whatsapp me', 'dm me',
    ];

    /**
     * @var array<int, string>
     */
    private const OFF_TOPIC_SIGNALS = [
        'wrong business', 'wrong location', 'wrong company', 'politics',
        'election', 'government', 'not about this business',
    ];

    /**
     * The supported policy contract (internal summaries only, no long quotes).
     *
     * @return array<int, array<string, mixed>>
     */
    public function contract(): array
    {
        return [
            [
                'POLICY_KEY' => 'PERSONAL_INFORMATION',
                'CUSTOMER_LABEL' => __('Personal information'),
                'GOOGLE_POLICY_REFERENCE' => self::POLICY_REFERENCE.' (personal information)',
                'SUPPORTED_BY_GREPLIO' => 'yes',
                'EVIDENCE_REQUIRED' => 'An identifiable living person AND a plausible private-information concern stated in the review text.',
                'AUTO_SURFACE_THRESHOLD' => 'POSSIBLE (a bare name is INSUFFICIENT)',
            ],
            [
                'POLICY_KEY' => 'PROFANITY_OR_OFFENSIVE_CONTENT',
                'CUSTOMER_LABEL' => __('Profanity or offensive language'),
                'GOOGLE_POLICY_REFERENCE' => self::POLICY_REFERENCE.' (obscenity and profanity)',
                'SUPPORTED_BY_GREPLIO' => 'yes',
                'EVIDENCE_REQUIRED' => 'The exact profane text must be present in the review.',
                'AUTO_SURFACE_THRESHOLD' => 'STRONG when the exact text is present',
            ],
            [
                'POLICY_KEY' => 'HARASSMENT_OR_BULLYING',
                'CUSTOMER_LABEL' => __('Harassment or bullying'),
                'GOOGLE_POLICY_REFERENCE' => self::POLICY_REFERENCE.' (harassment and bullying)',
                'SUPPORTED_BY_GREPLIO' => 'yes',
                'EVIDENCE_REQUIRED' => 'A directed threat, sustained personal attack or targeted abusive language.',
                'AUTO_SURFACE_THRESHOLD' => 'POSSIBLE (a harsh service complaint is INSUFFICIENT)',
            ],
            [
                'POLICY_KEY' => 'ADVERTISING_AND_SOLICITATION',
                'CUSTOMER_LABEL' => __('Advertising or solicitation'),
                'GOOGLE_POLICY_REFERENCE' => self::POLICY_REFERENCE.' (advertising and solicitation)',
                'SUPPORTED_BY_GREPLIO' => 'yes',
                'EVIDENCE_REQUIRED' => 'Promotional or contact-seeking text unrelated to a genuine visit.',
                'AUTO_SURFACE_THRESHOLD' => 'POSSIBLE',
            ],
            [
                'POLICY_KEY' => 'OFF_TOPIC',
                'CUSTOMER_LABEL' => __('Off-topic content'),
                'GOOGLE_POLICY_REFERENCE' => self::POLICY_REFERENCE.' (off-topic content)',
                'SUPPORTED_BY_GREPLIO' => 'yes',
                'EVIDENCE_REQUIRED' => 'The review is explicitly about a different business, place or subject.',
                'AUTO_SURFACE_THRESHOLD' => 'POSSIBLE',
            ],
            [
                'POLICY_KEY' => 'UNCLEAR_CONTENT',
                'CUSTOMER_LABEL' => __('Unclear content'),
                'GOOGLE_POLICY_REFERENCE' => self::POLICY_REFERENCE.' (unclear content)',
                'SUPPORTED_BY_GREPLIO' => 'yes',
                'EVIDENCE_REQUIRED' => 'The text genuinely carries no discernible meaning (not merely poor grammar).',
                'AUTO_SURFACE_THRESHOLD' => 'POSSIBLE (comprehensible complaints are INSUFFICIENT)',
            ],
            [
                'POLICY_KEY' => 'FAKE_ENGAGEMENT_OR_SPAM',
                'CUSTOMER_LABEL' => __('Fake engagement or conflict of interest'),
                'GOOGLE_POLICY_REFERENCE' => self::POLICY_REFERENCE.' (fake and misleading content)',
                'SUPPORTED_BY_GREPLIO' => 'no (text alone is never enough)',
                'EVIDENCE_REQUIRED' => 'Non-text corroboration: known duplicate contribution or a stored, trusted affiliation/pattern fact.',
                'AUTO_SURFACE_THRESHOLD' => 'INSUFFICIENT without non-text corroboration',
            ],
            [
                'POLICY_KEY' => 'SEXUALLY_EXPLICIT_CONTENT',
                'CUSTOMER_LABEL' => __('Sexually explicit content'),
                'GOOGLE_POLICY_REFERENCE' => self::POLICY_REFERENCE.' (sexually explicit content)',
                'SUPPORTED_BY_GREPLIO' => 'no',
                'EVIDENCE_REQUIRED' => 'Not reliably detectable from the review evidence Greplio stores.',
                'AUTO_SURFACE_THRESHOLD' => 'never auto-surfaced',
            ],
            [
                'POLICY_KEY' => 'DANGEROUS_OR_ILLEGAL_CONTENT',
                'CUSTOMER_LABEL' => __('Dangerous or illegal content'),
                'GOOGLE_POLICY_REFERENCE' => self::POLICY_REFERENCE.' (dangerous or illegal content)',
                'SUPPORTED_BY_GREPLIO' => 'no',
                'EVIDENCE_REQUIRED' => 'Legal/context determination beyond review evidence.',
                'AUTO_SURFACE_THRESHOLD' => 'never auto-surfaced',
            ],
        ];
    }

    /**
     * @param  array<int, string>  $evidence
     * @param  array<string, mixed>  $corroboration  Non-text, trusted facts (duplicate contribution, stored affiliation).
     * @return array{sufficiency: string, reasons: array<int, string>, evidence: array<int, string>, policy_key: string|null, policy_version: string}
     */
    public function evaluate(?string $category, string $reviewText, array $evidence = [], array $corroboration = []): array
    {
        $text = trim($reviewText);
        $lower = Str::lower($text);
        $category = $this->normalizeCategory($category);

        [$sufficiency, $reasons] = match ($category) {
            'personal_information' => $this->personalInformation($text, $lower, $evidence),
            'profanity' => $this->profanity($lower, $text),
            'harassment' => $this->harassment($lower),
            'advertising' => $this->keywordGate($lower, self::SOLICITATION_SIGNALS, 'promotional or contact-seeking text'),
            'off_topic' => $this->keywordGate($lower, self::OFF_TOPIC_SIGNALS, 'explicitly about another business or subject'),
            'unclear_content' => $this->unclearContent($text),
            'fake_engagement' => $this->fakeEngagement($corroboration),
            default => [self::SUFFICIENT_INSUFFICIENT, [__('This policy category is not supported by the review evidence Greplio holds.')]],
        };

        return [
            'sufficiency' => $sufficiency,
            'reasons' => $reasons,
            'evidence' => array_values(array_filter(array_map('strval', $evidence))),
            'policy_key' => $category,
            'policy_version' => self::POLICY_VERSION,
        ];
    }

    /**
     * INSUFFICIENT evidence can never be a customer-visible case.
     */
    public function verdictFor(array $gate, string $aiVerdict): string
    {
        if ($gate['sufficiency'] === self::SUFFICIENT_INSUFFICIENT) {
            return ReportabilityVerdict::NOT_ENOUGH_EVIDENCE;
        }

        if ($gate['sufficiency'] === self::SUFFICIENT_POSSIBLE && $aiVerdict === ReportabilityVerdict::STRONG_CASE) {
            return ReportabilityVerdict::POSSIBLE_CASE;
        }

        return $aiVerdict;
    }

    public function isVisibleCase(array $gate): bool
    {
        return in_array($gate['sufficiency'], [self::SUFFICIENT_STRONG, self::SUFFICIENT_POSSIBLE], true);
    }

    /**
     * @return array{0: string, 1: array<int, string>}
     */
    private function personalInformation(string $text, string $lower, array $evidence): array
    {
        $hasPerson = $this->hasIdentifiablePerson($text, $evidence);

        if (! $hasPerson) {
            return [self::SUFFICIENT_INSUFFICIENT, [__('No identifiable living person is evidenced in the review.')]];
        }

        foreach (self::PRIVATE_DETAIL_SIGNALS as $signal) {
            if (str_contains($lower, $signal)) {
                return [self::SUFFICIENT_POSSIBLE, [
                    __('The review names a person and includes a private detail (:detail).', ['detail' => $signal]),
                    __('Consent is unknown — the review may be reported only if the person\'s private information is genuinely exposed.'),
                ]];
            }
        }

        return [self::SUFFICIENT_INSUFFICIENT, [
            __('A person is named but no private or sensitive information is described.'),
            __('An ordinary name reference is not a personal-information violation, and consent cannot be inferred either way.'),
        ]];
    }

    private function hasIdentifiablePerson(string $text, array $evidence): bool
    {
        $haystack = $text.' '.implode(' ', array_map('strval', $evidence));

        // A capitalised two-word name (or a capitalised first name after a
        // person reference) is the minimum identifiable-person signal.
        return (bool) preg_match('/\b[A-Z][a-z]{2,}\s+[A-Z][a-z]{2,}\b/u', $haystack);
    }

    /**
     * @return array{0: string, 1: array<int, string>}
     */
    private function profanity(string $lower, string $text): array
    {
        foreach (self::PROFANITY as $word) {
            if (preg_match('/\b'.preg_quote($word, '/').'\b/u', $lower) === 1) {
                return [self::SUFFICIENT_POSSIBLE, [
                    __('The review contains the profane word ":word".', ['word' => $word]),
                    __('The exact text is the evidence; no intent is inferred.'),
                ]];
            }
        }

        return [self::SUFFICIENT_INSUFFICIENT, [__('No profane text is present in the review.')]];
    }

    /**
     * @return array{0: string, 1: array<int, string>}
     */
    private function harassment(string $lower): array
    {
        foreach (self::THREAT_OR_HARASSMENT_SIGNALS as $signal) {
            if (str_contains($lower, $signal)) {
                return [self::SUFFICIENT_POSSIBLE, [__('The review contains a directed threat or targeted attack: ":signal".', ['signal' => $signal])]];
            }
        }

        return [self::SUFFICIENT_INSUFFICIENT, [__('A harsh or angry service opinion is not harassment; no directed attack or threat is evidenced.')]];
    }

    /**
     * @param  array<int, string>  $signals
     * @return array{0: string, 1: array<int, string>}
     */
    private function keywordGate(string $lower, array $signals, string $description): array
    {
        foreach ($signals as $signal) {
            if (str_contains($lower, $signal)) {
                return [self::SUFFICIENT_POSSIBLE, [__('The review contains :description: ":signal".', ['description' => $description, 'signal' => $signal])]];
            }
        }

        return [self::SUFFICIENT_INSUFFICIENT, [__('The review does not evidence this policy issue.')]];
    }

    /**
     * @return array{0: string, 1: array<int, string>}
     */
    private function unclearContent(string $text): array
    {
        if ($text === '') {
            return [self::SUFFICIENT_INSUFFICIENT, [__('An empty review body is not unclear content.')]];
        }

        $letters = preg_replace('/[^\p{L}]+/u', '', $text) ?? '';
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $realWords = array_filter($words, fn (string $word): bool => preg_match('/^[\p{L}]{3,}$/u', $word) === 1);

        // Genuinely meaningless: almost no letters, or keyboard-mash style.
        if (mb_strlen($letters) < 4) {
            return [self::SUFFICIENT_POSSIBLE, [__('The review carries almost no readable letters.')]];
        }

        if (preg_match('/[bcdfghjklmnpqrstvwxz]{6,}/i', $letters) === 1) {
            return [self::SUFFICIENT_POSSIBLE, [__('The review contains a keyboard-mash style string with no readable words.')]];
        }

        $vowels = preg_match_all('/[aeiouy]/iu', $letters);
        if (mb_strlen($letters) >= 8 && $vowels / max(1, mb_strlen($letters)) < 0.3) {
            return [self::SUFFICIENT_POSSIBLE, [__('The review text has no readable word structure (keyboard-mash style).')]];
        }

        // Broken grammar with readable, meaningful words stays a review.
        if (count($realWords) >= 3) {
            return [self::SUFFICIENT_INSUFFICIENT, [
                __('The review contains readable words and a discernible subject; poor grammar alone is not unclear content.'),
            ]];
        }

        return [self::SUFFICIENT_INSUFFICIENT, [__('The review is short but still readable; unclear content requires genuinely indeterminate text.')]];
    }

    /**
     * Fake engagement can never be decided from review text alone.
     *
     * @return array{0: string, 1: array<int, string>}
     */
    private function fakeEngagement(array $corroboration): array
    {
        $supported = (bool) ($corroboration['duplicate_contribution'] ?? false)
            || (bool) ($corroboration['trusted_affiliation'] ?? false)
            || (bool) ($corroboration['provider_pattern'] ?? false);

        if (! $supported) {
            return [self::SUFFICIENT_INSUFFICIENT, [
                __('No non-text corroboration (duplicate contribution, stored affiliation or provider pattern) exists for this review.'),
                __('Review text alone never proves fake engagement, conflict of interest or a competitor.'),
            ]];
        }

        return [self::SUFFICIENT_POSSIBLE, [__('Greplio holds non-text corroboration for this review.')]];
    }

    private function normalizeCategory(?string $category): string
    {
        return match ($category) {
            ReviewReportabilityCategory::PERSONAL_INFORMATION_OR_PRIVACY, ReportabilityPolicyCategory::PERSONAL_INFORMATION, 'personal_information' => 'personal_information',
            ReviewReportabilityCategory::PROFANITY_OR_OFFENSIVE_CONTENT, ReportabilityPolicyCategory::OBSCENITY_AND_PROFANITY, 'profanity_or_offensive_content', 'profanity' => 'profanity',
            ReviewReportabilityCategory::HARASSMENT_OR_BULLYING, ReportabilityPolicyCategory::HARASSMENT, 'harassment_or_bullying', 'harassment' => 'harassment',
            ReviewReportabilityCategory::FAKE_ENGAGEMENT_OR_SPAM,
            ReviewReportabilityCategory::CONFLICT_OF_INTEREST,
            ReviewReportabilityCategory::RATING_MANIPULATION,
            ReviewReportabilityCategory::INCENTIVIZED_OR_BIASED_REVIEWS,
            ReportabilityPolicyCategory::FAKE_ENGAGEMENT,
            'fake_engagement' => 'fake_engagement',
            ReportabilityPolicyCategory::ADVERTISING_AND_SOLICITATION, 'advertising_and_solicitation' => 'advertising',
            ReviewReportabilityCategory::OFF_TOPIC, 'off_topic' => 'off_topic',
            ReportabilityPolicyCategory::UNCLEAR_CONTENT, 'unclear_content' => 'unclear_content',
            default => 'unsupported',
        };
    }
}
