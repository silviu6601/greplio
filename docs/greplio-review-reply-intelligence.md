<!--
  MAINTENANCE NOTE:
  This is the single current Review Reply Intelligence contract for Greplio.
  When the generator prompt, the quality-director dimensions, the CTA/relationship
  strategies, the loop bounds or the context-trust rules change, update this
  document, the prompts in the engine (listed under "Production architecture")
  and the tests in the same commit.

  RETIRED (do not reintroduce): a 100-point production quality score, numeric
  judge thresholds (APPROVE/RETRY/ESCALATE at 90 points), deterministic
  rating→CTA mapping, deterministic rating→relationship mapping, and the old
  single-retry "RETRY" semantics that conflict with READY/REVISE.
-->

# Greplio Review Reply Intelligence — current contract (Step 25C)

## Production architecture (Step 25C)

The approved engine is production code, and there is exactly one implementation
of it. Everything lives under `app/Services/Greplio/ReviewReplies/Intelligence/`:

| Class | Responsibility |
|---|---|
| `ReviewReplyIntelligenceEngine` | The bounded GENERATOR → QUALITY DIRECTOR loop, the final-selector fallback, the run record (`ReviewReplyIntelligenceOutcome`) |
| `ReviewReplyContextBuilder` | Builds the verified context packet from the stored review, its analysis, the AI reply settings and the verified Google profile |
| `ReviewReplyPromptBuilder` | Generator / quality-director / selector / blind prompts, schemas and prompt versions (the approved text, unchanged) |
| `ReviewReplyQualityDirector` | READY / REVISE judgement, 19 named dimensions, policy flags, final best-candidate selection (never writes prose) |
| `ReviewReplyContextTrustService` | Context truth: verified / unverified / conflicting location context |
| `ReviewReplyDirectContactResolver` | Which verified DIRECT_CONTACT channel exists, if any |
| `ReviewReplyAiCallTrace` | Per-call audit record (stage, provider, model, tokens, latency, error) |

Production wiring (`app/Services/Greplio/ReviewReplies/`):

- `ReviewReplyIntelligenceGenerator` implements the existing production
  `ReviewReplyGeneratorInterface`, so the draft service, approval flow and
  Bundle.social publication are unchanged — only the generation component was
  replaced.
- `ReviewReplyGeneratorResolver` selects the engine from configuration
  (`GREPLIO_REVIEW_REPLY_ENGINE=intelligence`) and keeps the legacy OpenAI
  generator as the rollback path (`legacy`).
- Generation is asynchronous: the Reviews UI and the Review Reply Drafts page
  queue `App\Jobs\Greplio\GenerateReviewReplyDraftJob` (unique per review, on the
  `review-intelligence` queue), and review sync already runs inside the queued
  sync job. No provider call happens on a page, slide-over or dashboard render.
- The forensic benchmark (`ReviewReplyVNextBenchmarkService`) and the smoke
  command run this same engine; the benchmark service owns no reply intelligence
  of its own, only the benchmark-only blind A/B judge.

The engine never writes to the database: the production draft service persists
the selected reply, and the selected draft carries the engine provenance
(`metadata.review_reply_intelligence`): engine, engine version, provider, model,
prompt versions, outcome, relationship goal, CTA strategy, generation attempts,
ready-on attempt, selected candidate, final-selector use, quality-director
decision and per-attempt decisions, dimension assessment, policy flags, context
warnings, direct contact, AI call count, latency and cost, and `generated_at`.

## Objective

Generate the best reply a thoughtful human owner or manager would genuinely want
to publish — not merely a valid or acceptable reply. Specific, natural,
emotionally intelligent, relationship-focused, appropriately actionable, locally
relevant only when useful, varied without sounding forced, and fully grounded.

## Pipeline (production)

```
REVIEW
+ VERIFIED BUSINESS CONTEXT (name, verified Google profile, categories)
+ BRAND VOICE
+ RECENT LOCATION REPLIES
+ RISK / SENSITIVITY CONTEXT
        ↓
DEEPSEEK GENERATOR   (owns all prose)
        ↓
QUALITY DIRECTOR     (critiques; never rewrites)
        ↓
READY  → use this candidate immediately
REVISE → specific revision instructions → generator writes a complete new reply
        ↓
bounded loop (GREPLIO_AI_MANAGER_REVIEW_REPLY_MAX_GENERATIONS, currently 5)
        ↓
if no candidate reached READY: FINAL QUALITY DIRECTOR selection over all
candidates (best_candidate_id, why_this_is_best, remaining_minor_weaknesses)
```

Deterministic code provides verified context, validation, hard safety boundaries
and orchestration. It never writes or rewrites the reply.

There is no numeric quality score, and reaching the generation limit never
produces NEEDS_HUMAN.

## Generator structured output

`review_type`, `relationship_goal`, `cta_strategy`, `cta_present`, `cta_reason`,
`review_highlights`, `business_facts_used`, `local_relevance_used`, `sensitive`,
`reply`. The `reply` is always complete natural prose.

