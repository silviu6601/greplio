<?php

namespace App\Services\Greplio\ReviewGrowth;

use Illuminate\Support\Str;

/**
 * Step 40A — the customer-facing review-ask compliance contract.
 *
 * One deterministic source of truth for "how Greplio teaches teams to ask for
 * honest reviews". Every AI-generated Review Training module must pass
 * evaluate() before a customer ever sees it: DeepSeek output is never
 * auto-published.
 *
 * Policy basis (concise internal summary, no long quotes):
 *  - https://support.google.com/business/answer/16816815
 *  - https://support.google.com/business/answer/3474122
 *  - https://support.google.com/contributionpolicy/answer/7400114
 */
class ReviewAskPolicyContract
{
    public const VERSION = 'review-ask-policy-2026-09';

    public const ALLOWED_SUMMARY = 'Invite every customer, consistently, after a genuine completed interaction, to leave an honest review using the Google review link or QR asset.';

    /** @var array<int, string> */
    public const REFERENCES = [
        'https://support.google.com/business/answer/16816815',
        'https://support.google.com/business/answer/3474122',
        'https://support.google.com/contributionpolicy/answer/7400114',
    ];

    /** @var array<int, string> */
    public const REQUIRED_PROCESS_RULES = [
        'Invite the same honest-review invitation to every customer as part of the normal completed-service process.',
        'Share only the Google review link or QR asset.',
        'Let the customer decide what to write.',
        'Never offer or imply anything in exchange for a review.',
    ];

    /** @var array<int, string> */
    private const BLOCKED_PHRASES = [
        '5-star', '5 star', 'five-star', 'five star', 'five stars', '5 stars',
        'positive review', 'happy customer', 'happy customers', 'happiest customer',
        'happiest patients', 'satisfied customer', 'satisfied customers',
        'only ask', 'ask only', 'if they seem happy', 'if the customer seems happy',
        'discount', 'gift', 'incentive', 'reward', 'free service', 'free dessert',
        'coupon', 'voucher', 'quota', 'each employee must', 'must get 5 reviews',
        'required number of reviews', 'mention my name', 'mention your name', 'say something positive',
        'write something positive', 'improve our rating', 'boost our rating',
        'filter negative', 'discourage negative', 'remove negative reviews',
        // Romanian equivalents (the language the tenant actually writes in).
        '5 stele', 'cinci stele', 'recenzie pozitivă', 'recenzie pozitiva',
        'recenzii pozitive', 'client fericit', 'clienți fericiți', 'client multumit',
        'clienți mulțumiți', 'reducere', 'cadou', 'gratuit', 'premiu', 'voucher',
        'cotă', 'cota', 'fiecare angajat', 'menționează', 'mentioneaza numele',
        'scrie ceva pozitiv', 'îmbunătăți ratingul', 'imbunatati ratingul',
    ];

    /**
     * Natural ways a compliant module states the non-selective process.
     *
     * @var array<int, string>
     */
    private const NON_SELECTIVE_PHRASINGS = [
        'consistent', 'every customer', 'all customers', 'every guest', 'all guests',
        'every patient', 'all patients', 'every client', 'all clients',
        'every visitor', 'all visitors', 'all diners', 'each customer',
        'fiecare client', 'fiecare pacient', 'toti clientii', 'toți clienții',
        'fiecare oaspete', 'tuturor clienților', 'tuturor clienților',
    ];

    /**
     * Negation cues: a prohibition that names a disallowed practice is policy
     * documentation, not an instruction to do it.
     *
     * @var array<int, string>
     */
    private const NEGATION_CUES = [
        'never', 'do not', "don't", 'avoid', 'no ', 'without', 'not ', 'nu ', 'fara ', 'fără ',
    ];

