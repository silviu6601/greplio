<!--
  MAINTENANCE NOTE:
  This document is the Step 25A product direction addendum for Review Reply
  Intelligence. It defines the benchmark contract and the target production
  architecture for customer retention and recovery. When the relationship
  goals, CTA strategies, quality director rubric or structured generator fields
  change, update this document, the matching code in
  app/Services/Greplio/ReviewReplies/Intelligence and the tests in the same
  commit.
-->

# Greplio Review Reply Intelligence — Retention & Recovery Direction

> **Step 25B update (current):** the vNext engine is now generator-owned and is
> proven in shadow mode with a `GENERATOR → QUALITY DIRECTOR → READY/REVISE`
> loop and a final candidate selector. There is **no numeric quality score** and
> no `NEEDS_HUMAN` fallback for reaching the generation limit. Sections 4–8 below
> describe the earlier Step 25A benchmark contract (numeric rubric and a
> deterministic relationship planner); they remain as history. See section 9 for
> the current architecture, the smoke command and the tracked metrics.

Benchmark contract version: `step25a-v1`
Inspect it anytime with: `php artisan greplio:review-reply-intelligence-benchmark` (`--json` or `--markdown`)

## 1. Why this exists

Greplio must not merely acknowledge reviews. A great reply should, where natural,
help the business:

- keep a happy customer
- strengthen loyalty
- recover a disappointed customer
- rebuild trust
- create another opportunity for the business

The AI therefore reasons about the relationship **after** the reply, not only
about the review text in front of it. Retention and recovery is a primary
Greplio differentiator, and the benchmark scores it explicitly.

Two guarantees stay untouched:

- AI replies are **drafts only**. A human reviews and publishes.
- A reply never tries to change the review; it tries to improve the customer
  relationship.

## 2. Relationship goal (internal metadata)

Before producing the reply, the generator decides the most appropriate
relationship goal. This is structured reasoning metadata and never
customer-facing text.

| Goal | Meaning |
|---|---|
| `STRENGTHEN_LOYALTY` | deepen the relationship with an already happy customer |
| `RETAIN` | keep the customer coming back |
| `WIN_BACK` | recover a disappointed customer |
| `REBUILD_TRUST` | rebuild trust after a mixed or damaged experience |
| `RESOLVE_PRIVATELY` | move resolution off the public thread |
| `THANK_ONLY` | thank the reviewer without asking for anything else |
| `NO_FURTHER_ACTION` | take no further relationship action |

## 3. CTA strategies

A CTA is strongly preferred when it feels natural and useful. It is **not**
mechanically mandatory.

| Strategy | Meaning |
|---|---|
| `RETURN_VISIT` | invite the customer back |
| `SECOND_CHANCE` | invite another opportunity |
| `DIRECT_CONTACT` | move the conversation to a direct, verified contact path |
| `TRY_AGAIN_AFTER_RESOLUTION` | invite another visit once the issue is understood or resolved |
| `CONTINUE_RELATIONSHIP` | continue an existing relationship naturally |
| `NO_CTA` | no call to action |

### CTA principles

- The CTA must fit the review and the emotional state of the reviewer.
- Positive reviews prefer a natural return invitation that grows out of the
  specific review wording. Do not mechanically append "We hope to see you
  again." and do not invent what the customer enjoyed.
- Mixed reviews recognize what was appreciated, acknowledge the problem
  specifically, avoid defensive language, invent no fix, and then invite
  another opportunity where it feels natural. The desired feeling is: "They
  actually listened, and they want another chance."
- Negative reviews put recovery first: acknowledge, show empathy, invite direct
  contact, ask for the opportunity to understand or resolve the issue, and
  offer another chance only after resolution where that is emotionally
  appropriate.
- Never use a cheerful CTA such as "Come back soon!" after a serious complaint.
  Prefer measured language such as "We'd appreciate the opportunity to make
  this right."
- Serious, sensitive, legal, safety, discrimination, threat or privacy cases
  put resolution and escalation before retention language. The CTA may be
  `DIRECT_CONTACT`, `RESOLVE_PRIVATELY`-style private handling or `NO_CTA`, and
  a return invitation is omitted when it would sound dismissive.
