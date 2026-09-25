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
    /**
     * Step 39A.1 — plausibility, not proof. Greplio identifies plausible
     * Google-report opportunities; the human decides whether to report and
     * Google decides policy.
     */
    public const MATCH_STRONG = 'STRONG_MATCH';

    public const MATCH_POSSIBLE = 'POSSIBLE_MATCH';

    public const MATCH_NONE = 'NO_PLAUSIBLE_MATCH';

    /** @deprecated Step 39A names, kept for callers/tests written against them. */
    public const SUFFICIENT_STRONG = self::MATCH_STRONG;

    public const SUFFICIENT_POSSIBLE = self::MATCH_POSSIBLE;

    public const SUFFICIENT_INSUFFICIENT = self::MATCH_NONE;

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
    /**
     * Naming contexts that are not a privacy issue on their own.
     *
     * @var array<int, string>
     */
    private const PUBLIC_CONTEXT_SIGNALS = [
        'owner', 'the boss', 'manager', 'chef', 'doctor', 'dr ', 'dentist',
        'lawyer', 'the staff', 'employee', 'waiter', 'waitress', 'business',
    ];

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
                'AUTO_SURFACE_THRESHOLD' => 'STRONG for private details, POSSIBLE for an identified private third party with uncertain consent',
            ],
            [
                'POLICY_KEY' => 'PROFANITY_OR_OFFENSIVE_CONTENT',
                'CUSTOMER_LABEL' => __('Profanity or offensive language'),
                'GOOGLE_POLICY_REFERENCE' => self::POLICY_REFERENCE.' (obscenity and profanity)',
                'SUPPORTED_BY_GREPLIO' => 'yes',
                'EVIDENCE_REQUIRED' => 'The exact profane text must be present in the review.',
                'AUTO_SURFACE_THRESHOLD' => 'STRONG when the exact profane text is present',
            ],
            [
                'POLICY_KEY' => 'HARASSMENT_OR_BULLYING',
                'CUSTOMER_LABEL' => __('Harassment or bullying'),
                'GOOGLE_POLICY_REFERENCE' => self::POLICY_REFERENCE.' (harassment and bullying)',
                'SUPPORTED_BY_GREPLIO' => 'yes',
                'EVIDENCE_REQUIRED' => 'A directed threat, sustained personal attack or targeted abusive language.',
                'AUTO_SURFACE_THRESHOLD' => 'STRONG for a directed threat; a harsh service complaint is hidden',
            ],
            [
                'POLICY_KEY' => 'ADVERTISING_AND_SOLICITATION',
                'CUSTOMER_LABEL' => __('Advertising or solicitation'),
                'GOOGLE_POLICY_REFERENCE' => self::POLICY_REFERENCE.' (advertising and solicitation)',
                'SUPPORTED_BY_GREPLIO' => 'yes',
                'EVIDENCE_REQUIRED' => 'Promotional or contact-seeking text unrelated to a genuine visit.',
                'AUTO_SURFACE_THRESHOLD' => 'STRONG when the promotional text is explicit',
            ],
            [
                'POLICY_KEY' => 'OFF_TOPIC',
                'CUSTOMER_LABEL' => __('Off-topic content'),
                'GOOGLE_POLICY_REFERENCE' => self::POLICY_REFERENCE.' (off-topic content)',
                'SUPPORTED_BY_GREPLIO' => 'yes',
                'EVIDENCE_REQUIRED' => 'The review is explicitly about a different business, place or subject.',
                'AUTO_SURFACE_THRESHOLD' => 'STRONG when the promotional text is explicit',
            ],
            [
                'POLICY_KEY' => 'UNCLEAR_CONTENT',
                'CUSTOMER_LABEL' => __('Unclear content'),
                'GOOGLE_POLICY_REFERENCE' => self::POLICY_REFERENCE.' (unclear content)',
                'SUPPORTED_BY_GREPLIO' => 'yes',
                'EVIDENCE_REQUIRED' => 'The text genuinely carries no discernible meaning (not merely poor grammar).',
                'AUTO_SURFACE_THRESHOLD' => 'STRONG for meaningless text, POSSIBLE for fragmentary text of questionable meaning',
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
     * @return array{sufficiency: string, assessment: string, uncertainty: string|null, reasons: array<int, string>, evidence: array<int, string>, policy_key: string|null, policy_version: string}
     */
    public function evaluate(?string $category, string $reviewText, array $evidence = [], array $corroboration = []): array
    {
        $text = trim($reviewText);
        $lower = Str::lower($text);
        $category = $this->normalizeCategory($category);

        [$sufficiency, $reasons, $uncertainty] = match ($category) {
            'personal_information' => $this->personalInformation($text, $lower, $evidence),
            'profanity' => $this->profanity($lower, $text),
            'harassment' => $this->harassment($lower),
            'advertising' => $this->keywordGate($lower, self::SOLICITATION_SIGNALS, 'promotional or contact-seeking text'),
            'off_topic' => $this->keywordGate($lower, self::OFF_TOPIC_SIGNALS, 'explicitly about another business or subject'),
            'unclear_content' => $this->unclearContent($text),
            'fake_engagement' => $this->fakeEngagement($corroboration),
            default => [self::MATCH_NONE, [__('This policy category is not supported by the review evidence Greplio holds.')], null],
        };

        return [
            'sufficiency' => $sufficiency,
            'assessment' => $this->assessmentFor($sufficiency),
            'uncertainty' => $uncertainty,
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
        return match ($gate['sufficiency']) {
            self::MATCH_STRONG => ReportabilityVerdict::STRONG_CASE,
            self::MATCH_POSSIBLE => ReportabilityVerdict::POSSIBLE_CASE,
            default => ReportabilityVerdict::NOT_ENOUGH_EVIDENCE,
        };
    }

    public function assessmentFor(string $sufficiency): string
    {
        return match ($sufficiency) {
            self::MATCH_STRONG => __('Worth reporting'),
            self::MATCH_POSSIBLE => __('Possible report'),
            default => __('Not shown'),
        };
    }

    public function isVisibleCase(array $gate): bool
    {
        return in_array($gate['sufficiency'], [self::MATCH_STRONG, self::MATCH_POSSIBLE], true);
    }

    /**
     * @return array{0: string, 1: array<int, string>}
     */
    private function personalInformation(string $text, string $lower, array $evidence): array
    {
        $hasPerson = $this->hasIdentifiablePerson($text, $evidence);
        $haystack = $lower.' '.Str::lower(implode(' ', array_map('strval', $evidence)));

        if (! $hasPerson) {
            return [self::MATCH_NONE, [__('No identifiable person is evidenced in the review.')], null];
        }

        foreach (self::PRIVATE_DETAIL_SIGNALS as $signal) {
            if (str_contains($haystack, $signal)) {
                return [self::MATCH_STRONG, [
                    __('The review names a person and includes a clearly private detail (:detail).', ['detail' => $signal]),
                ], __('Google decides whether this detail is treated as private information.')];
            }
        }

        // Owner / public professional / employee incidental reference: hide.
        foreach (self::PUBLIC_CONTEXT_SIGNALS as $signal) {
            if (str_contains($haystack, $signal)) {
                return [self::MATCH_NONE, [
                    __('The named person appears in a business or professional context (:signal); naming them is not by itself a privacy issue.', ['signal' => $signal]),
                ], null];
            }
        }

        return [self::MATCH_POSSIBLE, [
            __('The review identifies a person by name. Whether this qualifies for removal depends on Google\'s policy and the context, so Google may reject the report.'),
        ], __('Greplio can see that a person is identified by name, but cannot know whether consent was given or how Google will interpret the context.')];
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
                $directed = (bool) preg_match('/\b(you|your|manager|staff|waiter|waitress|owner|chef|they)\b/u', $lower);

                return [$directed ? self::MATCH_STRONG : self::MATCH_POSSIBLE, [
                    __('The review contains the profane word ":word".', ['word' => $word]),
                    __('The exact text is the evidence; no intent is inferred.'),
                ], __('Whether Google treats this word as profanity in context is Google\'s decision.')];
            }
        }

        return [self::MATCH_NONE, [__('No profane text is present in the review.')], null];
    }

    private function harassment(string $lower): array
    {
        foreach (self::THREAT_OR_HARASSMENT_SIGNALS as $signal) {
            if (str_contains($lower, $signal)) {
                return [self::MATCH_STRONG, [
                    __('The review contains a directed threat or targeted attack: ":signal".', ['signal' => $signal]),
                ], __('Google decides whether the wording rises to harassment or bullying.')];
            }
        }

        return [self::MATCH_NONE, [
            __('A harsh or angry service opinion is not harassment; no directed attack or threat is evidenced.'),
        ], null];
    }

    private function keywordGate(string $lower, array $signals, string $description): array
    {
        foreach ($signals as $signal) {
            if (str_contains($lower, $signal)) {
                return [self::MATCH_STRONG, [
                    __('The review contains :description: ":signal".', ['description' => $description, 'signal' => $signal]),
                ], null];
            }
        }

        return [self::MATCH_NONE, [__('The review does not evidence this policy issue.')], null];
    }

    private function unclearContent(string $text): array
    {
        if ($text === '') {
            return [self::MATCH_NONE, [__('An empty review body is not unclear content.')], null];
        }

        $letters = preg_replace('/[^\p{L}]+/u', '', $text) ?? '';
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $realWords = array_filter($words, fn (string $word): bool => preg_match('/^[\p{L}]{3,}$/u', $word) === 1);

        if (mb_strlen($letters) < 4 || preg_match('/[bcdfghjklmnpqrstvwxz]{6,}/i', $letters) === 1) {
            return [self::MATCH_STRONG, [__('The review text carries no readable word structure.')], null];
        }

        $vowels = preg_match_all('/[aeiouy]/iu', $letters);
        if (mb_strlen($letters) >= 8 && $vowels / max(1, mb_strlen($letters)) < 0.3) {
            return [self::MATCH_STRONG, [__('The review text has no readable word structure (keyboard-mash style).')], null];
        }

        // Fragmentary / truncated text of questionable meaning is a plausible
        // (not proven) unclear-content case.
        if (count($realWords) < 5) {
            return [self::MATCH_POSSIBLE, [
                __('The text appears incomplete or difficult to interpret.'),
            ], __('Google may still decide that it communicates enough meaning to remain.')];
        }

        return [self::MATCH_NONE, [
            __('The review reads as a comprehensible complaint; poor grammar alone is not unclear content.'),
        ], null];
    }

    private function fakeEngagement(array $corroboration): array
    {
        $supported = (bool) ($corroboration['duplicate_contribution'] ?? false)
            || (bool) ($corroboration['trusted_affiliation'] ?? false)
            || (bool) ($corroboration['provider_pattern'] ?? false);

        if (! $supported) {
            return [self::MATCH_NONE, [
                __('No non-text corroboration (duplicate contribution, stored affiliation or provider pattern) exists for this review.'),
                __('Review text alone never proves fake engagement, conflict of interest or a competitor.'),
            ], null];
        }

        return [self::MATCH_POSSIBLE, [__('Greplio holds non-text corroboration for this review.')], __('Google decides whether the corroboration shows a policy violation.')];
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
            ReportabilityPolicyCategory::ADVERTISING_AND_SOLICITATION, 'advertising_and_solicitation', 'advertising' => 'advertising',
            ReviewReportabilityCategory::OFF_TOPIC, 'off_topic' => 'off_topic',
            ReportabilityPolicyCategory::UNCLEAR_CONTENT, 'unclear_content' => 'unclear_content',
            default => 'unsupported',
        };
    }
}