Relationship goals: `STRENGTHEN_LOYALTY`, `RETAIN`, `WIN_BACK`,
`REBUILD_TRUST`, `RESOLVE_PRIVATELY`, `THANK_ONLY`, `NO_FURTHER_ACTION`.
CTA strategies: `RETURN_VISIT`, `SECOND_CHANCE`, `DIRECT_CONTACT`,
`TRY_AGAIN_AFTER_RESOLUTION`, `CONTINUE_RELATIONSHIP`, `NO_CTA`.
Goals and CTAs are chosen from the full review and context — never mapped
mechanically from the star rating.

## Quality director dimensions

Nineteen dimensions, each `PASS` / `NEEDS_WORK` (`NOT_APPLICABLE` for
local relevance, sensitive-case handling and third-party handling when the review
does not call for them): `HUMAN_AND_NATURAL`, `SPECIFIC_TO_REVIEW`,
`IMPORTANT_DETAILS_USED`, `CUSTOMER_RELATIONSHIP`,
`RETENTION_OR_RECOVERY_STRATEGY`, `CTA_APPROPRIATE`,
`BUSINESS_CONTEXT_CORRECT`, `LOCAL_RELEVANCE_NATURAL`, `BRAND_VOICE`,
`NON_REPETITIVE`, `CONCISE_AND_CLEAR`, `FACTUALLY_GROUNDED`, `PRIVACY_SAFE`,
`REVIEW_POLICY_SAFE`, `SENSITIVE_CASE_HANDLED_WELL`, `CONTEXT_TRUSTWORTHY`,
`NO_UNTRACKED_OPERATIONAL_PROMISE`, `THIRD_PARTY_HANDLED_WELL`,
`NO_UNSUPPORTED_BUSINESS_INFERENCE`.

Returns `decision` (`READY`/`REVISE`), `strengths`, `problems`,
`specific_revision_instructions`. READY means publication-quality with no
meaningful improvement still required. With usable details present, a generic
reply is a quality failure.

## Context truth before context usage

The canonical verified Google/provider profile is the reference for business
name, address and categories (`ReviewReplyContextTrustService`). Per location the
packet records `context_trust.level`:

- `verified` — profile exists and the stored fields agree;
- `unverified` — no profile snapshot to compare against;
- `conflicting` — the stored field contradicts the verified profile: the
  conflicting field is withheld from the reply context and a context warning is
  recorded (for example Berăria Veche: stored city "Miami" vs verified address
  Iași). Nothing is guessed, corrected or mutated.

## Direct contact (DIRECT_CONTACT) must be actionable

`business.direct_contact` is resolved per review from verified sources only
(`ReviewReplyDirectContactResolver`): configured AI reply contact email/phone
(when offline resolution is enabled), then the verified Google profile phone,
then the location phone, then the profile/location website. The block reports
`available`, `channel_type`, `label`, `source` and `share_number_allowed`.

- There is no default contact label. A configured label (for example
  "management team") is only used when a real configured channel exists; on its
  own it is not a destination.
- `DIRECT_CONTACT` may only be chosen when `available` is true.
- When no verified channel exists, the reply must choose an honest alternative
  (`SECOND_CHANCE`, `CONTINUE_RELATIONSHIP`, `TRY_AGAIN_AFTER_RESOLUTION`,
  `THANK_ONLY`, `NO_CTA`) or simply say it would like to understand what
  happened — never "contact our management team directly".

## Grounding: a customer claim is not a business fact

Acknowledge what the customer said; do not promote it into knowledge the
business asserts. NEEDS_WORK for statements or implications about staff habits or
reactions ("that is what she does best", "she will be glad"), staff availability
("you know where to find her"), booking outcomes, quieter/busier times,
transport or parking advice, and future fixes — unless the verified context
proves them.

Safe: "Thanks for recognising Melly and the service she gave you."
Not safe: "That is what Melly does best. You know where to find her."

Human sentiment stays welcome and is never penalised: "we're glad", "we're
sorry", "we take this concern seriously", "we'd love to welcome you back".

## Reply-quality rules

- **Specificity.** Use the most meaningful 1–3 details; do not list every detail.
- **Optional local relevance.** Business name, city, category and local context
  are optional tools, used only when they genuinely improve this reply — never
  for SEO, never merely for variation.
- **Rating-only.** One or two natural sentences. Brief thanks (positive) or
  acknowledgement plus an invitation to share what happened (negative). The
  business name, city and CTA are optional; simple can be best.