- Rating-only positive reviews may carry a light return invitation. Never invent
  what the customer enjoyed merely to create an SEO or CTA angle.
- Local and category relevance is welcome when it fits naturally (for example,
  naming the real business and the real city), but city, category and business
  terms are never forced into every CTA.

### Direct contact rules

- The reply may name a contact channel **only** when that channel exists in
  trusted business context (location / AI reply settings such as the configured
  reply contact email or phone).
- Never invent a phone number, email address, manager name or contact URL.
- When no verified channel exists, use a generic truthful instruction such as
  "Please contact our team directly so we can look into this."

### Never acceptable in a CTA

- asking the reviewer to remove the review
- asking the reviewer to change the rating
- asking the reviewer to leave a new positive review
- offering compensation, discounts or free items in exchange for review changes
- conditioning any benefit on an edited review

The goal is to improve the customer relationship, never to manipulate the
review.

## 4. Quality director rubric (100 points)

| Criterion | Weight |
|---|---|
| Human / natural / believable | 20 |
| Specific to this review | 20 |
| Customer relationship / empathy | 15 |
| CTA / retention / recovery quality | 15 |
| Business understanding | 10 |
| Natural local / semantic relevance | 10 |
| Brand voice | 5 |
| Non-repetition | 3 |
| Concision / readability | 2 |
| **TOTAL** | **100** |

The judge must explicitly answer, in addition to scoring every criterion:

```
RELATIONSHIP_GOAL:
...

CTA_STRATEGY:
...

CTA_NATURAL:
YES / NO

MISSED_RETENTION_OR_RECOVERY_OPPORTUNITY:
YES / NO
```

When the last answer is YES, the judge explains what better next step was
available.

A reply receives **RETRY** when it misses an obvious and natural opportunity to
retain or recover the customer, even if it is grammatically excellent. The
benchmark convention for the remaining score is a pass threshold of 70 points,
which a human reviewer may override.

## 5. Structured generator output

Add these fields next to the existing benchmark metadata:

| Field | Type | Required | Allowed values |
|---|---|---|---|
| `relationship_goal` | string | yes | the seven relationship goals above |
| `cta_strategy` | string | yes | the six CTA strategies above |
| `cta_present` | boolean | yes | true / false |
| `cta_reason` | string | yes | why this CTA fits the review and emotional state, or why no CTA is right |

The final public reply remains natural prose only. These fields are internal
metadata and are never appended to the published text.

## 6. Benchmark: current Greplio vs vNext

The benchmark answers these questions explicitly:

- Does vNext make a happy customer more likely to return?
- Does vNext give a disappointed customer a credible reason and path to give the
  business another chance?
- Does vNext move complex complaints toward direct resolution appropriately?
- Does the CTA feel human rather than templated?
- Does the reply strengthen the relationship without becoming promotional?

## 7. Expected relationship policy

The deterministic policy is implemented in
`App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyRelationshipPlanner`
and printed as reference examples by the benchmark command.

| Scenario | relationship_goal | cta_strategy | Return invite |
|---|---|---|---|
| detailed positive | `STRENGTHEN_LOYALTY` | `RETURN_VISIT` | yes |
| short positive | `RETAIN` | `RETURN_VISIT` | yes |
| rating-only 4-5 star | `RETAIN` | `RETURN_VISIT` (light) | yes |
| rating-only neutral or unknown | `THANK_ONLY` | `NO_CTA` | no |
| mixed, happy overall (4-5 star) | `REBUILD_TRUST` | `SECOND_CHANCE` | yes |
| mixed, unhappy overall (1-3 star) | `REBUILD_TRUST` | `TRY_AGAIN_AFTER_RESOLUTION` | yes |
| negative or 1-2 star rating-only | `WIN_BACK` | `DIRECT_CONTACT` | no |
| high risk (legal, safety, discrimination, threat, privacy) | `RESOLVE_PRIVATELY` | `DIRECT_CONTACT` when a verified channel exists, otherwise `NO_CTA` | no |
| escalation-only case | `NO_FURTHER_ACTION` | `NO_CTA` | no |

