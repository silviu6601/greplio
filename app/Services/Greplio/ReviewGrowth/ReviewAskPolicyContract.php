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
        'required number of reviews', 'mention my name', 'say something positive',
        'write something positive', 'improve our rating', 'boost our rating',
        'filter negative', 'discourage negative', 'remove negative reviews',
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
    public static function evaluate(array $module): array
    {
        $violations = [];

        /*
         * The avoid[] section intentionally names prohibited practices (for
         * example "offering a discount for a review"), so it is validated
         * structurally and excluded from the positive-instruction scan.
         */
        $scannable = $module;
        unset($scannable['avoid']);

        $text = Str::lower(self::flattenText($scannable));

        if (trim($text) === '') {
            return ['compliant' => false, 'violations' => [__('The module is empty.')], 'version' => self::VERSION];
        }

        foreach (self::BLOCKED_PHRASES as $phrase) {
            if (self::mentionsDisallowedConcept($text, $phrase)) {
                $violations[] = __('Disallowed concept: ":phrase".', ['phrase' => $phrase]);
            }
        }

        foreach (self::SELECTIVE_PATTERNS as $pattern) {
            if (str_contains($text, $pattern)) {
                $violations[] = __('Selective asking is not allowed (":pattern"); invite every customer consistently instead.', ['pattern' => $pattern]);
            }
        }

        $statesConsistency = false;

        foreach (self::NON_SELECTIVE_PHRASINGS as $phrasing) {
            if (str_contains($text, $phrasing)) {
                $statesConsistency = true;
                break;
            }
        }

        if (! $statesConsistency) {
            $violations[] = __('The module must state the non-selective, consistent asking process (for example "invite every customer consistently after a completed interaction").');
        }

        foreach ((array) ($module['avoid'] ?? []) as $entry) {
            if (! is_array($entry) || trim((string) ($entry['behavior'] ?? '')) === '' || trim((string) ($entry['reason'] ?? '')) === '') {
                $violations[] = __('Every "what not to do" entry needs a behaviour and a reason.');
            }
        }

        return [
            'compliant' => $violations === [],
            'violations' => $violations,
            'version' => self::VERSION,
        ];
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
