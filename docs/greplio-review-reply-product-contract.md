<!--
  MAINTENANCE NOTE:
  This is the product contract for review-reply generation and the quality
  loop. When the generation prompt, the quality-director contract, the CTA
  strategies or the loop bounds change, update this document, the prompts in
  app/Services/Greplio/Forensics/ReviewReplyVNextPromptBuilder and the tests in
  the same commit.
-->

# Greplio Review Reply Product Contract (Step 25B.2)

## Objective

The objective is not merely to generate a valid reply. Generate the best human
reply a thoughtful owner or manager would want to publish.

For every review the engine must:

1. understand the actual customer experience;
2. identify the most meaningful 1–3 details;
3. understand praise, criticism and emotional tone;
4. choose the best relationship strategy;
5. choose the best CTA, if any;
6. write one natural complete reply;
7. use verified business/local context only where it improves the reply;
8. avoid generic or template language and repetition.

## Specificity

If useful details exist, a generic reply is normally a quality failure.

Example review: "Great cocktails, Jen was very attentive and the skyline view
was amazing."

- Weak: "Thank you for your feedback. We hope to see you again."
- Better: naturally acknowledge Jen and the service, or the cocktails, or the
  skyline experience, and invite the customer back when appropriate.

Do not mechanically repeat every detail. Use the most meaningful details
naturally. The quality director enforces this: with usable details present, a
generic reply must receive `SPECIFIC_TO_REVIEW` and/or `IMPORTANT_DETAILS_USED`
as `NEEDS_WORK` and a `REVISE` decision. A general reply is only acceptable when
the review genuinely offers no usable detail (for example a rating-only review).

## Customer relationship

| Review type | Strategy |
|---|---|
| Positive | strengthen loyalty, acknowledge what they enjoyed, invite a return naturally |
| Mixed | recognise praise and criticism, show the criticism was heard, give a reason to try again where appropriate |
| Negative | address the actual problem, show empathy, prioritise recovery/resolution, use direct contact or a second-chance CTA where appropriate |
| Sensitive | still write the strongest safe, useful reply: do not argue, invent facts, or make unsupported admissions |

## CTA

The AI chooses the CTA from the full review and context. CTA is never mapped
mechanically from the star rating.

Strategies: `RETURN_VISIT`, `SECOND_CHANCE`, `DIRECT_CONTACT`,
`TRY_AGAIN_AFTER_RESOLUTION`, `CONTINUE_RELATIONSHIP`, `NO_CTA`.

Related internal metadata: `relationship_goal`, `cta_strategy`, `cta_present`,
`cta_reason`.

## Natural relevance

Business name, service, product, city/neighbourhood or category may be used when
verified and natural. Human quality beats keyword insertion. No keyword
stuffing.

## Repetition

Recent replies from the same location are supplied to the generator and the
quality director. Avoid repeatedly using the same openings, closings, apologies
and CTA phrases. The goal is variation that still sounds natural, not artificial
synonym rotation.

## Quality loop

```
GENERATOR → QUALITY DIRECTOR → READY or REVISE
```

- `READY` means publication-quality with no meaningful improvement needed.
- `REVISE` returns strengths, problems and `specific_revision_instructions`; the
  generator then produces a complete improved reply (never a patch).
- The loop runs until READY or the configured limit
  (`GREPLIO_AI_MANAGER_REVIEW_REPLY_MAX_GENERATIONS`, currently 5).
- If no candidate reaches READY, one FINAL QUALITY DIRECTOR selection compares
  every candidate and returns `best_candidate_id`, `why_this_is_best` and
  `remaining_minor_weaknesses`. The selector never generates or rewrites prose.
- There is no numeric quality score anywhere, and reaching the limit never
  produces `NEEDS_HUMAN`.

Tracked per review: `generation_attempts`, `ready_on_attempt`,
`final_selector_required`, `selected_candidate_number`, every judge decision,
every candidate, provider latency, tokens and cost.

## Quality director dimensions

`HUMAN_AND_NATURAL`, `SPECIFIC_TO_REVIEW`, `IMPORTANT_DETAILS_USED`,
`CUSTOMER_RELATIONSHIP`, `RETENTION_OR_RECOVERY_STRATEGY`, `CTA_APPROPRIATE`,
`BUSINESS_CONTEXT_CORRECT`, `LOCAL_RELEVANCE_NATURAL`, `BRAND_VOICE`,
`NON_REPETITIVE`, `CONCISE_AND_CLEAR`, `FACTUALLY_GROUNDED`, `PRIVACY_SAFE`,
`REVIEW_POLICY_SAFE`, `SENSITIVE_CASE_HANDLED_WELL`.

Each dimension is `PASS`, `NEEDS_WORK` (or `NOT_APPLICABLE` for local relevance
and sensitive-case handling when the review does not call for them). No points,
no percentages, no threshold.

## Configuration

| Setting | Env | Default |
|---|---|---|
| Generation limit | `GREPLIO_AI_MANAGER_REVIEW_REPLY_MAX_GENERATIONS` | 5 |
| Generator budget | `GREPLIO_AI_MANAGER_REVIEW_REPLY_MAX_OUTPUT_TOKENS` | 3000 |
| Quality director budget | `GREPLIO_AI_MANAGER_REVIEW_REPLY_JUDGE_MAX_OUTPUT_TOKENS` | 4000 |
| Final selector budget | `GREPLIO_AI_MANAGER_REVIEW_REPLY_SELECTOR_MAX_OUTPUT_TOKENS` | 1500 |
| Blind A/B budget | `GREPLIO_AI_MANAGER_REVIEW_REPLY_BLIND_MAX_OUTPUT_TOKENS` | 1200 |
| Reasoning effort | `GREPLIO_AI_MANAGER_REVIEW_REPLY_REASONING_EFFORT` | low |

Provider and model stay configurable through `.env` and `GreplioAiRouter`
(`GREPLIO_AI_MANAGER_PROVIDER`, `DEEPSEEK_MODEL`, `DEEPSEEK_PROTOCOL`,
`DEEPSEEK_TIMEOUT`, …). Nothing about the loop or the model is hardcoded in
application code.
