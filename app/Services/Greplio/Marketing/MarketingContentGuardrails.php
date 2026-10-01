<?php

namespace App\Services\Greplio\Marketing;

/**
 * Shared product-truth guardrails for the Greplio marketing prompts.
 *
 * These lines state the same rules the deterministic MarketingClaimValidator
 * enforces, so the model is told the truth before it writes and the validator
 * only has to catch model drift. Deliberately short: the schema, reference
 * packet and claim rules carry the rest.
 */
final class MarketingContentGuardrails
{
    /**
     * @return array<int, string>
     */
    public static function promptLines(): array
    {
        return [
            'NEVER SAY OR IMPLY: Greplio automatically publishes review replies or automatically replies to customers; Greplio guarantees higher rankings, review growth, review removal, business outcomes or SEO visibility; Greplio gets businesses more 5-star reviews.',
            'Do not use the word "guarantee" (or "guaranteed") anywhere. Describe what Greplio does, not what it guarantees.',
            'Canonical wording to use instead:',
            '- Review replies: Greplio PREPARES review reply drafts. A human approves and publishes them; the approval gate stays.',
            '- Review growth: Greplio helps businesses build a consistent process for asking genuine customers for honest reviews.',
            '- Ranking / local SEO: Greplio monitors and surfaces opportunities. It does not guarantee rankings.',
            '- Reportable reviews: Greplio identifies plausible policy reasons. The business decides whether to report; Google makes the final decision.',
            'GOOD: "Greplio prepares review reply drafts for your team to approve." BAD: "Greplio automatically replies to every review."',
            'GOOD: "Greplio helps you build a consistent process for asking genuine customers for honest reviews." BAD: "Greplio gets businesses more 5-star reviews."',
            'GOOD: "Greplio surfaces local SEO opportunities and does not guarantee rankings." BAD: "Greplio guarantees higher Google rankings."',
        ];
    }
}