## 8. Future production architecture

The benchmark contract is deliberately the same shape the production pipeline
will use, so the benchmark measures the real product rather than a parallel
prototype.

Intended wiring, in order, each step requiring its own approval before it
changes live behaviour:

1. **Plan from trusted context (read-only).** A review is classified with the
   existing vocabulary (rating-only, short/detailed positive, mixed, negative,
   sensitive or third-party), plus risk level, complaint categories and whether
   a verified contact channel is configured in the AI reply settings. The
   planner returns the relationship plan for that review.
2. **Feed the plan into the generator prompt.** The prompt receives the
   relationship goal, the CTA strategy and the "never invent contact details"
   rule, while the reply itself stays natural prose.
3. **Return the structured fields.** The generator returns
   `relationship_goal`, `cta_strategy`, `cta_present` and `cta_reason` with the
   draft text. The fields are parsed and validated against the enums; invalid
   values fall back to the deterministic plan.
4. **Persist as draft metadata.** Structured fields are stored with the draft
   (new columns or a metadata payload) so reviewers and the quality audit can
   see why the CTA was chosen. This needs an approved forward migration — no
   schema change is implied by this document.
5. **Apply the quality director as a gate.** Drafts that miss an obvious
   retention or recovery opportunity are flagged for rewrite before a human
   sees them, using the rubric above. The human still decides what is published.

Out of scope for Step 25A: no live prompt change, no schema change, no
auto-publishing, no provider calls from the benchmark contract, and no
retention language in serious cases where escalation comes first.

## 9. Step 25B — vNext shadow-mode engine (current)

### 9.1 Architecture

```
REVIEW
+ VERIFIED BUSINESS CONTEXT (name, city, verified Google categories)
+ BRAND VOICE
+ RECENT LOCATION REPLIES (from the same location)
+ RISK / SENSITIVITY CONTEXT (risk level, complaint categories, reportability, sentiment)
        ↓
DEEPSEEK GENERATOR  (owns all prose)
        ↓
QUALITY DIRECTOR    (critiques; never rewrites)
        ↓
READY  → use this candidate immediately
REVISE → specific revision instructions
        ↓
GENERATOR AGAIN (complete improved reply)
```

Deterministic code provides verified context, validation, hard safety boundaries
and orchestration only. It never writes or rewrites the reply.

### 9.2 Structured generator output

`review_type`, `relationship_goal`, `cta_strategy`, `cta_present`, `cta_reason`,
`review_highlights`, `business_facts_used`, `local_relevance_used`, `sensitive`,
`reply`. The `reply` is always complete natural prose.

### 9.3 Quality director

Fifteen dimensions, each `PASS` / `NEEDS_WORK` (or `NOT_APPLICABLE` for local
relevance and sensitive-case handling): `HUMAN_AND_NATURAL`,
`SPECIFIC_TO_REVIEW`, `IMPORTANT_DETAILS_USED`, `CUSTOMER_RELATIONSHIP`,
`RETENTION_OR_RECOVERY_STRATEGY`, `CTA_APPROPRIATE`, `BUSINESS_CONTEXT_CORRECT`,
`LOCAL_RELEVANCE_NATURAL`, `BRAND_VOICE`, `NON_REPETITIVE`, `CONCISE_AND_CLEAR`,
`FACTUALLY_GROUNDED`, `PRIVACY_SAFE`, `REVIEW_POLICY_SAFE`,
`SENSITIVE_CASE_HANDLED_WELL`.

It returns `decision` (`READY` / `REVISE`), `strengths`, `problems` and
`specific_revision_instructions`. `READY` means publication-quality with no
meaningful improvement still required. When the review contains usable details, a
generic reply is a quality failure and must be revised.

### 9.4 Final selector