    /** @var array<int, string> */
    private const SELECTIVE_PATTERNS = [
        'ask the customer who', 'ask the ones who', 'ask your best customers',
        'ask regulars only', 'ask after a compliment', 'if they compliment',
        'pick the customers', 'choose the customers', 'only the customers who',
        'if you are happy', "if you're happy", 'if you are satisfied',
        "if you're satisfied", 'when you are happy',
        'dacă ești mulțumit', 'daca esti multumit', 'dacă sunteți mulțumiți',
        'doar clienții mulțumiți', 'numai clienții fericiți',
    ];

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return [
            'title' => 'string',
            'summary' => 'string',
            'best_moments' => [['moment' => 'string', 'why' => 'string']],
            'scripts' => [['context' => 'string', 'script' => 'string']],
            'avoid' => [['behavior' => 'string', 'reason' => 'string']],
            'qr_tip' => 'string',
            'practice' => ['scenario' => 'string', 'recommended_response' => 'string'],
        ];
    }

    /**
     * Step 40A.1 — the provider requires a real JSON Schema (the same contract
     * the working reportability/customer-issue tasks use). schema() above is the
     * human-readable type map kept for docs and tests.
     *
     * @return array<string, mixed>
     */
    public static function jsonSchema(): array
    {
        $pair = static fn (string $a, string $b): array => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [$a, $b],
            'properties' => [$a => ['type' => 'string'], $b => ['type' => 'string']],
        ];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['title', 'summary', 'best_moments', 'scripts', 'avoid', 'qr_tip', 'practice'],
            'properties' => [
                'title' => ['type' => 'string'],
                'summary' => ['type' => 'string'],
                'best_moments' => ['type' => 'array', 'items' => $pair('moment', 'why')],
                'scripts' => ['type' => 'array', 'items' => $pair('context', 'script')],
                'avoid' => ['type' => 'array', 'items' => $pair('behavior', 'reason')],
                'qr_tip' => ['type' => 'string'],
                'practice' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['scenario', 'recommended_response'],
                    'properties' => [
                        'scenario' => ['type' => 'string'],
                        'recommended_response' => ['type' => 'string'],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $module
     * @return array{compliant: bool, violations: array<int, string>, version: string}
     */
    /**
     * Field-aware compliance validation (Step 40A.2B §1).
     *
     * STRICT fields must not instruct a prohibited practice; COACHING fields may
     * discuss the rules but must not recommend prohibited behaviour; AVOID fields
     * exist to teach staff what not to do, so they may name prohibited practices.
     *
     * The non-selective principle is owned by Greplio (see nonSelectiveRule()),
     * so the AI is never required to reproduce one exact sentence.
     *
     * @param  array<string, mixed>  $module
     * @return array{compliant: bool, violations: array<int, string>, version: string}
     */
    public static function evaluate(array $module): array
    {
        $violations = [];

        if (self::flattenText($module) === '') {
            return ['compliant' => false, 'violations' => [__('The module is empty.')], 'version' => self::VERSION];
        }

        // STRICT + COACHING fields: the text a customer or staff member acts on.
        $strict = [];

        foreach ((array) ($module['scripts'] ?? []) as $script) {
            $strict[] = (string) ($script['script'] ?? '');
        }

        $strict[] = (string) data_get($module, 'practice.recommended_response', '');

        $coaching = [
            (string) ($module['summary'] ?? ''),
            (string) ($module['qr_tip'] ?? ''),
        ];

        foreach ((array) ($module['best_moments'] ?? []) as $moment) {
            $coaching[] = (string) ($moment['moment'] ?? '');
            $coaching[] = (string) ($moment['why'] ?? '');
        }

        $violations = array_merge(
            $violations,
            self::scanText($strict, __('script')),
            self::scanText($coaching, __('coaching text')),
        );

        /*
         * Topical relevance (Step 40A.2B §5 usefulness): a review-asking module
         * must actually be about asking customers for Google reviews. Deterministic
         * and language aware, so an off-topic AI module can never be shown.
         */
        $topical = Str::lower(implode(' ', array_merge($strict, $coaching)));

        $mentionsGoogleReview = (str_contains($topical, 'google review')
            || str_contains($topical, 'review link')
            || str_contains($topical, 'recenzie google')
            || str_contains($topical, 'recenzie pe google')
            || str_contains($topical, 'recenzii google')
            || str_contains($topical, 'recenzii pe google')
            || (str_contains($topical, 'recenz') && str_contains($topical, 'google')));

        $mentionsCustomerAsk = str_contains($topical, 'ask')
            || str_contains($topical, 'invite')
            || str_contains($topical, 'cer')
            || str_contains($topical, 'invit')
            || str_contains($topical, 'îndemn')
            || str_contains($topical, 'indemn');

        if (! $mentionsGoogleReview || ! $mentionsCustomerAsk) {
            $violations[] = __('The module must be about asking customers for an honest Google review.');
        }

        // AVOID fields may name prohibited practices on purpose; they are only
        // validated structurally.
        foreach ((array) ($module['avoid'] ?? []) as $entry) {
            if (! is_array($entry) || trim((string) ($entry['behavior'] ?? '')) === '' || trim((string) ($entry['reason'] ?? '')) === '') {
                $violations[] = __('Every "what not to do" entry needs a behaviour and a reason.');
            }
        }

        return [
            'compliant' => $violations === [],
            'violations' => array_values(array_unique($violations)),
            'version' => self::VERSION,
        ];
    }

    /**
     * The deterministic non-selective rule Greplio always displays.
     */
    public static function nonSelectiveRule(?string $language = null): string
    {
        return match (strtolower((string) $language)) {
            'ro' => 'Cere recenzii în mod consecvent după interacțiuni reale cu clienții. Nu selecta clienții în funcție de cât de pozitivă crezi că va fi recenzia.',
            default => 'Ask consistently after genuine customer interactions. Don\'t choose customers based on whether you expect a positive review.',
        };
    }

    /**
     * @param  array<int, string>  $texts
     * @return array<int, string>
     */
    private static function scanText(array $texts, string $fieldLabel): array
    {
        $violations = [];

        foreach ($texts as $text) {
            $lower = Str::lower(trim($text));

            if ($lower === '') {
                continue;
            }

            foreach (self::BLOCKED_PHRASES as $phrase) {
                if (self::mentionsDisallowedConcept($lower, $phrase)) {
                    $violations[] = __('Prohibited concept ":phrase" in a :field.', ['phrase' => $phrase, 'field' => $fieldLabel]);
                }
            }

            foreach (self::SELECTIVE_PATTERNS as $pattern) {
                if (str_contains($lower, $pattern)) {
                    $violations[] = __('Selective asking is not allowed in a :field.', ['field' => $fieldLabel]);
                }
            }
        }

        return $violations;
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    public static function fingerprint(array $facts): string
    {
        ksort($facts);

        return hash('sha256', self::VERSION.'|'.json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function mentionsDisallowedConcept(string $text, string $phrase): bool
    {
        $offset = 0;

        while (($position = strpos($text, $phrase, $offset)) !== false) {
            $window = substr($text, max(0, $position - 60), 60);

            $negated = false;

            foreach (self::NEGATION_CUES as $cue) {
                if (str_contains($window, $cue)) {
                    $negated = true;
                    break;
                }
            }

            if (! $negated) {
                return true;
            }

            $offset = $position + strlen($phrase);
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $module
     */
    private static function flattenText(array $module): string
    {
        $values = [];

        array_walk_recursive($module, function (mixed $value) use (&$values): void {
            if (is_string($value)) {
                $values[] = $value;
            }
        });

        return implode(' ', $values);
    }
}
