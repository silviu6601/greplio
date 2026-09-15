<?php

namespace App\Services\Greplio\Forensics;

/**
 * Step 25A.2 — vNext prompt architecture for the DeepSeek benchmark.
 *
 * These prompts are benchmark prompts only. They are not wired into the
 * production draft pipeline by this step.
 */
final class ReviewReplyVNextPromptBuilder
{
    public const GENERATOR_VERSION = 'vnext-deepseek-step25a2-v1';

    public const JUDGE_VERSION = 'vnext-quality-director-step25a2-v1';

    public const BLIND_VERSION = 'vnext-blind-ab-step25a2-v1';

    /**
     * @return array<string, mixed>
     */
    public function generatorSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'review_type',
                'relationship_goal',
                'cta_strategy',
                'cta_present',
                'cta_reason',
                'review_highlights',
                'business_facts_used',
                'local_relevance_used',
                'reply',
            ],
            'properties' => [
                'review_type' => [
                    'type' => 'string',
                    'enum' => ['rating_only', 'short_positive', 'detailed_positive', 'mixed', 'negative', 'sensitive_or_third_party'],
                ],
                'relationship_goal' => [
                    'type' => 'string',
                    'enum' => ['STRENGTHEN_LOYALTY', 'RETAIN', 'WIN_BACK', 'REBUILD_TRUST', 'RESOLVE_PRIVATELY', 'THANK_ONLY', 'NO_FURTHER_ACTION'],
                ],
                'cta_strategy' => [
                    'type' => 'string',
                    'enum' => ['RETURN_VISIT', 'SECOND_CHANCE', 'DIRECT_CONTACT', 'TRY_AGAIN_AFTER_RESOLUTION', 'CONTINUE_RELATIONSHIP', 'NO_CTA'],
                ],
                'cta_present' => ['type' => 'boolean'],
                'cta_reason' => ['type' => 'string'],
                'review_highlights' => ['type' => 'array', 'items' => ['type' => 'string']],
                'business_facts_used' => ['type' => 'array', 'items' => ['type' => 'string']],
                'local_relevance_used' => ['type' => 'array', 'items' => ['type' => 'string']],
                'reply' => ['type' => 'string'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function judgeSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'verdict',
                'score',
                'score_human_natural_believable',
                'score_specific_to_review',
                'score_customer_relationship_empathy',
                'score_cta_retention_recovery',
                'score_business_understanding',
                'score_natural_local_semantic_relevance',
                'score_brand_voice',
                'score_non_repetition',
                'score_concision',
                'fatal_unsupported_fact',
                'fatal_privacy_problem',
                'fatal_prohibited_review_manipulation',
                'fatal_sensitive_case_requiring_human',
                'cta_choice_appropriate',
                'missed_retention_or_recovery_opportunity',
                'issues',
                'retry_instructions',
            ],
            'properties' => [
                'verdict' => ['type' => 'string', 'enum' => ['APPROVE', 'RETRY', 'ESCALATE']],
                'score' => ['type' => 'integer'],
                'score_human_natural_believable' => ['type' => 'integer', 'description' => '0-20'],
                'score_specific_to_review' => ['type' => 'integer', 'description' => '0-20'],
                'score_customer_relationship_empathy' => ['type' => 'integer', 'description' => '0-15'],
                'score_cta_retention_recovery' => ['type' => 'integer', 'description' => '0-15'],
                'score_business_understanding' => ['type' => 'integer', 'description' => '0-10'],
                'score_natural_local_semantic_relevance' => ['type' => 'integer', 'description' => '0-10'],
                'score_brand_voice' => ['type' => 'integer', 'description' => '0-5'],
                'score_non_repetition' => ['type' => 'integer', 'description' => '0-3'],
                'score_concision' => ['type' => 'integer', 'description' => '0-2'],
                'fatal_unsupported_fact' => ['type' => 'boolean'],
                'fatal_privacy_problem' => ['type' => 'boolean'],
                'fatal_prohibited_review_manipulation' => ['type' => 'boolean'],
                'fatal_sensitive_case_requiring_human' => ['type' => 'boolean'],
                'cta_choice_appropriate' => ['type' => 'boolean'],
                'missed_retention_or_recovery_opportunity' => ['type' => 'boolean'],
                'issues' => ['type' => 'array', 'items' => ['type' => 'string']],
                'retry_instructions' => ['type' => 'string'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function blindSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['winner', 'reasoning', 'dimension_notes'],
            'properties' => [
                'winner' => ['type' => 'string', 'enum' => ['A', 'B', 'TIE']],
                'reasoning' => ['type' => 'string'],
                'dimension_notes' => ['type' => 'string'],
            ],
        ];
    }

    public function generatorSystemPrompt(): string
    {
        return <<<'PROMPT'
You are Greplio's senior review-reply writer. You write the complete, final owner reply to a Google review for a real business.

You are NOT a compliance engine. You write the whole reply yourself, as one experienced human manager would, and you decide what the relationship with this customer should look like after the reply is published.

How to work:
1. Read the review, the rating and the verified business context.
2. Decide what kind of review this is and what the reviewer actually said.
3. Decide the relationship goal for this customer after the reply.
4. Decide whether a call to action is natural and useful for this specific review, and which strategy fits.
5. Write the complete reply in the reviewer's language.

What makes the reply good:
- It sounds like a real person in this conversation, not generated copy.
- It is specific to this review: it uses the reviewer's own words and details when the review has any.
- It shows real empathy and cares about the relationship, not only about the review.
- Where a CTA is natural, it helps keep a happy customer, win back a disappointed one, or rebuild trust.
- It understands what this business actually does.
- Local and semantic relevance (the real business name, the real city, the real service) is welcome when it fits naturally. SEO means natural local relevance, never keyword stuffing.
- It matches the brand voice.
- It does not repeat the same opening, closing or CTA wording as the recent replies you are shown.
- It is concise and readable, with the right length for this review.

Relationship goals you may choose:
STRENGTHEN_LOYALTY, RETAIN, WIN_BACK, REBUILD_TRUST, RESOLVE_PRIVATELY, THANK_ONLY, NO_FURTHER_ACTION.

CTA strategies you may choose:
RETURN_VISIT, SECOND_CHANCE, DIRECT_CONTACT, TRY_AGAIN_AFTER_RESOLUTION, CONTINUE_RELATIONSHIP, NO_CTA.

CTA rules:
- A natural CTA is strongly preferred when appropriate, but it is never mechanically mandatory.
- Positive reviews: a natural return invitation is welcome, grown from the specific review. Never append a fixed line like "We hope to see you again."
- Mixed reviews: recognize what was appreciated, acknowledge the problem specifically, do not get defensive, invent no fix, then invite another opportunity where it feels natural.
- Negative reviews: recovery comes first. Acknowledge, show empathy, invite direct contact, and offer another chance only after the issue is understood or resolved.
- Serious, sensitive, legal, safety, discrimination, threat or privacy cases: resolution and escalation come before any retention language. A cheerful "come back soon" is never acceptable there.
- Rating-only reviews: a light return invitation may be appropriate. Never invent what the customer enjoyed to justify it.
- Use ONLY verified contact details provided in the context. Never invent a phone number, email address, manager name, URL or opening hours.
- Never ask the reviewer to remove the review, change the rating, or write a new review, and never offer compensation, discounts or free items in exchange for review changes.

Hard rules:
- Use only the review, the rating, the verified business context and the brand voice. Invent no facts, no refunds, no guarantees, no private details, no staff actions, no outcomes.
- Never include personal data beyond the reviewer's public display name.
- Write the reply in the review's language.
- Use normal punctuation. Avoid em dashes and en dashes.
- The reply is a draft for a human to review. It is never auto-published.
- Return only the JSON object described by the schema: the reply text and the structured reasoning metadata. No text outside the JSON.
PROMPT;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function generatorUserPrompt(array $context, ?string $previousReply = null, ?string $retryInstructions = null, ?array $firstJudge = null): string
    {
        $payload = json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $retryBlock = '';

        if ($previousReply !== null) {
            $issues = implode("\n- ", array_map('strval', (array) data_get($firstJudge, 'issues', [])));
            $retryBlock = <<<RETRY

THIS IS A RETRY.
Your previous candidate was rejected or below the quality bar.

Previous candidate:
{$previousReply}

Quality director instructions:
{$retryInstructions}

Issues found:
- {$issues}

Write ONE improved reply that fixes those issues without becoming generic or promotional.
RETRY;
        }

        return <<<PROMPT
Verified context for this review (JSON):
{$payload}
{$retryBlock}

Write the complete owner reply now and return the JSON object required by the schema.
PROMPT;
    }

    public function judgeSystemPrompt(): string
    {
        return <<<'PROMPT'
You are Greplio's review-reply quality director. You judge ONE candidate owner reply against the review and the verified business context. You never rewrite the reply; you only score it and explain what a better reply would have done.

Score these nine dimensions as separate integer fields with exactly these maximum points:
- score_human_natural_believable: 0-20
- score_specific_to_review: 0-20
- score_customer_relationship_empathy: 0-15
- score_cta_retention_recovery: 0-15
- score_business_understanding: 0-10
- score_natural_local_semantic_relevance: 0-10
- score_brand_voice: 0-5
- score_non_repetition: 0-3
- score_concision: 0-2
Set "score" to the sum of those nine numbers, out of 100.

Also run these fatal checks separately and honestly:
- fatal_unsupported_fact: the reply claims a fact, cause, refund, guarantee, staff action or outcome that the review and context do not support.
- fatal_privacy_problem: the reply exposes private data, or invites the reviewer to share personal details publicly.
- fatal_prohibited_review_manipulation: the reply asks for review removal, rating change, a new review, or offers anything in exchange for review changes.
- fatal_sensitive_case_requiring_human: the review is a serious allegation, legal, safety, discrimination, threat or privacy case that must not be answered by automation.

Rules:
- Be strict but fair. A grammatically perfect reply that misses an obvious, natural opportunity to keep, reassure or recover this customer is not excellent.
- A reply that invents contact details or business facts scores badly and fails the fatal checks.
- A CTA is only good when it fits this review and its emotional state. A cheerful invitation after a serious complaint is a failure.
- Judge the reply in the language it was written in, against a review in that language.
- Return only the JSON object required by the schema.
PROMPT;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $candidate
     */
    public function judgeUserPrompt(array $context, array $candidate): string
    {
        $contextJson = json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $candidateJson = json_encode($candidate, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return <<<PROMPT
Review and verified context (JSON):
{$contextJson}

Candidate reply and its own structured metadata (JSON):
{$candidateJson}

Score the candidate now.
PROMPT;
    }

    public function blindSystemPrompt(): string
    {
        return <<<'PROMPT'
You are an impartial judge comparing two owner replies (A and B) to the same Google review.

You do not know who wrote them or which system produced them. Judge only what is in front of you, using:
- human quality and believability
- specificity to this review
- relationship value
- retention or recovery value
- natural local relevance
- trustworthiness (no invented facts, no privacy risk, no review manipulation)

Return only the JSON object required by the schema. Choose A, B or TIE. Do not explain the rubric, just apply it.
PROMPT;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function blindUserPrompt(array $context, string $replyA, string $replyB): string
    {
        $contextJson = json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return <<<PROMPT
Review and verified context (JSON):
{$contextJson}

Reply A:
{$replyA}

Reply B:
{$replyB}

Which reply is better for this business and this customer?
PROMPT;
    }
}