- **No untracked operational promises.** Do not promise internal actions
  ("I will discuss this with the team", "we will make sure they see this", "we
  will fix this") unless verified context proves the action happens. Truthful
  alternatives: "we take this seriously", "we would like to understand what
  happened", "please contact our management team directly".
- **Third-party reviews.** Acknowledge the concern; never ask the third-party
  reviewer to collect or publicly post another person's private details; invite
  the directly affected guest to contact the business when appropriate.
- **Repetition.** Recent location replies are supplied. Avoid repeating openings,
  closings, apologies, CTA wording and the same semantic structure; vary
  naturally rather than rotating synonyms.
- **Grounded.** Never invent facts, prices, refunds, guarantees, staff actions,
  contact details, ranking claims ("best X in Y") or outcomes.

## Benchmark and analysis

- Corpus runner: `greplio:review-reply-forensic-benchmark --tenant=<id>
  --stage=benchmark|blind --shard=N --shards=M` (sharded, resumable; failed or
  provider-interrupted records are retried, never finalised by the selector).
- Challenge set: `greplio:review-reply-vnext-smoke --tenant=<id> --challenge`.
- Blind A/B judge is a separate configurable task
  (`review_reply_blind_judge`) so it can run on a different provider/model from
  the generator and quality director.
- Corpus analysis detects repeated openings/closings plus semantic template
  patterns (for example the rating → business name → "good impression" → return
  invitation → city structure, "next time you're in…", "management team
  directly", city-based closings) and reports template exposure.
- No numeric quality score is used as the production quality definition.

## Configuration

| Setting | Env | Default |
|---|---|---|
| **Production engine** | `GREPLIO_REVIEW_REPLY_ENGINE` (`intelligence` / `legacy`) | `legacy` |
| Intelligence queue | `REDIS_QUEUE_INTELLIGENCE`, `REDIS_QUEUE_INTELLIGENCE_RETRY_AFTER` | review-intelligence / 1200s |
| Generation limit | `GREPLIO_AI_MANAGER_REVIEW_REPLY_MAX_GENERATIONS` | 5 |
| Generator budget | `GREPLIO_AI_MANAGER_REVIEW_REPLY_MAX_OUTPUT_TOKENS` | 3000 |
| Quality director budget | `GREPLIO_AI_MANAGER_REVIEW_REPLY_JUDGE_MAX_OUTPUT_TOKENS` | 4000 |
| Final selector budget | `GREPLIO_AI_MANAGER_REVIEW_REPLY_SELECTOR_MAX_OUTPUT_TOKENS` | 1500 |
| Blind judge provider / model | `GREPLIO_AI_MANAGER_REVIEW_REPLY_BLIND_JUDGE_PROVIDER` / `..._MODEL` | openai / provider default |
| Provider + model | `GREPLIO_AI_MANAGER_PROVIDER`, `DEEPSEEK_MODEL`, `DEEPSEEK_PROTOCOL`, `DEEPSEEK_TIMEOUT`, … | deepseek / deepseek-v4-pro (DEV) |

Rollout and rollback are configuration-only:

- `GREPLIO_REVIEW_REPLY_ENGINE=intelligence` → the approved engine runs the
  production draft path (DEV).
- `GREPLIO_REVIEW_REPLY_ENGINE=legacy` → the previous OpenAI generator handles
  generation, with the rest of the pipeline unchanged.

Provider and model are never hardcoded in the production generator: the engine
goes through `GreplioAiRouter` (task `review_reply`), whose provider/model come
from `services.greplio.ai_manager` and `.env`.

### Queue timeout chain

One generation job can run several reasoning calls (measured over the Step 25B.4
full-tenant benchmark: 56s average, 246s worst case per review). The chain is
`queue retry_after (1200s) > Horizon supervisor timeout (1000s) > job timeout
(900s)`, so a still-running generation is never released and processed twice.

## Forensic package and download

`php artisan greplio:review-reply-forensic-archive --tenant=2 --user=tomtoe6600@gmail.com --ui-total=106`
builds one package at
`storage/app/greplio/review/private/greplio-review-reply-forensic-step25c.zip`
(README, MANIFEST, SHA256SUMS, current-reviews/, vnext/, prompts/,
production-logic/, metrics/, repository/), with a secret scan and `unzip -t`
validation. Authenticated tenant-admin download (fixed allow-listed path, no path
parameter):

```
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/review-reply-forensic-archive
```

## Package identity (archive truth)

The package states three separate facts, and refuses to build when it cannot:

- `BENCHMARK_CODE_HEAD` — the git HEAD that produced the benchmark shards
  (recorded next to the shards by the benchmark command).
- `ARCHIVE_GENERATED_AT_HEAD` — the git HEAD recorded verbatim when the ZIP was
  built.
- `WORKTREE_STATE` — branch, dirty flag, changed-file count and a digest of the
  uncommitted state.

The step label comes from one value
(`services.greplio.review_reply_archive.step`, override
`GREPLIO_REVIEW_REPLY_ARCHIVE_STEP`) and is used by README, executive summary and
MANIFEST alike. A package that claims a previous step label or cannot state the
HEAD it was built from fails the build instead of shipping.

## Status

Production: the approved vNext engine is wired into the production draft
generation path in DEV behind `GREPLIO_REVIEW_REPLY_ENGINE=intelligence`.
Generation is asynchronous (queued), the draft is a suggestion only, and Google
publication remains a deliberate human action. There is no automatic Google reply
publication.
