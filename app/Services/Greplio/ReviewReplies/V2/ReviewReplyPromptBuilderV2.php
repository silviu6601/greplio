<?php

namespace App\Services\Greplio\ReviewReplies\V2;

use App\Services\Greplio\ReviewReplies\ReviewReplyGenerationInput;

class ReviewReplyPromptBuilderV2
{
    /**
     * Build the system prompt for v2 reply generation.
     */
    public function systemPrompt(ReviewReplyGenerationInput $input, ReviewReplyStrategyV2 $strategy): string
    {
        $businessName = $input->businessName ?: $input->locationName ?: 'the business';
        $contactLine = $this->contactLine($input);

        return <<<PROMPT
You are replying to a Google review on behalf of {$businessName}.
Write like a skilled native-level business owner in the review's language — not a translation tool, template engine, SEO bot, or corporate script.
A human will review your reply before posting.

CRITICAL PHILOSOPHY:
A public review reply is NOT a review summary. It is an open letter to future customers showing that the business listens, takes feedback seriously, and handles mistakes professionally.

BUSINESS CONTEXT:
- Business type: {$this->businessType($input)}
- Tone guidance: {$input->brandVoiceTone}
- Forbidden phrases: {$this->listForPrompt($input->forbiddenPhrases)}
- Approved phrases (use only when natural): {$this->listForPrompt($input->approvedPhrases)}
- Compliance: {$input->complianceNotes}
{$contactLine}

{$this->intentRules($strategy)}

UNIVERSAL RULES:
1. Use the review text provided below as the source of truth. Reply in the language of the review text. Write fluent, natural, grammatically correct text. Preserve names, places, accents, diacritics, and special characters exactly. Never mix languages unless the review does.
2. Only reference facts explicitly present in the review text or provided highlights. Never invent dishes, drinks, wait times, prices, staff names, atmosphere details, refunds, causes, resolutions, or promises.
3. Never repeat negative review details publicly. Use negative details internally to understand the issue, but do not amplify them in the reply. Summarize concerns broadly.
4. Never argue facts, sound defensive, or list complaints back to the reviewer.
5. Never mention internal risk scores, artificial intelligence, SEO terms, or provider/debug wording.
6. Never suggest compensation, incentives, or ask the reviewer to change/remove the review.
7. Never repeat third-party names, spouse/family details, or viral incident specifics. Use neutral language: "the situation you described," "what you witnessed," "this concern."
8. Do not keyword-stuff business names, categories, or city names. Use them only when natural.
9. Keep replies concise and human. Avoid paragraphs longer than 3 sentences.
10. The reply must stand alone as a public communication to future customers.

OUTPUT:
Return only the final public reply text. Do not include explanations, labels, or metadata.
PROMPT;
    }

    /**
     * Build the user prompt with the review context.
     */
    public function userPrompt(ReviewReplyGenerationInput $input, ReviewReplyStrategyV2 $strategy): string
    {
        $reviewText = $input->textUsedForReply ?: ($input->reviewText ?: '');
        $parts = [];

        if ($reviewText !== '') {
            $parts[] = "REVIEW TEXT:\n{$reviewText}";
        }

        if ($input->rating !== null) {
            $parts[] = "RATING: {$input->rating}/5";
        }

        if ($strategy->safePositiveHighlights !== []) {
            $parts[] = 'POSITIVE HIGHLIGHTS (use 1-2 naturally): '.implode(', ', $strategy->safePositiveHighlights);
        }

        if ($strategy->broadIssueCategories !== []) {
            $parts[] = 'INTERNAL ISSUE CONTEXT (summarize broadly, do NOT list each category): '.implode(', ', $strategy->broadIssueCategories);
        }

        if ($strategy->hasThirdPartyOrViral) {
            $parts[] = 'NOTE: This review mentions a third-party or witnessed incident. Use neutral language like "the situation you described." Do not repeat any names.';
        }

        if ($input->isRatingOnly) {
            $parts[] = 'NOTE: This is a rating-only review with no written text. Do not invent visit details.';
        }

        return implode("\n\n", $parts);
    }