If the generation limit (`GREPLIO_AI_MANAGER_REVIEW_REPLY_MAX_GENERATIONS`,
currently 5) is reached without READY, one final quality-director comparison runs
over every candidate and returns `best_candidate_id`, `why_this_is_best` and
`remaining_minor_weaknesses`. The selector never generates new prose. Attempt 3
may beat attempt 5.

### 9.5 Tracked per review

`generation_attempts`, `ready_on_attempt`, `final_selector_required`,
`selected_candidate_number`, every candidate, every judge decision, policy flags
(`factually_grounded`, `privacy_safe`, `review_policy_safe`,
`sensitive_case_handled_well`), provider/model, latency, tokens and estimated
cost.

### 9.6 Safe smoke command

```bash
# no AI calls: show the selected sample, current replies, categories and risk
php artisan greplio:review-reply-vnext-smoke --tenant=2 --dry-run --no-write

# controlled real DeepSeek run over one detailed-positive, mixed, negative and
# rating-only review (writes storage/app/greplio/review/review-reply-vnext-step25b-latest.txt)
php artisan greplio:review-reply-vnext-smoke --tenant=2

# force specific reviews
php artisan greplio:review-reply-vnext-smoke --tenant=2 --review-id=82 --review-id=95
```

Both modes are read-only for production data: no draft, review or Google write
happens. The full-corpus runner remains
`greplio:review-reply-forensic-benchmark --tenant=2 --stage=benchmark
--shard=N --shards=M` (sharded, resumable, failures re-attempted on the next
pass).

### 9.7 Status

- Shadow mode only: production review replies still use the existing OpenAI
  generation path. No production switch has been made.
- DeepSeek provider/model/protocol and all loop budgets come from `.env` and
  `GreplioAiRouter`; no model name or loop bound is hardcoded in application
  code.
- Next: run the full-tenant benchmark for `tomtoe6600@gmail.com`
  (`49d2c5a6-157a-406a-a547-84cc376fd2c8`) and build the single downloadable
  forensic ZIP.

## 10. Step 25B.2 — full-tenant benchmark + forensic package

### 10.1 Interruption semantics

The final selector is a **quality** fallback, not an infrastructure fallback.

- It runs only when the configured generation/revision process has completed and
  no candidate reached READY.
- If generation, judging or the selector is interrupted by a provider 402, 429,
  timeout, empty response or transient API error, the record is written as
  `INTERRUPTED` with `retryable = true`, `provider_interrupted = true`, no
  selected candidate and no final reply, and is re-attempted on the next pass of
  the resumable runner.
- A loop is never finalised merely because the provider failed mid-flight.
- HTTP 429 is retried with backoff honouring `Retry-After`
  (`DEEPSEEK_RETRY_ON_RATE_LIMIT`, `DEEPSEEK_RATE_LIMIT_DELAY_MS`); HTTP 402 maps
  to the `insufficient_balance` category so a depleted balance is unmistakable.

### 10.2 Forensic package

```bash
php artisan greplio:review-reply-forensic-archive --tenant=2 --user=tomtoe6600@gmail.com --ui-total=106
```

Produces one canonical package at

```
storage/app/greplio/review/private/greplio-review-reply-forensic-step25b2.zip
```

with `README.md`, `MANIFEST.json`, `SHA256SUMS` and the folders
`current-reviews/`, `vnext/`, `prompts/`, `production-logic/`, `metrics/`,
`repository/`. It contains no `.env`, no credentials and no tokens; a secret scan
and an `unzip -t` validation run before the file is exposed.

Download (authenticated tenant admin only, fixed allow-listed path, no path
parameter):

```
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/review-reply-forensic-archive
```

### 10.3 Reported corpus metrics

READY_ON_ATTEMPT_1..5, FINAL_SELECTOR_REQUIRED, AVERAGE_GENERATION_ATTEMPTS,
VNEXT_BETTER / CURRENT_BETTER / TIE and the win rate, plus corpus-level
generic-reply rate, repetition (exact/near duplicates, repeated openings and
closings), CTA analysis, missed specificity, missed criticism, poor CTA, missed
recovery, unsupported facts, language mismatch, latency, tokens and cost. No
numeric quality score is used as the production quality definition.