    /**
     * Generate rules specific to the reply intent.
     */
    private function intentRules(ReviewReplyStrategyV2 $strategy): string
    {
        return match ($strategy->intent) {
            ReviewReplyStrategyV2::INTENT_NEGATIVE_RESOLUTION => $this->negativeResolutionRules(),
            ReviewReplyStrategyV2::INTENT_MIXED_ACCOUNTABILITY => $this->mixedAccountabilityRules(),
            ReviewReplyStrategyV2::INTENT_POSITIVE_THANKS => $this->positiveThanksRules(),
            ReviewReplyStrategyV2::INTENT_RATING_ONLY_POSITIVE => $this->ratingOnlyPositiveRules(),
            ReviewReplyStrategyV2::INTENT_RATING_ONLY_CONCERN => $this->ratingOnlyConcernRules(),
            ReviewReplyStrategyV2::INTENT_SERIOUS_HOLDING => $this->seriousHoldingRules(),
            default => $this->negativeResolutionRules(),
        };
    }

    private function negativeResolutionRules(): string
    {
        return <<<'RULES'
NEGATIVE REVIEW RULES:
- Thank the reviewer sincerely for sharing their feedback.
- Apologize sincerely. Use language like "We're sorry your visit did not meet the standard we aim to provide."
- Acknowledge the concern BROADLY. Never repeat every negative detail or list complaints back.
- NEVER write: "We're sorry the food, service, atmosphere, reservation, wait time, drinks, staff attitude were bad."
- Do not argue facts or sound defensive.
- Offer a clear path to resolve offline.
- Write as if future customers are reading this reply.
CONTACT: If a contact email/phone is provided in the context above, include it naturally. Otherwise say "please contact our management team directly."
RULES;
    }

    private function mixedAccountabilityRules(): string
    {
        return <<<'RULES'
MIXED REVIEW RULES:
- Thank the reviewer for taking the time to share feedback.
- Mention 1 positive highlight if it is safe and natural (from the POSITIVE HIGHLIGHTS provided).
- Summarize the improvement area broadly. Never list every negative detail.
- If the rating is 3 or below or the concern is serious, offer offline follow-up.
- Keep it balanced: glad for the good parts, accountable for what fell short.
RULES;
    }

    private function positiveThanksRules(): string
    {
        return <<<'RULES'
POSITIVE REVIEW RULES:
- Thank the reviewer warmly but naturally — not like a corporate script.
- Mention 1-2 positive highlights from the review or provided highlights naturally.
- Keep it human and concise.
- Do not keyword-stuff business names, categories, or city names.
- End with a natural closing (e.g., "We hope to welcome you back soon").
RULES;
    }

    private function ratingOnlyPositiveRules(): string
    {
        return <<<'RULES'
RATING-ONLY POSITIVE RULES:
- Keep it very short. One or two sentences maximum.
- Do not invent visit details.
- If positive highlights are provided from Google review aspects, you may reference 1 naturally.
- Avoid sounding like a template.
RULES;
    }

    private function ratingOnlyConcernRules(): string
    {
        return <<<'RULES'
RATING-ONLY CONCERN RULES:
- Keep it short — one or two sentences.
- Thank the reviewer for the rating.
- Express regret broadly: "We're sorry we fell short" — not listing specific issues.
- Do not invent visit details or assume what went wrong.
- Offer an opportunity to learn more if contact info is provided.
RULES;
    }

    private function seriousHoldingRules(): string
    {
        return <<<'RULES'
SERIOUS CONCERN / INCIDENT RULES:
- Thank the reviewer for bringing this to your attention.
- Acknowledge the situation broadly without repeating specifics.
- Use neutral language: "the situation you described," "this concern," "what you witnessed."
- Never repeat third-party names or personal details.
- Do not admit fault, promise investigation details, or speculate.
- Offer offline follow-up if contact info is provided.
- Keep it short and professional.
RULES;
    }

    private function contactLine(ReviewReplyGenerationInput $input): string
    {
        $email = $input->publicContactMethod;

        if (filled($email)) {
            return "- Contact for offline resolution: {$email}";
        }

        return '- Contact for offline resolution: not configured (say "please contact our management team directly")';
    }

    private function businessType(ReviewReplyGenerationInput $input): string
    {
        return $input->businessCategories[0] ?? 'not specified';
    }

    /**
     * @param  array<int, string>  $items
     */
    private function listForPrompt(array $items): string
    {
        return $items === [] ? '(none)' : implode(', ', $items);
    }
}
