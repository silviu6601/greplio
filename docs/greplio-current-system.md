# Greplio Current Product

> Complete current Greplio system documentation — pre-specialized-AI-managers.
> This document describes exactly what Greplio is TODAY, what runs automatically,
> what requires a customer, what AI already does, and where a future small AI
> manager layer could sit WITHOUT rewriting the product.
>
> Generated: 2026-08-27.
> Original product baseline: `51135bfcbc08bee1217cbd8e4b2b9e5bee4480d9`.
> Current branch: `greplio/original-product-evolution`.
> Current HEAD: `84e400ced899a501b6ca3b1debd0e6b8f5743134` (Step 4A.1).

---

# Product Direction — AI Google Reputation & Growth Manager

> **FUTURE / EVOLVING PRODUCT DIRECTION**
>
> This section records the product direction agreed after the pre-manager
> documentation above was written. The historical sections above describe the
> product as it existed before this direction; this section is the direction
> Greplio now follows. Only what is explicitly marked as implemented is
> implemented.

## POSITIONING

Greplio — **Your AI Google Reputation & Growth Manager**.

## PROMISE

**Grow and protect your business on Google.**

Supporting promise: get more genuine reviews, build a stronger reputation,
improve local visibility, and catch customer problems before they hurt the
business. Greplio is not primarily review software, an AI reply generator, a
QR generator, a Google Posts tool, an SEO suggestion tool, an alerts
dashboard, a task manager, or reporting software — those are mechanisms. The
customer buys outcomes.

## FOUR OUTCOMES

1. **More Reviews** — continuously help each location generate more
   legitimate, neutral, policy-compliant customer reviews (never "more 5-star
   reviews"; use "more genuine reviews" and "build a stronger rating over
   time").
2. **Better Reputation** — respond quickly, catch risky reviews, detect
   potential policy/reportability issues, and protect the brand.
3. **More Visibility** — keep Google profiles healthy, active, fresh, and
   increasingly competitive in local search.
4. **Better Business** — identify recurring customer complaints, operational
   problems, and opportunities management/staff should act on.

## OPERATING LOOP

Monitor → Understand → Prioritize → Prepare → Ask Human When Needed → Act →
Verify → Improve.

The customer should increasingly feel "Greplio is managing this for me", not
"Greplio gives me more things to manage".

## SPECIALIZED MANAGER PRINCIPLE

Small specialized manager layers are added ABOVE existing pages and workflows
(Reviews, Google Posts, Suggestions, Google Profile Health, Review Requests,
QR Assets, Risk Alerts, Reportability, Staff Tasks, HQ Reports, Locations,
Alerts, Notifications). Existing pages and detailed workflows are kept.
Each manager explains: WHAT I FOUND / WHAT I ALREADY DID / PREPARED / WHAT
NEEDS YOU / WHAT HAPPENS NEXT, with existing detailed data underneath.

The manager is NOT a chatbot and NOT an LLM call on page load. It is
deterministic, derives real conclusions from existing tenant-scoped records,
links to real actions, and never fabricates observations.

## STEP 1 (implemented on this branch)

Dashboard Greplio Manager — a workspace-level **Greplio Reputation & Growth
Manager** briefing at the top of the Dashboard for the owner/HQ.

- Heading: **Greplio Manager**; supporting label: **AI Google Reputation &
  Growth Manager**; header copy: "Grow and protect your business on Google."
- Up to four concise sections: WHAT I FOUND, WHAT GREPLIO HANDLED, NEEDS YOU
  (max 5 human decisions, each linking to the existing relevant page), NEXT
  OPPORTUNITY (one meaningful, data-backed improvement).
- Deterministic only: no OpenAI call, no provider call, no real provider
  write during rendering or briefing.
- Location-aware and permission-safe: conclusions only cover the user's
  accessible locations (LocationAccessService), including which location
  needs attention.
- Terminology is precise: Greplio "prepared" drafts, "found" issues,
  "published" only provider-confirmed Google posts, "ready for your review"
  for approvals.
- Reuses existing services: GreplioDashboardMetricsService patterns,
  LocationScorecardService, GoogleProfileHealthService,
  LocationSeoSuggestionQueueService, ReviewRequestMetricsService,
  LocationAccessService; orchestration only in
  `App\Services\Greplio\GreplioManagerBriefService`.
- Other pages, workflows, sidebar, billing, and pricing were not changed.

No competitor tracking, Maps rank tracking, keyword rankings, share-of-voice,
or visibility history is claimed anywhere in Step 1; those remain future
product goals that require new data.

## STEP 2 (implemented on this branch)

Review Manager — a compact **Greplio Review Manager** briefing rendered ABOVE
the existing Reviews & A.I. Suggested Replies table on the Reviews page.

- Heading: **Greplio Review Manager**; supporting label: **AI Google
  Reputation & Growth Manager**; header copy: "Protect your reputation and
  keep every customer heard."
- Sections: WHAT I FOUND (max 4 prioritized findings), WHAT GREPLIO PREPARED
  (concrete stored work, never vague "AI processed your reputation"), NEEDS
  YOU (max 5 items, each naming a location when applicable and linking to an
  existing workflow), WHAT HAPPENS NEXT (wording that matches real scheduled
  background behavior).
- Deterministic only: no OpenAI call, no provider call, no provider write
  during rendering or briefing. All numbers derive from stored review,
  analysis, draft, risk-alert, and reportability records.
- Recurring business-issue signal: a simple deterministic detector compares
  complaint categories in the current 30 days vs the previous 30 days and
  only surfaces a theme when at least 3 real reviews share the category.
  "Increased" is only claimed when the current count exceeds the comparison
  period. For the DEV reference workspace the current recurring theme is
  "service" (7 reviews this month vs 5 last month, most at RoofTop at
  Exchange Place); wait-time complaints remain the largest category (27 this
  month vs 28 last month, flat, so not claimed as an increase).
- Auto-draft audit: drafts are already generated automatically during review
  import (ReviewSyncService → ReviewReplyDraftService::createDraftForImportedReview),
  gated by `services.greplio.ai_reply_drafts_enabled` and per-tenant
  AiReplySetting. The Review Manager therefore does NOT add a second
  generation pipeline; it verifies and surfaces the existing one. No
  background backfill job was needed: the DEV reference tenant has 0
  unanswered reviews without a usable draft.
- Reuses existing services: ReviewReplyDraftService, ReviewIntelligenceService
  data, ReviewRiskAlertService data, reportability analyses,
  AiReplySettingsResolver, LocationAccessService; orchestration only in
  `App\Services\Greplio\ReviewManagerBriefService`.
- The existing Reviews table, filters, columns, row actions, More menu,
  slide-over detail workflow, Risk Alerts handoff, and Reportable Reviews
  handoff are unchanged. Reply Status remains hidden by default.
- Other pages, workflows, sidebar, billing, and pricing were not changed.

---

## STEP 2.1 (implemented on this branch) — Manager Signal Calibration

Calibrated both managers (Dashboard Greplio Manager + Reviews Review Manager)
so they surface HUMAN DECISIONS, not raw database backlog. No new manager was
added; no page, table, sidebar, or workflow was redesigned.

### Raw operational records vs customer-facing manager decisions

The managers now distinguish four categories:

1. **ROUTINE WORK** — Greplio monitors/analyzes/prepares this without
   immediate human judgment (e.g., routine suggested replies). Surfaced in
   WHAT GREPLIO HANDLED / WHAT GREPLIO PREPARED, never as a per-item executive
   to-do.
2. **HUMAN DECISION REQUIRED** — the customer genuinely must judge or decide
   (sensitive unanswered review, policy/reportability decision, review where
   Greplio cannot safely prepare a reply, blocked draft). This is the only
   category that populates NEEDS YOU by default.
3. **HISTORICAL / STALE BACKLOG** — useful in the detailed pages, not an
   executive-manager alert (e.g., the 1,688-day-old unanswered review, old
   alert rows whose review already has an owner response).
4. **INFORMATIONAL** — useful context (review volume, routine counts, theme).

### Deduplication

- Alert-row counts are never called "reviews". Review-level counts are
  distinct reviews (one review can carry several open risk alerts; a review
  can also have a risk alert + reportability analysis + reply draft).
- The shared `ManagerSignalResolver` defines `needs_human_attention_now`
  deterministically: unanswered + open high/critical risk signal, latest
  reportability analysis needing a human decision, unanswered escalated
  draft, or blocked draft. The union is one review-level decision set.
- Same underlying issue is not triple-counted as risk alert + critical
  GreplioAlert + high-priority task; raw internal task/alert accumulation no
  longer drives the Dashboard manager.

### Time relevance

- Age is context, not the sole rule. Current issues outrank historical
  backlog; an old genuinely critical unresolved review can still surface.
- Review Manager age buckets (0–7d, 8–30d, 31–90d, 91–365d, >365d) are
  computed for audit; the manager uses recent (7d/30d) unanswered context
  instead of the full historical queue.

### Status calibration

- ACTION REQUIRED means a genuinely significant current human decision
  exists (the decision union is non-empty).
- NEEDS ATTENTION means current manageable attention (recent unanswered
  reviews, significant profile issues, prepared Google post approval).
- Raw rows (open alert rows, critical alert rows, open task rows) no longer
  force ACTION REQUIRED by themselves.

### Truthful terminology

- "alerts" for alert rows, "reviews" for distinct reviews, "prepared" for
  drafts, "ready for your review" for approvals, "needs your decision" for
  exceptional human judgment.

### Reused services

GoogleProfileHealthService (significant codes only; stale posting cadence is
a growth opportunity), LocationAccessService, LocationSeoSuggestionQueueService,
existing reportability/risk records; orchestration only in
`App\Services\Greplio\ManagerSignalResolver` + the two existing manager
services. No domain truth was changed, no alerts/tasks/reviews were mass
closed or rewritten.

---

## STEP 3A (implemented on this branch) — Content Manager Decision Layer

### PURPOSE

Greplio knows which locations need fresh Google content, explains why, and
recommends the best existing grounded content opportunity. This is the
MORE VISIBILITY manager's deterministic decision layer. It does NOT generate
copy or images yet, and it never auto-publishes.

### CUSTOMER VALUE

The Google Posts page shows a compact **Greplio Content Manager** above the
existing table: WHAT I FOUND / BEST NEXT CONTENT / NEEDS YOU / WHAT HAPPENS
NEXT. The customer understands which locations need content, why, and which
idea to use next — without being handed a raw suggestion backlog. The
manager is not a chatbot and not a generator widget.

### CONTENT-NEEDED DECISION

Deterministic per-location decision with three states:

- **CURRENT** — cadence is fresh, or a `ready` draft / `scheduled` post
  already covers the need (suppression).
- **NEEDS CONTENT** — cadence gap exists AND a valid grounded candidate is
  available (see Step 3A.1: content need and publish readiness are separate).
- **NEEDS CONNECTION** — content is needed, Greplio can prepare the post
  locally, but Google must be connected before publication.
- **BLOCKED** — gap exists but no safe candidate (`no_safe_content_candidate`),
  no cadence data (`no_cadence_data`), or location inactive.
- **UNKNOWN** — cadence cannot yet be determined safely (no snapshot).

Step 3A.1 refined the decision model: **CONTENT NEED** (cadence + confirmed
publication history + queued work) is independent from **PREPARATION
READINESS** (content needed + active + safe candidate) and **PUBLISH
READINESS** (adds the verified exact Google destination). A missing Google
connection blocks publication, never local content preparation. See
`STEP 3A.1 — CONTENT NEED VS PUBLISH READINESS` below.

### CADENCE SOURCE

`LocationSeoSnapshot` (`posts_count` / `effectiveDaysSinceLatestPost`) with the
canonical `GoogleProfileHealthService::CADENCE_DAYS_THRESHOLD` (45 days).
Provider-confirmed publication state is canonical; creation timestamps are
not used for freshness.

### READY DRAFT / SCHEDULED SUPPRESSION

`publish_status = ready` or `scheduled` (plus submitted/publishing/
waiting_for_google) suppresses a new content-needed action, so no duplicate
work is recommended.

### CANDIDATE SELECTION

Reuses `LocationSeoSuggestionQueueService::contentQueue()`: curated, fresh
(<=60 days), deduplicated, and already excludes used/consumed/dismissed
sources. Ready-now candidates are preferred; otherwise a safe evergreen
`google_post`/`review_driven_content` suggestion. No new idea is generated,
no OpenAI, no web research. The action deep-links into the existing Google
Posts create-from-suggestion flow (`?suggestion_id=...`); when a ready draft
already exists the manager links to that draft instead.

### BLOCKED_NO_SAFE_CONTENT

Returned when the location has a cadence gap but no currently valid grounded
candidate (inactive, expired, dismissed, consumed, wrong-location, or
verify-first-only). The manager never invents content.

### DASHBOARD INTEGRATION

The Dashboard Greplio Manager consumes the SAME
`GoogleContentManagerDecisionService` for its "needs fresh Google content"
signal and next-opportunity, so there is exactly ONE definition of
content-needed across Dashboard and Google Posts.

### NO-AI BOUNDARY

Step 3A performs zero OpenAI text generation, zero image generation, zero web
search, and zero embedding calls. Page render is read-only (no DB writes).

### NO-PROVIDER-WRITE BOUNDARY

No Bundle/Google write of any kind. Publishing remains the existing explicit
Google Posts workflow.

### NEXT PHASE — STEP 3B (FUTURE / NOT IMPLEMENTED)

STEP 3B — BACKGROUND GOOGLE POST COPY PREPARATION is FUTURE and NOT
implemented. When approved, Step 3B will run:

```
decision = GoogleContentManagerDecisionService (Step 3A)
if decision.can_prepare_post !== true: stop
decision -> canonical candidate -> GreplioAiRouter
  -> task google_post_copy (GreplioAiTask::GOOGLE_POST_COPY)
  -> DEV text provider DeepSeek Flash (deepseek-v4-flash, responses protocol;
     production OpenAI via GREPLIO_AI_MANAGER_PROVIDER=openai)
  -> normalized GreplioAiResult
  -> deterministic validation (existing grounding/transactional-claim/CTA
     guards, same semantics as GooglePostTextGenerator)
  -> existing Google Post draft (LocationSeoSuggestion post-type row)
```

Step 3A itself never calls GreplioAiRouter — the router exists for Step 3B+.
Step 3C (image preparation) and Step 3D (orchestration/approval refinements)
are also FUTURE.

---

## STEP 3A.1 (implemented on this branch) — Content Need vs Publish Readiness

### CONTENT NEED ≠ PREPARATION READINESS ≠ PUBLISH READINESS

The Content Manager decision layer answers three separate questions per
location:

1. **CONTENT NEED** — does the business need fresh Google content now?
   Derived ONLY from content state: posting cadence, provider-confirmed
   publication history, ready drafts, scheduled posts, and
   submitted/publishing/waiting posts. It NEVER depends on whether Google is
   connected. Values: `yes` / `no` / `unknown` (unknown when no reliable
   cadence data exists — stale state is never fabricated).
2. **PREPARATION READINESS** (`can_prepare_post`) — can Greplio safely
   generate and save a LOCAL draft in future Step 3B? Requires content
   needed = yes, active location, reliable cadence data, a safe grounded
   candidate, and no existing queued work. A verified Google destination is
   NOT required: the existing composer saves drafts without a destination;
   publishing is the only destination-gated step.
3. **PUBLISH READINESS** (`can_publish_now`) — can Greplio publish to Google
   right now? Adds the verified exact Google destination (and the normal
   publisher prerequisites). When the destination is missing:
   `can_publish_now = NO`, `publish_blocker = GOOGLE_CONNECTION_REQUIRED` —
   and this does NOT change content_needed or can_prepare_post.

### DECISION MODEL

Each location exposes: `state` (current / needs_content / needs_connection /
blocked / unknown), `content_needed` (yes/no/unknown),
`safe_candidate_available`, `can_prepare_post`, `can_publish_now`,
`preparation_blocker` (nullable), `publish_blocker` (nullable),
`latest_confirmed_post_at`, `days_since_latest_confirmed_post`,
`ready_draft_exists`, `scheduled_post_exists`, `best_candidate` (type/id/
title), and `candidate_selection_reason` (ready_now / safe_evergreen).
No persistence is used; decisions are derived from canonical records.

### CUSTOMER-FACING STATES

- **CURRENT** — content is already current or queued.
- **NEEDS CONTENT** — fresh content is needed and Greplio has a safe next
  content candidate (and can publish).
- **NEEDS CONNECTION** — fresh content is needed; Greplio can prepare the post
  locally; Google must be connected before publication.
- **BLOCKED** — fresh content is needed but Greplio cannot safely prepare it
  (no safe content candidate / no cadence data / location inactive).
- **UNKNOWN** — cadence cannot yet be determined safely.

### BRIEFING (FIXED CONTRADICTION)

The old briefing could claim "All locations have current or queued Google
content" while also reporting content gaps. The corrected briefing tells one
coherent story:

- WHAT I FOUND: "3 locations are current. 2 locations need fresh Google
  content." (never "all current" while gaps exist; unknown cadence is reported
  separately).
- BEST NEXT CONTENT: one deterministic grounded candidate per content-needed
  location that Greplio can prepare.
- NEEDS YOU: "Google connection is required before these posts can be
  published" (content is preparable locally; connection blocks publication).
- WHAT HAPPENS NEXT: "Greplio can prepare the content first, then wait for
  Google connection before publication."

### DASHBOARD SHARED SEMANTICS

The Dashboard Greplio Manager consumes the SAME corrected
`GoogleContentManagerDecisionService`. It distinguishes:

- WHAT I FOUND: ":location needs fresh Google content."
- WHAT GREPLIO CAN HANDLE: "A content idea is available."
- NEEDS YOU: "Google connection required before publication" (links to
  Locations) when the gap location can be prepared but cannot publish yet.

### STEP 3B CONTRACT (FUTURE / NOT IMPLEMENTED)

```
decision = GoogleContentManagerDecisionService
if decision.content_needed !== YES: stop
if decision.can_prepare_post !== true: stop
candidate
  -> GreplioAiRouter -> task google_post_copy
  -> DEV DeepSeek Flash (deepseek-v4-flash, responses protocol)
  -> normalized GreplioAiResult
  -> deterministic validation (existing grounding/transactional/CTA guards)
  -> save into the existing local Google Post draft workflow
```

`decision.can_publish_now` does NOT need to be true for local draft
preparation. Publication remains the existing explicit workflow and still
enforces all Google/Bundle destination requirements. Step 3B is NOT
implemented in this step.

### AI PROVIDER ARCHITECTURE RULE

`GreplioAiRouter` (`app/Services/Greplio/Ai/`) is now the provider-agnostic
gateway for NEW manager AI work. Managers own business orchestration; the
router owns provider, model, protocol, and normalized AI response.

- DEV text provider: DeepSeek Flash (`deepseek-v4-flash`, `responses`).
- PROD text provider: OpenAI / configurable
  (`GREPLIO_AI_MANAGER_PROVIDER=openai`).
- Images: existing OpenAI image pipeline retained for future Step 3C.
- Legacy OpenAI flows (review replies, post copy/images, SEO suggestions,
  reportability, risk triage) remain untouched; the router is not used by
  them.

---

## STEP 3B.1 (implemented on this branch) — Controlled Google Post Copy Preparation

### INPUT DECISION

The ONLY automatic-preparation eligibility authority is
`GoogleContentManagerDecisionService` (Step 3A.1). A location is prepared
only when:

```
content_needed = YES
AND can_prepare_post = true
AND a safe grounded candidate exists
```

`can_publish_now` is intentionally NOT required — a missing Google connection
blocks publication, never local preparation.

### GREPLIO AI ROUTER

Copy generation goes through `GreplioAiRouter::run()` with
`GreplioAiTask::GOOGLE_POST_COPY`. The manager service contains no provider
specific transport: it never knows the DeepSeek endpoint, API key, protocol,
or wire format. DEV resolves to provider `deepseek`, model
`deepseek-v4-flash`, protocol `responses`. There is NO silent OpenAI fallback:
DeepSeek failures fail safely and visibly.

### DEV DEEPSEEK FLASH

DEV text provider is DeepSeek Flash (`deepseek-v4-flash`) through the
configured DeepSeek OpenAI-compatible endpoint and `DEEPSEEK_PROTOCOL=responses`
protocol. The manager task requests structured json_schema output
(`post_text` only) and a bounded 2000-token budget so the model can emit the
final JSON message after reasoning. Reasoning-only responses (no message) are
treated as empty and never persisted.

### GROUNDING

`GooglePostCopyContextBuilder` builds provider-independent grounded context
shared with the legacy manual generator (identical sources: selected
candidate, location, BusinessProfileSnapshot, Business Facts, Ideas &
Sources, Brand Voice, review themes, approved capabilities, language).
DeepSeek may only write from that supplied context.

### LANGUAGE

The automatic draft follows the same language rules as the manual workflow
(location country → ro/de/fr/it/es/en; candidate override respected). The
generated copy must match the expected language.

### VALIDATION

`GooglePostCopyValidator` deterministically rejects: empty output, malformed
JSON, text over 1500 characters, placeholder text, Markdown/system garbage,
provider/debug artifacts, leaked prompt instructions, unsupported
price/discount/guarantee/availability claims, language mismatch, and
unsupported transactional claims (same rule table as the manual generator).
Provider success is not draft acceptance.

### DRAFT PERSISTENCE

A successful result is persisted as a NORMAL existing Google Post draft
(`LocationSeoSuggestion` post-type row, `suggestion_type=google_post`,
`publish_status=draft`, `post_source=profile_opportunity`,
`post_source_record_id=<candidate id>`). The existing Google Posts workflow
owns the post afterward: open, edit, improve, regenerate manually, upload/generate
image manually, CTA, schedule, publish, reconcile — all unchanged. No parallel
post model, no parallel publisher. (`LocationBusinessPost` remains the
DataForSEO read model, not the writable draft model.)

`draft` was chosen over `ready`: in the existing product `ready` requires
copy AND image; a manager-prepared copy-only post is a reviewable draft until
an image is added (manually or in future Step 3C).

### PROVENANCE

Manager-prepared identity is stored in existing metadata (no migration):

```json
"metadata": {
  "manager": {
    "prepared_by": "greplio_content_manager",
    "manager_step": "content",
    "prompt_version": "content-manager-v1",
    "decision_reason": "cadence_stale",
    "candidate_type": "...",
    "candidate_id": 558,
    "language": "ro",
    "prepared_at": "...",
    "protocol": "responses"
  },
  "source_snapshot": { "candidate_title": "...", "candidate_reason": "...", "candidate_evidence": [...] }
}
```

This supports future idempotency, trust records, and approval-rate metrics.

### IDEMPOTENCY

One active manager-prepared draft per location (draft/ready + manager marker)
suppresses the content gap (decision service returns `manager_draft_exists`)
and prevents duplicate generation. A repeated invocation returns
`SKIPPED_ALREADY_PREPARED` without calling AI. Immediately before persistence
the Step 3A.1 decision is recomputed: if another draft appeared during
generation the run returns `SKIPPED_ALREADY_COVERED` (race-safe).

### PUBLISH BOUNDARY

Prepared posts never publish automatically. `can_publish_now` remains
separate; the existing `BundleGooglePostPublisher` still enforces the exact
verified destination before any Google/Bundle write. Disconnected locations
prepare locally and show "Connect Google before publishing".

### NO IMAGE

STEP 3C IMAGE PREPARATION: FUTURE — no image automation, no
`GooglePostImageGenerator`, no `gpt-image-1` calls in this step.

### NO RECURRING SCHEDULE YET

AUTOMATIC RECURRING PREPARATION: FUTURE. Step 3B.1 ships the smallest callable
orchestration only: `GoogleContentManagerPreparationService` +
`greplio:content-manager:prepare` (explicit `--tenant`/`--tenant-id` scope,
optional `--location-id`, `--dry-run`, `--limit`, prints
PREPARED/SKIPPED/BLOCKED/FAILED; refuses to run without explicit tenant
scope).

### REAL DEV PILOT

Controlled pilot on workspace `49d2c5a6-157a-406a-a547-84cc376fd2c8`
(2026-08-30), two eligible locations:

- La Umbreluțe (candidate review_driven_content #558) → post 3493, Romanian.
- RoofTop at Exchange Place (candidate google_post #3268) → post 3494,
  English.

Both posts are `draft`, provider DeepSeek Flash (`deepseek-v4-flash` /
`responses`), grounded and validated; quality audit PASS on grounding,
business-fact accuracy, language, tone, Google-post quality; no
hallucinations or unsupported claims; not published (no destination required
for preparation). Real provider integration debugging found and fixed two
adapter issues (array `text` field parsing; reasoning-only responses under a
small token budget). No images, no scheduler, no provider writes.

---

## STEP 3B.2 (implemented on this branch) — Copy Reliability / Cost / Review-State Hardening

### NORMAL CALL COUNT

One eligible work item normally results in exactly ONE provider call:
`1 request → normalized response → deterministic validation → persistence`.
No speculative probes, no format-discovery calls, no hidden second
generation. If validation dislikes the writing, the item fails visibly — it
is never automatically regenerated.

### RETRY POLICY (FINAL)

TRANSPORT RETRY (allowed, bounded): 1 initial request + at most 1 retry, only
for genuinely transient failures (connection errors, retryable 5xx).
Permanent 4xx, valid-but-empty semantic responses (reasoning-only output),
and business/validation failures are NEVER retried. No loops, no runtime
response-shape probing.

### EMPTY RESPONSE ROOT CAUSE

During Step 3B.1, DeepSeek Flash with a small output budget could consume the
entire budget on reasoning and return NO visible message:

- PROVIDER_RESPONSE_VALID: YES (HTTP 200)
- VISIBLE_OUTPUT_EMPTY: YES
- TOKEN_LIMIT_EXHAUSTED: YES (reasoning reached the cap)
- REASONING_TOKENS_REPORTED: 700/700 at a 700-token budget; 786 reasoning +
  58 visible at a 1200-token budget (captured debug responses)
- OUTPUT_TOKENS_REPORTED: DeepSeek `output_tokens` INCLUDES reasoning tokens
- FINISH/STATUS: responses returned `status=completed`; the adapter now logs
  `status` + `incomplete_details` on failures for future diagnosis

### DEEPSEEK RESPONSES PARSING

The adapter deterministically supports the actual observed Responses shapes:
`output[].content[].output_text` and `text` parts, top-level `output_text`,
flat `text` arrays, and the echoed `text` config object `{format, verbosity}`
which is never treated as content or cast to a string. Usage is normalized:
`input_tokens`, `output_tokens`, and (where reported)
`reasoning_tokens` (`usage.output_tokens_details.reasoning_tokens`); visible
text tokens = output_tokens − reasoning_tokens. No runtime probes.

### TASK-SPECIFIC GENERATION BUDGET

`google_post_copy` has its own output budget:
`services.greplio.ai_manager.tasks.google_post_copy.max_output_tokens`
(default 2000 — the proven reliable bound for DeepSeek Flash; smaller budgets
produced reasoning-only responses). This is task-specific and does not change
other future manager tasks.

### USAGE ACCOUNTING

The manager task records input/output/reasoning tokens, latency, request id,
provider, model, and protocol in the prepared post's manager metadata (no
secrets). Retroactively, the two pilot posts store combined `output_tokens`
only; DeepSeek's reasoning breakdown is now captured for future runs.

### PROMPT COMPACTNESS

The manager path compacts the grounded context before sending: null/empty
blocks (customer idea, suggestion, review evidence, verified source, brand
voice, business type, empty business profile, empty facts) and null location
fields are removed; all factual grounding is preserved.

### REVIEW-STATE SEMANTICS

Manager-prepared posts persist with `publish_status = draft` (the existing
product's reviewable, editable draft state; `ready` would wrongly imply an
image and publishability). The Content Manager's "ready for review" wording
is the MANAGER REVIEW STATE for a normal editable draft — one truthful
semantic, no status change, no impact on the manual flow.

### PROVENANCE

Prepared posts identify: prepared_by (`greplio_content_manager`), manager
step, prompt version, decision reason, candidate type/id, language, task,
provider/model, protocol, timestamps, and usage — enough for future Trust
Record (prepared/approved/edited/rejected/published) without a UI today.

### FAILURE BEHAVIOR

Return/result and logs distinguish: not eligible (`blocked/content_not_needed`,
`blocked/no_safe_content_candidate`, `blocked/insufficient_grounding`),
already prepared (`skipped/already_prepared`), validation blocked
(`failed/validation_*`), and provider transient failure
(`failed/provider_*`). A future scheduler must persist failed-item state to
avoid re-hammering the same item — documented requirement, no migration now.

### IDEMPOTENCY

Re-verified on the real pilot posts: repeated preparation returns
`skipped/already_prepared` with ZERO AI calls and ZERO new posts.

### SCALE TOKEN ESTIMATE (observed usage only, no fabricated cost)

- AVERAGE_INPUT_TOKENS_PER_POST: ~1021 (989 + 1053 / 2)
- AVERAGE_TOTAL_OUTPUT_TOKENS: ~1048 (379 + 1716 / 2; includes reasoning)
- VISIBLE OUTPUT: not separately recorded for the two pilot posts (DeepSeek
  reports reasoning separately; the adapter now captures it)
- NORMAL_AI_CALLS_PER_POST: 1
- WORST_ALLOWED_TRANSPORT_ATTEMPTS: 2
- 100 locations × 4 posts/month = 400 posts → ~400 normal AI calls, ~408k
  input tokens, ~419k total output tokens (incl. reasoning). Dollar cost not
  fabricated (no reliable pricing configured).

---

## STEP 3C.1 (implemented on this branch) — Controlled Google Post Image Preparation

### IMAGE ELIGIBILITY (POST-BASED)

Image preparation operates on EXISTING manager-prepared posts — never on
`content_needed`. A post is eligible when: `metadata.manager.prepared_by =
greplio_content_manager`, `publish_status = draft`, post text exists, no valid
image attached (no media, no generated_image_path/post_image_url/
post_image_path), candidate provenance exists, location is active. One image
opportunity = one existing prepared post.

### EXISTING IMAGE PIPELINE REUSE

`GoogleContentManagerImagePreparationService` calls the EXISTING proven
`GooglePostImageGenerator` (OpenAI account, `gpt-image-1`, `/images/generations`,
b64 → durable PNG on the public disk under `google-posts/Y/m/d/`). The manager
service never knows the OpenAI endpoint, API key, HTTP payload, or response
format, never calls DeepSeek, never uploads to Bundle, and never publishes.
The generator accepts an optional additive `visualDirection` used only by the
manager path; the manual Generate/Regenerate flow is unchanged.

### SETTINGS

IMAGE_PROVIDER: OpenAI (existing account) · IMAGE_MODEL: gpt-image-1 ·
IMAGE_SIZE: 1024x1024 · ASPECT_RATIO: 1:1 · FORMAT: png · QUALITY: medium ·
STORAGE: public disk `google-posts/Y/m/d/<uuid>.png`.

### VISUAL TRUTHFULNESS POLICY

Generated images are editorial/conceptual marketing artwork, never documentary
photos of the real business. Prompts forbid exact storefront/interior/terrace/
skyline reproduction, real staff/customers, names, quotes, prices, hours,
logos, signage, and readable text; no before/after or medical/dental imagery.

### IMAGE PROMPT GROUNDING

The manager prompt is built only from trusted context: post text, selected
candidate, business category, location city, and a deterministic safe visual
direction (rooftop-evening editorial, hospitality-feedback concept, healthcare
concept, or generic category-appropriate atmosphere). Raw customer/review
names, private information, API metadata, and debug data are never included.

### PROVENANCE

Stored in existing metadata (`metadata.manager.image`): manager_step
`content_image`, post_id, candidate_type/id, image_prompt_version, provider
(openai), model, size, image_path, prompt summary, prepared_at — plus row-level
`generated_image_path` / `post_image_url` / `post_image_alt`. No migration.

### IDEMPOTENCY

Maximum one active manager-prepared image per post. Eligibility is rechecked
before generation AND immediately before attach; if an image appeared during
generation the temp file is deleted and the run returns
SKIPPED_ALREADY_COVERED. Repeated command execution produces
NEW_IMAGE_AI_CALLS = 0 and NEW_MEDIA = 0.

### FAILURE BEHAVIOR

Provider failure, invalid response, and persistence failure are distinct and
safe: no partial image state, temp files cleaned, bounded transport retry (1
initial + at most 1 retry via the existing generator). Aesthetically mediocre
output is NOT auto-regenerated — that belongs to manual review/regenerate.

### REAL DEV PILOT (2026-08-30)

Posts 3493 (La Umbreluțe, warm hospitality/feedback concept, Iași) and 3494
(RoofTop at Exchange Place, upscale rooftop-evening editorial concept, Jersey
City) each received ONE OpenAI gpt-image-1 image (1024x1024 PNG). Both remain
`draft` with no Bundle upload, no Google write. Real image calls: 2.
Idempotency recheck: 0 additional calls, 0 duplicates. Structural checks PASS
(valid TrueColor PNGs, correct dimensions, rich color variance); semantic
visual review is the human gate — inspect the exact edit URLs before approval.

### NO BUNDLE / NO GOOGLE / NO SCHEDULER

BUNDLE_UPLOAD_CALLS: 0 · GOOGLE_WRITE_CALLS: 0 · AUTO_PUBLISH: NO ·
RECURRING_SCHEDULER_ADDED: NO. Posts remain local drafts; the customer keeps
the normal Google Posts edit/replace/regenerate/publish flow.

## STEP 3D.1 (implemented on this branch) — Background Content Orchestration + Failure Memory

### PURPOSE

Connect the proven components (Step 3A decision → Step 3B copy → Step 3C
image) safely in the background: a customer can leave Greplio alone for 7
days and Greplio checks cadence, selects a safe grounded candidate, prepares
copy, prepares an image, and leaves ONE normal Google Post draft ready for
review — without duplicate work and without hammering failed work items.

### ORCHESTRATION (COMPOSE, DO NOT REBUILD)

`GoogleContentManagerOrchestrator` composes the existing proven services only:

```
GoogleContentManagerDecisionService
  → content_needed=YES + can_prepare_post=true
GoogleContentManagerPreparationService
  → existing manager-prepared Google Post draft
GoogleContentManagerImagePreparationService
  → image attached to the same post
```

No second decision engine, writer, prompt builder, image generator, post
model, or publisher was created. The orchestrator coordinates only.

### TENANT SCOPING

Every background run is tenant-scoped:

- Daily dispatcher (`greplio:content-manager:automate`) obtains
  automation-enabled tenants and dispatches ONE
  `RunGoogleContentManagerForTenantJob` per tenant (`ShouldBeUnique` per
  tenant, queue `seo`, timeout 180s, tries 1).
- The tenant job re-checks the gate and evaluates only that tenant's active
  locations; all queries are `tenant_id`-scoped and location-isolated.

### AUTOMATION CONFIG GATE

`services.greplio.content_manager_automation_enabled` (env
`GREPLIO_CONTENT_MANAGER_AUTOMATION_ENABLED`, default `false`) — business code
consumes config only, never `APP_ENV === production`. Controlled rollout:
`GREPLIO_CONTENT_MANAGER_AUTOMATION_TENANTS` (comma-separated tenant UUIDs)
restricts automation to an allowlist; empty allowlist = every tenant under
the global gate. DEV reference workspace is allowlisted; production default
stays OFF.

### FAILURE PERSISTENCE (MIGRATION ADDED)

New `google_content_manager_work_items` table + `GoogleContentManagerWorkItem`
model: tenant_id, location_id, work_type (`content_preparation`), stage
(`content_decision` / `copy_preparation` / `image_preparation`), status,
candidate_type, candidate_id, post_id (nullable), attempt_count,
last_attempt_at, next_attempt_at, failure_class, failure_code,
last_error_summary, resolved_at, metadata. Secrets, Authorization headers,
and full provider responses are never stored — only safe summaries.

### WORK IDENTITY

The canonical work stream is `tenant_id + location_id + work_type`
(`content_preparation`); one open work item per stream is reused (stage and
attempts are updated in place) instead of inserting duplicate attempt rows.
The chosen candidate/post and decision snapshot are recorded on the item so
outcome memory stays stable across daily runs.

### FAILURE CLASSES

success · partial_success_copy_only · already_covered · no_safe_content ·
insufficient_grounding · validation_failed · transient_provider ·
configuration · storage_failure · post_state_changed · suppressed ·
superseded · running.

### COOLDOWN POLICY

- SUCCESS / ALREADY_COVERED / POST_STATE_CHANGED / SUPPRESSED / SUPERSEDED →
  resolved (`resolved_at`, `next_attempt_at = null`).
- NO_SAFE_CONTENT / INSUFFICIENT_GROUNDING / VALIDATION_FAILED /
  CONFIGURATION → long cooldown (7 days default), no immediate AI retry.
- TRANSIENT_PROVIDER / STORAGE_FAILURE / PARTIAL_SUCCESS_COPY_ONLY →
  bounded retry after 24h default.
- Provider-layer transport retry (1 + 1) stays separate from scheduler
  retries; the two never combine into uncontrolled AI spend.

### RUN BUDGET

`GREPLIO_CONTENT_MANAGER_MAX_NEW_POSTS_PER_RUN` (default 5) bounds new copy
preparations AND image completions per tenant run. If eligibility logic
breaks, Greplio cannot create unbounded posts/images. One active
manager-prepared draft per location is enforced by the decision layer.

### MANUAL WORK WINS / REJECTION MEMORY

Decisions are recomputed before copy and before image; manual drafts,
scheduled/published posts, dismissed candidates, and inactive locations
suppress generation. If the customer rejects/cancels a manager-prepared
post, the post row is dismissed via the existing suggestion lifecycle and a
durable `suppressed` work item records the candidate so the same candidate
is never recreated on a later run.

### CANDIDATE LIFECYCLE

`suggested/planned/needs_verification` → selected by the decision service →
converted into a manager draft (post_source_record_id) → consumed (queue
exclusion via handled topic keys once active/published) → dismissed
(excluded from the curated queue) → human rejection (durable suppression).
AI failure never consumes a good candidate prematurely; it only records a
cooldown, and the same candidate may be retried after expiry.

### PARTIAL SUCCESS

If copy succeeds but the image fails, the good copy draft is KEPT and the
work item is `partial_success_copy_only`; the next run completes the image.
Customer-facing wording stays truthful ("copy ready, image needs attention"),
never "preparation failed".

### OBSERVABILITY

Each tenant run logs/records: TENANT, LOCATIONS_CHECKED, CONTENT_NEEDED,
ELIGIBLE, POSTS_PREPARED, IMAGES_PREPARED, PARTIAL_SUCCESS, BLOCKED, FAILED,
SKIPPED, TEXT_AI_CALLS, IMAGE_AI_CALLS, DURATION_MS. No secrets.

### SCHEDULER

Registered daily at location_seo_daily_time + 50 minutes (03:50 default,
after suggestion generation at +40) with `withoutOverlapping`, gated by the
automation config. Cheap steady state: when locations are current the run is
read-only with zero AI calls.

### PAGE RENDER SAFETY

Dashboard, Google Posts, Content Manager widget, Reviews, and Profile Health
render with zero AI calls (test-asserted).

### SEVEN-DAY-AWAY BEHAVIOR

With automation registered AND enabled for the tenant: Greplio checks
locations automatically, selects grounded content, prepares copy, prepares
the image, avoids duplicates, applies failure cooldowns, and lets manual
customer work win. It NEVER publishes without human approval. The customer
returns to a normal Google Post draft ("Greplio prepared this for you") and
keeps the existing review/edit/connect/publish workflow.

### NO-AUTOPUBLISH BOUNDARY

No Bundle media upload, no Bundle post creation, no Google write, no profile
mutation. Disconnected locations still get prepared locally; Google
connection remains a publish-only blocker.

### UX

The Content Manager "WHAT HAPPENS NEXT" only claims automatic checking when
the automation gate is truly enabled for the tenant; otherwise it keeps the
monitoring wording. Prepared post cards say "Prepared by Greplio — review
before publishing." when the image is attached. No dashboard technical cards
were added.

---

---

## STEP 4A (implemented on this branch) — Local Visibility & Competitor Evidence Foundation

### PURPOSE

Give Greplio a trustworthy external definition of "are my locations actually
winning on Google?" This is the EVIDENCE LAYER, not yet a Competitor
Manager: which local searches matter, does the Greplio location appear, at
what position, which real businesses appear above/around it, and which
competitor/review/activity gaps are directly measurable.

NO AI strategy, NO Next Best Action, NO Dashboard redesign, NO Content
Manager changes, NO billing changes. Small / safe / evidence-first.

### PROVIDER AND ENDPOINT

- Provider: DataForSEO (existing account/credentials reused).
- Endpoint: **Google Maps SERP Live Advanced** —
  `POST /v3/serp/google/maps/live/advanced` (confirmed against current
  DataForSEO docs).
- Capability: one synchronous POST returns up to 100 Google Maps local
  results for a keyword around a location coordinate (`search_this_area`
  semantics). No task polling.
- Why: this is the only current DataForSEO API that returns actual local
  Maps search results with query, geographic origin, rank/order, business
  identity (place_id / feature_id), rating/review counts, and address.
- Cost unit: measured `$0.002` per request in the live DEV response
  (DataForSEO SERP pricing page is authoritative for production; no
  fabricated rates).
- Location precision: `location_coordinate = "lat,lng,zoom"` (7 decimal
  places max), deterministic origin at the location's own coordinates.
- `search_places=false` is REQUIRED for local-intent keywords (DataForSEO
  docs recommendation): with the default `true`, Google Maps returns a
  single-place card for exact-match local terms instead of the local result
  set (observed in the pilot).

### PROVIDER ABSTRACTION

`LocalVisibilityProvider` contract + `DataForSeoLocalVisibilityProvider`
adapter. Business/domain code consumes normalized DTOs
(`LocalVisibilitySearchData` / `LocalVisibilityResultData`) and never sees
raw DataForSEO JSON. The adapter owns endpoint, auth, request format,
response normalization, and provider errors. No AI decides any rank or
competitor.

### TRACKED-TERM FOUNDATION (GROUNDED, MAX 3)

`location_visibility_terms` stores tracked searches with REQUIRED
provenance: `source_type` (`gbp_primary_category`,
`gbp_additional_category`, `location_name`, `verified_service`,
`customer_fact`, `explicit`) + `source_id` + `metadata.provenance`
explaining WHY the term is tracked. Terms are derived only from current
Greplio data (GBP categories, verified name, city, verified services);
never LLM-invented; generic "near me" style terms are rejected
deterministically. Maximum 3 tracked searches per location.

### SEARCH ORIGIN

One canonical search point per location: the location's own coordinates at
zoom `14z` (config `GREPLIO_LOCAL_VISIBILITY_ZOOM`, default `14z`), stored
as `search_origin_latitude/longitude/label` on every snapshot. Why 14z:
street-level `17z` produced degenerate 1-result windows for exact-match
local terms (observed), while 14z returns the local market context (3–100
results) centered on the business. No geo-grid, no multi-origin tracking.

### TARGET MATCHING

Deterministic hierarchy (never business-name alone):
1. exact Google place_id,
2. exact feature_id,
3. strong fallback: normalized name AND (street-level address overlap OR
   coordinates within 0.5 km).
Observed pilot match method: `exact_place_id`.

### RANK SEMANTICS

Canonical position = provider result position in the selected Google Maps
local result set (`rank_absolute`; `rank_group` preserved in metadata).
Never organic rank, never local-pack rank, never the GBP profile health
score. NOT FOUND is real data: target absent from the measured result
window stores `target_found = false` with NO fabricated position.

### PERSISTENCE (APPEND-ONLY)

New migration adds three tables:

- `location_visibility_terms` — grounded tracked terms (tenant/location
  scoped, provenance required, unique per term).
- `location_visibility_snapshots` — point-in-time evidence (term, search
  origin, provider, target_found/position, result_count, provider task id,
  check_url, provider cost, status/error class/summary, metadata).
- `location_visibility_results` — normalized local results (position,
  business name, place_id/feature_id, address, coords, rating_value,
  rating_max, votes_count, is_target, result_type).

Snapshots are never overwritten — history is append-only for future rank
movement / review velocity. No API keys, tokens, or full provider responses
are stored.

### LOCAL RESULT EVIDENCE / COMPETITOR-CANDIDATE DEFINITION

A result is first a `LOCAL_SEARCH_RESULT`; it becomes a competitor candidate
only when repeated/direct local search co-occurrence supports it (same
category/intent, same geographic market, appears in tracked results).
Pilot candidates (3): Greene Hook Bar & Kitchen, The Ashford,
Six26 - Lounge and Rooftop — each appeared in multiple tracked searches.
No permanent competitor table yet; results alone are the evidence.

### METRIC-SOURCE TRUTH

Own business rating/review count remains canonical `BusinessProfileSnapshot`
(official GBP owner/profile data) — never derived from the Maps result set.
Competitor ratings/review counts are provider-reported fields from the Maps
response, explicitly labeled `metric_source =
provider_reported_google_maps_result`. Incompatible metrics are never
silently compared.

### PILOT RESULT (DEV, 2026-08-30)

Pilot location: RoofTop at Exchange Place (location 12, tenant 2, Jersey
City, NJ; verified place_id, lat 40.7157003 / lng -74.0337627).

Final tracked terms (all grounded; 3 real requests, `$0.002` each):

- `rooftop bar jersey city` (name token + primary GBP category "Lounge bar"
  + city) → 6 results, target #1, exact_place_id.
- `rooftop lounge jersey city` (name token + primary category + city) →
  3 results, target #1, exact_place_id.
- `bars jersey city` (primary category bar intent + city) → 100 results
  (provider cap), target #1, exact_place_id.

A weak initial term (`rooftop restaurant jersey city`, single-result window)
was rejected/deactivated and replaced by the grounded broader term — weak
terms STOP rather than being invented.

REAL_PROVIDER_REQUESTS (final pilot): 3 · RESULTS_RETURNED: 109 ·
TARGET_FOUND: 3/3 · TARGET_POSITION: 1 on all three · DATA_QUALITY: PASS ·
CUSTOMER_TRUSTWORTHY: YES. Data-quality tuning additionally consumed 13
diagnostic requests (~$0.026) to confirm the search_places/zoom semantics;
the official pilot run is the 3-request final scan.

### COST / REQUEST VOLUME MODEL

Measured unit cost: `$0.002`/request. Model only: 100 locations × 5 terms ×
weekly = 500 searches/week ≈ 2,000 searches/month. NOT activated — Step 4A
has no scheduler and no recurring tracking.

### CONTROLLED COMMAND

`greplio:local-visibility:scan` requires explicit `--tenant`/`--tenant-id`
AND `--location-id` (refuses global scope), with optional `--term=*`,
`--dry-run`, `--limit` (default 3). It performs bounded read-only provider
searches and stores append-only evidence. No scheduler registered; page
renders never scan.

### NO-AI / NO-WRITE BOUNDARY

OPENAI_CALLS: 0 · DEEPSEEK_CALLS: 0 · IMAGE_AI_CALLS: 0. The only provider
interaction is the explicit read-only DataForSEO Maps request. No Google or
Bundle write, no auto-publish, no Content Manager changes.

### FUTURE STEP 4B BOUNDARY

If data quality passes review, FUTURE Step 4B will build the LOCAL
VISIBILITY MANAGER ("Your location appears in 2 of 3 important searches",
"Two nearby competitors consistently rank above you", "Your biggest
measurable gap is review volume"). NOT implemented in Step 4A.

---

## STEP 4A.1 (implemented on this branch) — Market-Position Validity & Search-Origin Bias

### PURPOSE

Step 4A measured every search from the business's own coordinates and the
pilot returned position #1 for all tracked searches. Before any customer-
facing Local Visibility UI, Step 4A.1 verifies what that rank means: does #1
mean the business wins across its local market, or only when searched from
its own premises? This is a small evidence-calibration step — not a geo-grid,
no manager UI, no AI, no scheduler, no Content Manager or billing changes.

### STEP 4A BASELINE REMAINS VALID

The existing near-premises snapshots (RoofTop at Exchange Place, Jersey City,
zoom 14z, exact_place_id matches) remain valid NEAR-PREMISES LOCAL SEARCH
EVIDENCE. They are never deleted, reinterpreted, or reclassified.

### SEARCH ORIGIN IS FIRST-CLASS EVIDENCE

Every new snapshot records origin metadata (no migration — the existing
`metadata` JSON column supports it):

- `origin_role`: `near_premises` | `market_reference` (future `multi_point`
  reserved),
- `origin_type`: `location_coordinate` | `location_name` | `location_code`,
- `origin_label` + `origin_location_name`/`origin_location_code`.

`search_origin_label` now carries the role and mechanism
(e.g. `near_premises:location_coordinate:40.7157003,-74.0337627,14z` or
`market_reference:location_name:Jersey City,New Jersey,United States`).
Step 4A-era snapshots without origin metadata are near-premises evidence by
documented default and are never rewritten.

### MARKET REFERENCE (DETERMINISTIC)

Provider semantics audited: DataForSEO Google Maps SERP Live Advanced
supports `location_name`, `location_code`, and `location_coordinate` as
alternative origins. The trusted market reference for the pilot is the
provider's documented city location name:

MARKET_REFERENCE: `Jersey City,New Jersey,United States` (origin role
`market_reference`, type `location_name`).

WHY_TRUSTWORTHY: it is a provider-supported location parameter (not an
arbitrary street corner), validated live (status 20000, real Jersey City
result sets), and deterministic per city. Cities without a validated
reference refuse market-reference scans (`LocalVisibilityMarketReferenceService`
returns null; the command errors rather than inventing an origin).

### TERM INTENT CLASSIFICATION

Terms are classified deterministically (`LocationVisibilityTermService`):

- `distinctive_name_overlap` — term contains a distinctive normalized token
  of the verified business name (e.g. "rooftop" for RoofTop at Exchange
  Place),
- `generic_market` — category/service words + market words only (e.g. "bars
  jersey city", "lounge bar jersey city"),
- `category_specific` — category phrase without a market word (reserved).

AUDIT: for RoofTop, "rooftop" is BOTH a category/service intent word and a
distinctive business-name token; the classifier labels such terms
`distinctive_name_overlap` and customer reporting must treat them as
brand/distinctive-intent evidence, not generic market evidence.

### TWO-ORIGIN COMPARISON (NOT A GEO-GRID)

Maximum 2 origins per validation: near-premises (business coordinates, 14z)
vs ONE deterministic market reference. Position delta = market_reference
position − near_premises position (null when either origin did not find the
target). No 3x3/5x5 grids, no heatmaps, no rank trackers.

### CUSTOMER-SAFE LANGUAGE CONTRACT

Allowed (future Step 4B): "Near your location, you appeared #1 for 'bars
jersey city'." · "From our Jersey City market reference, you appeared #29."
· "You appeared in all measured searches." · "The Ashford appeared near the
top across 3 tracked searches."

NOT allowed without stronger evidence: "You are #1 in Jersey City." · "You
dominate Jersey City." · "You have 100% local visibility." · "You beat every
competitor." · "Your SEO is excellent."

### REAL CALIBRATED EVIDENCE (2026-08-30, RoofTop at Exchange Place)

Official new requests: 4 (3 market-reference + 1 near-premises for the new
generic term). Existing near-premises snapshots were reused for "bars jersey
city" and "rooftop bar jersey city". Optional second-location sanity check:
Berăria Veche (Iași) attempted once; DataForSEO rejected the unvalidated
`Iași,Romania` location name — SECOND_LOCATION_USED: NO (no arbitrary
reference used; the provider failure is stored as evidence).

| TERM | INTENT_CLASS | NEAR | MARKET | DELTA |
| --- | --- | --- | --- | --- |
| bars jersey city | generic_market | #1 | #29 | +28 |
| lounge bar jersey city | generic_market | #1 | #4 | +3 |
| rooftop bar jersey city | distinctive_name_overlap | #1 | #1 | 0 |

PROXIMITY_BIAS_OBSERVED: YES — a #1 near-premises position does NOT imply a
city-wide #1 for generic terms ("bars jersey city" drops to #29 from the
market reference). Rooftop-specific searches stay #1 at both origins.

### COMPETITOR STABILITY

Deterministic candidate rule: a business is a competitor candidate when it
appears in ≥2 (term × origin) snapshot pairs with best position ≤20, OR in
both origin roles within the top 10, OR adjacent to the target in any
snapshot. Evidence strength: strong = ≥2 origins AND ≥3 pairs AND best ≤10;
moderate = ≥2 pairs OR best ≤10 OR adjacent; weak = candidate by adjacency
only. Step 4A candidates after calibration:

- Greene Hook Bar & Kitchen — STRONG (5 pairs, 2 origins, best #2, worst #36,
  4.2/671),
- The Ashford — STRONG (6 pairs, 2 origins, best #2, worst #20, 4.0/1962),
- Six26 - Lounge and Rooftop — STRONG (6 pairs, 2 origins, best #2, worst
  #46, 4.3/1034).

New candidates from the broader market-reference window: Canopy Central Bar
& Bistro (5 pairs, best #4, 4.4/38) and Sophia Rooftop (5 pairs, best #6,
3.8/5). One-off results (e.g. position #83 in a single window) are NOT
promoted.

### METRIC-SOURCE TRUTH (UNCHANGED)

Own rating/review count remains canonical `BusinessProfileSnapshot` (4.2 /
3625). Competitor rating/review counts are provider-reported Maps result
fields, explicitly labeled `metric_source = provider_reported_google_maps_result`.
Small timing discrepancies (e.g. 3627 vs 3625) are normal and documented.

### DATA QUALITY VERDICT / STEP 4B READINESS

PROXIMITY_BIAS_OBSERVED: YES · GENERIC_TERM_DATA_QUALITY: PASS ·
MARKET_REFERENCE_DATA_QUALITY: PASS · COMPETITOR_STABILITY: PASS ·
CUSTOMER_LANGUAGE_SAFE: YES.

STEP_4B_READY: YES — Greplio can say where a business ranks with measured
language, distinguish near-premises from market position, identify repeated
competitor candidates, and state factual review/rating gaps. It CANNOT claim
city-wide dominance without stronger evidence.

### READ-ONLY LOCAL VISIBILITY PAGE (Step 4A.1)

A small read-only `Local Visibility` page (dashboard panel, Locations
group) renders the measured evidence with no provider calls, no AI calls,
and no writes on render:

- Summary: TRACKED SEARCHES, SEEN IN LOCAL RESULTS (found/tracked), and
  AVERAGE OBSERVED POSITION (only across positions that were actually
  measured; null when nothing is measured yet).
- Per-search table: LOCATION · SEARCH · OBSERVED POSITION · TREND ·
  LAST CHECKED, with the deterministic search-origin label under each
  search. Trend is UP / DOWN / UNCHANGED only when the two latest
  snapshots are like-for-like (same term, same origin role + type);
  otherwise INSUFFICIENT_HISTORY. NOT FOUND is a real observation with no
  fabricated rank; a term with no snapshot says "Not measured yet".
- TOP COMPETITORS (max 5 per location): business, appears-across count,
  observed position range, provider-reported rating/review count. Derived
  deterministically from stored observations only; the customer's own
  location is excluded.
- Wording contract: "Observed position", "Based on a local Google search
  sample from your business area" — never "Your exact Google ranking".
- Empty state: "Local visibility hasn't been measured yet." plus the list
  of tracked searches that are ready to measure. No zeros implying poor
  performance.

Backing service: `LocalVisibilitySummaryService` (pure reads, tenant +
user-location permission scoped). Page: `LocalVisibility` (Filament page),
view `filament.dashboard.pages.local-visibility`. Dashboard gets no new
widgets; navigation gains one read-only page.

### WEEKLY AUTOMATION GATE (Step 4A.1)

- Gate: `GREPLIO_LOCAL_VISIBILITY_ENABLED` (config
  `services.greplio.local_visibility.enabled`), PRODUCTION DEFAULT false.
  Business code consumes config only — no `APP_ENV` checks. Optional
  rollout allowlist: `GREPLIO_LOCAL_VISIBILITY_TENANTS` (comma-separated
  tenant UUIDs; empty = all tenants once the gate is on).
- Weekly dispatcher: `greplio:local-visibility:weekly` — registered in the
  scheduler ONLY when the gate is enabled, default Monday 04:00
  (`GREPLIO_LOCAL_VISIBILITY_WEEKLY_DAY` / `_AT`), with
  `withoutOverlapping`. While the gate is off the command exits with zero
  provider calls.
- Per-location job: `RunLocalVisibilitySnapshotForLocationJob`
  (ShouldBeUnique per tenant+location+day, queue `seo`, timeout 180s,
  tries 1, `uniqueFor` 604800). One location failure never fails the
  tenant or queue. The job re-checks the gate and allowlist before any
  provider call.
- Term cap: `GREPLIO_LOCAL_VISIBILITY_MAX_TERMS` default 5 with a hard cap
  of 5 per location (Step 4A's original pilot max was 3; 4A.1 raises the
  bounded default). Coordinates are required for coordinate-origin scans;
  missing coordinates block without a provider call.

### COMPETITOR IDENTITY & DISCOVERY (Step 4A.1)

- Stable identity first: Google `place_id`, then `feature_id`; name+address
  fallback only when no stable id exists. Two businesses with the same name
  but different stable ids NEVER merge (covered by test).
- The customer's own location is excluded via exact place_id/feature_id
  matching first, then the strong name+address/coordinate fallback.
- Discovery is deterministic over stored (term x origin) snapshots: a
  result business is a candidate when it appears in ≥2 pairs with best
  position ≤20, OR in both origin roles within the top 10, OR adjacent to
  the target. Evidence strength: strong/moderate/weak. Exposed set bounded
  to 5 per location. No ML, no AI, and no invented revenue/staff/marketing
  facts.

### REAL DEV PILOT (Step 4A.1, 2026-08-31)

Reference tenant `49d2c5a6-157a-406a-a547-84cc376fd2c8`, single location:
RoofTop at Exchange Place (id 12; place_id `ChIJS41uHKlQwokRw7d-cj2eWew`;
40.7157003,-74.0337627; primary category "Lounge bar", additional
"Restaurant"). Live DataForSEO Google Maps SERP Live Advanced run:

- Preflight (dry run): 4 grounded queries, 0 provider calls.
- Pilot: 4 requests, 4/4 target found at position 1 (exact_place_id), 203
  normalized results stored, 0 failures, measured cost $0.002/request
  (total $0.008). Queries: `rooftop bar jersey city`,
  `rooftop lounge jersey city`, `bars jersey city`,
  `lounge bar jersey city` (near-premises origin, 14z).
- Trends (like-for-like near-premises, Aug 30 vs Aug 31): all 4 UNCHANGED
  at #1. History is retained for future UP/DOWN comparisons.
- Top observed competitors (derived, max 5, own location excluded): The
  Ashford, Six26 - Lounge and Rooftop, Greene Hook Bar & Kitchen, Canopy
  Central Bar & Bistro, Sophia Rooftop — with provider-reported
  rating/review counts and observed position ranges.

### STEP 4A.1 NO-AI / NO-WRITE BOUNDARY

DEEPSEEK_CALLS: 0 · OPENAI_TEXT_CALLS: 0 · OPENAI_IMAGE_CALLS: 0 ·
AI_QUERY_GENERATION_CALLS: 0 · PROVIDER_WRITES: 0 · GOOGLE_WRITES: 0 ·
BUNDLE_WRITES: 0. Page render makes zero provider calls, zero AI calls, and
zero writes. This step only observes; Step 4B (Competitor + Local
Visibility Manager, AI analysis consuming factual observations) is NOT
implemented.

---

## STEP 4A.2 (implemented on this branch) — Dual-Origin Local Visibility Calibration

### WHY

The Step 4A.1 real pilot found RoofTop at Exchange Place at #1 for all four
tracked queries from the near-premises origin, while an earlier
market-reference observation for "bars jersey city" showed ~#29. This is
expected local-search behavior: proximity strongly favors the business
immediately around its premises. One origin must never be presented as the
whole market, so Greplio now samples BOTH canonical origins for the SAME
tracked terms and exposes the two observations separately.

### NEAR PREMISES

Unchanged from Step 4A/4A.1: the business's actual coordinates at zoom 14z
(`location_coordinate`). Answers "how visible is this business to someone
searching very close to the business?"

### MARKET REFERENCE

One reproducible broader-market origin per location: the validated provider
`location_name` ("Jersey City,New Jersey,United States") from the config map
(`location_code` supported as an alternative). Unknown/unvalidated cities
refuse market-reference scans — no arbitrary city-center coordinates are
ever invented. Origin role/type/label are persisted on every snapshot.

### LOCAL-RANKING LIMITATIONS

Local results vary by searcher location, time, device, and personalization.
Neither origin is "the exact Google ranking"; near-premises strength does
not imply city-wide strength. The page explains this in plain English.

### DUAL-ORIGIN OBSERVATION

Same tracked terms (max 5) at both origins: 5 x 2 = 10 provider
observations/location/refresh, hard bound. No rings, grids, neighborhoods,
or device variants.

### ORIGIN-SPECIFIC HISTORY

Trends are origin-specific and like-for-like: query + origin role + origin
method compared against the same combination historically. A near-premises
#1 yesterday is never compared to a market-reference #20 today as a trend.

### POSITION GAP

`ORIGIN_GAP` = market position - near position, ONLY when both are numeric
for the same query. Example: near #1, market #29 -> gap +28. When one side
is not found or a measurement failed, the state is truthful
(`near_not_found` / `market_not_found` / `measurement_failed`) — a numeric
gap is never fabricated. Descriptive states (STRONG_BOTH,
STRONG_NEAR_WEAKER_MARKET, MARKET_STRONGER, MODERATE_BOTH,
NOT_FOUND_NEAR/MARKET/BOTH, MEASUREMENT_FAILED, INSUFFICIENT_DATA) use
simple explicit thresholds (near <= 3, market <= 10) and are Greplio
internal categories, never Google-defined and never AI.

### COMPETITOR ORIGIN CONTEXT

Competitors retain origin context: `current_terms_seen_near`,
`current_terms_seen_market`, `current_terms_seen_anywhere`,
`active_query_origin_pairs_seen`, `historical_observations`, plus
near/market best observed positions. A competitor can appear near-only,
market-only, or both without collapsing that information.

### RECURRENCE SEMANTICS

The ambiguous "appears in 7 of 4 searches" wording is gone. Customer-facing
metrics are current-scoped: presence = "X of N current tracked searches"
separately per origin, and pair counts are labeled
`active_query_origin_pairs_seen`. Historical observations are counted
separately (`historical_observations`) and never drive the current
competitor list; current recurrence (latest snapshot per term x origin)
drives it, still bounded to 5.

### COST BOUND

Max 10 observations/location/refresh (5 terms x 2 origins). Weekly
cadence only. Provider cost is taken from the provider response, never
assumed. Observed unit cost at pilot time: $0.002/request.

### WEEKLY AUTOMATION

The gated `RunLocalVisibilitySnapshotForLocationJob` now observes each
active term at BOTH origins in one run (near-premises + resolved market
reference). ShouldBeUnique per tenant+location+day prevents duplicate paid
scans; gate and tenant allowlist preserved; production default remains
false.

### REAL PILOT (2026-08-31)

Location 12 (RoofTop at Exchange Place, Jersey City), tenant
`49d2c5a6-157a-406a-a547-84cc376fd2c8`, 4 grounded terms. Same-day
near-premises observations reused; 4 new market-reference requests
($0.002 each, total $0.008):

| QUERY | NEAR | MARKET | GAP |
| --- | --- | --- | --- |
| rooftop bar jersey city | #1 | #1 | 0 |
| rooftop lounge jersey city | #1 | #1 | 0 |
| bars jersey city | #1 | #31 | +30 |
| lounge bar jersey city | #1 | #8 | +7 |

NEAR SUMMARY: 4/4 found, avg #1.0 · MARKET SUMMARY: 4/4 found, avg #10.3.
Market trends: "bars jersey city" DOWN (#29 Aug 30 -> #31 Aug 31) and
"lounge bar jersey city" DOWN (#4 -> #8). Top current competitors with
origin presence are listed in review.txt.

### NO AI

DEEPSEEK_CALLS: 0 · OPENAI_TEXT_CALLS: 0 · OPENAI_IMAGE_CALLS: 0 ·
AI_ANALYSIS: NO. No recommendations, no "why they beat you", no causal
claims. Step 4B is NOT implemented.

---

## STEP 4B.1 (implemented on this branch) — Competitor + Local Visibility Manager Decision Layer

### MANAGER PURPOSE

Answer one question: "What is the most important local visibility issue or
opportunity Greplio sees right now?" — not a list of every ranking, not ten
SEO tips, and not generic AI commentary. The manager is DETERMINISTIC and
consumes only STORED Step 4A/4A.1/4A.2 observations plus existing Greplio
facts. It never calls DataForSEO, DeepSeek, OpenAI, or a web search; pages
rendering it make zero provider/AI calls and zero writes.

### DETERMINISTIC PRIORITY SELECTION

At most ONE priority tracked search per location. Severity class first
(documented Greplio product heuristics, not Google-defined categories):

1. `market_not_found` — target absent from the market-reference sample
   (highest).
2. `strong_near_weak_market` — near <= 3 AND market > 10.
3. `market_declining` — market trend DOWN AND market > 3.
4. `moderate_market_gap` — market 4–10.
5. `strong_both` — near <= 3 AND market <= 10.

Within the same severity class, provenance bonus applies (primary category >
additional category/location name > verified service > explicit), then term
id for a deterministic tie-break. A huge broad-market weakness is never
hidden behind a weaker primary term.

### PRIORITY TERM / REASON CODES / EVIDENCE PACKET

The chosen term produces a bounded evidence packet: query, provenance,
priority, near/market positions, gap, per-origin trends, previous market
position, observed at, our rating/review count (canonical profile data), and
top relevant competitors. Reason codes are stable constants
(`market_not_found`, `strong_near_weak_market`, `market_declining`,
`moderate_market_gap`, `strong_both`, `insufficient_history`,
`insufficient_data`).

### COMPETITOR SELECTION

~3 competitors from the PRIORITY term's current market-reference snapshot
(top non-target results, stable place id preferred), enriched with current
tracked-term recurrence (business appears in latest near OR market snapshot
of each active term). Historical-only appearances never enter the brief.
Own business excluded at both origins.

### CONTROLLABLE DIFFERENCES

Only facts the data supports: review-count difference, rating difference
(never called meaningful below 0.5), market-position difference, profile
completeness (missing website/phone/hours/description), posting-cadence
staleness, and category completeness. When nothing is supportable the
manager says `NO_CLEAR_CONTROLLABLE_DIFFERENCE` instead of inventing SEO
advice. No keyword-stuffing recommendations. No "get N reviews" or
"reviews will move you to #1" promises.

### RECOMMENDATION TYPES

Bounded set: `monitor`, `review_growth_opportunity`,
`profile_completeness_opportunity`, `content_relevance_opportunity`,
`category_review_required`, `no_clear_action`. The decision layer never
executes the action; it only reports `can_greplio_prepare_action`
(YES/NO) + `future_action_type`. Google category changes require human
review and are never automatic.

### CAUSALITY BOUNDARY

Greplio does not know Google's ranking algorithm. Wording is limited to
"observed difference", "competitors consistently appearing in these results
have...", "one controllable gap Greplio can see is..." — never "this is why
they outrank you".

### FRESHNESS

Deterministic freshness from the configured weekly cadence (default 7 days):
`current` / `stale` / `insufficient`. Stale measurements never produce
"current" claims and never surface a Dashboard signal.

### LOCAL VISIBILITY PAGE MANAGER

Compact manager layer above the existing Step 4A.2 evidence: WHAT I FOUND
(2–3 findings) · WHY IT MATTERS · COMPETITORS TO WATCH · WHAT I RECOMMEND ·
WHAT HAPPENS NEXT. The full query table and competitor detail remain below.

### DASHBOARD SINGLE SIGNAL

`GreplioManagerBriefService` surfaces AT MOST ONE Local Visibility signal
(next-opportunity), only when the priority reason is meaningful and current,
and only when no stronger review/content/publication action already exists
(visibility is a growth opportunity with lower urgency). Metrics expose
`visibility_signal_present` + `visibility_priority_query`.

### NO AI

DEEPSEEK_CALLS: 0 · OPENAI_TEXT_CALLS: 0 · OPENAI_IMAGE_CALLS: 0 ·
AI_ANALYSIS: NO. Provider writes, Google writes, and Bundle writes remain 0.

### FUTURE 4B.2 CONTRACT

Step 4B.2 will hand this bounded decision contract to GreplioAiRouter for a
normalized explanation with deterministic claim validation. The AI will NOT
choose raw competitors, invent measurements, change the priority term,
claim ranking causation, or invent services/recommendations — the
deterministic manager owns those boundaries.

---

## STEP 4B.2 (implemented on this branch) — Bounded AI Visibility Explanation + Recommendation

### AI ROLE

The AI has one narrow job: turn a deterministic visibility decision into
clear, concise, business-friendly reasoning (WHAT IS HAPPENING / WHY IT
MATTERS / WHAT TO FOCUS ON / WHAT GREPLIO CAN DO NEXT). It explains; it never
decides.

### DETERMINISTIC BOUNDARY

`LocalVisibilityManagerDecisionService` continues to own: sufficient-data
locations, priority query, reason code, positions, trend, competitors,
controllable differences, recommendation type, future action type, and
whether customer action is required. The AI input is a compact evidence
packet derived ONLY from that decision + relevant cross-manager facts.

### EVIDENCE PACKET

LOCATION_FACTS · PRIORITY_QUERY · QUERY_PROVENANCE · PRIORITY_REASON_CODE ·
NEAR/MARKET POSITIONS · POSITION_GAP · MARKET_TREND · PREVIOUS_MARKET_POSITION
· STRONG_COMPARISON_QUERIES · OUR_PUBLIC_METRICS · RELEVANT_COMPETITORS ·
CONTROLLABLE_DIFFERENCES · RECOMMENDATION_TYPE · CAN_GREPLIO_PREPARE_ACTION ·
FUTURE_ACTION_TYPE · CROSS_MANAGER_FACTS. No raw provider payloads, no
unrelated tenant data.

### MANAGER_REASONING ROUTE

One `manager_reasoning` call through `GreplioAiRouter` (task constant
`GreplioAiTask::MANAGER_REASONING`). DEV routes to DeepSeek Flash
(`deepseek-v4-flash`, protocol `responses`); provider transport lives only in
the AI adapters — the visibility analysis service never touches HTTP or a
provider directly, and there is no silent OpenAI fallback. Task-specific
output budget: `GREPLIO_AI_MANAGER_MANAGER_REASONING_MAX_OUTPUT_TOKENS`
(default 2000; DeepSeek output_tokens include reasoning — the proven reliable
bound from Step 3B.2; 1600 was observed to exhaust in reasoning with no
visible output).

### CLAIM VALIDATION

`LocalVisibilityManagerAnalysisValidator` deterministically rejects output
that: changes the priority query/positions/competitors, invents ratings or
review counts, claims ranking causation, promises ranking improvement,
recommends keyword stuffing / category changes / paid ads / link building,
says "get N reviews" when our review volume is not the gap, exaggerates tiny
rating differences, contradicts strong-vs-weak dual-origin evidence, or
recommends duplicating existing prepared content.

### CAUSATION GUARD

Forbidden: "you rank #31 because...", "competitor X outranks you because...",
"more reviews will...", "posting will move you...", "Google favors...",
"your stale posts caused...". Allowed: "Greplio can see...", "One
controllable difference is...", "Competitors appearing ahead of you currently
show...", "Improving this does not guarantee a ranking change."

### RECOMMENDATION BOUNDARY

The AI may phrase the deterministic recommendation but may NOT convert it
into a different recommendation type (e.g. content relevance stays content
relevance; no review/category/ads pivot). `can_greplio_prepare_action` +
`future_action_type` are reported but never executed in this step.

### CROSS-MANAGER FACTS

The visibility service explicitly supplies only the relevant cross-manager
facts: whether Content Manager already has a prepared post for the location
and whether a verified Google destination exists. The real pilot found an
existing manager-prepared draft + missing Google connection, so the accepted
analysis says to review prepared content and reconnect Google rather than
generate another post.

### ANALYSIS FINGERPRINT

A deterministic SHA-256 fingerprint over the evidence packet + prompt version
(positions, trend, competitor identities/metrics, recommendation type,
cross-manager facts; no timestamps). Unchanged fingerprint => reuse the latest
accepted analysis with zero AI calls. Changed rank/priority/competitor/
cross-manager state => new analysis may be prepared. AI never runs on page
render or every scheduler tick.

### PERSISTENCE

New small table `local_visibility_manager_analyses` (tenant_id, location_id,
decision_fingerprint, prompt_version, status accepted/failed, the five text
fields, provider/model, input/output/reasoning tokens, latency, request_id,
generated_at, failure_code, metadata). Page render reads stored accepted
analysis only; no secrets or raw provider responses are stored.

### INVALIDATION

Stored analysis is only presented when its fingerprint still matches the
current deterministic decision; otherwise the page falls back to Step 4B.1
deterministic language. A race-safety recompute immediately before
persistence prevents a stale explanation from being stored as current.

### FALLBACK

Provider failure, malformed output, and validation failure all leave the
deterministic manager intact and the page useful. AI explanation is an
enhancement, never a dependency.

### REAL PILOT (2026-08-31)

One controlled DeepSeek call for RoofTop at Exchange Place (tenant
`49d2c5a6-157a-406a-a547-84cc376fd2c8`): task `manager_reasoning`, provider
DeepSeek, model `deepseek-v4-flash`, protocol `responses`; input 1410 tokens,
output 972 (781 reasoning + 191 visible), latency ~10s. Calibration attempts
(all safe failures): strict-schema 400 (fixed: all properties required) and
reasoning-exhausted empty response at 1600 budget (fixed: 2000). Accepted
analysis preserves both truths, respects the existing prepared content, and
notes the missing Google connection. Re-running with unchanged evidence
returns REUSED_CURRENT_ANALYSIS with zero AI calls.

### NO ACTION EXECUTION

Step 4B.2 only reasons/explains. No content generation, no profile changes,
no Google/provider writes, no global Next Best Action. Page render:
DeepSeek 0 · OpenAI 0 · DataForSEO 0 · DB writes 0.

---

## STEP 4C (implemented on this branch) — Visibility Action Bridge

### MANAGER OWNERSHIP

Local Visibility Manager owns observation, priority selection, competitor
evidence, and the visibility recommendation category. It does NOT own
whether another Google Post is needed, whether a review campaign is needed,
or whether profile data should change. Existing managers
(`GoogleContentManagerDecisionService`, Review Growth, Profile Health)
remain authoritative. The bridge never bypasses them.

### ACTION ROUTING

`LocalVisibilityActionBridgeService` routes the deterministic
recommendation to the existing owner: MONITOR/NO_CLEAR_ACTION → no action;
CONTENT_RELEVANCE_OPPORTUNITY → Content Manager; REVIEW_GROWTH_OPPORTUNITY →
Review Growth (future owner unavailable today → safe
FUTURE_OWNER_NOT_AVAILABLE, never automatic sends); PROFILE_COMPLETENESS →
Profile Health deep link + human review (no GBP write);
CATEGORY_REVIEW_REQUIRED → human review only. AI prose never controls
routing (tested); routing comes from deterministic fields + current
target-manager state.

### ACTION STATES

`monitor` · `already_handled` · `deferred_until_eligible` ·
`queued_for_existing_manager` · `needs_human` · `blocked` ·
`no_clear_action` · `future_owner_not_available`. The page shows
customer-friendly wording, not raw codes.

### CONTENT MANAGER AUTHORITY

The bridge first calls `GoogleContentManagerDecisionService::needsContent`
for the exact location and never generates content immediately. It never
calls `GoogleContentManagerPreparationService` merely because visibility is
weak; the normal Content Manager background orchestration decides whether
and when to prepare.

### CONTENT SLOT VS VISIBILITY OPPORTUNITY

Two distinct concepts: CONTENT SLOT COVERED (cadence current, ready/
scheduled/queued post, recent confirmed publication) and VISIBILITY
OPPORTUNITY ADDRESSED. The bridge never claims an existing post fixes the
visibility issue — it says the opportunity is retained for the next
appropriate content cycle.

### DEFERRED VISIBILITY OPPORTUNITIES

When the slot is covered, the bridge returns DEFERRED_UNTIL_ELIGIBLE (or
ALREADY_HANDLED for a manager-prepared draft, with "review the post" +
"reconnect Google" human actions when factual). No duplicate post is
created, no DeepSeek/OpenAI copy or image call runs.

### VISIBILITY-DERIVED CANDIDATE PROVENANCE

When the slot is genuinely open AND an equivalent active visibility
candidate does not exist, the bridge creates ONE existing-type
`LocationSeoSuggestion` (suggestion_type google_post, status suggested,
post_source `local_visibility`) with metadata: created_by
`local_visibility_action_bridge`, priority query, reason code, near/market
positions, trend, visibility fingerprint, observed_at, recommendation type.
No raw provider payloads, no AI secrets, no causal SEO claims.

### NO KEYWORD STUFFING / NO SEO CAUSATION

The query is customer intent, not exact-match marketing copy. Candidate
titles represent the intent naturally (e.g. category + city evenings) and
contain no "rank", "SEO", competitor names, or ranking promises. Competitor
evidence explains the market; customer content stays about the customer's
own business.

### FINGERPRINT / IDEMPOTENCY

At most ONE active bridge candidate per (tenant, location, visibility
fingerprint, action type). Repeated execution: NEW_ACTIONS 0 ·
NEW_CANDIDATES 0 · AI_CALLS 0. Materially changed fingerprints supersede
older active candidates (dismissed with provenance); a resolved opportunity
dismisses deferred candidates; recently dismissed candidates are not
recreated immediately.

### CROSS-MANAGER DEDUPLICATION

Before creating any handoff the bridge checks: Content Manager prepared
draft, manual/ready draft, scheduled/queued post, recent confirmed post,
equivalent visibility candidate, Profile Health issue, and existing Review
Manager action. No duplicate tasks/cards are created.

### BACKGROUND ANALYSIS HOOK

The gated weekly job now runs the deterministic bridge after measurement,
then — ONLY when `GREPLIO_LOCAL_VISIBILITY_AI_MANAGER_ENABLED` is true, the
decision fingerprint differs from the accepted analysis, and the AI failure
cooldown permits — prepares/reuses the AI explanation. UNCHANGED
FINGERPRINT: 0 AI calls. AI failure cooldown is bounded
(`GREPLIO_LOCAL_VISIBILITY_AI_FAILURE_COOLDOWN_HOURS`, default 24) using the
latest failed analysis row's generated_at; no schema change was needed.

### REAL ROOFTOP RESULT (2026-08-31)

Recomputed: visibility priority 'bars jersey city' (strong_near_weak_market,
near #1 / market #31, trend DOWN from #29); recommendation
content_relevance_opportunity; accepted Step 4B.2 analysis reused;
Content Manager state: manager-prepared draft exists (id 3494); Google
connection not verified. Bridge: ACTION_OWNER content_manager ·
ACTION_STATE ALREADY_HANDLED · NEW_VISIBILITY_CANDIDATE 0 · NEW_POSTS 0 ·
TEXT_AI_CALLS 0 · IMAGE_AI_CALLS 0 · HUMAN_ACTION review prepared post +
reconnect Google. That is a PASS.

### 7-DAY TEST

If the customer does not log in for 7 days: Greplio measures visibility
(when the weekly gate is enabled) · identifies one priority · prepares/
reuses the explanation only when evidence changes · routes the opportunity
to the correct existing manager · avoids duplicate work · Content Manager
still decides whether a post is actually needed · respects existing
prepared work · never publishes automatically.

### NO EXTERNAL WRITES

GOOGLE_WRITES 0 · BUNDLE_WRITES 0 · PROFILE_WRITES 0 · REVIEW_REQUEST_SENDS 0
· AUTO_PUBLISH NO · page render: AI 0, provider 0, bridge writes 0.

---

## STEP 5A (implemented on this branch) — Greplio Next Best Action Foundation

### PURPOSE

One canonical answer to "what is the single most valuable thing Greplio
should focus on now?" The executive layer selects ONE primary Next Best
Action from the specialized managers' canonical outputs and optionally keeps
the runner-up for audit. No executive to-do list of ten items.

### SPECIALIZED MANAGER OWNERSHIP

Next Best Action never re-diagnoses reviews, content need, profile health,
or visibility. It consumes outputs from `ManagerSignalResolver`,
`GoogleContentManagerDecisionService`, `GoogleProfileHealthService`,
`LocalVisibilityManagerDecisionService` + `LocalVisibilityActionBridgeService`.
Specialized managers remain authoritative; the action owner stays the
specialized manager.

### CANONICAL ACTION CANDIDATE

`GreplioNextBestActionCandidate` (derived in memory, no duplicate persisted
row): SOURCE_MANAGER · ACTION_OWNER · ACTION_TYPE · REASON_CODE · TITLE ·
SUMMARY · PRIORITY_CLASS · BUSINESS_IMPACT_TYPE · URGENCY · NEEDS_HUMAN ·
GREPLIO_ALREADY_HANDLING · PREPARED_WORK_EXISTS · BLOCKS_EXISTING_VALUE ·
TARGET_LOCATION · TARGET_RESOURCE_TYPE/ID · DEEP_LINK · FRESHNESS ·
OBSERVED_AT · STABLE_KEY · SOURCE_EVIDENCE_FINGERPRINT · WHY_NOW.

### PRIORITY CLASSES

A PROTECT_CUSTOMER_REPUTATION · B UNBLOCK_PREPARED_VALUE ·
C RESPOND_TO_ACTIVE_CUSTOMER_NEED · D REVIEW_PREPARED_WORK ·
E FIX_FOUNDATIONAL_PROFILE_GAP · F PURSUE_GROWTH_OPPORTUNITY · G MONITOR.
Named documented bands — never an opaque 0-100 score. Growth is never called
"critical".

### ORDERING

1 protect customer reputation · 2 resolve human-action blockers on prepared
value · 3 respond to active customer needs · 4 review prepared work · 5 fix
foundational profile gaps · 6 pursue growth opportunities · 7 monitor. These
follow the audited existing manager semantics (the old brief's content >
reviews > posts ordering is subsumed by the canonical service).

### TIE BREAKERS

Within a class: prepared-value blocker first, then needs-human, then higher
urgency, then oldest observed, then stable key. Deterministic (lowest
location id breaks location ties) — never DB row order.

### FRESHNESS

Every candidate uses the source manager's canonical freshness/status.
Resolved reviews, published posts, reconnected Google, fixed profile issues,
and resolved visibility opportunities disappear automatically — no manual
completion state.

### HUMAN VS GREPLIO-HANDLED WORK

Candidates distinguish NEEDS_HUMAN from GREPLIO_ALREADY_HANDLING. Items
Greplio is still safely working on are not presented as human tasks.

### PREPARED VALUE BLOCKERS

A Google connection (or publication blocker) on prepared work sets
BLOCKS_EXISTING_VALUE=true and sits in class B — above creating yet another
growth opportunity. Connection blockers are deduplicated: one primary
customer action per chain.

### CROSS-MANAGER DEDUP

Visibility `already_handled` never duplicates a content action; the same
prepared post produces one candidate; same resource/stable key is
suppressed. The real RoofTop visibility opportunity was suppressed because
Content Manager already owns the current slot.

### DEEP LINKS

Every primary action routes to the existing tenant-aware workflow (reviews,
google_posts, locations, profile_health, local_visibility, suggestions). No
new action screens.

### DASHBOARD

The existing Greplio manager area now shows "Greplio's priority" (one
sentence + WHY NOW + action button), delegating the old next-opportunity
logic to `GreplioNextBestActionService`. Specialized manager sections remain.

### REAL TENANT PRIORITY (2026-08-31)

5 candidates considered for tenant `49d2c5a6-157a-406a-a547-84cc376fd2c8`;
winner: review_manager `review_human_decision` for Berăria Veche
(PROTECT_CUSTOMER_REPUTATION) — a sensitive/reportable review needs a human
decision. Runner-up: La Umbreluțe `connect_google_for_prepared_post`
(UNBLOCK_PREPARED_VALUE, prepared post id 3493). RoofTop visibility was
suppressed (already handled; prepared post id 3494 blocks on Google
connection as a content-manager candidate).

### NO AI / NO EXECUTION

DEEPSEEK 0 · OPENAI 0 · DATAFORSEO 0 · GOOGLE_WRITES 0 · BUNDLE_WRITES 0 ·
MANAGER_WRITES 0 · AUTO_PUBLISH NO. AI never selects the winner; future Step
5B may add bounded executive explanation over the already-selected action.

---

## STEP 5B (implemented on this branch) — Next Best Action Executive Explanation + Trust Signals

### DETERMINISTIC NBA AUTHORITY

`GreplioNextBestActionService` remains the single authority for the winner,
priority class, action type, location, deep link, runner-up, and the
"why winner beats runner-up" explanation. The AI never chooses or changes
the winner.

### AI EXPLANATION ROLE

`GreplioNextBestActionExplanationService` turns the ALREADY-SELECTED action
into concise executive copy: WHAT TO DO · WHY NOW · WHAT GREPLIO ALREADY DID
· WHAT HAPPENS AFTER YOU ACT · optional caveat. One `manager_reasoning` call
through `GreplioAiRouter` (DEV DeepSeek Flash, deepseek-v4-flash, responses
protocol; no silent OpenAI fallback).

### EVIDENCE PACKET

Compact immutable packet: tenant · winner (all deterministic fields) ·
deterministic why-now · runner-up · why-winner-beats-runner-up · bounded
owner facts · Greplio-already-did · customer action · trust context. No raw
unrelated tenant data.

### PRIVACY / REVIEW DATA MINIMIZATION

For a review winner, the AI receives only bounded facts: rating, review age,
classification ("risky_or_reportable_needs_human_decision"), whether a reply
draft exists. No review text, reviewer identity, email, phone, or internal
notes. The validator rejects PII patterns.

### CLAIM VALIDATION

`GreplioNextBestActionExplanationValidator` rejects output that changes the
winner/location/class, promotes the runner-up, invents ROI/revenue/
guarantees, overstates a policy classification ("violates Google policy"),
claims Greplio published/sent anything, leaks PII, or asks for an unrelated
action. The real pilot's "no confirmed Google policy violation is implied"
caveat passed validation.

### FINGERPRINT

SHA-256 over the evidence packet + prompt version (winner stable key, reason,
class, location, needs_human, prepared-work/blocker flags, freshness,
runner-up, owner facts, trust context). Unchanged fingerprint reuses the
latest accepted explanation with 0 AI calls.

### PERSISTENCE

New small table `next_best_action_explanations` (tenant_id,
winner_stable_key, decision_fingerprint, prompt_version, status,
priority_summary, why_now, greplio_already_did, after_you_act, caveat,
provider/model/tokens/latency/request_id, generated_at, failure_code,
metadata). Dashboard renders only the latest accepted row matching the
current fingerprint.

### INVALIDATION

Winner change (review resolved, post published, Google reconnects, profile
gap wins, visibility rises) changes the fingerprint; the old explanation
remains in history but never renders as current.

### FAILURE FALLBACK

Provider failure, invalid output, validation failure, or stale race all leave
the deterministic Step 5A copy (priority + why now + action button) intact.
The executive manager is never blanked.

### TRUST DATA AUDIT

Measurable now: CONTENT prepared (2) · published verified (1) · rejected (0)
· REVIEWS AI-prepared replies (183) · approved (0) · rejected (0) ·
published (2) · VISIBILITY analyses prepared (4, 1 accepted — internal
validation, not customer approval). NOT_MEASURABLE_YET: approved-unchanged /
edited for posts and replies (no reliable original-snapshot edit detection),
and per-issue profile-fixed history.

### TRUST SUMMARY

`GreplioTrustSummaryService` derives factual counts read-only. No AI
accuracy/confidence scores. Small-sample policy: counts only; no rate is
shown below a minimum sample of 5, and prepared != approved != published.

### SMALL-SAMPLE SAFETY

Real tenant signal is counts-based, never a percentage:
"Greplio has prepared 2 Google posts for review; 1 published and verified on
Google. Greplio prepared 183 reply drafts; 2 published."

### PREPARED VS APPROVED VS PUBLISHED

Distinct stages are never collapsed: prepared != approved != published !=
business outcome. Publication counts use only provider-confirmed / canonical
published state (draft/scheduled/submitted never count).

### REAL DEV PILOT (2026-08-31)

Current deterministic winner: review_human_decision @ Berăria Veche
(protect_customer_reputation); runner-up connect_google_for_prepared_post @
La Umbreluțe. One real DeepSeek call (input 1107, output 590, reasoning 442,
visible 148, latency 6.6s). Accepted explanation preserves winner/location/
class, uses the runner-up only as why-now context, states "may involve a
reportable/policy issue" (no confirmed violation), and withholds review
PII. Idempotency recheck: REUSED_CURRENT_EXPLANATION, 0 AI calls.

### NO ACTION EXECUTION

No review-reply sends, no posts, no profile writes, no Google/Bundle writes,
no auto-publish. Step 5B explains only; a future Step 5C/Trust/Proof step
may expose detailed history.

---

## STEP 6A (implemented on this branch) — Review Growth + Issue -> Action -> Outcome V1

### REVIEW GROWTH MANAGER

`ReviewGrowthManagerDecisionService` deterministically answers whether a
location needs review-growth attention: current rating, total reviews,
reviews last 7d/30d, previous comparable 30d, days since latest review,
existing campaign state, QR availability. One growth priority per tenant.
States: low_review_velocity · long_time_since_last_review ·
review_growth_consistent · campaign_already_active · insufficient_data ·
no_action_needed.

### GROWTH SIGNALS

All signals come from stored review/profile/request data. Unmeasurable
metrics are never fabricated; attribution ("reviews after campaign") stays
NOT_MEASURABLE unless a reliable key exists.

### REVIEW REQUEST SAFETY

Permanent rules: "Get more genuine reviews" — never "get more 5-star
reviews"; review requests are neutral and compliant; no happy-customer-only
filtering, no sentiment exclusion, no incentives, no review gating.
`ReviewGrowthCampaignPreparationService` creates ONE DRAFT
`ReviewRequestCampaign` per eligible location (existing workflow, zero
recipients, nothing sent) with a neutral message and compliance metadata.

### ISSUE DETECTION

`BusinessIssueManagerService` detects recurring negative themes from stored
`ReviewAnalysisResult` complaint categories (distinct reviews) in the last
30d vs the previous 30d. A theme needs more than one random complaint
(current >= 2, or >=1 with established previous recurrence). Severity is
deterministic (current count + trend); themes `general`/`low_rating` are
excluded.

### ISSUE LIFECYCLE

Durable `business_issues` rows keyed by (tenant, location, issue_key =
`theme:<theme>`): OPEN → ACTION_PREPARED → ACTION_IN_PROGRESS → MONITORING →
IMPROVING / RESOLVED / DISMISSED. Duplicate syncs update the same issue;
resolved issues are retained; recurrence can reopen.

### ACTION ROUTING

Operational themes route to the EXISTING Staff Task system
(`ReputationTask`, task_type `investigate_recurring_issue`, source
`business_issue`, source_key = issue id) with provenance
(prepared_by=greplio_issue_manager, issue_id, manager_reason, evidence).
Review growth routes to the existing ReviewRequestCampaign workflow. No
external send or auto-publish.

### ACTION PROVENANCE

Every prepared action records issue id, source evidence, manager reason,
prepared_by, action type, prepared_at, target location, and
owner/resource id — the beginning of the signal → diagnosis → action chain.

### OUTCOME VERIFICATION

Like-for-like: baseline = theme count in the 30d BEFORE the action was
prepared; current = theme count since the action was prepared. States:
action_not_started · awaiting_outcome_data · no_measurable_change ·
signal_improving · signal_worsening · signal_not_recurring ·
insufficient_data. A completed task is never labeled "success" — only
observed signal movement.

### BEFORE/AFTER SEMANTICS

Only comparable windows are compared (same theme, same location, same
metric). No incomparable periods.

### NO CAUSAL ATTRIBUTION

"After the action, X mentions were N (baseline M)" — never "the action
caused N". Reviews after a campaign are observed, never attributed.

### PROOF OF VALUE

`GreplioProofOfValueService` derives factual counts: issues detected/open/
resolved/improving, actions prepared/completed, campaigns prepared/sent,
posts published/verified, replies published. No revenue/ROI/accuracy.

### TRUST RECORD

Lifecycle stages stay distinct: PREPARED · APPROVED · EDITED · REJECTED ·
EXECUTED · VERIFIED · OUTCOME_OBSERVED. The Step 5B trust summary is
extended with issue/action/campaign counts; small samples show counts only.

### NBA INTEGRATION

Issue and review-growth candidates feed `GreplioNextBestActionService`:
high-severity recurring issues → respond_to_active_customer_need;
medium/low with prepared action → review_prepared_work; review growth →
pursue_growth_opportunity (never outranks customer-risk/reputation work).
Existing campaign suppresses the growth candidate.

### BACKGROUND OPERATION

`greplio:review-growth-and-issues:refresh` runs the deterministic chain
(growth signals, issues, actions, outcomes — 0 AI). Gated daily scheduler
behind `GREPLIO_REVIEW_GROWTH_ENABLED` (default false). AI copy for neutral
requests is a separate gate (default false).

### 30-DAY OWNER TEST

With the gate enabled, Greplio keeps syncing reviews, detecting growth
weakness and recurring issues, preparing safe internal actions (draft
campaigns/staff tasks), avoiding duplicates, verifying completed tasks, and
observing like-for-like signal changes — without claiming causation and
without executing human-gated external actions.

### REAL DEV PILOTS (2026-08-31)

Review growth: La Umbreluțe (1 review/30d, low velocity) → one DRAFT email
campaign (#6, neutral message, google_place_id review URL, sent_count 0).
Issues: 9 durable issues created (6 staff tasks prepared, 0 AI, 0 sends);
strongest = RoofTop wait_time (current 10 vs previous 17, high severity,
task #431). NBA winner after Step 6A: review_human_decision @ Berăria Veche
(protect_customer_reputation) — the serious customer decision still outranks
operational and growth candidates.

### NO EXTERNAL WRITES

GOOGLE_WRITES 0 · BUNDLE_WRITES 0 · PROFILE_WRITES 0 ·
REVIEW_REPLY_SENDS 0 · REVIEW_REQUEST_SENDS 0 · AUTO_PUBLISH NO.

---

## STEP 7A (implemented on this branch) — Multi-Location HQ Intelligence + Proof of Value V1

### HQ PURPOSE

One multi-location executive surface answers: which locations need attention,
which are strong, which are deteriorating, which customer issues recur across
locations, what Greplio prepared/completed, what was externally verified, and
what HQ should focus on this week. It aggregates existing canonical managers
only; it never re-diagnoses reviews, content, visibility, growth, or issues.

### PORTFOLIO MODEL

`GreplioHqIntelligenceService` builds one factual portfolio row per active
authorized location: rating, total reviews, reviews last 30d, review growth
state, open reputation risk, open issues + trend, prepared/completed actions,
content state, Google connection, visibility priority, profile state, next
action, attention state, proof events 30d, last meaningful activity. Health is
explicit dimensions (healthy / attention / needs_attention / insufficient
data), never a blended score.

### PRIORITY LOCATIONS

Deterministic ranked shortlist (max 5, sorted by the SAME NBA priority bands:
protect_customer_reputation → unblock_prepared_value →
respond_to_active_customer_need → review_prepared_work →
fix_foundational_profile_gap → pursue_growth_opportunity), then issue burden,
then location id. Each row exposes primary reason, source manager, action
type, priority class, why-now, needs human, prepared work exists, deep link,
and secondary signals. Growth never outranks reputation/customer risk. AI
never ranks locations.

### CROSS-LOCATION ISSUES

`organizationIssues()` groups durable `business_issues` by issue type across
authorized locations. A pattern requires the same theme at 2+ locations;
semantically different themes are never merged. Max 3 patterns, ranked by
locations affected then current evidence. Each row reports affected locations,
current/previous comparable counts, trend, open/completed actions, outcome
state.

### PEER BENCHMARKING

Only comparable metrics are benchmarked across the customer's OWN locations:
review velocity (30d), rating, open issue count — each vs portfolio median with
above/at/below wording. Visibility positions are never compared across
different markets/origins. No "worst location" shaming; language is
"needs attention" / "below portfolio median" / "strong relative performance".

### REVIEW GROWTH PORTFOLIO

Aggregates the Review Growth Manager outputs: healthy locations, low-velocity
locations, campaigns prepared/awaiting approval/sent, requests sent, campaign
recipients, available recipient source count, and observed reviews after
campaign (NOT_MEASURABLE without a reliable attribution key). The real
recipient source audit is explicit: `recipient_source_available` YES/NO and
`recipient_source_count` — no fake recipient numbers.

### PROOF OF VALUE

`GreplioProofOfValueService` (all-time canonical counts) is expanded with a
per-period factual breakdown (`proof_counts` 7d / 30d / all_time): issues
detected, actions prepared/completed, campaigns prepared, posts
published/verified (provider-confirmed), replies published, visibility
analyses accepted. Prepared, executed, verified, and outcome stay distinct.
No revenue, ROI, or accuracy numbers.

### PROOF TIMELINE

Bounded chronological event list (max 50): issue_detected, action_prepared,
action_completed, review_campaign_prepared, post_prepared,
post_published_verified, reply_published, visibility_analysis_prepared —
each with date, location, category, factual detail, source resource, and
verification/outcome state. Customer-meaningful only; no audit-log dump.

### PREPARED / EXECUTED / VERIFIED / OUTCOME

The four stages remain visually and semantically distinct: Greplio prepared
work ≠ staff completed it ≠ external verification ≠ observed signal change.
A completed staff task is never called a successful outcome.

### NO CAUSAL ATTRIBUTION

Allowed: "After the campaign, 8 reviews were received." Never: "the campaign
generated 8 reviews" without reliable attribution. All real outcomes are
reported with CAUSALITY NOT_CLAIMED; reviews_after_action and
attributable_reviews are NOT_MEASURABLE until a reliable key exists.

### HQ UI

One read-only Filament page `HqIntelligence` (Reputation Overview group)
with: portfolio status executive line, canonical NBA, bounded HQ priorities,
location performance table, organization-wide issues, peer benchmarks,
review growth + proof counts, and recent activity. Deep links point to the
existing Reviews / Growth & Issues / Google Posts / Local Visibility /
Profile Health / Locations workflows. No duplicate detail screens.

### WEEKLY EXECUTIVE REPORT

`GreplioWeeklyExecutiveReportBuilder` + `greplio:hq:generate-weekly-report`
persist a real `WeeklyReport` row (existing model/resource) from the canonical
HQ facts — summary, metrics, recommended actions, priority — and print the
safe preview URL. No email is sent by this path; delivery remains the
existing human-gated weekly-report workflow.

### ACCESS CONTROL

Tenant isolation and location access are enforced through
`LocationAccessService`: admins see all active locations; restricted users see
only assigned/authorized locations. Every HQ query is scoped to the tenant and
to the accessible location ids; unauthorized locations never appear in rows,
patterns, benchmarks, proof, or timeline.

### PERFORMANCE

PAGE_RENDER_AI_CALLS 0 · PAGE_RENDER_PROVIDER_CALLS 0 ·
PAGE_RENDER_EXTERNAL_WRITES 0. HQ reads persisted manager state only; no
provider refresh on render; bounded queries and eager-friendly aggregation;
proof timeline is capped; no data warehouse.

### 30-DAY HQ TEST

Specialized managers keep working while an HQ user is away; HQ aggregates
their current persisted state, identifies priority locations and
cross-location issues, shows review-growth weakness, distinguishes
prepared/executed/verified/outcome, shows factual proof of value, avoids
false attribution, and always surfaces the ONE canonical Next Best Action.

### $999/MONTH TEST

With 20–100 locations the HQ view replaces manual per-location review:
attention is bounded to ≤5 priority locations, cross-location issue patterns
appear automatically, Greplio's actual work and verified outputs are visible,
and after-action signal movement is shown without pretending causation.

### REAL DEV RESULTS (2026-08-31)

Reference tenant 49d2c5a6-157a-406a-a547-84cc376fd2c8: 5 locations, 4 needing
attention. Canonical NBA unchanged: review_human_decision @ Berăria Veche
(protect_customer_reputation). HQ priorities: Berăria Veche (protect) →
RoofTop at Exchange Place (unblock) → La Umbreluțe (unblock) → Rooftop Bars
NYC (review_prepared_work). One organization-wide pattern: wait_time at 3
locations (17 current vs 27 previous, improving; 3 open actions).
Review-growth: RoofTop (47/30d) + Rooftop Bars (5/30d) consistent; Berăria
campaign active; La Umbreluțe has the prepared draft campaign; Dental
insufficient data. Peer medians: review velocity 5, rating 4.35, open issues
1. Proof (all-time): 9 issues, 6 actions prepared / 0 completed, 1 campaign,
1 post published/verified, 2 replies published, 1 accepted visibility
analysis. Recipient source: YES (2 recipients). Weekly report preview #99
generated; REPORT_SENDS 0. Zero real DeepSeek calls (deterministic copy is
customer-ready).

### NO EXTERNAL WRITES (Step 7A)

GOOGLE_WRITES 0 · BUNDLE_WRITES 0 · REVIEW_REQUEST_SENDS 0 ·
REVIEW_REPLY_SENDS 0 · PROFILE_WRITES 0 · AUTO_PUBLISH NO · REPORT_SENDS 0.

---

## STEP 8A (implemented on this branch) — Customer Audience + Compliant Review Growth Activation V1

### CURRENT REVIEW GROWTH GAP

Greplio could detect low review velocity, recommend review growth, and
prepare a compliant ReviewRequestCampaign, but the real prepared campaign
could carry zero recipients. Review growth was not yet a complete customer
value loop: audience → eligible contacts → campaign → human approval →
existing email/SMS execution → delivery/click evidence → continued Google
review observation → post-campaign outcome observation → proof of value.

### AUDIENCE SOURCES

The canonical audience pool is the existing `review_request_recipients`
table (manual single recipients and CSV imports). No CRM connector is
invented; the real DEV tenant has 2 legitimate CSV recipients. Imported
audiences require an explicit attestation that the user has a right to
contact the customers, recorded with actor, timestamp, and communication
basis on each imported recipient.

### RECIPIENT MODEL

`ReviewRequestRecipient` remains the one canonical recipient/audience
record: tenant + location, first/last name, email, normalized E.164 phone,
channel preference, email/SMS consent + consent source/date, opt-out state
(global + per channel), source, last review-request time, GDPR deletion
marker. No parallel email/SMS/campaign contact systems were created.

### ELIGIBILITY

`ReviewRequestAudienceService` is the deterministic eligibility engine: an
active location, a valid contact method for the channel, explicit consent,
not suppressed, and outside the recipient cooldown. It NEVER considers
review sentiment, satisfaction, complaint status, predicted rating, or
whether the customer is "happy".

### PERMISSION

Email eligibility requires `email_consent`; SMS eligibility requires
explicit `sms_consent` evidence (`consent_source`/`consented_at` where
available). A phone number alone never makes a recipient SMS-eligible.

### SMS SAFETY

SMS_PERMISSION_RULE: explicit canonical consent required; UNKNOWN
permission → SMS eligibility false. Twilio STOP/STOPALL-style inbound
webhooks mark `sms_opted_out_at`; channel opt-outs map to the OPTED_OUT
recipient status and are never automatically reversed.

### SUPPRESSION

Durable suppression at recipient level (global + email/SMS channel) with
opt-out reason, unsubscribe token, Twilio STOP handling, and a manual
Suppress action on the Recipients resource. Suppression is only removed
manually.

### COOLDOWN

`GREPLIO_REVIEW_REQUEST_RECIPIENT_COOLDOWN_DAYS` (default 90) prevents
re-requesting the same customer after a recent request, in the audience
service, in campaign audience sync, and in the send-path skip guard.

### CSV / MANUAL IMPORT

The existing campaign import flow is kept and extended: CSV upload/paste,
email-only or phone-only rows, validation (email syntax, E.164 phone,
location ownership, duplicates, empty rows), per-row result reporting, and
mandatory attestation before import. Import preview happens before commit
through the existing page flow.

### CAMPAIGN LIFECYCLE

Existing states (draft / ready / scheduled / sending / completed / failed /
cancelled) are kept. New durable fields: `approved_by_user_id`,
`approved_at`, `audience_frozen_at`, `campaign_started_at`,
`campaign_completed_at`. Draft ≠ approved ≠ sent ≠ delivered ≠ clicked ≠
review observed.

### HUMAN APPROVAL

Campaigns are prepared automatically but never send automatically. The
explicit Approve action (or Send Now / Schedule) records the approving
user and time and freezes the intended audience. Sending requires both
approval and the rollout gate.

### EMAIL EXECUTION

Existing tenant SMTP path reused. Sends are campaign/recipient scoped,
idempotent (unique campaign-recipient identity, completed-campaign no-op,
unique job), and record `delivery_state = provider_accepted` with no
fabricated `delivered` state (no email delivery callbacks exist).

### SMS EXECUTION

Existing Twilio path reused for recipients with explicit SMS permission.
Provider message id is stored (`provider_message_id`); `delivery_state =
provider_accepted`; STOP handling is integrated via the existing inbound
webhook. No real SMS is sent during this step.

### SEND GATE

`GREPLIO_REVIEW_REQUEST_SENDING_ENABLED` (default false, no APP_ENV logic)
guards every actual dispatch — service, job, and scheduled command. The UI
may still prepare, preview, approve, and schedule while the gate is off.
DEFAULT false · DEV false · PRODUCTION false until explicitly enabled.

### TRACKED REVIEW LINK

One opaque random token per campaign recipient (`tracking_token`) with a
redirect route (`/r/t/{token}`) that records the click and immediately
redirects to the SAME canonical Google review destination for the campaign.
Tokens never contain email, phone, name, tenant, or location identifiers.
A click means "review link clicked", never "review submitted".

### DELIVERY EVIDENCE

Truthful states only: pending → provider_accepted (SMTP/Twilio acceptance),
failed/bounced where known, clicked via tracked links. `delivered` is never
claimed without provider confirmation.

### ATTRIBUTION LEVELS

NONE (no campaign start) / TEMPORAL_ASSOCIATION (like-for-like windows
around an activated campaign) / DIRECTLY_ATTRIBUTED (never used yet — only
with a genuine first-party technical key). Name matches and click-then-
review timing are explicitly insufficient for direct attribution.

### OUTCOME OBSERVATION

`ReviewRequestCampaignOutcomeService` compares baseline and post-campaign
windows (default 30 days) with factual wording ("5 reviews were observed in
the comparable period after the campaign"), states AWAITING_SEND / SENDING /
AWAITING_REVIEW_DATA / REVIEW_ACTIVITY_OBSERVED / NO_MEASURABLE_CHANGE /
INSUFFICIENT_DATA, causality always NOT_CLAIMED.

### PROOF OF VALUE

`GreplioProofOfValueService` extended with campaign lifecycle facts:
campaigns prepared/approved, requests queued/sent, requests delivered only
when provable, link clicks, and reviews observed after campaigns —
prepared/sent/delivered/clicked/review-observed stay distinct. No revenue,
ROI, accuracy, or conversion metrics.

### HQ INTEGRATION

The existing HQ Intelligence page (no new HQ page) shows campaigns awaiting
approval, eligible recipients (distinct), requests sent 30d, link clicks
30d, locations needing review growth, and post-campaign review activity;
the proof timeline adds campaign_approved, requests_sent, request_link_
clicked, and review_activity_observed_after_campaign events.

### NBA INTEGRATION

The single `GreplioNextBestActionService` surfaces a prepared campaign
awaiting human approval as `review_growth_approval` (growth band; never
outranks reputation/customer risk). Approved scheduled/sending campaigns
are Greplio-handled and do not appear as human tasks.

### BACKGROUND LOOP

Review sync → velocity evaluation → ReviewGrowthManagerDecisionService →
prepare/reuse campaign with real eligible audience → human approval →
queued execution (gate) → delivery/click evidence → review sync →
post-campaign observation → proof/HQ. Nothing is sent from page render;
detection/preparation continue automatically under existing conventions.

### PRIVACY

Only the data needed for eligibility, delivery, suppression, and proof is
stored. Phone numbers are masked in list views; logs contain campaign,
tenant, location, and recipient internal ids, never full email/phone,
message secrets, tracking tokens, or provider auth. Import attestation is
stored per recipient.

### 30-DAY TEST

While an owner is away, Greplio keeps measuring velocity, detects growth
opportunities, prepares campaigns with a legitimate eligible audience,
avoids suppressed/ineligible contacts and gating, avoids duplicate
campaigns, never sends without human approval, and can observe review
activity afterward without false attribution.

### $999 TEST

A multi-location operator can prepare and run review growth without
manually assembling recipients: HQ shows which locations need campaigns and
which campaigns await approval; who was contacted and when is provable;
suppression/cooldown are enforced; delivery/clicks are shown where
provable; post-campaign review activity is shown without fake conversion
claims. Remaining major gap: a scalable compliant contact source plus
attributable outcomes.

### REAL DEV PILOT (2026-09-01)

Reference tenant 49d2c5a6-157a-406a-a547-84cc376fd2c8: 5 active locations,
2 legitimate CSV recipients (Berăria Veche 1 eligible by email; RoofTop 1 in
cooldown; La Umbreluțe 0). Campaign #6 (La Umbreluțe, Greplio-prepared)
truthfully has 0 recipients and 0 would-send; Berăria Veche has 1 eligible
email recipient. Weekly report preview #99 regenerated with review-growth
facts; REPORT_SENDS 0. Real email/SMS sends 0; real AI calls 0.

---

## STEP 9A (implemented on this branch) — Customer / Visit Data Hub + Review Growth Operations V1

### PRODUCT GAP
Step 8A proved the approval/send/tracking loop, but the real bottleneck was
scalable, legitimate customer/visit data. DEV had only 2 canonical recipients
across 2 of 5 locations, and no way for customer data to arrive continuously
without rebuilding campaign CSVs. Step 9A adds a connector-neutral ingestion
foundation (API/webhook) while keeping CSV first-class through one shared
normalization/eligibility pipeline. No fake contacts, no review gating, no
direct-attribution fiction, no live DEV sends.

### DATA SOURCES
- CSV / manual upload: existing Step 8A path, now sharing the same contact
  normalizer as API ingestion (email/phone canonicalization).
- Authenticated customer-visit ingestion API: connector-neutral
  `POST /api/v1/customer-events`, usable by booking software, practice
  management, POS, Zapier/Make/n8n, and custom integrations. No vendor-specific
  connectors were built.
- Real DEV audit: 2 legitimate CSV recipients (Berăria Veche 1 email-eligible;
  RoofTop at Exchange Place 1 in cooldown; La Umbreluțe 0).

### INGESTION MODEL
`CustomerVisitEvent` is the canonical first-party event record:
tenant, location (nullable when unresolved), connection, source type,
external_event_id, event_type, customer_external_id, names, email, normalized
phone, occurred_at, language, email/sms permission state + source + captured
at, status, test_data flag, recipient link, safe metadata, ingested_at.
No generic CDP, no clinical/financial/purchase-content fields.

### API / WEBHOOK
`POST /api/v1/customer-events` with `Authorization: Bearer <token>`.
Request body: `{"events": [...], "test_data": false}`. Bounded batch
(default max 100, configurable), per-row results (accepted / duplicate /
invalid / unresolved_location / ineligible), one bad row never fails the
batch. Rate limited per connection (default 120/min, configurable).

### AUTHENTICATION
`CustomerDataConnection` credentials: random 64-char token, sha256-hashed at
rest, preview shown only, revocable (revoke kills the token immediately),
last-used tracked. The token is the only credential a source needs and is
never returned again after creation.

### LOCATION MAPPING
Events resolve via canonical `location_id` (tenant-validated) or an
`external_location_key` mapped on the connection (UI-managed, no SQL).
Ambiguous/unknown mappings are stored as `unresolved_location` and never
silently assigned to another location.

### IDEMPOTENCY
`(tenant, source_type, connection, external_event_id)` is the stable event
identity. Replayed webhooks produce duplicate rows with zero new recipients
and zero new campaign contacts (proved live in the DEV pilot).

### RECIPIENT MATERIALIZATION
Accepted resolved events with a contact method create/update the canonical
`ReviewRequestRecipient` through `CustomerVisitIngestionService`, preserving
source provenance (source=api, last event, source type), language, and
permission. Later visits update optional fields; email/phone identity is
deduplicated conservatively (never by name alone). Suppression and cooldown
are never touched by ingestion.

### CONSENT
Email: granted only from explicit source evidence (`email_permission_state:
granted` + `permission_source`); not-provided preserves existing consent;
denied clears it. SMS: only explicit `sms_permission_state: granted` enables
SMS. UNKNOWN_PERMISSION_SMS_ELIGIBLE: NO.

### SUPPRESSION / COOLDOWN
Opt-out (global + channel) and the 90-day recipient cooldown are enforced by
the existing Step 8A audience service and send-path guards. Ingestion never
unsuppresses and never resets cooldown.

### CSV/API SHARED PIPELINE
CSV import and API ingestion share `CustomerContactNormalizer` (email/phone
canonicalization), the same `ReviewRequestRecipient` model, and the same
`ReviewRequestAudienceService` eligibility. No divergent logic.

### AUTOMATIC CAMPAIGN PREPARATION
`ReviewGrowthManagerDecisionService` remains the authority. The background
loop (`greplio:review-growth-and-issues:refresh`) now also enforces
`GREPLIO_REVIEW_GROWTH_MIN_ELIGIBLE_RECIPIENTS` (default 3) before preparing a
campaign, so single-recipient noise is avoided. Prepared campaigns wait for
human approval; nothing sends automatically.

### HUMAN APPROVAL
Same Step 8A contract: approve freezes the audience; only approved + gated
campaigns enter the send path.

### OUTCOME FUNNEL
Factual funnel on Growth & Issues: eligible (frozen selected audience) →
sent → provider accepted → delivered (only when provable) → clicked → reviews
observed after campaign. Never labeled conversions; attribution is
temporal-association only.

### ATTRIBUTION BOUNDARY
NONE / TEMPORAL_ASSOCIATION / DIRECTLY_ATTRIBUTED (reserved, unused).
DIRECT_ATTRIBUTION_SUPPORTED: NO. Name matches, click-then-review timing, and
location are never direct attribution.

### HQ INTEGRATION
Existing HQ page adds: locations with enough eligible audience, locations
without a customer source, stale/error sources, locations actively sending,
per-location source health. No new HQ page, no PII in HQ payloads.

### NBA INTEGRATION
New growth-band candidates: `connect_customer_source` (growth opportunity +
no source connected) and `map_external_location` (recent unresolved events);
`approve_review_growth_campaign` remains. Integration setup never outranks
customer-risk/reputation work.

### PRIVACY
Minimum data only. Sensitive fields (clinical notes, treatment, purchase
items, amounts, payment, insurance, etc.) are rejected and never persisted.
Raw request bodies are not stored; only normalized event metadata is.

### PERFORMANCE
Ingestion is lightweight: validation + idempotent insert + recipient upsert,
with no campaign generation in the request. Campaign sends are dispatched as
bounded per-recipient jobs (`GREPLIO_REVIEW_REQUEST_CAMPAIGN_BATCH_SIZE`,
default 100) with a finalize job; no synchronous all-sends request.

### REAL DEV PILOT
Tenant 49d2c5a6-157a-406a-a547-84cc376fd2c8. Created DEV connection
"Step 9A DEV pilot (synthetic)" with external mapping la-umbrelute→11,
beraria-veche→10. Ingested 2 clearly synthetic test events (test_data=true):
accepted 2, recipients created 2 (La Umbreluțe + Berăria Veche), replay →
duplicate 2 / new 0. Synthetic recipients are excluded from real audience
counts, source health, and Proof of Value. Real audience remains truthful
(Berăria Veche 1 eligible email; La Umbreluțe 0; RoofTop 1 cooldown).

### 999 TEST
Continuous feed YES · no manual CSV rebuilding YES · location mapping YES ·
automatic eligible audiences YES · consent/suppression/cooldown YES ·
automatic campaign preparation YES · external sends human-gated YES · HQ
source/audience/campaign health YES · post-campaign review observation YES ·
no fake direct attribution YES.

---

# Specialized Manager Evolution

## STEP 10A (implemented on this branch) — Autonomy Controls + Trust Record V1

### PRODUCT GOAL
Answer "how much of this work may Greplio safely do without asking every
time" with conservative, customer-configurable autonomy policies plus a
durable, append-only Trust Record. No unsupervised profile mutation, no
auto-published review replies in V1, no fake trust scores, no AI deciding
policy.

### CURRENT AUTONOMY AUDIT
Automatic internal work: content preparation, reply draft preparation,
review-growth campaign preparation, issue detection/actions, local
visibility analysis. Human-gated external work: review-request sends,
Google post publication, review reply publication, profile mutation.
Execution gates: GREPLIO_REVIEW_REQUEST_SENDING_ENABLED, Google post
publication validation + Bundle connection, approvals. Audit/history: proof
counts, trust summary, campaign outcome snapshots — no cross-manager
append-only ledger existed before Step 10A.

### AUTONOMY LEVELS
MANUAL_ONLY · AUTO_PREPARE · APPROVAL_REQUIRED · AUTO_EXECUTE_WITH_LIMITS ·
PAUSED (plain-language wording in the UI: manual only / prepare
automatically / ask before every action / run automatically within my limits).

### POLICY MODEL
`greplio_autonomy_policies`: tenant scope (location_id null) or location
override, action_type, mode, enabled, limits JSON (daily/weekly review
requests, weekly Google posts), created/updated by. No per-user policy in V1.

### POLICY INHERITANCE
GLOBAL DEFAULT → TENANT POLICY → LOCATION OVERRIDE (location wins). Pause
rows (mode PAUSED, tenant or location) block execution deterministically.

### ACTION TAXONOMY / RISK CLASSES
Canonical `GreplioActionType` (internal analysis, content preparation,
Google post publication, reply preparation/publication, campaign
preparation/send, operational task creation, profile suggestion, GBP profile
mutation) mapped to deterministic risk classes (SAFE_INTERNAL,
LOW_RISK_EXTERNAL, PUBLIC_CONTENT, SENSITIVE_PUBLIC_RESPONSE, PROFILE_MUTATION,
DESTRUCTIVE/UNSUPPORTED). Product policy classes, not legal certifications.

### V1 SUPPORT MATRIX
SAFE_INTERNAL: auto-execute (default). CONTENT_PREPARATION + REPLY_PREPARATION
+ CAMPAIGN_PREPARATION + PROFILE_SUGGESTION: auto-prepare (default).
INTERNAL_OPERATIONAL_TASK_CREATION: auto-execute (default).
REVIEW_GROWTH_CAMPAIGN_SEND + GOOGLE_POST_PUBLICATION: APPROVAL_REQUIRED by
default, AUTO_EXECUTE_WITH_LIMITS supported only when explicitly enabled.
REVIEW_REPLY_PUBLICATION + GBP_PROFILE_MUTATION: auto-execution unsupported
in V1 regardless of customer request.

### EXTERNAL AUTONOMY
Google Post autopilot: DEFAULT OFF · TENANT_OPT_IN_REQUIRED YES ·
LOCATION_OVERRIDE SUPPORTED. Review Growth autopilot (standing authorization):
policy is the human pre-authorization; every compliance control (consent,
suppression, cooldown, quiet hours, review gating, minimum audience, send
gate) still applies. Autonomy never bypasses compliance.

### LIMITS / PAUSE / KILL SWITCH
Daily/weekly review-request limits, weekly Google-post limit, per-run budget
(GREPLIO_AUTONOMY_MAX_EXTERNAL_ACTIONS_PER_RUN, default 20), global gate
(GREPLIO_AUTONOMY_ENABLED, default false), tenant/location pause. Limit
exhaustion defers (LIMIT_DEFERRED trust events), never fails the campaign.

### EXECUTION ENGINE
`GreplioAutonomyExecutor` delegates ONLY to canonical workflows
(ReviewRequestCampaignService, BundleGooglePostPublisher, staff task flow).
Re-checks resource state immediately before execution (cancelled/rejected/
published/sent/disconnected/paused/limits). Per-recipient idempotency is
inherited from Step 8A jobs. No parallel provider clients.

### TRUST RECORD
`greplio_trust_records`: append-only cross-manager ledger
(tenant/location, correlation_id, source_manager, action_type, risk_class,
resource, event_type, actor, policy_id, decision_reason, verification/
outcome/limit state, metadata, occurred_at). Event types: observed, decided,
prepared, human_approved, policy_authorized, execution_started, executed,
verified, outcome_observed, failed, rejected, cancelled, paused,
limit_deferred, policy_changed, correction. EXECUTED ≠ VERIFIED ≠ OUTCOME.
No raw payloads or PII.

### CORRELATION / POLICY AUTHORIZATION
One stable correlation id spans a lifecycle (e.g., campaign send:
POLICY_AUTHORIZED → EXECUTION_STARTED → EXECUTED). Every autonomous execution
links the policy row that authorized it (policy id, source, mode, limits).
Human approval records actor + timestamp; policy changes (enabled/disabled/
limit/pause) are Trust Record events with actor + scope.

### NBA INTEGRATION
If effective policy auto-authorizes a candidate → GREPLIO_HANDLING (removed
from human tasks, counted as greplio_handling). Approval-required candidates
remain human NBA. Failed autonomous actions become human exceptions.
Reputation risk always outranks growth/autonomy work.

### HQ INTEGRATION
HQ adds: locations in autopilot, paused locations, auto actions 7d/30d,
actions awaiting approval, failed auto actions, verified auto actions, and a
bounded exceptions list (no raw errors). No autonomy score.

### FAILURE / CIRCUIT BREAKER
N consecutive autonomous external failures (default 3) pause that action
type/location automatically (PAUSED policy + trust event). No hammering, no
ML anomaly detection.

### REAL DEV AUDIT
Tenant 49d2c5a6-157a-406a-a547-84cc376fd2c8: audit found 2 ready Google
posts (approval_required by default). Posts 3493/3494 (drafts) and campaign
#6 (0 eligible) → APPROVAL_REQUIRED / no candidate, WOULD_EXECUTE NOW NO.
Trust Record bootstrapped from canonical history only: 215 factual events
(9 issues observed, 202 prepared, 2 executed + 2 verified published replies,
1 prepared campaign). No fabricated timestamps.

### 30-DAY / $999 TEST
Observation continues YES · safe preparation continues YES · policy-approved
safe actions execute YES (gate on) · human-gated actions stay blocked YES ·
review replies + profile mutation human-gated YES · limits/consent/
suppression apply YES · failures stop hammering YES · every auto action has a
trust record YES · HQ shows exceptions YES · NBA avoids asking for
Greplio-handled work YES · customer sees exactly what happened YES.

### NO REAL DEV EXTERNAL WRITES
REAL_GOOGLE_POST_PUBLICATIONS 0 · REAL_REVIEW_REQUEST_SENDS 0 ·
REAL_REVIEW_REPLY_PUBLICATIONS 0 · REAL_PROFILE_WRITES 0.

DEV URL: https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/autonomy-settings

---

## STEP 11A (implemented on this branch) — Multi-Location Operations Automation + Issue Resolution V1

### PRODUCT GAP
Greplio detected recurring customer issues and prepared internal staff tasks,
but a prepared task is not a resolved business problem. Step 11A completes the
loop: issue → action → owner → due date/SLA → remind → escalate → complete →
verify completion → monitor customer signal → outcome → HQ exception / proof.
Not a generic project-management system; a reputation-driven operations loop.

### CURRENT TASK AUDIT
Reused the existing ReputationTask/Staff Task model and
ReputationTaskEscalationService (assignment routing, overdue reminders,
escalation levels, cooldowns). Extended with business_issue_id, action_type,
started_at, completion evidence, prepared_by/source_manager, and
autonomy_correlation_id. BusinessIssueManagerService remains the issue
authority; the operations layer consumes durable issue state and never
re-diagnoses reviews.

### ISSUE → ACTION
Deterministic theme→action templates with concrete completion criteria
(wait_time → investigate peak waiting periods + one operational change;
cleanliness → inspection; staff_behavior/communication → coaching + process
check; appointment_delay → scheduling review; pricing → pricing/communication
review; food/service quality → manager quality review; default → general
operational review). No vague "improve customer satisfaction". Repeated
refresh never creates a duplicate active task; a follow-up is allowed only
after the previous action completed AND the durable issue reopens on fresh
material recurrence.

### ACTION MODEL
ReputationTask now carries: business_issue_id, action_type, due_at, started_at,
assigned_to_user_id, status (open/in_progress/overdue/completed/skipped),
completion_note + completion_evidence_type/metadata, prepared_by,
source_manager, autonomy_correlation_id, provenance (source/source_key).

### OWNER ASSIGNMENT
Deterministic hierarchy: designated operations owner (config) → configured
location manager (LocationUserAssignment) → tenant admin → unassigned/needs
assignment. Unauthorized/location-restricted users are never assigned.

### DUE DATES / SLA
Severity-based business-day due dates in the location timezone
(high 1, medium 3, low/normal 7, configurable, weekends skipped). Documented
as Greplio operating defaults, not contractual SLAs.

### REMINDERS / ESCALATION
Bounded reminders (due soon, due today, overdue) with cooldown; overdue tasks
derive OVERDUE state and escalate deterministically (assigned owner →
location manager → tenant/HQ admin) with Trust Record events. Notification
failures never corrupt task status.

### AUTONOMY
Step 10A INTERNAL_OPERATIONAL_TASK_CREATION is used: policy-authorized safe
task creation/assignment may run automatically; task COMPLETION remains
human/provider-evidence driven — autonomy never marks a task complete.

### COMPLETION ≠ OUTCOME
Completion records note + evidence category (process_changed, staff_trained,
inspection_completed, schedule_changed, other). On completion the issue moves
to MONITORING — never RESOLVED. Outcomes wait for a comparable post-action
observation window (AWAITING_OUTCOME_DATA with early signal counts until the
window completes), then improving/worsening/no-measurable-change/not-recurring.
RESOLVED only when the signal no longer recurs over the full window; a
resolved issue that recurs reopens the SAME durable lineage, preserving the
previous resolution date.

### CROSS-LOCATION INITIATIVES
HqOperationsInitiative (small model) created only when the same normalized
issue appears at >= 2 locations with fresh evidence. Per-location actions
remain intact; initiative completion never claims resolution; outcomes are
reported per location ("3 locations affected, 2 improving, 1 still
recurring") only when factual.

### NBA / TRUST / PROOF / HQ
NBA: unassigned/overdue actions can become human candidates; assigned
on-track actions are suppressed; reputation risk outranks operations. Trust
Record: observed, prepared, assigned, started, overdue, escalated, completed,
monitoring, signal improving/worsening, resolved/reopened events with
correlation. Proof of Value: issues detected/active/monitoring/improving/
worsening/resolved/reopened + actions prepared/assigned/completed/overdue —
prepared ≠ completed ≠ outcome. HQ: bounded operations exceptions, health
states (on track / needs assignment / due soon / overdue / blocked /
monitoring outcome), cross-location initiatives. No operations score.

### REAL DEV RESULTS
Tenant 49d2c5a6-157a-406a-a547-84cc376fd2c8: 9 durable issues recomputed;
6 operational tasks reused (no duplicates); wait_time cross-location
initiative (3 locations) created; 0 completed actions → NO_COMPLETED_ACTIONS /
AWAITING_OUTCOME_DATA; autonomy dry-run: 0 would-execute under the default
gate. No real external writes.

### 30-DAY / $999 TEST
Keep detecting issues YES · prepare policy-authorized internal actions YES ·
real owners YES · due dates YES · reminders YES · escalation YES · completion
recorded YES · completion distinct from outcome YES · keep monitoring review
evidence YES · improve/worsen/resolve only from real evidence YES · HQ shows
exceptions YES · trust record shows the full lifecycle YES. Operator can
avoid manual review-reading/spreadsheets YES · convert recurring feedback to
owned actions YES · HQ sees overdue/unassigned/worsening YES · accountability
without generic task manager YES · improved-after-completed without fake
causation YES · durable resolution history YES.

---

## STEP 12A (implemented on this branch) — Multi-Location Go-Live + Organization Setup Automation V1

### PRODUCT GAP
Greplio had deep capability but no fast, safe path for a real 20–100 location
customer to get it all live. Configuration blockers (unassigned actions, no
Google connection, no customer source, conservative autonomy) lived across
unrelated product areas. Step 12A builds a portfolio activation engine, not a
pretty signup wizard.

### CURRENT SETUP AUDIT
Reused: registration/tenant/team flows, Add Location + Google Places, Bundle
Google binding, LocationUserAssignment, invitations + pending location
assignments, Customer Data Hub, Autonomy Settings, notification preferences,
HQ Intelligence, NBA, Trust Record. Added: go-live state/timestamp, default
operations owner on the tenant, deterministic readiness, bulk location import,
owner reconciliation, and queued activation.

### READINESS MODEL
GreplioGoLiveReadinessService: explicit dimensions per location
(LOCATION_SETUP, GOOGLE_CONNECTION, REVIEW_DATA, CUSTOMER_DATA_SOURCE,
REVIEW_GROWTH, CONTENT_MANAGER, LOCAL_VISIBILITY, PROFILE_HEALTH,
OPERATIONS_OWNER, NOTIFICATIONS, AUTONOMY, BACKGROUND_JOBS) with states
READY / ACTION_REQUIRED / OPTIONAL / NOT_CONFIGURED / BLOCKED /
INSUFFICIENT_DATA / NOT_APPLICABLE. No opaque score; portfolio state is
factual counts (ready / needs setup / blocked) with bounded blockers.

### REQUIRED VS OPTIONAL
Core go-live: active location, Google connection, review data sync, operations
owner, notifications, background jobs. Optional: customer-data source, Review
Growth audience, content manager, local visibility, profile health, autonomy,
Slack/Teams. Optional growth features never block Go-Live.

### ACTIVATION PROFILES
ESSENTIAL (reviews, alerts, profile monitoring) · MANAGED (Essential + Content,
Review Growth, Local Visibility, Business Issues) · AUTOPILOT (Managed +
proposed selected external actions within limits). AUTOPILOT only proposes;
external auto-execution still requires explicit confirmation and the global
feature gates remain authoritative.

### BULK LOCATION IMPORT
CSV (V1) with preview: valid / duplicate / existing_location / missing data /
invalid timezone / invalid Google ID / unknown owner / unresolved. Bounded
(100 rows/run); duplicate-safe; owner emails resolve to existing team members
or invitations; external location keys land in a CustomerDataConnection
mapping reused by Step 9A; trust events recorded.

### OWNERSHIP / OPERATIONS OWNER
Existing LocationUserAssignment for location managers; tenant default
operations owner (new column) feeds the Step 11A assignment hierarchy
(designated owner → location manager → tenant admin → unassigned). Owner
invitations reuse the team invitation flow; pending invitations are not
active owners.

### TASK RECONCILIATION
greplio:operations:reconcile-assignments recomputes assignment for unassigned
ACTIVE business-issue tasks once a canonical owner exists; existing assigned
tasks are preserved; no tasks recreated; no arbitrary fallback; ASSIGNED
trust events recorded.

### GOOGLE / CUSTOMER DATA / AUTONOMY READINESS
Per location: CONNECTED / NOT_CONNECTED via the canonical Bundle connection
state (no new OAuth); customer source ACTIVE / STALE / OPTIONAL via Step 9A
source health; autonomy effective policies with conservative defaults (no
external auto-execution enabled during this epic).

### NOTIFICATIONS / HQ REPORT RECIPIENTS
Notification readiness reflects configured preferences; the Setup & Go-Live
page configures default in-app preferences and points to team/report surfaces.
No new mailing-list subsystem.

### BASELINE ACTIVATION
ACTIVATE GREPLIO → GreplioActivationService (idempotent) → queued
RunGreplioGoLiveForTenantJob that fans out canonical specialist-manager work
per location (Business Issue refresh, Review Growth decision/preparation).
The job contains no domain logic; existing baseline data is reused (no
duplicate issues/campaigns/tasks); one location failure never blocks the
portfolio; progress states queued/running/ready/action-required/failed.

### NBA / HQ / TRUST
Setup blockers surface on the Setup & Go-Live page and HQ readiness; NBA
setup candidates are opt-in (default OFF) so established priority behavior is
never distorted, and reputation risk outranks setup. HQ adds go_live facts
(portfolio state, ready/action/blocked counts, top blockers, go_live_at, no
opaque score). Trust events: location_added, owner_assigned, integration_
configured, activation_started/completed/failed.

### REFERENCE TENANT AUDIT
Tenant 49d2c5a6-157a-406a-a547-84cc376fd2c8 (5 locations): portfolio
PARTIALLY_READY → LIVE after activation. Google: 4/5 need connection
(Dental Clinic connected). Customer sources: Berăria Veche + La Umbreluțe
stale (pilot mappings), others optional. Operations owners: all ready via the
canonical tenant admin fallback (tomtoe6600@gmail.com). 6 unassigned tasks →
reconciled to 6 assigned (0 unassigned) with 6 ASSIGNED trust events.
Activation: go_live_state live, go_live_at 2026-09-01, all 5 locations ready.

### 30-LOCATION / TIME-TO-VALUE / $999 TEST
Import in bulk YES · assign owners YES · see Google status YES · connect
customer data YES · configure review growth YES · choose autonomy posture YES ·
configure notifications YES · activate YES · see progress YES · see per-location
blockers YES · get one canonical NBA YES · HQ intelligence YES · no duplicate
setup work YES. A competent HQ admin can configure a 20-location customer in
one working session via bulk import + owner mapping + readiness + activation
(no invented minute count). Onboarding without professional-services-heavy
manual setup YES.

### NO REAL DEV EXTERNAL WRITES
REAL_GOOGLE_WRITES 0 · REAL_REVIEW_REQUEST_SENDS 0 · REAL_REVIEW_REPLY_SENDS 0
· REAL_PROFILE_WRITES 0.

---

## STEP 14A (implemented on this branch) — Multi-Source Reputation Intelligence V1

### PRODUCT GOAL
Understand a business's reputation across the important places customers leave
feedback — read/intelligence first. Google remains the primary action channel;
new external sources are read-only in V1. No automated external replies,
cross-provider publishing, or provider-specific write automation; no scraping
that violates provider terms; no fake cross-source identity matching; no magic
blended reputation score.

### PROVIDER AUDIT
Existing abstraction: ReviewProviderInterface (providerSlug, supportsReply,
fetchReviews) with DataForSeoReviewProvider (Google reviews via DataForSEO) and
FakeReviewProvider. DataForSEO supports Google reviews only
(/v3/business_data/google/reviews). Bundle is Google Business Profile only.
Facebook appears only in social-login settings (out of scope per product
rules). No existing Yelp/Tripadvisor/Trustpilot integration.

### VIABILITY MATRIX
FACEBOOK: official Graph API requires Meta app + customer OAuth; no current
credentials; out of product scope → DEFER. YELP: official Fusion API
(read-only reviews, rating, review_count); customer-provided API key; no
credentials in DEV → IMPLEMENT as adapter (production path) with real pilot
deferred until a customer key exists. TRIPADVISOR: partner API requires
credentials → DEFER. TRUSTPILOT: business API requires credentials → DEFER.

### IMPLEMENTED SOURCES
Google (existing, registered with full capabilities: read, rating, count,
owner reply, incremental, reply, report) and Yelp (new read-only adapter:
reviews, rating, review count, owner reply read, incremental sync; no reply/
report/publish). A sandbox source (FakeReviewProvider) exercises the pipeline
in tests without live calls.

### PROVIDER CAPABILITY CONTRACT
ReviewSourceRegistry exposes explicit capabilities per provider
(CAN_READ_REVIEWS, CAN_READ_RATING, CAN_READ_TOTAL_REVIEW_COUNT,
CAN_READ_OWNER_REPLY, CAN_INCREMENTALLY_SYNC, CAN_REPLY, CAN_REPORT_REVIEW,
CAN_PUBLISH_CONTENT). Read-only sources simply lack write capabilities; the UI
never shows unsupported actions.

### CANONICAL REVIEW MODEL
Reused the canonical Review table (no per-source silos): added source
(google/yelp/fake), source_location_id, first_seen_at, last_seen_at,
source_removed_at, plus an index on (tenant, provider, external_review_id).
Google owner rating/review count remain from the canonical Google profile
snapshot; source-specific limitations are explicit.

### LOCATION SOURCE MAPPING
ReputationSourceLocation (tenant, location, source, external_location_id,
external_url, status matched/needs_confirmation/not_configured/invalid/error,
last_sync_at, last_success_at, last_error_code, metadata). Matching is
deterministic; ambiguous matches require human confirmation. A Filament
"Review Sources" resource + Setup & Go-Live optional section manage mappings;
Google bindings are not duplicated.

### SYNC
MultiSourceReviewSyncService + SyncReputationSourceForLocationJob
(ShouldBeUnique tenant+location+source): provider adapter → normalize →
canonical review persistence → existing analysis. Idempotent by
(tenant, provider, external_review_id); updates preserve first_seen_at;
retry never duplicates. Source cadence is provider-specific (Yelp default
daily via GREPLIO_YELP_SYNC_CADENCE_MINUTES; cost not measurable without live
credentials). Provider failures are isolated per location; tenant-wide auth
failures are a bounded source-connection state, not per-location exceptions.

### SOURCE METRICS / NO BLENDED RATING
GreplioMultiSourceReputationService: per-location factual source metrics
(rating, total reviews, 7d/30d/previous-30d, velocity) with missing metrics as
NOT_AVAILABLE (never forced to zero). Google baseline always present from the
canonical snapshot. NO blended overall rating; source divergence is reported
as "Reputation differs materially across sources" (no cause inference).

### CROSS-SOURCE ANALYSIS / ISSUES
BusinessIssueManagerService aggregates the same normalized theme across
sources into ONE issue per tenant/location/theme: evidence_sources (counts by
source) + cross_source_status (single_source / multi_source_confirmed).
Severe single-evidence themes (discrimination, abuse, fraud, safety, etc.)
still create issues from one review — no cross-source confirmation required.
Existing issue→action pipelines update (no duplicate operational tasks).

### NBA / HQ / PROOF / TRUST
NBA remains source-agnostic (canonical Review/Issue Manager feeds it; no
provider-specific candidates). HQ adds "Reputation across sources"
(sources connected, locations with source gaps, multi-source issues, source
divergence, new reviews by source). Proof adds external_sources_monitored,
external_reviews_observed, multi_source_issues_identified (no causation
claim). Trust events: source connection state, source_connection_failed,
multi_source_issue_observed — never per fetched review (sync history lives in
source state).

### REVIEWS UI / PORTFOLIO AUTOPILOT
Reviews page adds a Source column + Source filter (All/Google/Yelp/Demo);
existing slide-over preserved; read-only sources show read-only semantics and
"Open original review" deep links. Portfolio cycle's INGEST/SYNC phase
dispatches canonical source sync jobs for configured mappings (no provider
code in the coordinator).

### REAL PROVIDER PILOT
Reference tenant 49d2c5a6-157a-406a-a547-84cc376fd2c8: 0 external source
mappings (honest — no Yelp Fusion API key in DEV, no fabricated business
identity). Reviews by source: google 225 (17 new in 7d). HQ: sources_connected
0, all 5 locations with source gaps, new reviews 7d google 17. Yelp pilot is
DEFERRED until a customer-provided API key + a verifiable external business id
exist; the adapter and sync pipeline are proven with mocked HTTP + the sandbox
source in automated tests. No external writes.

### 30-DAY / $999 TEST
Google keeps working YES · external sources keep syncing (when configured)
YES · new reviews normalized YES · review analysis runs YES · cross-source
issues update YES · duplicate operational tasks avoided YES · NBA source-
agnostic YES · HQ multi-source reputation YES · portfolio autoplot continues
YES · provider failure isolated YES. $999: understand reputation across
sources without logging into multiple platforms YES · identify issues across
several sources YES · same operational management loop YES · see source gaps/
stale connections YES · avoid duplicate actions from duplicate themes YES ·
Google fully managed while other sources add intelligence YES.

---

## STEP 15A (implemented on this branch) — Competitive Growth Intelligence V2

### PRODUCT GOAL
Across all locations, show where competitors win, what factual differences
Greplio can observe, which opportunities matter most, and what Greplio can
actually do about them — routed through existing managers. No opaque
competitive/SEO score; no ranking-causation claims; no scraping workarounds;
no provider writes; no new social/publishing system.

### CURRENT COMPETITIVE FOUNDATION (reused, not rebuilt)
DataForSEO local/maps visibility observations, near-premises + market-reference
origins, tracked search terms, competitor recurrence, competitor
rating/review-count evidence, LocalVisibilityManagerDecisionService,
LocalVisibilityManagerAnalysisService (bounded AI explanation), and
LocalVisibilityActionBridgeService (content/review/profile/category routing)
all remain canonical. Step 15A adds a deterministic V2 layer on top that
consumes persisted evidence only.

### MARKET OPPORTUNITY MODEL
CompetitiveGrowthIntelligenceService computes per-location/per-query
opportunities: near position, market position, gap, like-for-like trend,
competitors, own facts, observable differences, gap reason, recommended
existing manager, actionability (including ALREADY_HANDLED), freshness, and a
stable key. Portfolio view is bounded to 5 opportunities with deterministic
priority bands and an explicit no_opaque_score flag. No provider calls on
render; no AI prioritization; AI never changes the deterministic
recommendation.

### QUERY CLUSTERS
Deterministic grouping only: core category, high-intent service/category,
location-modified category, specialty/subcategory. Ambiguous terms remain
separate; no AI keyword explosion; no invented search-volume estimates.

### GAP REASONS
Explicit reason codes: STRONG_NEAR_WEAK_MARKET, WEAK_NEAR_AND_MARKET,
MARKET_DECLINING, COMPETITOR_DOMINANCE, REPUTATION_GAP, REVIEW_VOLUME_GAP,
CONTENT_FRESHNESS_GAP, PROFILE_FOUNDATION_GAP, NO_OBVIOUS_CONTROLLABLE_GAP,
INSUFFICIENT_DATA. Each opportunity uses one primary reason; the decision
reason applies only to the manager's priority query, all other queries are
derived from per-query evidence.

### COMPETITOR RECURRENCE + IMPORTANCE
Recurrence aggregates current persisted observations by stable place/feature
identity (place_id, feature_id, or normalized name fallback — no fuzzy brand
merge). Importance classes: PRIMARY_COMPETITOR, RECURRING_COMPETITOR,
QUERY_SPECIFIC_COMPETITOR, OCCASIONAL_COMPETITOR with documented deterministic
rules. Current vs historical recurrence is separated by snapshot freshness.

### OWN VS COMPETITOR FACTS
Own location rating/review count come from the canonical Google profile
snapshot (never sampled DataForSEO task rows). Competitor rating/review counts
preserve their provider source. Observable differences: rating difference with
a documented materiality threshold (≥0.2 material) and review-volume ratio
(≥2× material); unavailable metrics stay NOT_AVAILABLE.

### REPUTATION / CONTENT / PROFILE DIFFERENCES
Reputation and review-volume differences are compared only when both sides
have current data. Content freshness and profile fields are NOT_AVAILABLE
unless the provider reliably exposes them (DataForSEO maps results do not
include competitor posts or profile completeness in V1). The boundary is
evidence, never causation.

### CAUSATION BOUNDARY
Outcome wording is strictly observational: "After the action, market-reference
position moved from #X to #Y." No claim that an action caused a ranking
change. Proof of Value records visibility improvements/declines observed
afterward with no_competitive_causation_claim = true.

### ACTIONABILITY + ROUTING
Routing uses only the existing Local Visibility Action Bridge into Content
Manager, Review Growth, or Profile Health. If the bridge reports
ALREADY_HANDLED (an existing prepared post already owns the slot), no
duplicate resource is created. Competitor intelligence never creates
operational Business Issues (that pipeline stays customer-feedback driven).
No-action cases remain MONITOR with no manufactured work.

### PORTFOLIO PRIORITIES
Deterministic ordering by named priority bands (severe deterioration →
strong-near/weak-market → competitor dominance → profile foundation →
reputation/review → content → monitor), never raw cross-query position
comparisons. Maximum customer-visible 5.

### CROSS-LOCATION PATTERNS
Same competitor entity recurring across multiple locations is reported only
when the stable identity matches; COMPETITOR_LOCATION is never merged into a
brand group by similar names.

### OUTCOME OBSERVATION
outcomeForOpportunity links a location's local_visibility-linked prepared
candidate and reports before/after market-reference positions around its
created_at with causality = not_claimed. Insufficient history is reported as
such.

### HQ / NBA / AUTOPILOT
HQ Intelligence gains a Competitive growth card (actionable markets, tracked
locations/queries, competitors observed, top opportunities, handling state).
NBA remains canonical — competitive candidates enter only via the existing
local_visibility bridge source; no new priority engine. Portfolio Autopilot
recomputes competitive intelligence in its executive aggregation phase using
the same persisted evidence; visibility cadence and cost caps are unchanged.

### COST
Query cap: max 5 tracked terms/location × 2 origins (10 observations/location/
week), weekly cadence. Historical DataForSEO Maps cost ≈ $0.002/request (not
re-measured this step; provider results did not expose cost). Projected:
5 locations = 50 req/week ≈ $0.10/week ≈ $0.43/month; 100 locations = 1000
req/week ≈ $2.00/week ≈ $8.67/month. No new provider calls added by this step.

### REAL DEV AUDIT
Reference tenant (5 locations): only RoofTop at Exchange Place has visibility
evidence — 4 active tracked queries, 22 snapshots (all fresh), 802 competitor
result rows, 167 distinct competitors observed. RoofTop recheck: bars jersey
city near #1 / market #31 (market trend down from #29 on 2026-08-30) →
strong-near/weak-market persists; rooftop bar + rooftop lounge near #1 /
market #1 → no obvious controllable gap; lounge bar near #1 / market #8 (down
from #4) → competitor dominance. Own facts: 4.2 rating / 3,628 reviews.
Top bars competitors: The Junto (#1, 4.4/242), Pint (#2, 4.4/466), No 75
(#3, 4.7/44). Content/profile freshness: not available. Real routing: Content
Manager already owns the slot (bridge ALREADY_HANDLED, no duplicate created).
No outcome history with before/after visibility exists yet (insufficient).
No cross-location competitor brand pattern (all recurrence is single-location).

### 30-DAY TEST
Visibility continues on correct cadence YES · competitor recurrence updates
YES · market movements update YES · reputation differences update YES ·
opportunities route to existing managers YES · duplicate actions avoided YES ·
no-gap cases remain monitor-only YES · NBA canonical YES · HQ current market
opportunities YES · cost bounded YES.

### 999 TEST
HQ identifies the handful of markets where competitive attention matters YES ·
sees which competitors repeatedly beat each location YES · factual
reputation/profile/content differences YES · no fake ranking causation YES ·
opportunities route into existing execution managers YES · duplicate work
suppressed YES · HQ sees what changed afterward YES · 100-location portfolio
avoids manual competitor checking YES.

## STEP 16A (implemented on this branch) — Agency + Franchise Command Center V1

### COMMERCIAL GOAL
Let one operator manage many client organizations or a large franchise
network without logging into each account: a cross-client command center,
delegated access, reusable policy templates, branded client reporting, and
agency proof. No cross-tenant data leakage, no global client score, no fake
benchmarks, no shared PII, no billing rewrite, Lemon Squeezy preserved.

### CURRENT TENANCY AUDIT
SaaSykit multi-tenant model: Tenant <-> User (many-to-many via TenantUser
pivot with Spatie roles/permissions), Filament tenancy + tenant switcher
(UUID routes), tenant-scoped Teams, LocationUserAssignment/LocationTeamAssignment,
invitations, per-tenant Lemon Squeezy subscriptions. No agency/parent,
location-group, or cross-tenant command-center concept existed. Agency mode
reuses the existing tenancy model; client tenants remain the canonical
business-data boundary.

### AGENCY MODEL
AgencyAccount (uuid, name, slug, owner_user_id, status, branding fields).
AgencyTenant relationships (status requested/accepted/revoked, relationship
type, display-name override, managed since). AgencyUserAssignment with a small
role model (AGENCY_OWNER / AGENCY_MANAGER / AGENCY_ANALYST) and optional
restricted client scopes via agency_user_tenant_scopes. Authorization is
always derived from the relationship + assignment — never from URL/email
guessing.

### CLIENT TENANT RELATIONSHIP
Link requires tenant-owner authorization for existing tenants. Revocation
removes agency access and scopes only; tenant data, billing, and automation
remain intact. Duplicate links prevented by unique (agency_id, tenant_id).
No duplicate tenant records are created.

### FRANCHISE MODEL
One normal tenant with many locations remains the franchise/corporate model.
No separate franchise-tenant architecture. Agency relationships are optional
parent access on top.

### LOCATION GROUPS
LocationGroup (tenant, name, type: region/district/brand/division) with
location membership and regional-manager user assignment. One simple grouping
layer; no nested organization trees. LocationAccessService now includes group
membership in accessible locations; HQ (view-all) is unchanged.

### ACCESS CONTROL
Agency owner sees all accepted managed clients; managers see assigned clients
only; analysts view only. Client users never see agency surfaces or other
clients. Every aggregate query derives authorized tenant ids from the agency
relationship + user assignment.

### COMMAND CENTER
GreplioAgencyCommandCenterService derives client summaries from canonical HQ
intelligence, portfolio runs, weekly reports, proof, risk alerts, issues, and
operations — persisted into AgencyClientSummary as a read model. Priority
classes (reputation risk > automation failure > operations attention > human
action required > setup blocked > growth opportunity > management active) are
deterministic; at most 10 attention clients; no opaque score. The page reads
persisted state only (zero provider/AI calls on render) and deep-links into
each tenant's canonical pages. Scheduled aggregation (gated) refreshes the
read model; one tenant's failure never fails the agency.

### TENANT SWITCHING
Agency staff with tenant membership use the existing Filament tenant
switcher; command-center deep links open the canonical tenant surface with
authorization enforced per tenant.

### POLICY TEMPLATES
ManagementTemplate (agency/tenant scope, autonomy / review_growth /
operations / reporting / branding, versioned JSON settings). Apply is a
snapshot: preview shows scope, changes, unchanged keys, and blocked targets;
explicit client overrides remain authoritative. Provider credentials and
location-specific identities are rejected. External autonomy (auto-publish /
auto-send) requires explicit confirmation. No provider writes from template
application.

### TEMPLATE SAFETY
Autonomy templates write tenant GreplioAutonomyPolicies via the canonical
policy service; review-growth templates update sending defaults (never
webhook/SMTP credentials); operations templates set the tenant owner fallback;
reporting templates store report profile/approval/recipients on the
relationship; branding templates update agency report branding.

### BRANDING / WHITE LABEL
Agency display name, logo path, report header/footer, contact email, and
accent color render on agency surfaces and client report previews; default
Greplio branding is the fallback. White-label never hides provider consent or
legal identity.

### CUSTOM DOMAIN STATUS
DEFERRED. No existing custom-domain/tenant-routing infrastructure; DNS,
certificate, and tenant routing work are out of scope for V1.

### WEEKLY REPORTING
Reuses the canonical weekly executive report builder (now period-aware:
week default, month supported) with branded previews per client. Previews
only in V1 — REAL_REPORT_EMAIL_SENDS 0. No causal language, no fake ROI.

### MONTHLY REPORTING
Monthly previews use the same canonical 30-day HQ facts and WeeklyReport
period_type = month.

### PROOF OF VALUE
Agency aggregate: clients managed, locations managed, actions prepared,
auto-executed, verified, outcomes observed, clients needing attention,
reports generated — factual sums over client summaries, no ROI, no fake
benchmark. Client proof stays tenant-isolated; cross-client benchmarking is
off by default.

### BILLING BOUNDARY
Lemon Squeezy subscriptions remain per tenant and untouched.
AGENCY_CONSOLIDATED_BILLING: DEFERRED.

### SECURITY
Agency audit events (linked, unlinked, template applied, branding changed,
report generated) live in a separate agency audit context; tenant Trust
Records receive only tenant-relevant events. URL/agency/client/template/
report id swapping is rejected by relationship-scoped authorization; tests
cover all swapping vectors. No secrets or PII in audit metadata.

### REAL DEV PILOT
One real DEV agency ("Greplio DEV Agency") owned by the reference operator
links the reference tenant (5 locations). Real command center: priority
reputation_risk (open review risk alerts), NBA "A review needs your decision",
last cycle completed, proof 5 locations / 8 actions prepared / 2 verified.
Weekly + monthly branded previews generated (no sends). Fixture clients used
only in automated scale tests.

### 30-DAY AGENCY TEST
Client portfolio cycles keep running YES · client autonomy policies keep
working YES · client operations keep working YES · client reports keep
generating YES · client failures isolated YES · command center shows current
exceptions on return YES · client tenants isolated YES · reports client-scoped
YES · templates avoid overriding client customization YES.

### FRANCHISE TEST
100-location single tenant: group locations YES · delegate regional access YES
· apply safe portfolio templates YES · keep location overrides YES · HQ
intelligence YES · operations exceptions YES · competitive growth YES ·
branded executive reports YES.

### COMMERCIAL TEST
Manage 20+ independent clients from one command center YES · restrict
individual managers to assigned clients YES · clients retain independent
data/access/config YES · standardize safe management defaults with templates
YES · generate client-ready branded reports YES · see which clients need
attention without opening every tenant YES · client can remove agency access
without losing business data YES.

## STEP 17A (implemented on this branch) — Business Outcome Intelligence + Management Learning V1

### PRODUCT GOAL
Turn months of operating data into longitudinal facts: which locations
improve/deteriorate, which issues stay resolved or return, which completed
actions are followed by better signals, which locations follow through, and
which management patterns HQ should investigate. Association is never
causation; no fake ROI, no magic improvement score, no AI deciding whether an
action worked, no cross-client benchmarking of unrelated businesses.

### HISTORICAL DATA AUDIT
Existing stores: business_issues (durable per-issue lineage with resolved_at +
outcome fields), reputation_tasks (action history: completed_at, due_at,
reopened_at, escalation), review_request_campaigns/recipients (sends, clicks),
reviews + review_analysis_results (reviewed_at, complaint categories), posts
(published_at, provider_confirmed_at), visibility snapshots (searched_at,
position, origin), trust records (lifecycle events incl. issue reopened/
resolved), portfolio runs, weekly reports, profile snapshots, location groups.
Reopen lineage is reconstructible via trust REOPENED events + issue metadata
(previous_resolved_at). No daily/periodic outcome snapshot existed — Step 17A
adds the smallest append-only periodic read model (metrics only).

### OUTCOME INTELLIGENCE
GreplioOutcomeIntelligenceService — deterministic longitudinal read model.
Consumes persisted canonical data only; no providers on render, no AI
classification, no BusinessIssue/NBA mutation, no causation claims.

### TIME WINDOWS
30 / 90 / 180 days / all available history; default 90d. Like-for-like
30-day windows; incomplete windows are AWAITING/INSUFFICIENT_DATA. A prior
baseline period is required before any improvement/worsening claim.

### SUSTAINED STATES
IMPROVING / SUSTAINED_IMPROVEMENT / NO_MEASURABLE_CHANGE / WORSENING /
SUSTAINED_WORSENING / RECOVERED / RELAPSED / INSUFFICIENT_DATA. Sustained
requires the same direction across two comparable transitions (three windows);
a single better observation is never sustained.

### ISSUE STABILITY / RELAPSE
Per resolved issue: resolved_at, evidence before, post-resolution windows,
days without recurrence, reopen count, current state. Classes:
RESOLVED_AND_STABLE, RESOLVED_THEN_REOPENED, TEMPORARY_IMPROVEMENT,
NEVER_IMPROVED. Same durable issue lineage is preserved across reopen.
Task completion never equals resolution.

### ACTION ASSOCIATION
For each completed action with a linked issue and sufficient post window:
baseline 30d vs post 30d vs second post 30d; outcome state; association
strength (INSUFFICIENT_DATA / TEMPORAL_ASSOCIATION /
SUSTAINED_TEMPORAL_ASSOCIATION); causality always NOT_CLAIMED.

### ASSOCIATION BOUNDARY
Language is strictly observational: "followed by", "observed after",
"associated with". Causal wording (caused/resulted in/drove/generated/fixed/
solved/because of) is rejected in AI output; deterministic facts are the
authority.

### ACTION TYPE LEARNING
Per action type: actions completed, with sufficient outcome data, followed by
improving / no change / worsening. Sample threshold = 5 comparable completed
actions; below threshold counts only, never rates. "Observed in 6 of 9
comparable cases" style only.

### OPERATIONS FOLLOW-THROUGH
Per location: assigned, completed, completed on time, overdue, escalated,
monitoring, average completion days, follow-through state
(CONSISTENT / MIXED / NEEDS_ATTENTION / INSUFFICIENT_DATA). Explicitly not a
staff quality judgment.

### REVIEW GROWTH LONGITUDINAL
30-day velocity windows per location plus campaign temporal associations
(baseline vs post windows from the canonical campaign outcome service).
Sustained review growth states; no attribution of reviews to campaigns.

### VISIBILITY LONGITUDINAL
Like-for-like per (term, origin): latest, 30d prior, 90d prior, best/worst,
top-3/top-10 and found/not-found transitions. Near and market kept separate;
insufficient history is explicit.

### COMPETITIVE LONGITUDINAL
Competitive V2 historical evidence feeds the same visibility positions and
market-gap movement; no ranking-cause claims.

### COMPARABILITY
Same location group => COMPARABLE; otherwise same tenant only =>
PARTIALLY_COMPARABLE. Unrelated markets are never compared on raw positions.

### FRANCHISE LEARNING
Location groups (Step 16A) provide the peer basis for comparable-location
outlier detection; group benchmarks never mix unrelated markets.

### AGENCY BOUNDARY
Client outcome maturity is surfaced per client; no cross-client learning or
benchmarking in V1.

### MANAGEMENT LEARNING
GreplioManagementLearningService derives bounded patterns:
REPEATED_SUCCESSFUL_ASSOCIATION, REPEATED_NO_CHANGE, RELAPSE_PATTERN,
EXECUTION_BOTTLENECK, PERSISTENT_ISSUE, REPEATED_ACTION_NO_CLEAR_IMPROVEMENT,
COMPARABLE_LOCATION_OUTLIER, INSUFFICIENT_DATA. Every finding carries pattern
type, scope, locations, signal, sample size, time period, facts, association,
limitation, and actionability (routed to existing managers; never a new
execution engine). Deterministic only; AI never selects patterns.

### HQ
HQ Intelligence gains an OUTCOMES & LEARNING section: resolved-stable,
reopened, actions with outcome data, persistent issues, execution
bottlenecks, management patterns (bounded), data maturity. Growth & Issues
gains a bounded outcome-history section per location/issue.

### MONTHLY REPORT
The canonical monthly executive report includes a BUSINESS OUTCOMES section
from outcome intelligence; weekly stays operational (outcome developments
only when meaningful).

### PROOF
GreplioProofOfValueService adds longitudinal facts: issues resolved stable,
reopened, actions with outcome data, sustained improvements/worsening,
persistent issues, no outcome-causation claim.

### TRUST
Only material transitions enter Trust Record (sustained_improvement_observed,
issue_relapsed), recorded once per issue/state — no analytics spam.

### AI ROLE
Optional short executive interpretation via GreplioAiRouter (manager_reasoning),
gated off by default; deterministic facts remain authority; unchanged
fingerprint => 0 calls; causal wording rejected.

### DATA MATURITY
EARLY / DEVELOPING / SUFFICIENT / RICH_HISTORY based on completed observation
periods, completed actions, history duration, and signal coverage — a named
band, never a score.

### REAL DEV AUDIT
Reference tenant: reviews since 2022-01-14 (228 reviews as of 2026-09-02),
Greplio management history since 2026-06-21 (tasks/trust/reports; issues
observed 2026-08-31), 0 completed actions, 0 resolved/reopened issues,
2 completed campaigns with sent_count > 0 (loc 12; 1 timestamped send,
0 clicks), 1 published + verified Google post (loc 30, 2026-08-27), 22
visibility snapshots (0 like-for-like rows have a 30d prior yet), 132 periodic
outcome snapshots persisted across 2 idempotent refresh runs, follow-through
INSUFFICIENT_DATA per location (0 completed / 0 overdue — no invented
bottlenecks). Data maturity: EARLY. Learning: INSUFFICIENT_DATA (honest).

### 180-DAY TEST
Which locations improved/deteriorated YES · issues stayed resolved YES · issues
reopened YES · actions with outcome data YES · action types commonly followed
by improvement/no-change YES · execution bottlenecks YES · sustained review
growth YES · sustained visibility movement YES · limitations explained YES ·
causal overclaims avoided YES.

### 999 TEST
HQ keeps Greplio for months/years (not a dashboard) YES · learns from the
customer's own historical management activity YES · recurring operational
failure patterns YES · sustained improvements vs one-day changes YES ·
management actions commonly followed by better signals YES · evidence vs
causation YES · accumulated historical data harder to replace YES.

### STEP 17A RE-RUN VERIFICATION (2026-09-02)
Re-run of the Step 17A epic on branch `greplio/original-product-evolution`
against the previously delivered implementation. HEAD_BEFORE was the literal
current HEAD at run start
(22f43d1ab8dd0561d6f52aafaf195df512d69e77); the code delta is commit
6a7c2801 ("fix(outcomes): Step 17A re-run — visible monthly outcomes, honest
follow-through, deterministic comparability") with this documentation/handoff
commit following. Verification findings and fixes:

- Monthly executive report: the persisted `outcomes_and_learning` metrics were
  never rendered. The HQ Reports view + PDF now render a visible
  "Business Outcomes — Last 90 Days" section for month reports only (weekly
  stays operational), with resolved/stable, reopened, actions completed,
  outcome-data coverage, improving/no-change/worsening counts, persistent
  issues, data maturity, bounded "What Greplio is learning" patterns, and the
  explicit "association, never causation; no outcome score" caveat. When the
  report metrics lack the key (older rows or location-scoped regenerated
  metrics), the section is recomputed deterministically for the visible
  locations from canonical persisted state — zero provider/AI calls.
- Pre-existing report render crash fixed: Step 16A report rows store
  `recommended_actions` as structured arrays; the report partial rendered them
  with `e()` and the infolist imploded them, causing an
  `htmlspecialchars(): array given` TypeError that made every HQ Report page
  500. Structured actions now render as readable "Location — reason" lines.
  Per-location QR/review-request metrics are bound to their canonical keys
  (`qr_location_metrics`, `review_request_location_metrics`) as collections so
  fixture/metrics arrays cannot crash the table.
- HQ Intelligence "Outcomes & learning" card now states its factual basis:
  last 90 days with like-for-like 30-day observation windows.
- Agency Command Center rows (needs-attention and all-managed-clients) now
  surface per-client outcome maturity facts (data maturity, resolved/stable,
  reopened) with an explicit "No cross-client benchmark" marker from the
  persisted read model.
- `portfolioOutcomes` `actions_completed` now counts every completed task in
  scope (issue-linked and standalone); `actions_with_outcome_data` remains
  issue-linked with a complete post window only.
- Follow-through semantics refined: a location with no completed work and no
  overdue work is INSUFFICIENT_DATA (nothing to follow through on yet), never
  NEEDS_ATTENTION; NEEDS_ATTENTION still applies when overdue work exists.
  This removed invented "execution bottlenecks" for the reference tenant's
  five locations (all 0 completed / 0 overdue).
- `comparableLocations` pair output is deterministically ordered
  (location_a, location_b), fixing flaky pair selection in reads/tests.
- Real reference-tenant audit refreshed (2026-09-02): 228 reviews since
  2022-01-14; Greplio management history since 2026-06-21 (tasks/trust/
  reports); issues observed 2026-08-31..09-02; 0 completed actions,
  0 resolved issues, 0 reopened; 2 completed campaigns with sent_count > 0
  (loc 12; 1 timestamped recipient send, 0 clicks); 1 published + verified
  Google post (2026-08-27, loc 30); 22 visibility snapshots across 13
  like-for-like term/origin keys (all INSUFFICIENT_DATA — no 30d prior yet);
  132 periodic outcome snapshots (2 idempotent refresh runs); data maturity
  EARLY; management learning INSUFFICIENT_DATA (honest, no forced insight).
  Monthly report preview refreshed at weekly-reports/106 with the outcome
  section.
- Tests: GreplioOutcomeIntelligenceStep17ATest 31 tests / 133 assertions;
  regression gates (standalone runs) passed for Step 16A agency/franchise,
  Step 13A portfolio autopilot, Step 11A operations, Step 7A HQ, report
  location scope, weekly report service/delivery, plus the Step 17A suite.
  Combined-process Carbon `setTestNow` pollution (known baseline) reproduces
  without Step 17A and is excluded from gate evidence.

## STEP 18A (implemented on this branch) — Commercial Packaging + Entitlements + Self-Service Agency Provisioning V1

### COMMERCIAL GOAL
Turn the existing Greplio product into sellable packages without rewriting
billing: customer chooses a product -> subscription/entitlements -> tenant ->
capabilities unlocked -> limits enforced -> locations/clients provisioned ->
setup & go-live -> usage visible -> upgrade through the existing Lemon Squeezy
flow -> entitlement state updates safely. Agencies can self-provision client
management. No fake revenue, no invented payment events, no destructive
downgrade.

### CURRENT BILLING AUDIT
SaaSykit multi-tenant billing is unchanged. Provider: Lemon Squeezy. Greplio
catalog: three configured products/plans
(greplio-starter 5 locations, greplio-growth 15, greplio-scale 30), each with
one monthly flat-rate plan, prices defined in the existing SaaSykit catalog
(not modified). Subscriptions are per tenant (tenant_id + user_id), canonical
statuses via SubscriptionStatus (new/pending/active/inactive/canceled/paused/
past_due/pending_user_verification); active means status active AND
ends_at > now (or trial_ends_at > now). Trial is represented by
trial_ends_at on an active subscription. Checkout routes/change-plan routes
are SaaSykit/Lemon Squeezy; no second checkout was added.

### LEMON SQUEEZY BOUNDARY
Lemon Squeezy remains the billing authority. Webhooks (subscription_created/
updated/cancelled/expired/paused/resumed, payment events) update the canonical
Subscription row through SubscriptionService and now additionally sync a
deduplicated plan-entitlements-changed Trust event (fingerprint keyed by plan,
status, cancel-at-period-end, ends_at). Repeated delivery of the same state is
idempotent. No Stripe/Paddle/usage-invoicing work was introduced; provider
code under app/Services/PaymentProviders is upstream SaaSykit and untouched.

### PRODUCT PACKAGE MODEL
Capability bundles are configuration-driven (config/greplio-entitlements.php)
and keyed by the canonical product slug, not by marketing-name comparisons in
controllers. The architecture supports CORE (single location), GROWTH
(multi-location), MULTI_LOCATION/SCALE, and AGENCY packages conceptually;
final pricing and Lemon Squeezy variant ids stay in the SaaSykit catalog.

### CAPABILITY CATALOG
Bounded GreplioCapability catalog: core_reviews, review_reply_ai,
profile_health, google_posts, review_growth, customer_data_ingestion,
operations_manager, local_visibility, competitive_growth,
multi_source_reputation, portfolio_autopilot, autonomy, hq_intelligence,
outcome_intelligence, location_groups, monthly_reports,
agency_command_center, white_label_reports. Internal services are not exposed
as commercial features.

### ENTITLEMENT SERVICE
GreplioEntitlementService resolves subscription -> product slug -> capability
bundle and capacity limits deterministically (no AI, no providers, no
mutation). Answers canUse(feature), max_locations, agency client/staff
capacity, and a full resolution contract (deployment gate AND plan entitlement
AND capacity AND customer policy AND domain readiness with an explicit
reason). Pre-subscription tenants keep legacy behavior until a Greplio
subscription is resolved (plan_resolved=false -> enforcement=legacy_unresolved;
locations already governed by the existing location billing default of 0).
null = unlimited (no magic numbers). DEV unlock (GREPLIO_COMMERCIAL_UNLOCK_ALL,
false by default, true in this DEV .env) is a documented override, never an
APP_ENV check.

### COMMERCIAL READINESS SERVICE
GreplioCommercialReadinessService reports subscription_valid, plan_resolved,
entitlements_resolved, capacity_state, over_capacity, billing_action_required,
agency capacity, trial state, and capabilityState (included /
upgrade_required / deployment_disabled) from persisted subscription state
only — no provider calls on render.

### LIMITS
Location capacity (5/15/30, unlimited via enterprise metadata) is enforced at
manual add (CreateLocation + LocationOnboardingService), and bulk import now
previews exact capacity outcomes (valid vs plan_capacity_exceeded) before
commit. Agency client capacity defaults to 100 (config) and can be lowered
per agency metadata; staff capacity is optional/null (not enforced unless
configured — no arbitrary limit). Local visibility effective tracked-query cap
= min(plan cap, system safety cap 5).

### DOWNGRADE / OVER-CAPACITY
Non-destructive by design: existing locations, reviews, issues, tasks,
reports, snapshots, trust and customer data are never deleted or deactivated
on downgrade. Over-capacity is an explicit state (over_capacity_locations /
over_capacity_clients), new additions/links are blocked with a clear upgrade
message, and historical access remains. Autonomy downgrade: stored policies
remain; GreplioAutonomyPolicyService returns BLOCKED/plan_not_entitled before
any auto-execute; manual/approval flows remain where the base plan allows.

### PREMIUM EXECUTION GATES
- Autonomy: plan gate in GreplioAutonomyPolicyService::decide (auto-execute
  only).
- Local visibility: plan gate inside LocalVisibilityScanService::scan before
  provider work; deployment/customer/domain gates remain in canonical callers.
- Portfolio autopilot: decide_review_growth, autonomy_execute and
  outcome_intelligence phases skip with reason plan_not_entitled when the
  capability is locked; the cycle still completes and other managers continue.
- NBA: candidates from non-entitled managers are filtered before ranking
  (review/operations core sources remain, so active reputation risk is never
  outranked by upsell).
- Management templates: applying an autonomy template to a tenant without
  autonomy entitlement is blocked (autonomy_upgrade_required) — no hidden
  partial apply.
- Reporting: monthly report generation is blocked when monthly_reports is not
  entitled (historical reports remain accessible); agency branding falls back
  to Greplio/default branding when white-label is not entitled without
  corrupting stored report records.

### AGENCY SELF-SERVICE
Existing Greplio DEV Agency (id 1) is reused — no duplicate agency was
created. New: AgencyProvisioningService lets an existing user create their own
agency account with the same login (owner assignment + agency_created audit),
exposed from the Plan & Usage page (DEV-unlock gated). Agency Command Center
shows plan source, client capacity/usage and over-capacity warnings; client
linking enforces capacity while preserving tenant-owner authorization. Client
tenants are provisioned through canonical tenant creation/subscription
semantics; agency consolidated billing is explicitly DEFERRED in V1 (no fake
parent-paid entitlements; client capacity/white label are configuration +
explicit metadata until an agency billing product exists).

### TRIAL / CANCELLATION
Trial = active subscription with trial_ends_at in the future (same capability
and capacity semantics as the plan). Cancellation at period end stays entitled
until ends_at (canonical status active + is_canceled_at_end_of_cycle);
expired/canceled subscriptions lose validity and entitlement re-resolves to
the legacy/safe state. No local billing statuses were invented.

### PLAN & USAGE UI
One customer-facing page (Plan & Usage, Billing navigation group): current
plan + billing status, locations used/allowed, included and upgrade-required
capabilities, upgrade deep links to the existing Lemon Squeezy checkout, and
agency provisioning when available. Setup/Go-Live bulk import preview states
capacity up front. No generic 403 messaging is emitted by these surfaces.

### REAL DEV AUDIT (2026-09-02)
Reference tenant 49d2c5a6-157a-406a-a547-84cc376fd2c8: subscription ACTIVE
on greplio-starter-monthly (Greplio Starter, Lemon Squeezy), ends 2026-09-16,
no trial, 5/5 locations (at capacity, can_add=false, not over), 16/16
capabilities effective under the documented DEV unlock. Greplio DEV Agency
(id 1): source agency_config_or_metadata, clients 1/100, staff capacity not
configured, white-label and monthly reports entitled under DEV defaults.

### TESTS
GreplioCommercialEntitlementStep18ATest: 22 tests / 95 assertions covering
plan resolution, unknown-plan safety, booleans, finite/unlimited limits,
deployment/customer/domain layers, active/trial/grace/expired, webhook
idempotent sync, no checkout-return dependency, location capacity + bulk
import preview, downgrade over-capacity non-destruction, agency capacity and
downgrade, self-service agency creation, autonomy downgrade, visibility
effective caps, feature matrix, portfolio skip, NBA filtering, template
blocking, white-label fallback, commercial readiness, tenant isolation and
bounded 100-tenant resolution. Regression gates (standalone runs) passed:
Step 10A 54/147, Step 12A 24/79, Step 16A 31/102, Step 13A+17A 49/193,
Local Visibility 3 files 66/261, NBA Step 5A/5B 41/131, location billing/
entitlement/onboarding 20/54 + billing-readiness 12/43 standalone (the two
combined-process failures are the documented cross-file pollution class).

### 20-LOCATION / AGENCY / 999 TESTS
20-location buyer: correct plan YES · import 20 YES (capacity preview) · see
limits YES · included managers YES · locked features visible YES · upgrade
through existing billing YES · data kept on downgrade YES · no manual
engineering YES. Agency operator: create account YES · see capacity YES ·
link within capacity YES · clean block at limit YES · invite staff YES ·
apply template YES (blocked when target lacks autonomy) · branding when
entitled YES · start client go-live YES (existing Setup flows) · billing
through existing flow YES · without engineering YES (DEV unlock for pilot).
999 test: packaged higher-tier SaaS YES · capabilities sellable without code
changes per package YES · capacity enforced safely YES · agency self-service
YES · non-destructive downgrade YES · autonomy stops immediately on plan
loss YES · understandable unavailability YES · Lemon Squeezy remains billing
authority YES.

## STEP 19A (implemented on this branch) — Full Customer-Facing Product Regression V1

### REGRESSION_SCOPE
Full customer-facing sweep of the reference tenant
(49d2c5a6-157a-406a-a547-84cc376fd2c8) on dev.greplio.com: baseline workspace/
log/queue audit, canonical route inventory, page-by-page HTTP render sweep of
every navigation page plus post-epic pages and the Agency Command Center,
tenant/location scoping checks, log-window verification after fixes, and
focused regression tests. No product redesign, no frozen-manager reopening, no
SaaSykit billing rewrite.

### PAGE_INVENTORY
35 dashboard routes + Agency Command Center were exercised through the real
DEV URL with an authenticated reference operator (admin of the reference
tenant): dashboard, overview, HQ intelligence, trust & activity, HQ reports
list + monthly report detail, greplio alerts, google profile health, customer
data sources, ideas & sources, suggestions, google posts, reviews, reportable
reviews, risk alerts, location groups, local visibility, staff tasks, staff
schedules, notifications, users, invitations, brand voice, notification
preferences, advanced monitoring, plan & usage, orders, subscriptions,
transactions, setup greplio, documentation, growth & issues, autonomy
settings, setup & go-live, locations, and agency command center. Greplio
Alerts canonical route is /dashboard/{tenant}/greplio-alerts (the duplicated
segment in the prompt was a paste artifact; the badge number 422 is a count,
not an HTTP status).

### RUNTIME_LOG_AUDIT
Baseline laravel.log contained 92 recent ERROR/CRITICAL lines, mostly known
historical signatures (PlanAndUsage navigation type error, duplicate import
name, ambiguous `id` from the Location Groups members query, undefined
Filename `Filament\\Tables\\Actions\\Action` on Customer Data Sources, and
debugging artifacts from earlier steps). Serve-error log was empty; nginx
errors were not separately retained (DEV serves via nginx -> artisan serve);
HORIZON/systemd logs showed no worker crashes in the window.

### QUEUE_AUDIT
60 failed_jobs rows exist (baseline, historical since June). Recent rows are
background GenerateLocationSeoSuggestionsJob timeouts (seo queue, 2026-08-31)
and older ReconcileSocialWorkspaceJob Bundle 404s — background/provider
artifacts, not customer-page bugs; not retried blindly. FAILED_JOB_COUNT did
not change during the regression.

### NAVIGATION_AUDIT
All supplied navigation links resolve; no dead menu items or duplicates
found. Badges (Alerts 422, Greplio Notifications 2115) are canonical
open/unread counts, not HTTP codes or totals; no mismatch reproduced. The
"Growth Assets" group heading is empty-but-intentional legacy grouping; not
removed. Active hidden customer routes that exist outside the sidebar:
growth-and-issues, autonomy-settings, setup-go-live, plan-and-usage, agency
command center — all render correctly.

### BUGS_FOUND / FIXED
B1: Customer Data Sources (customer-data-connections) returned HTTP 500 —
`Filament\\Tables\\Actions\\Action` imported from a namespace that does not
exist in Filament v5 (class not found at table configuration). Fix: import
`Filament\\Actions\\Action`; replaced invalid `Heroicon::OutlinedBan` with
`Heroicon::OutlinedStopCircle`. Regression test added.
B2: Location Groups returned HTTP 500 — `$tenant->users()->get(['id',...])`
is ambiguous because the tenant pivot also has `id`. Fix: qualified
`users.id as id` / order by `users.name`. Regression test added.
Historical errors not reproducible after the fixes: PlanAndUsage
navigationGroup property type, duplicate import name, and the ambiguous-id
query are all resolved; no new occurrences in the final window.

### SECURITY / TENANT SCOPE
All resources remained tenant-scoped in the sweep; existing cross-tenant and
location-restricted-user regression suites passed (see REGRESSION_TESTS). No
new cross-tenant path or data leak introduced.

### FINAL_PAGE_MATRIX
Final sweep: all 36 rows HTTP 200 with no error markers (page matrix in the
Step 19A review artifact). SaaSykit-owned pages (orders, subscriptions,
transactions, plan & usage) render correctly and were not modified.

### FINAL_LOG_WINDOW
Post-fix window (after the last reproduced error): 0 Laravel ERROR/CRITICAL,
0 PHP runtime errors, 0 new failed jobs, no 4xx/5xx from the sweep.

### REGRESSION_TESTS
GreplioCustomerPageRegressionStep19ATest: 3 tests / 11 assertions covering the
two reproduced page bugs and Plan & Usage render through real Filament route
paths. Full frozen-area suites (Step 18A/17A/16A/13A+17A/12A/10A, Local
Visibility, NBA, billing/location) were re-run green in Step 18A; no code
change here touches those areas beyond the two page fixes.

### SAASYKIT_BILLING_BOUNDARY
No checkout/subscription/webhook/order/transaction/billing-portal change.
Orders, Subscriptions, Transactions and Plan & Usage were tested and left
untouched.

### KNOWN_EXTERNAL_BLOCKERS
Background AI/SEO job timeouts (seo queue) and older Bundle.social 404s are
historical/external; they do not affect customer page rendering.

### FINAL_PRODUCT_STATUS
PASS — all customer-facing pages render, reproduced current errors fixed and
covered by tests, final log window clean.

### STEP 19A RE-RUN (2026-09-02)
Re-run of the full customer-facing sweep against the completed Step 19A
handoff. One additional current bug was reproduced in the re-run: Setup &
Go-Live used the same unqualified tenant-users query pattern
(`$tenant->users()->orderBy('name')->get(['id', ...])`) that the original
sweep fixed on Location Groups, throwing `SQLSTATE 1052 Column 'id'
ambiguous` in the Livewire data request (the plain GET shell returned 200).
Fix: qualified `users.id as id` and `orderBy('users.name')`, covered by
`GreplioCustomerPageRegressionStep19ATest` (4 tests / 14 assertions). Final
re-run sweep: 36/36 routes HTTP 200, zero new log errors.

## STEP 19B (implemented on this branch) — Customer-Facing UI/UX Consistency V1

### UX GOAL
One coherent professional SaaS feel without a redesign: consistent page
headers, cards, tables, forms, badges, buttons, empty states, plain-language
customer copy, and responsive behavior. Product semantics, manager logic,
Reviews (table + slide-over), the mature Google Posts workflow, and SaaSykit
billing remain untouched.

### CURRENT DESIGN AUDIT
Greplio uses the Filament v5 dashboard panel with the project Tailwind/Filament
theme; most customer pages already follow Filament-native headers, cards and
tables (reuse-first). No second CSS framework exists. Audited duplication:
custom card/table markup is consistent across HQ/Growth/Outcome/agency blades;
no custom CSS pile exists. Main inconsistencies were wording-level
(internal source/status keys shown to customers) and one runtime asset issue
that made browser pages load loopback Vite URLs.

### PAGE_CHANGES
P0: public/hot pointed remote browsers at http://127.0.0.1:5173 Vite assets,
which browsers blocked (CORS/loopback) — pages rendered unstyled with console
errors. Fixed with the canonical greplio:fix-dev-assets (public/hot removed;
built manifest served); final browser console errors 0.
P2: Plan & Usage now shows plain-language entitlement/trial copy instead of
raw keys (`Your subscription` / `None yet` / `Trial active` / `Not on trial`);
Agency Command Center shows `Configured capacity — no separate agency billing
plan yet` instead of `agency_config_or_metadata`. AI terminology audit kept
the repository's established "A.I." convention (frozen Review Manager labels
and tests use it) — no rename.
Deferred P3 cosmetics (not blocking): further per-page typography/spacing
polish across the 36-page surface.

### FUNCTIONAL REGRESSION
GreplioCustomerPageRegressionStep19ATest 4 tests / 14 assertions PASS after
the copy changes; page renders verified 200; 0 provider/AI calls on render.

## STEP 20A.4 (implemented on this branch) — Multi-Channel Orchestration + Notification Center V1

Final orchestration layer over 20A.1/20A.2/20A.3: GreplioNotificationPolicyService
defines the canonical event matrix (email ON by default for reputation risk,
human approval, operations, reports, connection/setup, system; web push
activated only after explicit browser opt-in; SMS OFF unless explicitly
enabled), quiet hours (22:00-08:00 user/tenant timezone, critical bypass, SMS
most conservative), and core dispatch enforces per-channel preference,
channel-specific dedupe, and SMS quiet-hour gating. Tests cover matrix
defaults, quiet hours, email+push only, all-disabled, per-channel dedupe and
legitimate recurrence. Step 20A overall: COMPLETE (email + native web push +
client-owned Twilio team SMS through one notification core; Review Request
consent domain untouched).

## STEP 20A MOBILE WEB PUSH ADDITION (implemented on this branch)

Mobile Web Push is first-class using the same Step 20A.2 standards
architecture (one /greplio-sw.js service worker, one VAPID backend, one
preference model). GreplioWebPushPlatformService exposes deterministic
platform states (desktop/android supported, iOS home-screen required vs
eligible standalone, permission/subscribed/unsupported); /web-push/state
returns platform_state + ios guidance flag from browser-provided headers.
public/manifest.webmanifest adds a minimal standards-compliant web manifest
(no tenant hard-code, no offline caching, normal auth start_url). No native
apps, no OneSignal/Firebase, no platform-specific service workers, no paid
push vendor. Real mobile device pilots were not possible in this environment;
fixture tests cover platform states, 3-device logical delivery semantics,
single-device revocation, manifest validity, and single-service-worker rule.

## STEP 20A — MULTI-CHANNEL CLIENT/TEAM NOTIFICATIONS V1 — COMPLETE (FINAL)

Final acceptance completed: Notification Preferences now renders a customer
NotificationCenterGuide widget with real platform state (desktop/Android
enable flow, iOS Home Screen guidance with steps, blocked/unsupported wording,
device count) driven by /web-push/state; no internal state keys shown; SMS
copy stays user-phone + business-Twilio availability. Final acceptance tests
run exact 20-client isolation, 100-location/500-user fixture, and 30-day
persistent-condition dedupe with legitimate recurrence. Review Request
compliance suite passes. VAPID remains unconfigured in DEV (deployment secret
only, not an architecture gap); no real mobile devices available, so real
Android/iOS receipt is NOT_VERIFIED_TOOLING_UNAVAILABLE.

## STEP 20B (implemented on this branch) — Self-Hosted ntfy Mobile App Notifications V1

### PRODUCT GOAL
A Greplio team member can install the ntfy mobile app, connect it to
Greplio's self-hosted ntfy server, receive important Greplio notifications on
Android/iPhone, and manage the channel from the existing Notification
Preferences page. Clients do not buy ntfy subscriptions, operate servers,
configure providers, or enter per-employee credentials. Greplio operates ONE
shared self-hosted ntfy server; every user gets a private authenticated topic.
This is an optional channel added to the frozen Step 20A architecture; email,
native Web Push and client-owned Twilio SMS are unchanged.

### NTFY VERSION
Pinned ntfy server v2.28.0 (latest stable at implementation time). No floating
"latest" image/tag; public ntfy.sh is never used as Greplio's message server.

### SELF-HOST ARCHITECTURE
One Greplio-operated ntfy service supports many Greplio users and many
independent clients. No per-tenant/per-client/per-location ntfy servers, and
no ntfy credentials attached to Tenant/Client/Location records.

### SERVER DEPLOYMENT
systemd unit `greplio-ntfy.service` matching existing DEV conventions
(systemd + nginx + loopback apps). Binary: `/usr/local/bin/ntfy` (v2.28.0).
Config: `/etc/ntfy/server.yml` (repo copy under `infrastructure/ntfy/`).
Data: `/var/lib/ntfy/` (auth/user.db, cache.db). Logs:
`/var/log/greplio/ntfy.log`. Local bind: `127.0.0.1:2586`. External DNS
`ntfy.dev.greplio.com` + TLS were NOT provisioned in this run, so the public
DEV hostname is DEPLOYMENT-BLOCKED/controlled-localhost; `behind-proxy: true`
and the HTTPS base URL are prepared for a future public proxy.

### HTTPS
External mobile access must use HTTPS. No credentials over HTTP and no
production self-signed certificates. Current DEV testing is loopback-only and
does not expose credentials over the public Internet.

### AUTH
ntfy auth enabled with SQLite `auth-file`; users managed through supported
`ntfy user` CLI commands only (never direct SQLite mutation). Web UI disabled
(`web-root: disable`), `enable-login`/`enable-signup` false.

### ACL
`auth-default-access: deny-all` (anonymous read and publish denied). ACLs are
granted through the supported `ntfy access` CLI:
- Subscriber (one per Greplio user): `read-only` to their own opaque topic.
- Publisher `greplio-publisher`: `write-only` on the `greplio-*` namespace,
  so the server-side publisher can write Greplio topics but never read them.
Verified live: subscriber publish -> 403; cross-user topic read -> 403;
publisher read -> 403; anonymous read/publish -> 403.

### PUBLISHER
Dedicated `greplio-notification-publisher` concept (username
`greplio-publisher`, non-admin). Publisher credential is an access token kept
only in environment configuration (`GREPLIO_NTFY_PUBLISHER_TOKEN`), never in
the database, queue payloads, browser, logs or review artifacts.

### USER TOPICS
ONE private topic per Greplio user: `greplio-<32 random hex>` (cryptographic
opaque value). Topics contain no client name, location, user id, email or
phone. One setup serves a user across multiple clients, locations and agency
assignments; Greplio authorization is re-checked before every publish.

### SUBSCRIBER CREDENTIALS
Mobile apps (Android/iOS) authenticate per server with username + password,
so V1 uses an opaque ntfy identity per Greplio user (`g-<24 random hex>`)
with a strong random password shown ONCE at setup/reset and never stored by
Greplio (no credential column; only a credential_reference label). Rotation =
"Reset mobile connection", which changes the ntfy password; existing devices
must reconnect. Per-device credentials are not offered because the official
Android/iOS apps store one credential per server, not per device; Greplio
never claims per-device revocation.

### PAIRING
Notification Preferences shows a customer-facing "Mobile app notifications"
section (secondary "through the ntfy app"). Flow: Install ntfy -> add
Greplio server/topic -> sign in with one-time username/password -> send test.
No developer jargon (ACL/pub-sub/topic hash/bearer) in primary instructions.
Deep links and QR pairing are not used in V1; copy/paste setup is safer and
supported by both platforms.

### ANDROID
Official ntfy Android app (Google Play and F-Droid, plus GitHub APKs). The
Google Play flavor may use Firebase Cloud Messaging infrastructure for push
delivery; the F-Droid flavor does not use Firebase and provides a direct
self-hosted path. Greplio does not claim "no Google infrastructure" for every
Android installation.

### ANDROID F-DROID
F-Droid build = direct self-host/no-Firebase path with always-instant
delivery. Truthful documentation only; no fabricated device claims.

### IOS
Official ntfy iOS app. Self-hosted iOS instant notifications require an
upstream poll_request path (`upstream-base-url`, normally `https://ntfy.sh`)
that wakes the device through APNs; without it iOS delivery can be delayed.
In this DEV run `upstream-base-url` is empty, so no metadata leaves Greplio.
Physical iPhone receipt was NOT verified (no device/tooling).

### IOS UPSTREAM
If enabled later, `upstream-base-url: https://ntfy.sh` sends ONLY a
poll_request containing the SHA256 of the topic URL as upstream topic, the
message ID (`X-Poll-ID`) and the literal body "New message"; the actual
message content is fetched by the iOS app directly from Greplio's server.
Message bodies remain minimal and privacy-safe regardless.

### PRIVACY
Notifications are privacy-safe for lock screens (same standard as Step 20A
Web Push): short title/message, no full review text, no customer PII, no
attachments. Message cache is bounded (12h). No attachment uploads in V1.

### MESSAGE RETENTION
`cache-duration: 12h` (ntfy official default, bounded); messages pruned after
that window. Greplio stores no message history in the ntfy mapping table;
`AlertNotificationDelivery` remains delivery history.

### NOTIFICATION CORE INTEGRATION
GreplioNotificationEvent -> recipient resolver -> tenant/location
authorization -> preference -> timing -> dedupe -> queued
`GreplioNtfyNotificationJob` -> self-hosted ntfy. No new alert engine, no new
event matrix. Job carries only the delivery id; authorization, preference and
active connection are re-checked at execution.

### PREFERENCES
Channel key `ntfy`; customer label "Mobile App". Default OFF until the user
explicitly sets up/activates. Setup enables user-level defaults for
reputation risks, approvals, operations and account/setup; reports and
system/account stay off and can be toggled per category. Email, Browser Push
and SMS preferences are never changed by ntfy setup.

### DELIVERY HISTORY
`/alert-notification-deliveries` channel filter/label uses customer-safe
"Mobile App". No ntfy topic, username, subscriber password, publisher token
or raw HTTP response is stored in delivery rows.

### QUIET HOURS
ntfy deliveries obey the Step 20A quiet-hours policy (22:00-08:00 tenant/user
timezone) with the canonical critical-severity bypass; no separate ntfy quiet
hours logic.

### DEDUPE
Same Step 20A dedupe (event + recipient + channel `ntfy`). Persistent
conditions produce one logical push; legitimate recurrence still delivers.

### USER REVOCATION
User deletion revokes the ntfy identity and deactivates the mapping. Client
removal never destroys the user topic while other memberships remain;
authorization blocks events before publish. Disconnect revokes the ntfy user
and stops future sends; delivery history is retained.

### AGENCY / MULTI-CLIENT USERS
One mobile setup per user across Client A + Client B; removing Client A
stops A events while B continues, with no re-pairing.

### FAILURE ISOLATION
ntfy outage/ACL failure never blocks email, native Web Push, client Twilio
SMS, in-app alerts or portfolio work. Transient ntfy failures get bounded
retries; permanent ACL/config failures stop without endless retries and never
duplicate the logical delivery row.

### REAL DEV PILOT
Reference operator (tenant 49d2c5a6-.../user id 4) was connected through the
real browser Notification Preferences flow. Server acceptance 200; subscriber
API receipt contained the safe test message and click URL; subscriber publish
403; cross-user read 403; ntfy service restart preserved auth/ACL. Physical
Android/iOS receipt NOT_VERIFIED (no device available).

### SECURITY
No subscriber/publisher credentials stored or logged; topic names opaque and
PII-free; queue payloads identifiers-only; secret scan and PII review clean;
secret leak count 0.

### SCALE
Automated fixtures prove 20-client isolation (0 cross-tenant leaks) and
100-location/500-user bounded recipient resolution with one user topic and no
client-topic fanout.

### REGRESSION
Step 20A.1-20A.4, mobile Web Push, Review Request compliance, agency
authorization and SaaSykit billing suites remain green; email/native Web
Push/Twilio/Review Request messaging unchanged.

## STEP 20C (implemented on this branch) — Contextual AI Images + Business / Location Media Library V1

### PRODUCT GOAL
Post images that are relevant to the post, the industry and the business,
subtly relevant to location mood, and never fabricated business reality.
AI may create topic/industry/business-mood/location-mood visuals (levels
1-3); level 4 (actual premises, staff, products, results) comes only from
customer-approved real media.

### CURRENT IMAGE AUDIT
Existing pipeline: GooglePostImageGenerator (OpenAI images API,
/v1/images/generations; canonical default model gpt-image-2) -> durable
public-disk PNG under google-posts/date/uuid; Content Manager
GoogleContentManagerImagePreparationService prepares one image per eligible
manager draft; Google Posts editor already supports upload (Spatie Media),
generate/regenerate, remove, source idea photos; post provenance in
metadata.manager.image; GooglePostImageGenerator prompt builds topic/type/city
and enforces no-text/no-fake-premises constraints. Canonical default image
model: gpt-image-2 (config `GREPLIO_GOOGLE_POST_IMAGE_MODEL` in
config/services.php). Historical gpt-image-1 images keep their provenance and
are never silently regenerated or re-labeled.

### IMAGE SOURCE PRIORITY
Explicit customer image -> approved relevant location media -> approved
shared business media -> contextual AI fallback -> no image.

### SPECIFICITY CEILING
AI levels 1-3 only; real customer-approved media may represent level 4.

### BUSINESS VISUAL PROFILE
Visual profile lives on the existing per-client BrandVoiceSetting row
(Brand Voice & Visuals page): visual style, tone, composition, people policy,
environment, color hints, avoid list, custom visual instructions, AI image
policy. No new per-client model/table.

### LOCATION VISUAL OVERRIDES
Optional Location fields: use business visual style, location mood (urban/
suburban/coastal/...), environment feel, visual notes. Inherits business
profile by default.

### MEDIA LIBRARY
Reuses existing Spatie Media Library: BrandVoiceSetting owns
business_images/business_logo; Location owns location_images. No new media
table. Custom properties store category, provenance, approved_for_posts,
uploaded_by, alt.

### BUSINESS VS LOCATION MEDIA
Business images shared across locations; location images scoped to one
location unless promoted explicitly (promotion not implemented in V1).

### MEDIA APPROVAL
Uploads through Brand Voice & Visuals / Location pages are explicit customer
uploads and stored as approved_for_posts=1. Unapproved/external/discovered
images are never auto-selected.

### PROVENANCE
CUSTOMER_UPLOAD, AI_GENERATED, LEGACY_GENERATED, EXTERNAL_SOURCE distinctions
stored; post metadata manager.image keeps source, media id, provenance,
fingerprint and status.

### UPLOAD
JPEG/PNG/WebP, max 5 MB, validated MIME + dimensions, safe UUID filenames,
no SVG, no traversal, no EXIF/PII retention.

### CROP / EDIT
Server-side GD crop creates a non-destructive post-ready derivative; original
media is preserved. Customer-facing Crop / Adjust now uses the native Filament
image editor on upload fields (Google Post photo, business images, location
images): preview, reposition, zoom, rotation, save/cancel without leaving the
post workflow. "Edit with AI" remains deferred.

### USER SELECTION
Post editor exposes Choose from my images (approved business/location),
upload, generate/regenerate, remove; explicit customer choices are persisted
and never auto-replaced by Content Manager reruns.

### AI FALLBACK / AI DISABLED
Automatic image prep selects real media first; AI fallback is max one
automatic call per eligible post; ai_image_policy no_ai/no_images leaves the
draft valid with no image; no image is always a valid outcome.

### CONTEXT SERVICE
GoogleContentManagerVisualServices builds structured bounded context
(subject/style/mood/people/forbidden/specificity), a deterministic prompt
direction and an image-context fingerprint (text hash + profile + vertical +
location mood + settings; no irrelevant timestamps).

### VERTICAL IMAGE POLICY
Deterministic grouped registry: dental, restaurant, hospitality, real estate,
automotive, general; unknown verticals use general safe policy.

### DENTAL POLICY
Natural smiles/lifestyle/wellness; no fake clinic/dentist/staff/treatment,
no before-after, no unrealistic teeth, no medical outcome implication.

### RESTAURANT / HOSPITALITY / REAL ESTATE / AUTOMOTIVE POLICY
Exact menu item/hotel property/listing/garage protected: AI generates only
general complementary or lifestyle imagery, never a fabricated specific
premise/product/result.

### LOGO / TEXT RULE
Never generate logos or text; real uploaded logo asset stored/used only.

### LOCATION / SEASONAL CONTEXT
Location specificity influences mood/lighting/season/environment subtly;
no landmarks or fake addresses; season neutral unless clearly relevant and
climate-appropriate.

### IMAGE FINGERPRINT / IDEMPOTENCE
Same bounded inputs => same fingerprint, no automatic regeneration; material
text/profile/location changes change fingerprint (may refresh review label);
user-selected images untouched.

### COST CONTROL
One automatic AI call per eligible post when no real media; explicit
user-selected/real media = 0 calls; no automatic alternatives.

### GOOGLE POST INTEGRATION
Existing Google Posts/Content Manager workflow preserved; publication and
approval semantics unchanged.

### SECURITY / AGENCY
Media queries scoped tenant+location; cross-tenant/location manipulation
blocked; agency has no shared media; no raw storage keys/enum labels in UI.

### 100-LOCATION TEST
Automated fixture proves bounded generation, no cross-location/client leaks.

### REAL AI PILOT
Controlled real OpenAI calls performed in final acceptance: 4 images
(professional cleaning, teeth whitening, implants, seasonal/local), model
gpt-image-2, 1024x1024, quality medium, output png. Valid 1024x1024 PNGs
stored under google-posts/2026/09/02 with AI_GENERATED +
CONTROLLED_STEP20C_PILOT provenance. A signed human visual-review gallery
(/greplio-review/step20c-gpt-image-2-visual-review) and a deterministic 2x2
contact sheet (Cleaning · Whitening · Implants · Seasonal) are available for
semantic inspection. Codex does NOT claim semantic PASS from HTTP 200;
SEMANTIC_ACCEPTANCE remains PENDING_HUMAN_VISUAL_REVIEW until a human
examines the images. No customer publication occurred.

### GPT-IMAGE-2 DEFAULT CORRECTION
- DEFAULT_IMAGE_MODEL: gpt-image-2 (configurable via
  GREPLIO_GOOGLE_POST_IMAGE_MODEL; single config source in config/services.php).
- GOOGLE_POST_IMAGE_GENERATOR_REUSED: YES — no second generator or pipeline.
- SILENT_MODEL_FALLBACKS: 0 — a failed gpt-image-2 call never silently retries
  with gpt-image-1.
- LEGACY_GPT_IMAGE_1_IMAGES_REGENERATED: 0 — existing gpt-image-1 generated
  images and their provenance remain valid and untouched.
- Model participates in the image-context fingerprint; changing only the
  global default does not trigger bulk regeneration of existing images.
- Image source priority unchanged: explicit customer image -> approved
  location media -> approved business media -> AI (gpt-image-2) -> no image.
- Real pilot: 4 gpt-image-2 calls (cleaning, whitening, implants,
  seasonal/local); REAL_GPT_IMAGE_1_CALLS: 0.

### GPT-IMAGE-2 VISUAL REVIEW PENDING
Human visual review page with per-image safe context and a review checklist
is served at the signed URL recorded in review.txt. Semantic acceptance stays
PENDING_HUMAN_VISUAL_REVIEW until the human review is completed.

### HUMAN-FIRST VISUAL QUALITY CORRECTION (HUMAN REVIEW: FAIL -> NEW PILOT)
PREVIOUS PILOT HUMAN REVIEW: FAIL — the first GPT-Image-2 pilot produced
fabricated dental operatories/chairs/instruments (cleaning, whitening,
seasonal) and a literal tooth/implant hardware model (implants). Those four
images remain as historical FAILED evidence and were not deleted.

ROOT CAUSE: the generator prompt anchored on the business name + literal city
("Demo Dental Practice ... in Miami") and the raw post topic; the old dental
branch never matched the category "Dentist", so the direction stayed generic
and then appended literal "tastefully evoking Miami". The result was
premises/equipment-first imagery.

BENEFIT-FIRST IMAGE PRINCIPLE: generate benefit-first, human-first,
lifestyle-first, editorial social-media imagery rather than procedure-first,
equipment-first, premises-first or object-first visuals. When a generated
image could be mistaken for the business's actual asset, move one level more
abstract/human/lifestyle.

HUMAN-FIRST DENTAL DEFAULT: normal dental posts default to generic smiling
adults/families in everyday settings. PEOPLE_DEFAULT_FOR_DENTAL: YES; people
are generic lifestyle models, never real patients, dentists, staff or the
owner (no uniforms, no name badges, no branded clothing).

VISUAL ARCHETYPES: deterministic bounded archetypes added to the structured
context: HUMAN_LIFESTYLE, HUMAN_PORTRAIT, FAMILY_LIFESTYLE,
GENERAL_WELLNESS, PRODUCT_OR_SERVICE_DETAIL, ABSTRACT_CONCEPT,
SEASONAL_LIFESTYLE, REAL_MEDIA_REQUIRED. Raw enum names never reach
customers. Cleaning -> HUMAN_LIFESTYLE; whitening -> HUMAN_PORTRAIT;
implants -> HUMAN_LIFESTYLE (mature adult); children -> FAMILY_LIFESTYLE;
seasonal -> SEASONAL_LIFESTYLE around the human subject.

LITERAL-DENTAL BAN: dental AI default forbids dental chair/operatory,
treatment room, reception, clinic premises, dental lamp/drill/instruments/
trays, implant hardware/tooth/dentures models, x-ray, medical monitor,
uniforms/scrubs/gloves and clinical procedure. These are exceptional only
when an explicit equipment/detail archetype is selected.

LOCATION ABSTRACTION: normal service/education prompts never include the city
name, region, coastline, skyline or waterfront. LOCATION_VISUAL_STRENGTH
defaults to SUBTLE (warm daylight, airy contemporary lifestyle mood);
EXPLICIT is reserved for genuine local-event/community topics and still never
fabricates premises.

HIGH QUALITY DEFAULT: GREPLIO_GOOGLE_POST_IMAGE_QUALITY defaults to high for
new generated post images (configurable; medium/high supported; not exposed
to normal customers). Timeout default raised to 180s because gpt-image-2
high-quality generations can take ~2 minutes.

NEW PILOT: four new GPT-Image-2 high-quality images generated (cleaning,
whitening, implants, seasonal) with positive-first human/lifestyle prompts;
all final prompts audited with zero literal location words. Final state:
SEMANTIC_ACCEPTANCE PENDING_HUMAN_REVIEW until a human inspects the new
images (old vs new comparison gallery + contact sheet provided).

RE-VERIFIED 2026-09-03: independent re-verification run with no code
changes — focused/regression suites re-executed green (248 tests / 1145
assertions), signed old-vs-new gallery inspected in a real browser at
desktop and 390px (0 console errors / 0 5xx), official GPT Image 2 cost
evidence re-confirmed (1024x1024 high $0.211/image), Pint/PHPStan clean.
SEMANTIC_ACCEPTANCE remains PENDING_HUMAN_REVIEW.

### FINAL STEP 20C SUBSECTION — SEASONAL RELEVANCE, VISUAL VARIETY, REAL
MULTI-LOCATION CUSTOMER PILOT
SEASONAL RELEVANCE: seasonal imagery is derived from the scheduled/suggested
post date plus location hemisphere and warm-climate state; winter posts never
default to pumpkins/autumn and warm-climate winter never auto-adds snow.
VISUAL VARIETY: deterministic rotation memory cycles safe composition
options (portrait, candid lifestyle, social duo, indoor/outdoor neutral)
across consecutive posts per location; aesthetic variety only, no protected
traits, topic-required subjects preserved.
REAL MULTI-LOCATION CUSTOMER PILOT (2026-09-03):
USER: tomtoe6600@gmail.com (id 4, tenant 2 Tom Toe workspace #1, admin).
AUTHORIZED_ACTIVE_LOCATIONS: 5 — Rooftop Bars NYC (bar, NY), Berăria Veche
(restaurant, Iași RO), La Umbreluțe (bar, Iași RO), RoofTop at Exchange
Place (lounge bar, Jersey City NJ), Dental Clinic Demo Postify (dental
clinic demo, Iași RO).
POSTS: 5 internal drafts created (one per location), publish_status=draft /
PENDING_APPROVAL, staggered future scheduled_for dates, never published.
IMAGE SOURCE COUNTS: USER_SELECTED 0 · LOCATION_MEDIA 0 · BUSINESS_MEDIA 0 ·
AI_GENERATED 0 · NO_IMAGE 5.
REAL AI CALL COUNTS: text 7 attempts / 5 successful (deepseek-v4-flash);
GPT-Image-2 image 5 attempts / 0 successful — OpenAI returned HTTP 429
credit_balance_exhausted, so drafts were kept valid with NO_IMAGE for human
review (images will be retried when provider credit is available).
NO PUBLICATIONS: REAL_GOOGLE_POST_PUBLICATIONS=0 and all other real external
writes = 0.
STATUS: READY_FOR_HUMAN_REVIEW.

IMAGE REGENERATION (2026-09-03, customer added OpenAI credits): the five
pilot drafts were regenerated through the canonical Content Manager image
pipeline — all 5 succeeded (gpt-image-2, quality high, 1024x1024,
AI_GENERATED). Image source counts now: USER_SELECTED 0 · LOCATION_MEDIA 0 ·
BUSINESS_MEDIA 0 · AI_GENERATED 5 · NO_IMAGE 0. Posts remain
draft/PENDING_APPROVAL; nothing was published. Status remains
READY_FOR_HUMAN_REVIEW for visual inspection of the five posts/images.

### BROWSER QA HARNESS (Playwright + Headless Chromium)
BROWSER QA HARNESS: reusable repository-local Playwright runner +
`@playwright/test`-compatible tooling on headless Chromium for the real DEV
UI (https://dev.greplio.com). AUTH MODEL: reads QA credentials from Laravel
root `.env` (preferred names USER_TEST/USER_PASSWORD/LOGIN_URL with the
existing PLAYWRIGHT_EMAIL/PLAYWRIGHT_PASSWORD as compatibility fallback),
never prints them, and persists a private reusable session in
`.browser-qa/auth/state.json` (700/600, gitignored). PRIVATE AUTH STATE:
`.browser-qa/` is gitignored and never served by dev.greplio.com.
SCREENSHOT CAPTURE: timestamped `.browser-qa/screenshots/<run-id>/` PNGs for
desktop (1440x1000) and mobile (390x844), plus a private manifest and
optional contact sheet under `.browser-qa/reports/`. CONSOLE/NETWORK
CAPTURE: console.error, pageerror, failed requests, 4xx/5xx collected with
sensitive values filtered. SAFE EXTERNAL WRITE MATRIX: central
`tests/browser-qa/safety.mjs` defaults all real external writes to DENY;
the Google Post demo publication is enabled only by the explicit `--publish`
flag after strict `LocationSocialDestinationResolver` verification.
REAL DEMO GOOGLE POST FLOW: browser create -> AI text -> draft -> edit ->
schedule validation -> publish confirmation modal -> Bundle media upload ->
Bundle post create -> Greplio reconciliation -> provider-confirmed
Published. HOW FUTURE CODEX TASKS USE IT:
`bin/greplio-browser-auth` (login once), then
`bin/greplio-browser-qa --smoke|--full|--flow=google-posts|--mobile [--headed]
[--publish]`; inspect screenshots/console/network and rerun after fixes.

### FINAL ACCEPTANCE STATUS
Crop/reposition customer UI complete and regression-tested (desktop + 390px);
canonical default corrected to gpt-image-2; real GPT-Image-2 pilot executed
(quality high); first pilot failed human semantic review; human-first visual
quality correction executed with a new real pilot; idempotence/real-media/
AI-disabled regressions green; semantic image review remains
PENDING_HUMAN_REVIEW for the new human-first images.

### STEP 20C.1 — ASYNC IMAGE GENERATION + REAL VISUAL/MEDIA UX ACCEPTANCE
WHY ASYNC: gpt-image-2 high can take ~2–3 minutes; a synchronous
Livewire/browser request exceeded Cloudflare/proxy caps even when the server
completed. REQUEST STATE: new `google_post_image_generations` table
(tenant/location/post scope, request_token, context_fingerprint, status
queued/generating/ready/failed/superseded, timestamps, failure category,
generated image path; no secrets/base64/provider payloads). QUEUE JOB:
`GenerateGooglePostImageJob` (identifiers only; re-verifies tenant/location/
request currency and customer override; bounded generator retry inside the
canonical client; failure states failed/superseded). POLLING: photo preview
uses bounded `wire:poll` only while queued/generating; stops on
ready/failed. REFRESH/NAVIGATION SAFETY: job is queue-owned; browser refresh
or navigation cannot duplicate it (unique job per generation + status guard).
CONCURRENCY: a second generation supersedes the first; a late result can
attach only while its request is current and no customer override exists.
CUSTOM IMAGE AUTHORITY: customer_override flag persists in manager.image
metadata; Content Manager and async jobs never replace it. FILEPOND
PERSISTENCE: real browser upload returns HTTP 401 and does not persist —
reproduced as a genuine unresolved defect in this run (see review).
LOCATION CONTEXT RESOLVER: authoritative Google external-identity address
components (locality/state/country) now win over the legacy city column;
BERĂRIA STALE CITY REGRESSION PASS (city=“Miami” legacy ignored; context
resolves Iași/Romania, no Miami/coastal cues). DENTAL/NYC/IAȘI REAL IMAGES:
three async gpt-image-2 high 1024×1024 generations completed for posts
4193/4194/4195 and stored with provenance. PLAYWRIGHT FLOWS: edit-page
Generate returns immediately (~1.3 s), generating state visible, navigation
away/back safe, ready images render; screenshots stored privately under
.browser-qa/screenshots/step20c1/. REAL AI CALLS: text 0, image 3 normal.
FAILURE HANDLING: safe customer copy only (“Generating image…”, “We couldn't
generate the image. Try again.”). MOBILE: image preview UI rendered at
390×844 (no overflow in checked states). SECURITY: queue job re-checks
tenant/location scope; cross-tenant/location leaks 0; no provider secrets.
REGRESSION: focused suites green (see review.txt).

### BUSINESS REALITY FIREWALL (all IndustryBusinessType values)
AI images must be post-relevant and industry-relevant while staying generic
and conceptual enough never to claim business reality. Added
`industryFirewallSpec()` in GoogleContentManagerVisualServices mapping every
IndustryBusinessType value to bounded fields: business_reality_risk
(LOW/MODERATE/HIGH), depiction_mode (CONCEPTUAL/LIFESTYLE_GENERIC/
DETAIL_GENERIC/ABSTRACT; never REAL_CUSTOMER_MEDIA), environment_specificity
(NONE/ABSTRACT/GENERIC; never REAL), allowed_objects, allowed_people_context,
forbidden_extra and firewall_instruction. High-risk physical-venue groups
(rooftop bar, restaurant/cafe, hotel, salon/fitness clusters, auto, real
estate, daycare, education, pet/vet) now switch their AI scene to tightly
framed generic detail or abstract concepts rather than environmental people
scenes; dental/healthcare keep safe neutral human/close-up concepts with
explicit no-clinic/no-staff/no-treatment prompts. Every generated prompt
carries an explicit anti-misrepresentation instruction; location influences
light/climate/season only, never venue views or recognizable scenery. Real
customer-approved media remains the only path to business-specific visuals
and keeps priority 1-3.
ROOFTOP: the legacy text branch that generated rooftop-evening venue scenes
was removed; rooftop topics now route through the bar_pub firewall concept
(tightly framed generic drinks with abstract bokeh). A replacement Rooftop
Bars NYC image was generated (d020cc18-…png) under the corrected policy; the
previous 4194 image is retained only as rejected evidence.

### REGRESSION
Step 3A/3B/3C/3D content manager suites, Google Posts, Brand Voice, Location
and Step 20A/20B suites remain green; SaaSykit billing untouched.

## STEP 13A (implemented on this branch) — Portfolio Autopilot + Weekly Operating Cycle V1

## STEP 20A.1 (implemented on this branch) — Notification Core + Email Foundation V1

Reuses AlertNotificationDelivery/Preference, Greplio Alerts, ReviewRiskAlert,
WeeklyReportDelivery and existing notification services. Adds canonical
GreplioNotification event contract (event type, category, severity, tenant,
location, recipient, title, message, action URL, dedupe key), bounded
categories (reputation_risk, human_approval_required, operations, reports,
connection_or_setup, system_or_account), severity set (critical/important/
normal/informational), GreplioNotificationCoreService (recipient resolution:
explicit user / operations owner / tenant admin; tenant+location
authorization re-check; preference resolution with user-over-tenant-default;
dedupe), queued GreplioEmailNotificationJob with auth re-check, bounded retry,
delivery states (pending/sent/skipped/failed; suppressed via dedupe) and safe
failure categories. Migration makes alert_notification_deliveries.greplio_alert_id
nullable (email deliveries do not require an in-app alert). Web Push and BYO
Twilio are NOT implemented (sub-epics 20A.2/20A.3).

## STEP 20A.2 (implemented on this branch) — Native Web Push V1

Standards-based browser push using the Push API + Notifications API + a
service worker + VAPID, powered by maintained open-source minishlink/web-push.
Adds user_push_subscriptions (user/device ownership, encrypted endpoint/
p256dh/auth via encrypted casts, endpoint_hash dedupe, multi-device,
revocation), authenticated subscribe/unsubscribe/state endpoints
(/web-push/*), public/greplio-sw.js (push + notificationclick, same-origin
action only, no broad caching), VAPID config under services.greplio.web_push,
GreplioWebPushService transport with per-endpoint failure isolation and
endpoint-expiry revocation, GreplioWebPushNotificationJob (queued, logical
delivery per user/channel, re-checks tenant authorization), and Step 20A.1
core integration with per-channel dedupe and independent email/push
preferences (existing AlertNotificationPreference rows with channel
web_push). No OneSignal/Firebase/paid push vendor; no tenant Twilio; review
request messaging untouched. UI enable flow consumes the state endpoint;
browser push permission/subscription remains explicit user action only.

## STEP 20A.3 (implemented on this branch) — Client-Level Shared Twilio + SMS V1

One Twilio connection per client/business: reuses the existing tenant-scoped
ReviewRequestSendingSetting encrypted client credentials (no new credentials
table; no credential re-entry). ClientTwilioConnectionService resolves the
shared connection for review-request SMS and Greplio team notification SMS;
GreplioTeamSmsService sends team notifications through the client's own
Twilio only — never platform/env fallback. Users gain phone_e164; team SMS is
OFF by default, per-category preferences use AlertNotificationPreference
channel sms; queued GreplioTeamSmsNotificationJob carries identifiers only,
rechecks authorization/preference/phone/connection, enforces a per-client
hourly safety cap (config services.greplio.sms, independent of review-request
limits), and records delivery in alert_notification_deliveries. Auth failures
set a 30-minute connection circuit breaker. Review-request consent/STOP/
cooldown/suppression semantics are untouched.
## STEP 13A (implemented on this branch) — Portfolio Autopilot + Weekly Operating Cycle V1

### PRODUCT GOAL
Make the individual engines operate together as one reliable management
system: data arrives → specialist managers observe → deterministic decisions →
safe work prepared → autonomy policy resolved → allowed work executed → human
exceptions routed → execution verified → outcomes observed → NBA updated → HQ
updated → executive brief generated. No new manager; no duplicate domain
logic; no AI prioritization; no fake causation/ROI; no real DEV external
sends/Google writes.

### CURRENT AUTOMATION AUDIT
Existing scheduled work: review/profile sync (02:00), DataForSEO task checks,
content-manager automate (gated), local-visibility weekly (gated),
review-growth-and-issues refresh (04:30), operations refresh (03:30), overdue
reminders (hourly), autonomy run (hourly), go-live activation jobs, weekly
reports. Duplicated scheduling risk was low, but there was no single
coordinated portfolio loop or orchestration history.

### OPERATING CYCLE
GreplioPortfolioOperatingCycleService + RunGreplioPortfolioCycleForTenantJob
(ShouldBeUnique, one main cycle per tenant). The coordinator contains no
domain logic; it calls canonical specialist managers in a bounded dependency
order, isolates failures per phase and per location, and records orchestration
history in greplio_portfolio_runs.

### PHASES
1 INGEST/SYNC (consumes persisted first-party state; no provider polling) ·
2 OBSERVE (BusinessIssueManagerService refresh) · 3 DECIDE (Review Growth
decisions) · 4 PREPARE (idempotent campaign/action preparation only when the
canonical manager says needed) · 5 POLICY/EXECUTE (GreplioAutonomyExecutor —
auto-authorized → canonical workflow; approval-required → human exception;
blocked → exception) · 6 VERIFY/OUTCOMES (campaign outcome aggregation;
outcome engines run inside the issue manager) · 7 EXECUTIVE AGGREGATION (NBA,
HQ, Proof, Trust read-only; no external queries).

### DEPENDENCY GRAPH
Review sync → review-derived issues → operations actions/outcomes → review
growth (audience/state) → campaign preparation → autonomy execution → proof →
NBA → HQ → executive report. Customer events → recipient state → review
growth. Visibility observations → visibility manager (gated weekly).
Content state → Content Manager (gated).

### EVENT-DRIVEN VS SCHEDULED
Event-driven (existing): customer events, provider callbacks, campaign clicks,
task completion, human approval. Scheduled reconciliation (new cycle): review
changes, stale state, reminders, outcome windows, portfolio audit. The cycle
runs daily at 05:30 after sync/manager refreshes, with withoutOverlapping.

### COST CONTROL / MATERIAL CHANGE
Cheap work (DB state, NBA, HQ, proof, trust, policy, reminders) runs in the
cycle; expensive work (DataForSEO, DeepSeek, image generation) stays behind
its own gates and fingerprints. Unchanged state: 0 AI calls, 0 duplicate
work, 0 external execution, no Trust Record spam (portfolio runs are separate
orchestration history). Real DeepSeek calls: 0.

### PORTFOLIO RUN MODEL
greplio_portfolio_runs: tenant, trigger_type, started/completed, status,
locations_considered, actions_prepared, actions_auto_executed,
actions_waiting_human, blocked_actions, failures, compact metadata + phase
results. No giant raw logs; Trust Record remains meaningful action history.

### FAILURE ISOLATION / RETRY / CONCURRENCY
One location or phase failure never stops the portfolio (per-phase try/catch,
per-location manager calls). The orchestrator never retries provider
requests itself; specialist cooldowns are respected. One main cycle per
tenant (ShouldBeUnique + withoutOverlapping); existing location-specific
unique jobs remain authoritative; manual state changes always win (state is
re-read before automation).

### HUMAN EXCEPTIONS / GREPLIO HANDLING
GreplioNeedsYouService: ONE canonical NBA priority + up to 5 bounded
secondary "also needs you" items (approve campaign, needs owner, overdue
action, autonomy exception) + a small factual Greplio-handling summary
(scheduled internal actions, campaigns processing, issues monitored,
background checks). No new task system.

### READINESS SEMANTIC FIX
ACTIVATION_EXECUTION_STATE (queued/running/completed/failed per location) is
permanently distinct from LOCATION_CAPABILITY_READINESS (Google connection
action_required etc.). A tenant can be LIVE while optional capabilities are
NOT_CONFIGURED, or LIVE_WITH_EXCEPTIONS. Activation progress values were
renamed from "ready" to "completed" to remove the conflation; readiness never
reflects activation-job completion.

### WEEKLY EXECUTIVE BRIEF
GreplioWeeklyExecutiveReportBuilder now emits the complete operating-cycle
output from canonical state only (NBA, HQ, Proof, operations, needs-you,
portfolio): YOUR #1 PRIORITY · WHAT GREPLIO HANDLED · WHAT NEEDS YOU ·
PORTFOLIO CHANGES · CUSTOMER ISSUES · REVIEW GROWTH · CONTENT/VISIBILITY ·
OUTCOMES OBSERVED · PROOF OF VALUE · WHAT GREPLIO WILL KEEP WATCHING. No
separate business rules; no AI required (0 calls); no causal claims.

### REAL DEV RUN
Reference tenant 49d2c5a6-157a-406a-a547-84cc376fd2c8: preflight 5 locations,
9 issues, 6 tasks, 6 campaigns, 0 explicit autonomy policies; NBA winner
review_human_decision; HQ partially_ready. Dry run: 6 phases, 0 failures, 0
expected external writes. Real safe cycle: status completed, 5 locations
processed, 0 new work (all reused), 0 auto-executed external, 2 waiting
human, 6 blocked by the conservative autonomy gate, 0 failures. Activation
progress corrected to execution-state semantics; capability readiness remains
action_required where Google/sources are missing. No external writes.

### 7-DAY / 30-DAY / 100-LOCATION / $999 TEST
Reviews keep syncing YES · risks detected YES · content need evaluated YES ·
review growth evaluated YES · visibility on cadence YES · business issues
update YES · operations remind/escalate YES · policy-authorized actions
execute YES · human-gated work waits YES · execution verification YES ·
outcome monitoring YES · NBA current YES · HQ current YES · weekly brief ready
YES · duplicate work avoided YES. 30-day autonomous operation: manage within
policies YES · surface only genuine human exceptions YES · track what it did
YES · show what was verified YES · show what changed afterward YES · no false
causal claims YES · no provider/AI cost runaway YES · recover from isolated
failures YES. 100-location fixture cycle: bounded, per-location isolation, no
N+1 provider calls, no global synchronous provider loop, unique jobs work
(test-verified; no fabricated benchmark). $999: leave Greplio alone for a week
and return to an actively managed portfolio YES · handled vs needs-human
distinguished YES · coordinated system not per-module visits YES · weekly
brief shows what changed/matters YES · manage by exception YES · evidence of
work rather than recommendations YES.

---

## Step 2 — Review Manager

### PURPOSE

Make the Reviews page feel like Greplio is continuously managing the review
workload and bringing the customer only the exceptions, instead of a manual
inbox. The Review Manager supports Better Reputation and Better Business and
contributes indirectly to More Reviews.

### CUSTOMER VALUE

The customer opens Reviews and immediately understands:

1. Is my review reputation okay? (status badge + summary line)
2. What did Greplio already do? (WHAT GREPLIO PREPARED)
3. Which reviews actually need me? (NEEDS YOU, max 5, with location names)
4. Is there a recurring customer problem? (one real recurring theme when
   supported by at least 3 reviews)
5. What will Greplio keep doing automatically? (WHAT HAPPENS NEXT)

### WHAT I FOUND

Maximum 4 findings, prioritized:

- CRITICAL: high/critical open risk alerts, reportability needing a human
  decision.
- HIGH: location with reviews still waiting for replies, old unanswered
  review.
- OPERATIONAL: recurring negative theme with real evidence, location
  concentration.
- POSITIVE: review momentum in the last 7 days (only when higher-priority
  findings do not fill the slots).

### WHAT GREPLIO PREPARES

Concrete stored work only: reviews analyzed (last 30 days), suggested replies
prepared (last 30 days), risky reviews identified (last 30 days), reviews
checked for policy issues (last 30 days).

### WHAT NEEDS HUMAN

Max 5 items, each linking to an existing workflow (Reviews, Risk Alerts,
Reportable Reviews). Items name the location when it matters (e.g.
"Berăria Veche has 53 reviews still waiting for a reply").

### WHAT HAPPENS NEXT

Matches real background behavior: Greplio keeps monitoring incoming reviews
(daily monitor + 5-minute DataForSeo task checks), new routine reviews receive
suggested replies automatically when auto-draft is enabled for the tenant,
and sensitive reviews are escalated instead of treated as routine.

### AUTO-DRAFT CURRENT BEHAVIOR

Enabled in DEV: `services.greplio.ai_reply_drafts_enabled = true`, tenant 2
has one tenant-wide AiReplySetting with enabled=1, provider=openai,
model=gpt-5.6-terra. Drafts are generated during review import; generation is
idempotent (existing draft reused), skips owner-answered reviews, applies
risk/reportability gates, and records failure diagnostics with a rule-based
fallback draft (never a publish).

### CHANGES MADE

- Added `App\Services\Greplio\ReviewManagerBriefService` (orchestration only).
- Added `App\Filament\Dashboard\Widgets\ReviewManagerWidget`.
- Added `resources/views/filament/dashboard/widgets/review-manager-widget.blade.php`.
- Rendered the widget above the Reviews table via
  `ListReviews::getHeaderWidgets()`.
- Added `tests/Feature/ReviewManagerStep2Test.php`.

### REUSED SERVICES

ReviewReplyDraftService (auto-draft pipeline), ReviewIntelligenceService data
(analysis results, complaint categories), ReviewRiskAlertService data,
reportability analyses, AiReplySettingsResolver, LocationAccessService,
existing Review/Risk/Reportability resources for handoffs.

### AI BOUNDARY

No OpenAI call on page render. AI generation only happens in the import
pipeline, background jobs, and explicit Generate/Regenerate actions.

### PROVIDER WRITE BOUNDARY

No Bundle/Google review reply writes, no Google report actions, no Google
post writes, no SMS/email sends in this step. Automatic AI draft generation is
local preparation only; publishing remains human-controlled.

### RECURRING BUSINESS ISSUE SIGNAL

Deterministic, stored-data-only detector: complaint categories from
`ReviewAnalysisResult` in the current 30 days vs previous 30 days; at least 3
matching negative-theme reviews required; "increased" only when current >
previous + 1. DEV: service (7 vs 5, most at RoofTop at Exchange Place);
wait_time is the largest category but flat (27 vs 28) so not claimed as an
increase.

### CURRENT LIMITATIONS

- The theme detector covers complaint categories already produced by the
  existing analysis pipeline; it does not invent new themes.
- No rating-mix breakdown in the manager (not needed for current decisions).
- No auto-publish, no auto-report, no external communications.

---

# 1. Executive Product Model

## What Greplio currently is

Greplio is a multi-location Google review and reputation SaaS. A business owner,
regional manager, or multi-location HQ team connects one or more Google Business
Profiles (GBPs) to a Greplio workspace, and Greplio:

1. Monitors every connected location automatically (reviews, business profile
   data, posting cadence, local events, SEO/profile health).
2. Prepares safe AI content (suggested review replies and Google Business post
   copy/images) that a human reviews and explicitly approves before anything is
   published.
3. Publishes through the exact verified Google destination via Bundle.social —
   and never by default without an explicit human action.
4. Runs the operational back office: risk alerts, reportability analysis,
   staff tasks and schedules, alerts/notifications, weekly HQ reports, QR
   review signs, and review-request campaigns (email/SMS).

Greplio is a tenant-isolated, TALL-stack (Tailwind + Alpine + Laravel + Livewire)
Laravel application built on the SaaSykit starter kit. Filament 5 powers both the
admin panel and the customer dashboard. The current social platform scope is
Google Business Profile only. Facebook is not implemented and not part of any
customer-facing behavior, tests, or readiness requirements.

## Target customer

- Small and multi-location local businesses (cafes, bars, restaurants, dental
  clinics, salons, home services, retail) and the agencies/HQ teams that manage
  them.
- Workspaces can contain multiple locations (the DEV reference workspace has 5
  locations; the architecture supports many more, subject to the location
  entitlement on the subscription).
- Roles range from read-only executives to compliance reviewers, regional
  managers, location managers, and staff users, each with location-scoped
  permissions.

## Multi-location model

- A **Tenant** is a workspace (e.g. "Tom Toe workspace #1", id 2, UUID
  `49d2c5a6-157a-406a-a547-84cc376fd2c8`).
- A **Location** is a monitored business (name, city, Google place data, status
  active/inactive/archived, optional Google identity).
- Each location can have an **ExternalLocationIdentity** (the Google place
  identity used by DataForSEO reads), one **primary SocialWorkspace** (the
  Bundle.social workspace/team), connected **SocialConnections**, and an exact
  verified **LocationSocialDestination** that binds the Greplio location to one
  Google Business Profile for writes.
- Users are assigned to locations directly (LocationUserAssignment) or through
  teams (LocationTeamAssignment); every customer resource is location-scoped and
  permission-checked.

## Customer problems it solves

1. **No missed reviews / slow replies** — reviews are imported automatically,
   AI drafts are prepared, and the work-first Reviews page tells the owner what
   still needs a reply.
2. **Safe AI content** — AI writes grounded review replies and Google post copy
   + images, but nothing is auto-published; a human reviews and confirms.
3. **Profile hygiene** — Google Profile Health shows exactly what is missing or
   stale (hours, phone, website, photos, logo, posting cadence).
4. **Content ideas** — Ideas & Sources (customer-provided) and Suggestions
   (Greplio-discovered) feed a Google Posts composer with provenance.
5. **Risk and policy guidance** — risk alerts for sensitive reviews and
   reportability analysis against Google review policy, with recommended
   actions and export.
6. **Getting more reviews** — QR review assets with scan tracking and
   review-request campaigns (email/SMS) with consent, opt-out, and neutral
   solicitation compliance.
7. **Operations** — staff tasks, schedules, alerts, notifications
   (in-app/email/SMS/Slack/Teams), and weekly HQ reports.

## What is already automated

- Daily review + business-profile sync from DataForSEO (scheduled), with
  5-minute task polling and pingbacks.
- Review risk classification, review analysis, reply draft generation, and
  reportability analysis on import (rule-based by default; optional AI flags).
- Daily location SEO snapshot, local event discovery, and content suggestion
  generation (rule-based + optional OpenAI).
- Google post publication reconciliation every 5 minutes.
- Alerts generated from domain events; notifications routed by preference.
- Weekly report generation + delivery on Mondays.
- Scheduled review-request campaigns and overdue task reminders.
- Staff-task recommendations on the daily monitoring pass.

## What is still manually initiated

- Adding/connecting a location and choosing the exact Google Business Profile.
- Generating an AI reply or post text/image (per-row / per-post click).
- Reviewing/editing any AI output.
- Explicitly publishing a reply or a Google post (with confirmation).
- Creating QR assets, campaigns, tasks, invitations, brand voice, schedules.
- Resolving/dismissing alerts, risk alerts, and reportability findings.
- Reporting a review to Google (never automated).

## What has been proven live

- Real OpenAI text generation and real OpenAI image generation (DEV).
- Real Bundle.social media upload (multipart) and real Bundle post creation.
- **One real Google Business post published end-to-end** and confirmed
  `published` by provider reconciliation on 2026-08-27 (Dental Clinic Demo
  Postify, tenant 2, post 3114), visible in Google "From the owner".
- Real Google Business Profile connections through Bundle OAuth and verified
  location-to-profile binding (a second real profile was discovered but left
  unbound by design).
- Real DataForSEO review/profile collection in DEV.
- Review-request email/SMS delivery paths exist but are verified by tests with
  mocked providers; no production review-request sends are claimed.

## Important distinction

**CURRENT PRODUCT** is the set of pages, services, jobs, and provider
integrations described in this document.

**FUTURE POSSIBLE AI-MANAGER LAYER** is a planned, NOT-implemented addition:
small specialized AI managers / agent summaries at the top of existing pages.
None of those managers exist yet. Nothing in this document that is marked as a
"possible future manager" should be treated as implemented.

---

# 2. Baseline, Branch, and Evolution

| Item | Value |
| --- | --- |
| ORIGINAL BASELINE | `51135bfcbc08bee1217cbd8e4b2b9e5bee4480d9` |
| CURRENT BRANCH | `greplio/original-product-evolution` |
| CURRENT HEAD | `04b91b85fa9a29cf311d8e0c3a03de878358b9e8` |
| Commits since baseline | 57 |
| Files changed since baseline | 86 (43 added, 43 modified) |
| Diff size | +22,991 / −258 |
| Merge-base with baseline | the baseline itself (it is a direct ancestor) |

The baseline `51135b` is the immutable pre-redesign capability reference. The
current branch evolves that product; it does not restore the redesign archive
(`greplio/archive-v2-redesign-2026-08-25`).

## Major product evolution between original and current

1. **Google Profile Growth workflow (original epic).** Completed the
   Location SEO Event Posts / SEO Suggestions / Growth Plans workflow so a
   Google Business post can be prepared with copy + image, reviewed/edited,
   explicitly approved, submitted to the exact verified Google destination via
   Bundle.social, and reconciled to `Published`. Auto Google posting remains
   OFF.
2. **Google Content Studio epic + Steps 1–2.5.** Built "Ideas & Sources" as the
   customer-owned source of truth (free-form sources + photos + source types),
   kept "Business Facts" (Location Growth Plans) underneath, built the Google
   Posts composer, then corrected the information architecture: Ideas &
   Sources and Suggestions live under **Content**; Google Posts is its own
   top-level group; the Google Content landing page was demoted to a hidden
   compatibility route.
3. **Google Posts Steps 3–3.9.** Completed the full customer post workflow:
   create → AI text → image (AI/upload/source photo) → preview → publish now /
   schedule → Bundle media upload → Bundle post creation → provider
   reconciliation. Verified the authoritative Bundle API contract, fixed real
   OpenAI text/image contract bugs, fixed local media upload, added
   location-timezone scheduling, CTA validation, customer-safe failures, and
   strict verified destination binding. **First real live Google post
   published and confirmed 2026-08-27.**
4. **Step 4 — curated Suggestions.** Replaced the raw suggestion queue with a
   curated customer queue (3–5 best per location), customer categories,
   freshness/dedup/ranking, verify-first, and handoff to the Google Posts
   composer with provenance.
5. **Steps 5 / 5.1 / 5.2 — content vs profile health.** Split Google Profile
   Health (diagnostics: missing hours/phone/website/photos/logo/cadence) from
   Content Suggestions (publishable topics). Fixed cadence-meta leaks,
   near-duplicate dedup, health redundancy, and the reversed
   `days_since_latest_post` sign bug.
6. **Reviews & A.I. Replies Phase 1.** Made the Reviews page a work-first
   operational page: "Needs action" default view, one primary action per state
   (Generate reply / Review reply / Review issue / View), risk + reportable
   handoffs, "Ready to publish" label, and hidden-by-default technical columns
   (Review Origin, Reply Status).

Nothing was redesigned at the customer-facing level beyond these targeted
workflow/navigation improvements; every original capability was preserved.

---

# 3. Complete Navigation Map (current customer sidebar)

Base URL for the reference workspace:
`https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8`

Filament sidebar groups, in order, with the pages each contains (route is
relative to the base URL unless noted):

| NAV GROUP | PAGE NAME | ROUTE | PURPOSE | MAIN RESOURCE/PAGE | MAIN SERVICES | CUSTOMER ACTIONS |
| --- | --- | --- | --- | --- | --- | --- |
| (none) | Dashboard | `/` | Landing page with widgets | `App\Filament\Dashboard\Pages\Dashboard` | `GreplioDashboardMetricsService`, widget services | Open setup/attention/locations/reviews; see today's priorities |
| (none) | Locations | `/locations` | Manage monitored locations | `LocationResource` | `LocationOnboardingService`, `LocationConnectionHealthService`, `DataForSeoLocationSyncDispatchService` | Add/view/edit/connect/sync locations, open SEO/QR/request data |
| Reputation Overview | Overview | `/overview` | Cross-location reputation summary | `Pages\Overview` | `GreplioDashboardMetricsService`, `LocationScorecardService` | Inspect ranking/scorecards; open reviews/alerts/tasks |
| Reputation Overview | HQ Reports | `/weekly-reports` | Weekly/custom HQ reports | `WeeklyReportResource` | `WeeklyReportService`, `ReputationReportService`, `WeeklyReportDeliveryService` | Generate/view/export reports |
| Reputation Overview | Alerts | `/greplio-alerts` | Alert feed | `GreplioAlertResource` | `GreplioAlertService`, `AlertNotificationDispatcherService` | View/acknowledge/resolve/dismiss alerts |
| Reputation Overview | Google Profile Health | `/google-profile-health` | Profile diagnostics (hours/phone/photos/logo/cadence) | `Pages\GoogleProfileHealth` | `GoogleProfileHealthService` | Fix in Google / Add photos / Add logo / Create Google post (cadence only) |
| Review Management | Reviews & A.I. Replies | `/reviews` | Imported reviews + AI reply workflow | `ReviewResource` | `ReviewReplyDraftService`, `ReviewIntelligenceService`, `ReviewSyncService` | Generate/edit/approve/publish replies, triage risk/reportability |
| Review Management | Risk Alerts | `/review-risk-alerts` | Risky review triage | `ReviewRiskAlertResource` | `ReviewRiskClassifier`, `ReviewRiskAlertService`, `ReviewRiskTriageService` | Triage, resolve/dismiss, open review, copy reply |
| Review Management | Reportable Reviews | `/review-reportability-analyses` | Google policy report guidance | `ReviewReportabilityAnalysisResource` | `ReviewReportabilityService` + analyzers, `GoogleReviewCategoryGate` | Inspect, report now, mark resolved, export |
| Growth Assets | QR Review Assets | `/review-request-assets` | Printable QR review signs | `ReviewRequestAssetResource` | `ReviewRequestAssetService`, `ReviewRequestReviewLinkResolver`, `QrScanMetricsService` | Create/edit/print QR assets, view scan counts |
| Growth Assets | Review Requests | `/review-request-campaigns` | Review-request campaigns | `ReviewRequestCampaignResource` | `ReviewRequestCampaignService`, `ReviewRequestSendingReadinessService`, `SendReviewRequestCampaignJob` | Create/edit campaigns, import CSV, send/schedule |
| Content | Ideas & Sources | `/location-content-ideas` | Customer-provided ideas/sources/photos | `LocationContentIdeaResource` | `LocationContentIdea` model + Spatie media | Add/edit/archive sources, upload photos, create Google post, edit Business Facts |
| Content | Suggestions | `/location-seo-suggestions` | Curated content ideas (publishable topics) | `LocationSeoSuggestionResource` | `LocationSeoSuggestionQueueService`, `LocationSeoSuggestionService` | Create Google post, review verify-first, copy/status/regenerate/archive |
| Google Posts | Google Posts | `/google-posts` | Google post drafts/ready/scheduled/published | `GooglePostResource` | `BundleGooglePostPublisher`, `GooglePostTextGenerator`, `GooglePostImageGenerator` | Create, AI text/image, review/edit, publish/schedule, check status |
| Operations | Staff Tasks | `/reputation-tasks` | Assigned operational tasks | `ReputationTaskResource` | `ReputationTaskService`, `ReputationTaskEscalationService` | Create/assign/complete/reopen/skip tasks |
| Operations | Staff Schedules | `/staff-working-schedules` | Per-user working hours | `StaffWorkingScheduleResource` | `StaffWorkingSchedule` model | Configure days/hours/timezone per user |
| Operations | Notifications | `/alert-notification-deliveries` | Notification inbox + delivery log | `AlertNotificationDeliveryResource` | `InAppNotificationService`, `GreplioNotificationDeliveryService` | View/mark read/dismiss notifications, retry failed |
| Settings | Brand Voice | `/brand-voice-settings` | Reply/content tone control | `BrandVoiceSettingResource` | `BrandVoiceSettingsService` | Create/edit tone + response length + business context |
| Settings | Notification Preferences | `/alert-notification-preferences` | Channel/event preferences | `AlertNotificationPreferenceResource` | `AlertNotificationPreferenceService`, `GreplioNotificationRoutingService` | Configure in-app/email/SMS/Slack/Teams per event |
| Settings | Advanced Monitoring | `/advanced-monitoring` | Provider/sync diagnostics | `Pages\AdvancedMonitoring` | `DataForSeoDiagnosticsLogger`, provider clients | Inspect health, live checks, policy cache, JSON details |
| Team Management | Users | `/users` | Workspace users + roles | `Pages\Users` | `TenantPermissionService`, `UserService` | Manage users, roles, location assignment |
| Team Management | Invitations | `/invitations` | Invite teammates | `InvitationResource` | `PendingInvitationLocationAssignmentService` | Create/resend/edit invitations |
| Team Management | Teams | `/teams` | Teams for location assignment | `TeamResource` | `TeamService` | Create/edit teams, assign members |
| Team Management | Roles | `/roles` | Role/permission management | `RoleResource` | `TenantPermissionService` | Create/edit roles and permissions |
| Billing | Subscriptions | `/subscriptions` | Plan/status management | `SubscriptionResource` | SaaSykit `SubscriptionService` + Lemon Squeezy | View/change/cancel/add discount |
| Billing | Orders | `/orders` | Order history | `OrderResource` | SaaSykit `OrderService` | View orders |
| Billing | Transactions | `/transactions` | Payment transactions | `TransactionResource` | SaaSykit `TransactionService` | View transactions |
| Documentation | Setup Greplio | `/setup-greplio` | Guided first-time setup | `Pages\SetupGreplio` | `GreplioOnboardingChecklistService` | Complete checklist, add location, connect Google |
| Documentation | How Greplio Works | `/greplio-documentation` | Plain-language product guide | `Pages\GreplioDocumentation` | — | Read guidance |
| Referrals | Referrals | `/referrals` | Referral program | `ReferralResource` | SaaSykit `ReferralService` | Copy referral link, view stats |
| Referrals | Referral Rewards | `/referral-rewards` | Referral rewards | `ReferralRewardResource` | SaaSykit referral services | View rewards |

## Hidden / support / admin routes (still routable)

| Resource | Route | Why hidden |
| --- | --- | --- |
| Business Facts (Location Growth Plans) | `/location-growth-plans` | Reached from Ideas & Sources; guardrail records |
| Business Profile Snapshots | `/business-profile-snapshots` | Support/audit (official Google profile data) |
| Business Profile Sync Runs | `/business-profile-sync-runs` | Support/audit |
| Review Sync Runs | `/review-sync-runs` | Support/audit |
| Google Live Checks | `/google-live-checks` | Support/audit |
| Location Monitoring Settings | `/location-monitoring-settings` | Support; automation defaults |
| AI Reply Settings | `/ai-reply-settings` | Support; model/approval configuration |
| Industry Onboarding Settings | `/industry-onboarding-settings` | Support; industry packs |
| Review Reply Drafts | `/review-reply-drafts` | Workflow lives in Reviews |
| Review Reply Approvals | `/review-reply-approvals` | Magic-link workflow; approval records |
| Review Request Templates | `/review-request-templates` | Campaigns manage templates inline |
| Review Request Recipients | `/review-request-recipients` | Campaign-scoped recipient management |
| Review Request Sending Settings | `/review-request-sending-settings` | Email/SMS/Slack/Teams config |
| Social Destinations | `/social-destinations` | Support; deterministic routing internals |
| Location SEO Event Opportunities | `/location-seo-event-opportunities` | Raw event discovery (support) |
| Location SEO Event Post Ideas | `/location-seo-event-post-ideas` | Support |
| Location SEO Event Posts | `/location-seo-event-posts` | Legacy route, kept for support |
| Google Content (compatibility) | `/google-content` | Landing page replaced by direct sidebar navigation |
| Tenant Settings | `/tenant-settings` | SaaSykit tenant settings |
| Create Workspace | `/create-workspace` | Onboarding flow |
| Admin panel | `/admin` (separate panel) | SaaSykit admin: products, plans, discounts, providers, blog, users, transactions, etc. |

## Non-dashboard public/support routes

- `/review/latest.txt`, `/review/doc.txt`, and ~22 `/review/*-latest.txt` safe
  review artifact routes (public plain-text, no-store).
- `/review-requests/opt-out/{token}` — recipient opt-out.
- `/r/{publicKey}` — QR asset scan redirect (records scan, then redirects to
  Google review URL).
- `/review-reply-approvals/{approval}` (+ `/approve`, `/reject`, `/result`) —
  magic-link reply approval.
- `/webhooks/twilio/review-requests/stop` — SMS STOP compliance webhook.
- `/api/greplio/dataforseo/reviews/pingback` and
  `/api/greplio/dataforseo/business-profiles/pingback` — DataForSEO task
  pingbacks.
- `/api/greplio/bundle-social/webhook` — Bundle webhook intake (not required
  for Google connection/publishing/reconciliation).
- Payment webhooks: `/api/payments-providers/{stripe|paddle|lemon-squeezy|
  creem|polar}/webhook`.
- Checkout/auth/registration/blog/roadmap routes (SaaSykit public shell).

---

# 4. Page-by-Page Documentation

Format per page: customer name, exact DEV URL, purpose, what the customer sees,
current workflow, automatic work, customer actions, AI used, provider data,
provider writes, background jobs, database, canonical services, safety,
original 51135b state, evolution, strengths, manual/static parts, possible
future AI manager box (NOT implemented), main files, tests, inspection URL.

--------------------------------------------------
PAGE: Dashboard

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8

CUSTOMER PURPOSE:
Landing page after login; day-start view of attention items, review operations,
location performance, and getting-started progress.

WHAT CUSTOMER SEES:
Filament dashboard widgets: Getting started (onboarding checklist), Attention
(alerts/tasks needing action), Review operations summary, Location performance
table, Today's priorities, Referrals, Social coverage. Each card links into the
underlying resource.

CURRENT WORKFLOW:
1. Land on Dashboard.
2. Read widgets; open the most important attention item.
3. Navigate to Locations / Reviews / Alerts / Tasks / Overview.

AUTOMATIC WORK:
Widget data computes live from domain records; onboarding progress derived from
workspace state.

CUSTOMER ACTIONS:
Open setup, navigate, act on attention items.

AI USED:
NO (widgets are metric aggregation; no generation).

PROVIDER DATA:
Aggregated counts from synced reviews, profile snapshots, alerts, tasks.

PROVIDER WRITES:
NONE.

BACKGROUND JOBS:
None page-specific (metrics render on request).

DATABASE:
Review, Location, BusinessProfileSnapshot, LocationSeoSnapshot, GreplioAlert,
ReputationTask, ReviewRiskAlert, AlertNotificationDelivery.

CANONICAL SERVICES:
GreplioDashboardMetricsService, LocationScorecardService,
ReviewOperationsMetricsService, GreplioOnboardingChecklistService,
LocationPerformanceTableService.

SAFETY:
Tenant-scoped; widget queries respect location access.

ORIGINAL 51135B:
Same widget-based dashboard (Getting started, Attention, Review operations,
Location performance, Referral, Social coverage).

EVOLUTION SINCE ORIGINAL:
Added Today's priorities widget; metrics derived from new SEO/QR/request data;
onboarding links updated; dashboard full-width layout.

CURRENT STRENGTHS:
Live aggregated view; no stale caches; entry points for every workflow.

CURRENT MANUAL / STATIC PARTS:
Static cards only; no narrative summary, no natural-language status.

POSSIBLE FUTURE AI MANAGER BOX:
Summarize workspace state ("3 reviews need replies, 1 post is ready, 1 location
needs attention") from the same metrics; prepare a short daily briefing;
ask the human to approve any drafted action. Reuses GreplioDashboardMetricsService.

MAIN FILES:
app/Filament/Dashboard/Pages/Dashboard.php,
app/Filament/Dashboard/Widgets/*,
app/Services/Greplio/GreplioDashboardMetricsService.php.

TESTS:
GreplioDashboardMetricsTest, DashboardLocationPerformanceTableTest,
TodaysPrioritiesTest, GreplioOnboardingDashboardTest.

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8
--------------------------------------------------

--------------------------------------------------
PAGE: Locations

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/locations

CUSTOMER PURPOSE:
Manage every monitored business location and its Google connection, sync
status, scorecard, and SEO/QR/request metrics.

WHAT CUSTOMER SEES:
Table: Location, City, Region, Status, Google Business connection, Setup sync
status, Scorecard score/risk level/average rating/unanswered reviews/open risk
alerts, latest SEO post date + days since post, total photos, open suggestion
count, profile completeness, upcoming event count, QR scans/assets, review
requests sent. Header actions: Add location (from Google / manually), Connect
Google, More.

CURRENT WORKFLOW:
1. Add a location from Google (search/confirm) or manually.
2. Connect Google Business Profile for the location.
3. Monitoring sync bootstraps automatically.
4. Open row actions for SEO Suggestions / Growth Plan / sync history / manual
   syncs.

AUTOMATIC WORK:
Review + profile sync after bootstrap; scorecards and SEO metrics computed from
live domain data; initial setup sync run.

CUSTOMER ACTIONS:
Add/edit/delete location, connect Google, choose profile, manual sync buttons,
open SEO/growth links.

AI USED:
NO (page). (Connected workflows use AI elsewhere.)

PROVIDER DATA:
Google Places (add-from-Google), DataForSEO profile/review state, Bundle
connection state.

PROVIDER WRITES:
No writes from this page itself; Connect Google opens OAuth (authorization).

BACKGROUND JOBS:
BootstrapLocationMonitoringJob, DataForSeoReviewSyncJob,
DataForSeoBusinessProfileSyncJob, LocationInitialSetupSyncCommand.

DATABASE:
Location, ExternalLocationIdentity, SocialWorkspace, SocialConnection,
LocationSocialDestination, BusinessProfileSnapshot, LocationSeoSnapshot,
ReviewSyncRun, BusinessProfileSyncRun, ReviewRequestAsset, ReputationTask.

CANONICAL SERVICES:
LocationOnboardingService, LocationConnectionHealthService,
LocationScorecardService, DataForSeoLocationSyncDispatchService,
LocationBootstrapService, LocationEntitlementService.

SAFETY:
Tenant + location scoping; location-add entitlement (plan limits); Google
identity verification.

ORIGINAL 51135B:
Same resource; technical provider/sync columns visible; same add/connect/sync
actions.

EVOLUTION SINCE ORIGINAL:
Scorecard/SEO/QR/request columns added; connection states simplified to
customer-facing labels; hidden technical columns; Google binding integrity
guardrails.

CURRENT STRENGTHS:
One place for all location operations; clear connection status; actionable
metrics.

CURRENT MANUAL / STATIC PARTS:
No per-location narrative; no proactive "what to do next" for a location.

POSSIBLE FUTURE AI MANAGER BOX:
"Location health briefing": summarize connection state, stale data, open
alerts, and overdue tasks per location; propose next action; ask approval to
sync or create tasks. Reuses LocationScorecardService + connection health.

MAIN FILES:
app/Filament/Dashboard/Resources/Locations/LocationResource.php,
app/Filament/Dashboard/Resources/Locations/Tables/LocationsTable.php,
Pages/{ListLocations,ViewLocation,EditLocation,CreateLocation,AddLocationFromGoogle,
ConnectGoogleForLocation}.php.

TESTS:
GreplioLocationResourceTest, LocationFoundationTest, LocationViewPageTest,
LocationOnboardingServiceTest, LocationConnectionHealthServiceTest,
LocationScorecardServiceTest, SeamlessAddLocationGoogleConnectionTest.

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/locations
--------------------------------------------------

--------------------------------------------------
PAGE: Location detail

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/locations/{location}

CUSTOMER PURPOSE:
Full view of one location: profile facts, connection, scorecard, social
accounts, team/user assignments, external identities.

WHAT CUSTOMER SEES:
Infolist (name, status, address, Google data), scorecard, connection state,
relation managers (External Location Identities, Social Accounts, Team
Assignments, User Assignments).

CURRENT WORKFLOW:
1. Open a location row.
2. Inspect profile/connection/scorecard.
3. Open Connect Google / edit / SEO / tasks from actions.

AUTOMATIC WORK:
Scorecard and connection state computed live.

CUSTOMER ACTIONS:
View, edit, connect, assign teams/users.

AI USED:
NO.

PROVIDER DATA / WRITES:
Reads: Google Places/DataForSEO state. Writes: none directly.

BACKGROUND JOBS:
Location-level sync jobs as above.

DATABASE:
Location + related models above.

CANONICAL SERVICES:
LocationScorecardService, LocationConnectionHealthService,
LocationOnboardingProgressService.

SAFETY:
Tenant + permission checks; MANAGE_LOCATION_IDENTITIES for identity work.

ORIGINAL 51135B:
View page existed with same relation managers.

EVOLUTION SINCE ORIGINAL:
Added scorecard, onboarding progress, connection state simplification.

MAIN FILES:
app/Filament/Dashboard/Resources/Locations/Pages/ViewLocation.php,
Schemas/LocationInfolist.php.

TESTS:
LocationViewPageTest, LocationInfolistTest, LocationScorecardLocationPageTest.

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/locations/9
--------------------------------------------------

--------------------------------------------------
PAGE: Connect Google

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/locations/{location}/connect-google

CUSTOMER PURPOSE:
Connect the location to its Google Business Profile through Bundle.social OAuth
and explicitly verify the exact profile used for writes.

WHAT CUSTOMER SEES:
Connection status, "Connect Google" (OAuth), profile selection ("Use this
profile"), confirmation requirement, connected-profile label, change/disconnect
actions, conflict banner when multiple bindings exist.

CURRENT WORKFLOW:
1. Open Connect Google for a location.
2. Authorize the Bundle/Google workspace (OAuth through Bundle portal).
3. Choose the correct Google Business Profile from returned accounts.
4. Confirm the exact profile; a verified LocationSocialDestination is created.
5. Conflict/unverified states show safe messages and block publishing.

AUTOMATIC WORK:
OAuth reconciliation after return; binding verification and integrity checks;
workspace provisioning (EnsureTenantSocialWorkspacesJob).

CUSTOMER ACTIONS:
Authorize, choose profile, confirm, change/disconnect.

AI USED:
NO.

PROVIDER DATA:
Bundle workspaces/teams, connected Google accounts, GBP profiles.

PROVIDER WRITES:
OAuth authorization + destination verification state (no content writes).

BACKGROUND JOBS:
EnsureTenantSocialWorkspacesJob, ReconcileSocialWorkspaceJob,
ProcessSocialWebhookEventJob (webhook intake).

DATABASE:
SocialWorkspace, SocialConnection, SocialDestination, LocationSocialDestination,
SocialAuditEvent, SocialWebhookEvent.

CANONICAL SERVICES:
BundleSocialPortalService, SocialConnectionService,
BundleGoogleBusinessConnectionService, LocationSocialDestinationResolver,
GoogleBusinessBindingIntegrityService, SocialWorkspaceService.

SAFETY:
Exact verified binding (LocationSocialDestination status verified), unique
verified_binding_key constraint (one active verified binding per GBP), no
fuzzy/first-available fallback, cross-tenant isolation, conflict fail-closed.

ORIGINAL 51135B:
Same Bundle OAuth/connection flow; provider internals exposed; no
single-active-verified-binding invariant.

EVOLUTION SINCE ORIGINAL:
Step 3.7 binding integrity: explicit "Use this profile" confirmation,
unique verified binding per GBP, conflict handling, shared publish gate for
posts and review replies, synthetic destination guard.

CURRENT STRENGTHS:
Deterministic destination routing; wrong-profile risk effectively eliminated
at the gate.

CURRENT MANUAL / STATIC PARTS:
Customer must choose and confirm; no automation of profile selection (by
design).

POSSIBLE FUTURE AI MANAGER BOX:
Connection assistant: explain why a location is not publishable, detect
conflicts and safe next steps, prepare "choose this profile" suggestions with
evidence (matching name/address), always require human confirmation.

MAIN FILES:
app/Filament/Dashboard/Resources/Locations/Pages/ConnectGoogleForLocation.php,
app/Services/Greplio/BundleSocial/*.

TESTS:
BundleGbpConnectionUxTest, GoogleProfileBindingStep37Test,
BundleGoogleBusinessConnectionReconciliationTest, ConnectGoogleBusinessUxSimplificationTest,
SocialWorkspaceFoundationTest, SocialWorkspaceResetTest.

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/locations/30/connect-google
--------------------------------------------------

--------------------------------------------------
PAGE: Overview

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/overview

CUSTOMER PURPOSE:
Full reputation overview across all locations: ranking, ratings, review
totals, risks, tasks, profile data, location comparison.

WHAT CUSTOMER SEES:
Location ranking/scorecards; rating/review totals from official profile data;
risk/task summaries; onboarding state messaging; period/scope filters.

CURRENT WORKFLOW:
1. Open Overview.
2. Select period/location scope.
3. Inspect per-location performance and open the relevant resource.

AUTOMATIC WORK:
Metrics computed live from Review, Location, BusinessProfileSnapshot,
LocationSeoSnapshot, ReviewRiskAlert, ReputationTask.

CUSTOMER ACTIONS:
Interpret, filter, navigate.

AI USED:
NO.

PROVIDER DATA:
Latest official profile snapshots + synced review rows.

PROVIDER WRITES:
NONE.

BACKGROUND JOBS:
None page-specific.

DATABASE:
Location, BusinessProfileSnapshot, LocationSeoSnapshot, Review,
ReviewRiskAlert, ReputationTask.

CANONICAL SERVICES:
GreplioDashboardMetricsService, LocationScorecardService.

SAFETY:
Location-scoped; tenant isolation.

ORIGINAL 51135B:
Original Overview page with location ranking/health context.

EVOLUTION SINCE ORIGINAL:
Scorecards, SEO data, setup messaging, period filters improved.

CURRENT STRENGTHS:
Single cross-location reputation view.

CURRENT MANUAL / STATIC PARTS:
Numbers only; no natural-language summary; no automated explanation of
changes.

POSSIBLE FUTURE AI MANAGER BOX:
HQ summary: "Overall rating held, 3 locations gained stars, 2 lost; top issue
is unanswered reviews at X." Reuses overview metrics.

MAIN FILES:
app/Filament/Dashboard/Pages/Overview.php,
resources/views/filament/dashboard/pages/overview.blade.php.

TESTS:
OverviewPageTest, GreplioReputationOverviewTest.

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/overview
--------------------------------------------------

--------------------------------------------------
PAGE: HQ Reports

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/weekly-reports

CUSTOMER PURPOSE:
Generate and view owner/HQ reputation reports (daily/weekly/monthly/custom,
all/single/selected locations).

WHAT CUSTOMER SEES:
Report list with period type, location scope, status, delivery state;
generate action; report detail with summary text, metrics, recommended
actions; delivery log.

CURRENT WORKFLOW:
1. Generate HQ report (period + location scope) or wait for Monday 08:00.
2. View report details.
3. Deliver via email/Slack/Teams or view in-app.

AUTOMATIC WORK:
Weekly report generation + delivery scheduled Mondays 08:00; delivery
channels per tenant settings.

CUSTOMER ACTIONS:
Generate custom reports, view/export, configure delivery.

AI USED:
NO (metrics-based summary text; deterministic recommended actions).

PROVIDER DATA:
Domain metrics only.

PROVIDER WRITES:
NONE.

BACKGROUND JOBS:
SendWeeklyReportsCommand (weeklyOn(1, 08:00)).

DATABASE:
WeeklyReport, WeeklyReportDelivery.

CANONICAL SERVICES:
WeeklyReportService, ReputationReportService, WeeklyReportDeliveryService,
HqReportLocationScopeService.

SAFETY:
Location scope permission check; tenant isolation.

ORIGINAL 51135B:
Same resource/service.

EVOLUTION SINCE ORIGINAL:
Delivery channels, location scope, HqReportLocationScopeService tests.

CURRENT STRENGTHS:
Deterministic, explainable reports; export.

CURRENT MANUAL / STATIC PARTS:
Template-like summary text; no narrative AI commentary.

POSSIBLE FUTURE AI MANAGER BOX:
HQ Manager: draft a weekly narrative (wins, risks, actions) from existing
metrics and recommended actions; human approves before delivery.

MAIN FILES:
app/Filament/Dashboard/Resources/WeeklyReports/*,
app/Services/Greplio/WeeklyReportService.php,
app/Services/Greplio/ReputationReportService.php.

TESTS:
WeeklyReportServiceTest, WeeklyReportScheduledCommandTest,
WeeklyReportDeliveryChannelsTest, HqReportExportTest, HqReportLocationScopeTest.

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/weekly-reports
--------------------------------------------------

--------------------------------------------------
PAGE: Alerts

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/greplio-alerts

CUSTOMER PURPOSE:
See the Greplio alert feed (new/low/risky reviews, unanswered thresholds,
sync failures, profile issues, task overdue, no-new-reviews).

WHAT CUSTOMER SEES:
Alert table (type, severity, status, location, title), details page, dismiss/
acknowledge/resolve actions, navigation badge for open alerts.

CURRENT WORKFLOW:
1. Alerts created automatically from domain events.
2. Customer opens alert, reviews linked record, resolves/dismisses.

AUTOMATIC WORK:
GreplioAlertService.generateAlertsFromReview / risk alert / reply draft /
sync runs / snapshots / tasks / scorecards / no-new-reviews.

CUSTOMER ACTIONS:
Acknowledge, resolve, dismiss, open linked record.

AI USED:
NO (alert generation is deterministic).

PROVIDER DATA:
Synced reviews/profile snapshots (alerts react to them).

PROVIDER WRITES:
NONE.

BACKGROUND JOBS:
Alerts generated within sync/analysis flows and daily monitoring.

DATABASE:
GreplioAlert, AlertNotificationDelivery.

CANONICAL SERVICES:
GreplioAlertService, AlertNotificationDispatcherService.

SAFETY:
Tenant/location scoping; dedup by alert_key.

ORIGINAL 51135B:
Same alert resource/service.

EVOLUTION SINCE ORIGINAL:
More alert types; notification routing; location guards.

CURRENT STRENGTHS:
Deterministic feed; notification routing.

CURRENT MANUAL / STATIC PARTS:
No prioritization narrative; no grouping by impact.

POSSIBLE FUTURE AI MANAGER BOX:
Alert triage summary ("2 critical, 3 warnings — all from review sync") with
grouped actions; prepare replies/tasks, require approval to create.

MAIN FILES:
app/Filament/Dashboard/Resources/GreplioAlerts/*,
app/Services/Greplio/GreplioAlertService.php.

TESTS:
GreplioAlertResourceTest, GreplioAlertServiceTest,
AlertNotificationLocationGuardTest.

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/greplio-alerts
--------------------------------------------------

--------------------------------------------------
PAGE: Google Profile Health

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/google-profile-health

CUSTOMER PURPOSE:
"What is missing, stale, or incomplete on my Google Business Profile?" —
diagnostic profile hygiene, separate from content.

WHAT CUSTOMER SEES:
Table: Location | Health issue | Why it matters | Recommended action | Status
(Needs attention). Concrete wording: "Website missing", "Phone number missing",
"Missing business hours", "Add current photos", "Add a logo", "No Google posts
yet". "Create Google post" only for posting-cadence issues; "Fix in Google" /
"Add photos" / "Add logo" text actions for the rest.

CURRENT WORKFLOW:
1. Health issues derived from the latest LocationSeoSnapshot per accessible
   location (grounded-only; no snapshot => no issue).
2. Customer fixes profile fields in Google or creates a cadence post.

AUTOMATIC WORK:
Snapshot pipeline (daily), issue derivation, cadence calculation with
effectiveDaysSinceLatestPost (never negative).

CUSTOMER ACTIONS:
Fix in Google, add photos/logo, publish a current business update.

AI USED:
NO (deterministic diagnostics).

PROVIDER DATA:
LocationSeoSnapshot (DataForSEO-derived): missing_profile_fields, total_photos,
main_image_present, logo_present, posts_count, days_since_latest_post,
profile_completeness_score, synced_at.

PROVIDER WRITES:
NONE from this page.

BACKGROUND JOBS:
SyncLocationSeoDataJob (daily), GenerateLocationSeoSuggestionsJob,
DiscoverLocationSeoEventsJob (feeding snapshots/suggestions).

DATABASE:
LocationSeoSnapshot, LocationSeoSuggestion (legacy health rows),
Location, LocationBusinessPost.

CANONICAL SERVICES:
GoogleProfileHealthService, LocationSeoSnapshotService.

SAFETY:
Location access scoping; grounded-only claims; generic completeness row
suppressed when specific issues exist; cadence uses corrected positive age.

ORIGINAL 51135B:
No customer page; data lived inside mixed Location SEO Suggestions and hidden
Business Profile Snapshots.

EVOLUTION SINCE ORIGINAL:
Step 5 created the dedicated page; 5.1 fixed redundancy/wording; 5.2 fixed
reversed cadence sign and made consumers normalize.

CURRENT STRENGTHS:
Clear separation of diagnostics from content; concrete actions; no invented
issues.

CURRENT MANUAL / STATIC PARTS:
Static diagnosis; no repair tracking; no "what happens next".

POSSIBLE FUTURE AI MANAGER BOX:
Profile Manager: summarize the biggest profile gaps, estimate impact
(e.g. missing hours affect searches), prepare checklist + post for cadence,
ask approval before creating anything.

MAIN FILES:
app/Services/Greplio/GoogleProfileHealthService.php,
app/Filament/Dashboard/Pages/GoogleProfileHealth.php,
resources/views/filament/dashboard/pages/google-profile-health.blade.php.

TESTS:
ContentSuggestionsProfileHealthStep5Test, ContentSuggestionQualityStep51Test,
ProfileHealthCadenceStep52Test.

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/google-profile-health
--------------------------------------------------

--------------------------------------------------
PAGE: Ideas & Sources

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/location-content-ideas

CUSTOMER PURPOSE:
One place where the business gives Greplio accurate information, photos, and
ideas it may use when preparing Google content ("what Greplio knows about the
business").

WHAT CUSTOMER SEES:
Table: Idea/Source | Type | Location | Photos | Available until | Priority |
Status (Available / Use soon / Used / Expired / Archived). Header: "+ Add idea
or source" and "Business facts". Filters: Location, Status.

CURRENT WORKFLOW:
1. Add a source (type: business_information, service, product, offer, event,
   update_news, content_idea, other) with photos (JPEG/PNG/WebP, multiple).
2. Mark availability window and priority; confirm marketing approval.
3. "Create Google post" hands off to the composer with provenance
   (?idea_id=<id>), location preselected, every idea photo offered.
4. "Business facts" opens Location Growth Plans for that location.

AUTOMATIC WORK:
Photos stored via Spatie Media Library; source status derived; no generation.

CUSTOMER ACTIONS:
Add/edit/archive sources, upload photos, mark used, create Google post, edit
business facts.

AI USED:
NO (page); source content is AI grounding input elsewhere.

PROVIDER DATA:
None external (customer-owned data).

PROVIDER WRITES:
NONE.

BACKGROUND JOBS:
None.

DATABASE:
LocationContentIdea (+ media collection `idea_photos`).

CANONICAL SERVICES:
LocationContentIdeaResource; LocationGrowthPlan (Business Facts) underneath.

SAFETY:
Tenant/location scoping; marketing-approval flag; photos public disk only for
Greplio-hosted URLs.

ORIGINAL 51135B:
No free-form sources page; only Location Growth Plans (manual guardrails).

EVOLUTION SINCE ORIGINAL:
Step 1 built the resource; Step 2/2.5 navigation changes; Step 3 provenance +
photo options in composer; Step 5 confirmed it stays separate from health.

CURRENT STRENGTHS:
Customer controls the source of truth; photos available for posts; explicit
approval flags.

CURRENT MANUAL / STATIC PARTS:
No auto-suggestions from sources; no enrichment.

POSSIBLE FUTURE AI MANAGER BOX:
Source intake assistant: validate/classify new sources, flag contradictions
with Business Facts, prepare post drafts from approved sources; approval
required before any post is created.

MAIN FILES:
app/Filament/Dashboard/Resources/LocationContentIdeas/*,
app/Models/LocationContentIdea.php.

TESTS:
GoogleContentStep1Test, GoogleContentStep2Test, GoogleContentStudioIdeaTest,
ContentSuggestionsProfileHealthStep5Test (unchanged page).

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/location-content-ideas
--------------------------------------------------

--------------------------------------------------
PAGE: Business Facts (Location Growth Plans; hidden route)

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/location-growth-plans

CUSTOMER PURPOSE:
Long-term approved services, products, offers, and recurring events per
location that Greplio may safely reference when preparing content (guardrails).

WHAT CUSTOMER SEES:
Table/forms: location, counts, status (Empty / Needs details / Ready / Expired),
active window, guardrail tags, starter ideas from existing Greplio data.

CURRENT WORKFLOW:
Reached from Ideas & Sources ("Business facts" / per-source "Edit business
facts"); customer maintains guardrails manually; generator consumes them as
approved-facts context.

AUTOMATIC WORK:
None (manual guardrail records; status derived).

CUSTOMER ACTIONS:
Add/edit/delete business facts per location.

AI USED:
NO (page); facts are grounding input for generators.

PROVIDER DATA / WRITES:
None.

BACKGROUND JOBS:
None.

DATABASE:
LocationGrowthPlan.

CANONICAL SERVICES:
LocationGrowthPlanResource (hidden from nav).

SAFETY:
Location scoping; used only as approved-facts grounding; never auto-invents.

ORIGINAL 51135B:
Same manual growth-plan guardrail records.

EVOLUTION SINCE ORIGINAL:
Hidden from primary navigation; location preselect via ?location_id=;
starter-ideas section.

CURRENT STRENGTHS:
Explicit approval boundary for facts used in AI content.

CURRENT MANUAL / STATIC PARTS:
Entirely manual.

POSSIBLE FUTURE AI MANAGER BOX:
Facts keeper: propose additions from verified profile data/ideas, flag
conflicts/expiry, require human confirmation.

MAIN FILES:
app/Filament/Dashboard/Resources/LocationGrowthPlans/*.

TESTS:
LocationGrowthPlanResourceTest, GoogleContentStep1Test.

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/location-growth-plans
--------------------------------------------------

--------------------------------------------------
PAGE: Suggestions (Content Suggestions)

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/location-seo-suggestions

CUSTOMER PURPOSE:
"Useful content ideas Greplio found for what you can publish next." Publishable
topics only; profile health lives elsewhere.

WHAT CUSTOMER SEES:
Curated queue (3–5 best per location): Location | Suggestion (topic) | Type |
Why now | Status | primary action (Create Google post / Review & create post) +
More. Count cards: Best content ideas / Ready for a post / Verify first.

CURRENT WORKFLOW:
1. Daily generation produces suggestions (rule-based + optional OpenAI).
2. Curation service picks the best 3–5 per location (dedup, freshness, ranking,
   permissions).
3. Customer creates a Google post (provenance + verify-first warning) or
   reviews/copies/regenerates.

AUTOMATIC WORK:
Generation (scheduled), curation/dedup/ranking, cadence-meta exclusion,
verify-first classification.

CUSTOMER ACTIONS:
Create Google post, review verify-first, copy, status change, regenerate,
location filter, archive.

AI USED:
YES for generation (see AI inventory): OpenAiLocationSeoGenerator + fallback
RuleBasedLocationSeoGenerator; configured via `location_seo_ai_enabled`,
`location_seo_model`.

PROVIDER DATA:
LocationSeoSnapshot, event opportunities, seasonal calendar, growth plans,
content ideas, review themes, posting cadence.

PROVIDER WRITES:
NONE.

BACKGROUND JOBS:
SyncLocationSeoDataJob, DiscoverLocationSeoEventsJob,
GenerateLocationSeoSuggestionsJob (daily chain).

DATABASE:
LocationSeoSuggestion (+ events), LocationSeoSnapshot, LocationSeoEventOpportunity,
LocationContentIdea, LocationGrowthPlan.

CANONICAL SERVICES:
LocationSeoSuggestionService, LocationSeoSuggestionQueueService,
RuleBasedLocationSeoGenerator, OpenAiLocationSeoGenerator,
LocationSeoEventPostDraftService.

SAFETY:
Content-only types; cadence-meta instructions excluded; near-duplicate dedup;
verify-first never treated as fact; tenant/location scoping.

ORIGINAL 51135B:
Mixed Location SEO Suggestions queue (all types incl. health).

EVOLUTION SINCE ORIGINAL:
Step 4 curation; Step 5 content-only; Step 5.1 quality (multilingual meta
classifier, theme dedup, counts); Step 5.2 cadence semantics.

CURRENT STRENGTHS:
Small useful queue; provenance; verify-first discipline.

CURRENT MANUAL / STATIC PARTS:
No auto-drafting from suggestions (customer clicks); no scheduling.

POSSIBLE FUTURE AI MANAGER BOX:
Content Manager: rank today's best ideas with reasons, prepare 1–2 drafts
grounded in sources/facts, ask approval before creating posts.

MAIN FILES:
app/Filament/Dashboard/Resources/LocationSeoSuggestions/*,
app/Services/Greplio/LocationSeoSuggestionQueueService.php.

TESTS:
LocationSeoSuggestionCurationStep4Test, LocationSeoSuggestionResourceTest,
ContentSuggestionsProfileHealthStep5Test, ContentSuggestionQualityStep51Test.

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/location-seo-suggestions
--------------------------------------------------

--------------------------------------------------
PAGE: Google Posts (list)

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/google-posts

CUSTOMER PURPOSE:
Operational workspace for Google Business Profile posts: drafts, ready,
scheduled, publishing, published, needs attention.

WHAT CUSTOMER SEES:
Table: Location | Title | Type | Language | Image | Status badge (Draft /
Ready to publish / Scheduled / Publishing / Published / Needs attention /
Archived) | Scheduled time (local tz) | actions. Filters by status
(Active/Drafts/Ready/Scheduled/Published/Needs attention/All) + location.
Header: "+ Create Google post".

CURRENT WORKFLOW:
1. Create post (from scratch, from Idea, or from Suggestion).
2. Compose text (manual or AI), choose image (upload/AI/source photo), optional
   CTA/event/offer, language, publish now or schedule.
3. Preview, confirm, publish (explicit confirmation).
4. Track status; reconciliation confirms published.

AUTOMATIC WORK:
Status reconciliation every 5 minutes (greplio:reconcile-google-posts);
provider status mapping; scheduled post handoff.

CUSTOMER ACTIONS:
Create, edit, generate text/image, publish, schedule, check status, archive.

AI USED:
YES: GooglePostTextGenerator (Responses API), GooglePostImageGenerator
(gpt-image-2 default; legacy gpt-image-1 images preserved). See AI inventory.

PROVIDER DATA:
BusinessProfileSnapshot grounding, business type, sources/suggestions, review
evidence, brand voice.

PROVIDER WRITES:
Bundle media upload + Bundle create-post only after explicit publish
confirmation; no auto-posting.

BACKGROUND JOBS:
GreplioReconcileGooglePostsCommand (every 5 minutes, withoutOverlapping);
GreplioGooglePostPublishCommand (CLI).

DATABASE:
LocationSeoSuggestion (post-type rows with publish fields), media collection
`post_image`, Bundle ids (provider_post_id, bundle_upload_id,
bundle_media_url).

CANONICAL SERVICES:
BundleGooglePostPublisher, BundleSocialPostClient, GooglePostTextGenerator,
GooglePostImageGenerator, GoogleBusinessBindingIntegrityService,
LocationSocialDestinationResolver.

SAFETY:
Verified exact destination required; synthetic ids rejected; text <= 1500;
image required, <= 5 MB, min 250x250; CTA URL validation; no duplicate
submissions; customer-safe failures; no raw Bundle payloads shown.

ORIGINAL 51135B:
Location SEO Event Posts raw discovery view; no publishing.

EVOLUTION SINCE ORIGINAL:
Full composer (Steps 3–3.6), binding integrity (3.7), preflight (3.8),
first live publication + verification (3.9), then Steps 4–5.2 kept it stable.

CURRENT STRENGTHS:
Complete human-in-the-loop publish pipeline; proven live end-to-end.

CURRENT MANUAL / STATIC PARTS:
Every publish is human-initiated; no auto-scheduling of suggestions.

POSSIBLE FUTURE AI MANAGER BOX:
Content Manager: summarize pipeline state (drafts ready, scheduled, needs
attention), propose next best post from Suggestions, prepare draft + image,
ask approval before publishing/scheduling.

MAIN FILES:
app/Filament/Dashboard/Resources/GooglePosts/GooglePostResource.php,
Pages/{CreateGooglePost,EditGooglePost,ListGooglePosts}.php,
app/Services/Greplio/BundleGooglePostPublisher.php.

TESTS:
GooglePostsStep3Test, GooglePostRuntimeStep36Test, GoogleProfileBindingStep37Test,
GoogleBusinessPostWorkflowTest, GoogleContentStudioPostTest.

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/google-posts
--------------------------------------------------

--------------------------------------------------
PAGE: Create Google Post

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/google-posts/create
(from Idea: `?idea_id=<id>`; from Suggestion: `?suggestion_id=<id>`)

CUSTOMER PURPOSE:
Compose a complete, reviewable Google Business post before any publish.

WHAT CUSTOMER SEES:
Composer steps: Location → Source (Manual / Idea / Suggestion with provenance
and verify-first warning) → Post text (manual or Generate with AI / Improve) →
Image (Upload / Generate with AI / Choose source photo / URL for Greplio-hosted)
→ CTA (BOOK/ORDER/SHOP/LEARN_MORE/SIGN_UP/CALL + URL) → Event/Offer fields →
Language (default from location) → Publishing (Publish now / Schedule in
location timezone) → Preview.

CURRENT WORKFLOW:
1. Choose/create source or start Manual.
2. Write or AI-generate text; select/generate image; optional CTA/event/offer.
3. Preview exact text + image + timing.
4. Save as Draft/Ready or publish now/schedule with confirmation.

AUTOMATIC WORK:
AI text/image generation on click; language default; timezone conversion;
image storage; grounding context assembly.

CUSTOMER ACTIONS:
All composition choices; explicit publish/schedule confirmation.

AI USED:
YES (text + image generators).

PROVIDER DATA / WRITES:
Reads grounding data; writes only on publish (Bundle upload + create).

BACKGROUND JOBS:
Reconciliation (after submission).

DATABASE:
LocationSeoSuggestion create with post fields.

CANONICAL SERVICES:
GooglePostTextGenerator, GooglePostImageGenerator, BundleGooglePostPublisher.

SAFETY:
Grounding rules (no invented claims); image safety (no fake people, no
before/after, no baked-in text); 5 MB/250x250 image; CTA validation; verify-first
preserved.

ORIGINAL 51135B:
No composer.

EVOLUTION SINCE ORIGINAL:
Steps 3–3.6 full composer; Step 3.6 runtime fixes.

MAIN FILES:
app/Filament/Dashboard/Resources/GooglePosts/Pages/CreateGooglePost.php.

TESTS:
GooglePostsStep3Test, GooglePostRuntimeStep36Test, GoogleContentStudioPostTest.

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/google-posts/create?suggestion_id=3205
--------------------------------------------------

--------------------------------------------------
PAGE: Review / Edit Google Post

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/google-posts/{record}/edit

CUSTOMER PURPOSE:
Review and edit an existing post before/after scheduling or publishing.

WHAT CUSTOMER SEES:
Same composer fields as create, plus status, provider ids (hidden from ordinary
customers), publish state, reconciliation history, primary action per state
(Review & publish / Schedule / Check status / View status).

CURRENT WORKFLOW:
1. Open post; edit text/image/CTA/schedule.
2. Publish now (confirmation) or schedule.
3. Check status (manual) or wait for automatic reconciliation.

AUTOMATIC WORK:
Reconciliation; image upload invalidation on change; failure state handling.

CUSTOMER ACTIONS:
Edit, publish, schedule, check, archive.

AI USED:
YES (on-demand text/image generation).

PROVIDER DATA / WRITES:
Bundle state read on check/reconcile; writes only on explicit publish.

BACKGROUND JOBS:
GreplioReconcileGooglePostsCommand.

DATABASE:
LocationSeoSuggestion publish fields.

CANONICAL SERVICES:
BundleGooglePostPublisher.

SAFETY:
State-aware actions; no duplicate submissions; failed_retryable without
provider_post_id; image replacement invalidates upload.

ORIGINAL 51135B:
No edit/publish path.

MAIN FILES:
app/Filament/Dashboard/Resources/GooglePosts/Pages/EditGooglePost.php.

TESTS:
GooglePostRuntimeStep36Test, GoogleBusinessPostWorkflowTest.

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/google-posts/3114/edit
--------------------------------------------------

--------------------------------------------------
PAGE: Reviews & A.I. Suggested Replies

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/reviews

CUSTOMER PURPOSE:
Review imported Google reviews and act on them with safe AI-suggested replies;
publish only after human review.

WHAT CUSTOMER SEES:
Full-width table: Location | Rating | Review | Suggested Reply | Reply Status
(hidden by default) | Received. "View" filter defaulting to "Needs action";
"All reviews" restores full inbox. One primary button per row: Generate reply /
Review reply / Review issue / View reply / View, plus a More menu
(risk handoff, reportability handoff, copy, open original review, bulk
analyze/generate). Columns risk/reportable remain toggleable hidden.

CURRENT WORKFLOW:
1. Review imported automatically; analysis + draft generation runs on import.
2. Needs-reply rows: click Generate reply (per-row safe AI draft).
3. Ready rows: open slide-over, review/edit draft, mark ready, publish with
   confirmation.
4. Blocked rows: Review issue → Risk Alerts handoff.
5. Published rows show View reply; owner reply detection prevents duplicates.

AUTOMATIC WORK:
DataForSEO import; risk classification; analysis; reportability analysis;
draft generation (when enabled); alerts; reply-status derivation.

CUSTOMER ACTIONS:
Generate, edit, approve, publish, triage risk/reportability, bulk actions.

AI USED:
YES (reply drafts): OpenAiReviewReplyGenerator with rule-based fallback
(see AI inventory).

PROVIDER DATA:
DataForSEO review rows; Bundle review identity for publish routing.

PROVIDER WRITES:
Review-reply publishing only on explicit customer publish (Bundle reply API +
verification); never auto-published.

BACKGROUND JOBS:
DataForSeoReviewSyncJob + pingbacks; draft/analysis chained in sync.

DATABASE:
Review, ReviewReplyDraft (+ events), ReviewAnalysisResult, ReviewAnalysisSource,
ReviewRiskAlert, ReviewReportabilityAnalysis, ReviewProviderMapping.

CANONICAL SERVICES:
ReviewSyncService, ReviewReplyDraftService, ReviewIntelligenceService,
ReviewRiskClassifier, ReviewReportabilityService, BundleReviewReplyPublisher,
ReviewReplyPublishPreparationService.

SAFETY:
Tenant/location scoping; customer states; never auto-publish; duplicate
prevention + owner-reply detection; exact verified destination; risk/reportable
handoffs.

ORIGINAL 51135B:
Full review + AI reply workflow with technical columns and separate
sub-resources; no work-first default.

EVOLUTION SINCE ORIGINAL:
Phase 1: work-first default, primary actions, per-row generate, risk/reportable
handoffs, "Ready to publish" label, hidden technical columns.

CURRENT STRENGTHS:
Clear operational page; safe AI; human-in-the-loop publish.

CURRENT MANUAL / STATIC PARTS:
Per-row generate (not bulk-scheduled); publish is always manual; no reply SLA
tracking.

POSSIBLE FUTURE AI MANAGER BOX:
Review Manager: summarize inbox (needs reply, ready, blocked), prepare reply
drafts with risk notes, surface suggested priority, ask approval before
publishing or drafting.

MAIN FILES:
app/Filament/Dashboard/Resources/Reviews/ReviewResource.php,
app/Models/Review.php.

TESTS:
ReviewsAiRepliesPhase1Test, FilamentReviewUiFoundationTest,
BundleReviewReplyLocationScopingTest, ReviewReplyDraftServiceTest,
ReviewRiskClassifierTest, ReviewReportabilityServiceTest.

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/reviews
--------------------------------------------------

--------------------------------------------------
PAGE: Review detail / slide-over workflow

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/reviews/{record}
(plus the inline slide-over from the list)

CUSTOMER PURPOSE:
Read one review, understand its risk/reportability context, review/edit the
suggested reply, and publish safely.

WHAT CUSTOMER SEES:
Review infolist (text, rating, dates, language, reviewer metadata), suggested
reply, reply status, risk/reportability summary, actions (edit draft, generate,
publish, copy, open original review, mark manually published).

CURRENT WORKFLOW:
1. Open review or slide-over.
2. Read; check risk/reportability signals.
3. Edit/generate reply; approve; publish (confirmation).

AUTOMATIC WORK:
Analysis/draft state; risk/reportability eager-loaded.

CUSTOMER ACTIONS:
Edit, generate, approve, publish, copy, open original.

AI USED:
YES (draft generation).

PROVIDER DATA / WRITES:
Review identity via ReviewProviderMapping; writes on publish.

DATABASE:
Review + related.

CANONICAL SERVICES:
ReviewReplyDraftService, ReviewReplyPublishPreparationService,
BundleReviewReplyPublisher.

SAFETY:
Manual publish gate; exact binding; owner-reply guard; risk block.

ORIGINAL 51135B:
Review detail + separate Reply Drafts/Approvals pages.

EVOLUTION SINCE ORIGINAL:
Slide-over workflow, Reply Status hidden by default, risk/reportable handoffs.

MAIN FILES:
app/Filament/Dashboard/Resources/Reviews/Pages/ViewReview.php,
Schemas/ReviewInfolist.php.

TESTS:
ReviewsAiRepliesPhase1Test, GreplioRecordDetailPagesTest,
ManualReviewReplyWorkflowTest.

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/reviews/{id}
--------------------------------------------------

--------------------------------------------------
PAGE: Reportable Reviews

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/review-reportability-analyses

CUSTOMER PURPOSE:
Review Google policy reportability guidance for problematic reviews before any
report action.

WHAT CUSTOMER SEES:
Analysis table: Location | Review | Recommendation (Likely/Possibly/Unlikely/
Not reportable / Needs human review) | Category | Confidence | Report status.
Actions: Inspect, Report now, Mark resolved/not reportable, Copy report note,
copy suggested public response, Export CSV. Tabs: Actionable / All.

CURRENT WORKFLOW:
1. Analysis runs automatically on import (deterministic by default; optional
   OpenAI analyzer when enabled).
2. Customer inspects guidance, decides, reports to Google outside Greplio,
   records outcome (mark reported/resolved).

AUTOMATIC WORK:
ReviewReportabilityService.analyzeReview on sync (low-rating and strong-policy
signals); success-chance scoring; report status tracking; events.

CUSTOMER ACTIONS:
Report now (manual), mark resolved/not reportable, copy note/response, export.

AI USED:
YES (optional): OpenAiReviewReportabilityAnalyzer when
`review_reportability_ai_enabled` + provider `openai`; otherwise deterministic.

PROVIDER DATA:
Review text + Google policy category gate (GoogleReviewCategoryGate).

PROVIDER WRITES:
NONE (reporting happens on Google by the customer; Greplio records outcome).

BACKGROUND JOBS:
GreplioAnalyzeReportableReviewsCommand / GreplioAnalyzeReviewReportabilityCommand
(CLI); analysis chained in ReviewSyncService.

DATABASE:
ReviewReportabilityAnalysis, ReviewReportabilityEvent.

CANONICAL SERVICES:
ReviewReportabilityService, DeterministicReviewReportabilityAnalyzer,
OpenAiReviewReportabilityAnalyzer, GoogleReviewCategoryGate,
ReviewReportabilityStatus/Confidence/Category constants.

SAFETY:
Never auto-reports; report note is copy-only; category gating; tenant/location
scoping.

ORIGINAL 51135B:
Same resource/service.

EVOLUTION SINCE ORIGINAL:
Reportability tabs, handoff from Reviews page, export command, success-chance
labels.

CURRENT STRENGTHS:
Policy-grounded guidance without auto-actions.

CURRENT MANUAL / STATIC PARTS:
No submission integration (by design); no tracking of Google's final decision
except manual status.

POSSIBLE FUTURE AI MANAGER BOX:
Compliance Manager: summarize reportable candidates, prepare the report note
and response, ask human to submit; track outcomes.

MAIN FILES:
app/Filament/Dashboard/Resources/ReviewReportabilityAnalyses/*,
app/Services/Greplio/ReviewReportability/*.

TESTS:
ReviewReportabilityServiceTest, ReviewReportabilityAnalysisTest,
ReportableReviewResourceTest, ReviewReportabilityResourceTest,
ReviewReportabilityTabsTest, GreplioReportableReviewsTest.

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/review-reportability-analyses
--------------------------------------------------

--------------------------------------------------
PAGE: Risk Alerts

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/review-risk-alerts

CUSTOMER PURPOSE:
Review risky/sensitive reviews flagged by the risk classifier and triage them
with recommended actions.

WHAT CUSTOMER SEES:
Alert table: Location | Review | Category (low_rating, risky_keyword,
unanswered_negative, industry_keyword, review_intelligence) | Severity |
Status (open/acknowledged/resolved/dismissed) | recommended action. Detail
page with analysis, triage guidance, actions.

CURRENT WORKFLOW:
1. Risk alerts created from ReviewAnalysisResult on import.
2. Customer reviews triage guidance, resolves/dismisses, opens review, copies
   suggested reply.

AUTOMATIC WORK:
ReviewRiskClassifier.classify (deterministic keywords + industry packs +
review intelligence); ReviewRiskAlertService.process; triage guidance
(deterministic; optional AI triage when enabled).

CUSTOMER ACTIONS:
Triage, resolve, dismiss, open review, copy reply.

AI USED:
YES (optional): risk triage AI (`risk_triage_ai_enabled`) for recommended
actions; core classification is deterministic.

PROVIDER DATA:
Review text/rating/industry keywords.

PROVIDER WRITES:
NONE.

BACKGROUND JOBS:
GreplioProcessReviewRiskAlertsCommand, GreplioRegenerateRiskAlertTriageCommand
(CLI).

DATABASE:
ReviewRiskAlert, ReviewAnalysisResult.

CANONICAL SERVICES:
ReviewRiskClassifier, ReviewRiskAlertService, ReviewRiskTriageService,
ReviewIntelligenceService.

SAFETY:
Never auto-replies; blocked reviews cannot publish; tenant/location scoping.

ORIGINAL 51135B:
Same resource/service.

EVOLUTION SINCE ORIGINAL:
Review Intelligence category, triage guidance, handoff from Reviews page.

CURRENT STRENGTHS:
Deterministic risk detection; clear triage path.

CURRENT MANUAL / STATIC PARTS:
Manual resolution; no SLA/escalation by default (escalation exists for tasks).

POSSIBLE FUTURE AI MANAGER BOX:
Risk coach: group open alerts by theme, suggest reply framing, flag legal/
defamation cases for compliance approval.

MAIN FILES:
app/Filament/Dashboard/Resources/ReviewRiskAlerts/*,
app/Services/Greplio/ReviewRisk*.

TESTS:
ReviewRiskClassifierTest, ReviewRiskAlertServiceTest,
ReviewRiskAlertResourceTest, GreplioRiskAlertTriageTest,
RiskAlertNotificationRoutingTest.

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/review-risk-alerts
--------------------------------------------------

--------------------------------------------------
PAGE: QR Review Assets

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/review-request-assets

CUSTOMER PURPOSE:
Create printable QR review signs (front-desk, table tent, receipt insert,
email signature) that direct customers to the location's Google review page.

WHAT CUSTOMER SEES:
Asset list: Location | Type | Status | Review link | Scans | Last scanned.
Create/edit forms with asset type, template style (premium/minimal/Google
review), print size (A6–A4, US letter, 4x6, table tent), custom message,
QR format, default flag; print/PDF; scan tracking.

CURRENT WORKFLOW:
1. Create asset for a location; review link resolved from Google identity.
2. Print/export the QR sign.
3. Customer scans `https://dev.greplio.com/r/{publicKey}` → scan recorded →
   redirected to the Google review URL.

AUTOMATIC WORK:
Scan recording (ReviewRequestAssetScanEvent), scan_count update, redirect.

CUSTOMER ACTIONS:
Create/edit/print/archive assets.

AI USED:
NO.

PROVIDER DATA:
Google review URL resolved for the location identity.

PROVIDER WRITES:
NONE.

BACKGROUND JOBS:
GreplioBackfillQrScanEventsCommand (support), GenerateQrReviewAssetMatrixCommand
(support).

DATABASE:
ReviewRequestAsset, ReviewRequestAssetScanEvent.

CANONICAL SERVICES:
ReviewRequestAssetService, ReviewRequestReviewLinkResolver,
QrScanMetricsService.

SAFETY:
Public-key scan URLs; no PII in QR; compliance-safe default message
("Share your experience with us.").

ORIGINAL 51135B:
Same resource/service with scan redirect.

EVOLUTION SINCE ORIGINAL:
Scan events table, print sizes, template styles, final visual QA fixes.

CURRENT STRENGTHS:
Tracked QR funnel into Google reviews; printable assets.

CURRENT MANUAL / STATIC PARTS:
No campaign wiring from QR scans; no conversion tracking.

POSSIBLE FUTURE AI MANAGER BOX:
Review Growth Manager: suggest which locations need QR signs (low review
velocity), prepare message copy, propose campaign from scan data.

MAIN FILES:
app/Filament/Dashboard/Resources/ReviewRequestAssets/*,
app/Http/Controllers/Greplio/ReviewRequestAssetScanController.php.

TESTS:
ReviewRequestAssetFoundationTest, ReviewRequestAssetScanEventTest,
ReviewRequestReviewLinkResolverTest, QrScanMetricsServiceTest.

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/review-request-assets
--------------------------------------------------

--------------------------------------------------
PAGE: Review Requests (campaigns)

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/review-request-campaigns

CUSTOMER PURPOSE:
Ask customers for reviews via email/SMS campaigns with neutral solicitation
and compliance.

WHAT CUSTOMER SEES:
Campaign list: Name | Location | Channel (email/SMS) | Status (draft/ready/
scheduled/sending/completed/failed/cancelled) | counts (recipients, sent,
skipped, failed) | last sent. Create/Edit forms: location, template, channel,
subject/body, review link, schedule + timezone; recipients relation manager;
import CSV leads; send/schedule.

CURRENT WORKFLOW:
1. Create campaign; choose template/channel; add or import recipients.
2. Validate readiness (email/SMS config, compliance, review link).
3. Send now (confirmation) or schedule; SendReviewRequestCampaignJob delivers.
4. Track recipient statuses (pending/sent/skipped/failed/opted_out).

AUTOMATIC WORK:
Scheduled sends (every minute command), template rendering with tokens,
delivery snapshots, opt-out handling, SMS STOP webhook.

CUSTOMER ACTIONS:
Create/edit/import/send/schedule/cancel.

AI USED:
NO.

PROVIDER DATA:
Google review link; recipient contacts (customer-provided).

PROVIDER WRITES:
Email (tenant SMTP or app mailer) and SMS (Twilio) only when a human sends or
schedules.

BACKGROUND JOBS:
SendScheduledReviewRequestCampaignsCommand (every minute),
SendReviewRequestCampaignJob (queued).

DATABASE:
ReviewRequestCampaign, ReviewRequestCampaignRecipient, ReviewRequestRecipient,
ReviewRequestTemplate, ReviewRequestSendingSetting.

CANONICAL SERVICES:
ReviewRequestCampaignService, ReviewRequestRecipientImportService,
ReviewRequestTemplateRenderer, ReviewRequestEmailSender,
ReviewRequestSmsSender, ReviewRequestSendingReadinessService,
ReviewRequestComplianceValidator, ReviewRequestOptOutService.

SAFETY:
Consent/opt-out; neutral solicitation validator (no gating, no incentives);
token requirements; sending readiness checks; tenant isolation.

ORIGINAL 51135B:
Same campaign resource/service.

EVOLUTION SINCE ORIGINAL:
Professional flow (lead selection, scheduling, channel preference), CSV
import, GDPR opt-out, Twilio webhook, sending settings.

CURRENT STRENGTHS:
Compliance-aware solicitation; scheduled sending; tracking.

CURRENT MANUAL / STATIC PARTS:
Recipient acquisition is manual; no follow-up automation; no conversion
tracking.

POSSIBLE FUTURE AI MANAGER BOX:
Review Growth Manager: propose campaign timing/segments from review velocity,
draft neutral copy from templates, ask approval before send; report open/click
if provider data exists (not currently collected).

MAIN FILES:
app/Filament/Dashboard/Resources/ReviewRequestCampaigns/*,
app/Jobs/Greplio/SendReviewRequestCampaignJob.php,
app/Services/Greplio/ReviewRequest*.

TESTS:
ReviewRequestCampaignTest, ReviewRequestCampaignProfessionalFlowTest,
ReviewRequestSchedulingTest, ReviewRequestCsvUploadTest,
ReviewRequestRecipientImportTest, ReviewRequestComplianceTest,
ReviewRequestGdprOptOutTest, ReviewRequestSendingTest,
ReviewRequestSendingSettingsTest, ReviewRequestBulkSendingTest,
ReviewRequestDuplicateLeadTest, ReviewRequestReadinessTest.

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/review-request-campaigns
--------------------------------------------------

--------------------------------------------------
PAGE: Campaign creation / detail

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/review-request-campaigns/create
and /{record}/edit

CUSTOMER PURPOSE:
Configure one campaign end-to-end (recipients, copy, channel, timing).

WHAT CUSTOMER SEES:
Form: name, location, channel, template, subject, message body (with tokens),
review link source, schedule + timezone; recipients table with statuses and
quick actions.

CURRENT WORKFLOW:
1. Fill campaign details.
2. Import/add recipients.
3. Validate readiness; save as draft/ready; send or schedule.

AUTOMATIC WORK:
Readiness checks; template token rendering; recipient dedup; counts refresh.

CUSTOMER ACTIONS:
Configure, import, send/schedule, cancel.

AI USED:
NO.

MAIN FILES:
app/Filament/Dashboard/Resources/ReviewRequestCampaigns/Pages/*,
RelationManagers/CampaignRecipientsRelationManager.php.

TESTS:
ReviewRequestFilamentResourceTest, ReviewRequestLeadSelectionTest.
--------------------------------------------------

--------------------------------------------------
PAGE: CSV review-request import

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/review-request-campaigns/{campaign}/import-leads

CUSTOMER PURPOSE:
Upload consented customers for a campaign.

WHAT CUSTOMER SEES:
CSV upload form + import summary; sample CSV download.

CURRENT WORKFLOW:
1. Download sample CSV.
2. Upload file; service validates headers, dedups, stores recipients with
   consent snapshot.

AUTOMATIC WORK:
Validation, dedup (email/phone), consent recording, import summary.

CUSTOMER ACTIONS:
Upload + confirm.

MAIN FILES:
ImportReviewRequestCampaignLeads.php,
app/Http/Controllers/Greplio/ReviewRequestCampaignLeadImportController.php,
ReviewRequestRecipientImportService, ReviewRequestSampleCsvService,
ReviewRequestLeadExportService.

TESTS:
ReviewRequestCsvUploadTest, ReviewRequestRecipientImportTest,
ReviewRequestMultipartImportTest, ReviewRequestDuplicateLeadTest,
ReviewRequestLeadExportTest.
--------------------------------------------------

--------------------------------------------------
PAGE: Email sending (within campaigns)

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/review-request-campaigns

CUSTOMER PURPOSE:
Send email review requests to consented recipients.

WHAT CUSTOMER SEES:
Email readiness status; campaign channel email; send/schedule actions; test
send.

CURRENT WORKFLOW:
Customer sends/schedules → SendReviewRequestCampaignJob → per-recipient
ReviewRequestMail with unsubscribe/opt-out link.

AUTOMATIC WORK:
Mailer configuration per tenant setting; delivery status recording.

CUSTOMER ACTIONS:
Send/schedule.

MAIN FILES:
app/Services/Greplio/ReviewRequestEmailSender.php,
app/Mail/Greplio/ReviewRequestMail.php.

TESTS:
ReviewRequestSendingTest, ReviewRequestTestSenderSettingsTest.
--------------------------------------------------

--------------------------------------------------
PAGE: SMS sending (within campaigns)

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/review-request-campaigns

CUSTOMER PURPOSE:
Send SMS review requests with STOP compliance.

WHAT CUSTOMER SEES:
SMS readiness (Twilio config); campaign channel SMS; send/schedule actions.

CURRENT WORKFLOW:
Customer sends/schedules → ReviewRequestSmsSender (Twilio) → STOP webhook
records opt-out.

AUTOMATIC WORK:
Twilio message send; STOP keyword handling (webhook signature verified).

CUSTOMER ACTIONS:
Send/schedule.

MAIN FILES:
app/Services/Greplio/ReviewRequestSmsSender.php,
ReviewRequestTwilioWebhookSignatureVerifier,
app/Http/Controllers/Greplio/ReviewRequestTwilioStopWebhookController.php.

TESTS:
ReviewRequestSendingTest (mocked; no real SMS).
--------------------------------------------------

--------------------------------------------------
PAGE: Review-request templates / sending settings (hidden)

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/review-request-templates
and /review-request-sending-settings

CUSTOMER PURPOSE:
Maintain reusable request copy and Email/SMS/Slack/Teams delivery config.

WHAT CUSTOMER SEES:
Template list (channel, body, subject, status); sending settings form (SMTP,
Twilio, Slack/Teams webhooks, from/reply-to, channels enabled) with test
buttons.

CURRENT WORKFLOW:
Configure once; campaigns reference templates; readiness checks surface config
state.

AUTOMATIC WORK:
Default template creation; encrypted secret storage.

CUSTOMER ACTIONS:
Create/edit templates and settings.

MAIN FILES:
ReviewRequestTemplateResource, ReviewRequestSendingSettingResource,
ReviewRequestDefaultTemplateService, ReviewRequestTemplateRenderer.

TESTS:
ReviewRequestDefaultTemplateTest, ReviewRequestSendingSettingsTest,
ReviewRequestTestSenderSettingsTest.
--------------------------------------------------

--------------------------------------------------
PAGE: Staff Tasks

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/reputation-tasks

CUSTOMER PURPOSE:
Assign and complete operational follow-up (reply to reviews, approve drafts,
print QR signs, upload photos, confirm hours, publish posts, send requests,
review risk alerts).

WHAT CUSTOMER SEES:
Task table: Task | Type | Location | Assigned to | Status (open/in_progress/
completed/overdue/skipped) | Due date | priority + filters; create/edit forms;
completion with proof upload/note; overdue detection; escalation.

CURRENT WORKFLOW:
1. Tasks created manually or recommended automatically on daily monitoring.
2. Assign to users; user completes with optional proof.
3. Overdue detection + hourly reminders; escalation to managers after cooldown.

AUTOMATIC WORK:
createRecommendedTasksForLocation (daily), detectOverdueTasks, reminders,
escalation; alert/task-assigned notifications.

CUSTOMER ACTIONS:
Create/assign/complete/reopen/skip tasks.

AI USED:
NO.

PROVIDER DATA / WRITES:
None directly.

BACKGROUND JOBS:
GreplioDailyMonitoringCommand (task recommendations),
SendOverdueTaskRemindersCommand (hourly), ReputationTaskEscalationService.

DATABASE:
ReputationTask.

CANONICAL SERVICES:
ReputationTaskService, ReputationTaskEscalationService,
GreplioNotificationRoutingService.

SAFETY:
Location assignment scoping; notification routing to assignee/managers.

ORIGINAL 51135B:
Same task resource/service.

EVOLUTION SINCE ORIGINAL:
Completion audit fields, escalation, dashboard UX, notification routing.

CURRENT STRENGTHS:
Lightweight ops tracking with reminders/escalation.

CURRENT MANUAL / STATIC PARTS:
Task creation from signals is limited to recommended templates; no
auto-creation from risk/reportability directly.

POSSIBLE FUTURE AI MANAGER BOX:
Staff/Operations Coach: suggest task assignments from workloads, group
overdue items, draft completion notes; ask approval before creating tasks.

MAIN FILES:
app/Filament/Dashboard/Resources/ReputationTasks/*,
app/Services/Greplio/ReputationTaskService.php,
app/Services/Greplio/Tasks/ReputationTaskEscalationService.php.

TESTS:
ReputationTaskFoundationTest, ReputationTaskDashboardUxTest,
ReputationTaskEscalationServiceTest, OverdueTaskReminderCommandTest,
ReputationTaskNotificationRoutingTest.

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/reputation-tasks
--------------------------------------------------

--------------------------------------------------
PAGE: Staff Schedules

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/staff-working-schedules

CUSTOMER PURPOSE:
Configure per-user working hours so notifications/tasks respect staff
availability.

WHAT CUSTOMER SEES:
Schedule list per user: timezone, per-day enabled + start/end, enabled flag,
notes.

CURRENT WORKFLOW:
1. Create/edit a schedule for a user.
2. Notifications/task reminders enforce working hours
   (StaffScheduleNotificationEnforcement).

AUTOMATIC WORK:
Working-hours validation; enforcement in notification routing.

CUSTOMER ACTIONS:
Configure schedules.

AI USED:
NO.

MAIN FILES:
app/Filament/Dashboard/Resources/StaffWorkingSchedules/*,
app/Models/StaffWorkingSchedule.php.

TESTS:
StaffWorkingScheduleTest, StaffScheduleNotificationEnforcementTest.
--------------------------------------------------

--------------------------------------------------
PAGE: Greplio Notifications (inbox)

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/alert-notification-deliveries

CUSTOMER PURPOSE:
In-app notification inbox + delivery audit for alerts routed to the user.

WHAT CUSTOMER SEES:
Delivery list: alert | channel (in_app/email/SMS/Slack/Teams) | status
(pending/skipped/sent/failed) | user | read state. Detail page with payload and
related record; retry failed; mark read/unread/dismiss.

CURRENT WORKFLOW:
1. Alerts generated → GreplioNotificationRoutingService finds recipients by
   location/event/preference → deliveries created.
2. User reads in inbox, opens related record, marks read.

AUTOMATIC WORK:
Routing, delivery attempts (email/SMS/Slack/Teams), failure recording,
working-hours enforcement.

CUSTOMER ACTIONS:
Read, mark read/unread, dismiss, retry failed.

AI USED:
NO.

PROVIDER DATA / WRITES:
Email/SMS/Slack/Teams sends based on preferences.

BACKGROUND JOBS:
AlertNotificationDispatcherService (sync/queued), GreplioNotificationDeliveryService.

DATABASE:
AlertNotificationDelivery, AlertNotificationPreference.

CANONICAL SERVICES:
GreplioNotificationRoutingService, GreplioNotificationDeliveryService,
InAppNotificationService, AlertNotificationDispatcherService.

SAFETY:
Location guards; preference checks; no cross-tenant leakage.

ORIGINAL 51135B:
Same delivery/preference infrastructure.

EVOLUTION SINCE ORIGINAL:
Inbox UX, read state, retry, related-record resolver, working-hours
enforcement.

CURRENT STRENGTHS:
Unified inbox + audit trail.

CURRENT MANUAL / STATIC PARTS:
No smart digest/grouping.

POSSIBLE FUTURE AI MANAGER BOX:
Operations Manager: summarize unread notifications into themes, propose
priority, draft replies where applicable; approval before actions.

MAIN FILES:
app/Filament/Dashboard/Resources/AlertNotificationDeliveries/*,
app/Services/Greplio/Notifications/*.

TESTS:
GreplioNotificationInboxTest, GreplioNotificationDeliveryServiceTest,
GreplioNotificationRoutingServiceTest, GreplioNotificationEmailDeliveryTest,
GreplioNotificationSmsDeliveryTest, GreplioNotificationSlackDeliveryTest,
GreplioNotificationTeamsDeliveryTest, GreplioNotificationDeliveryAuditTest.

INSPECTION URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/alert-notification-deliveries
--------------------------------------------------

--------------------------------------------------
PAGE: Users

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/users

CUSTOMER PURPOSE:
Manage people with workspace access and their workspace roles.

WHAT CUSTOMER SEES:
User list with role/status; role assignment; location access management
(UsersLocationAccessTest).

CURRENT WORKFLOW:
1. Open Users.
2. Assign/revoke workspace roles and location access.

AUTOMATIC WORK:
Permission checks.

CUSTOMER ACTIONS:
Manage users/roles/location access.

AI USED:
NO.

MAIN FILES:
app/Filament/Dashboard/Pages/Users.php,
app/Livewire/Filament/Dashboard/Users.php.

TESTS:
UsersLocationAccessTest, GreplioPermissionVisibilityTest,
LocationScopedResourceAccessTest, TenantPermissionServiceTest.
--------------------------------------------------

--------------------------------------------------
PAGE: Invitations

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/invitations

CUSTOMER PURPOSE:
Invite teammates to the workspace with roles and location assignments.

WHAT CUSTOMER SEES:
Invitation list (email, role, status), create/edit forms, resend action.

CURRENT WORKFLOW:
1. Create invitation with role.
2. Optionally assign pending location access (PendingInvitationLocationAssignment).
3. Invitee accepts via email flow; access applied.

AUTOMATIC WORK:
Email sending, redirect after accept, location assignment application.

CUSTOMER ACTIONS:
Create/resend/edit invitations.

AI USED:
NO.

MAIN FILES:
app/Filament/Dashboard/Resources/Invitations/*,
PendingInvitationLocationAssignmentService.

TESTS:
InvitationResource tests, InvitationEmailTest, InvitationLocationAssignmentTest,
InvitationRedirectTest.
--------------------------------------------------

--------------------------------------------------
PAGE: Brand Voice

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/brand-voice-settings

CUSTOMER PURPOSE:
Control tone, response length, and business context used by AI reply and
content generation.

WHAT CUSTOMER SEES:
Form: tone (professional, warm, friendly, calm, premium, casual, legal-safe,
healthcare-safe, hospitality-style, ...), response length (short/medium/long),
business context notes.

CURRENT WORKFLOW:
1. Configure brand voice per tenant.
2. Generators resolve it (AiReplySettingsResolver/BrandVoiceSettingsService).

AUTOMATIC WORK:
Applied during generation; no generation itself.

CUSTOMER ACTIONS:
Configure.

AI USED:
NO (page); config consumed by AI.

MAIN FILES:
app/Filament/Dashboard/Resources/BrandVoiceSettings/*,
app/Services/Greplio/BrandVoiceSettingsService.php.

TESTS:
BrandVoiceSettingsTest.
--------------------------------------------------

--------------------------------------------------
PAGE: Notification Preferences

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/alert-notification-preferences

CUSTOMER PURPOSE:
Choose which channels (in-app, email, SMS, Slack, Teams) receive which event
types, per user.

WHAT CUSTOMER SEES:
Preference rows per event type/channel with enable flags.

CURRENT WORKFLOW:
Configure once; routing service respects preferences + working hours.

AUTOMATIC WORK:
Channel routing.

CUSTOMER ACTIONS:
Configure.

MAIN FILES:
app/Filament/Dashboard/Resources/AlertNotificationPreferences/*,
AlertNotificationPreferenceService.

TESTS:
AlertNotificationPreferenceServiceTest, GreplioNotificationPreferencesUxTest.
--------------------------------------------------

--------------------------------------------------
PAGE: Advanced Monitoring

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/advanced-monitoring

CUSTOMER PURPOSE:
Support/debug view of provider/sync health: review health, profile health,
live checks, policy cache, sync runs.

WHAT CUSTOMER SEES:
Sections with statuses, counts, JSON details (AdvancedMonitoringJsonController),
links to Review Sync Runs / Business Profile Sync Runs / Google Live Checks.

CURRENT WORKFLOW:
Inspect only; used for diagnostics.

AUTOMATIC WORK:
Diagnostics collection (DataForSeoDiagnosticsLogger), watchdogs.

CUSTOMER ACTIONS:
Inspect.

AI USED:
NO.

MAIN FILES:
app/Filament/Dashboard/Pages/AdvancedMonitoring.php,
Support/AdvancedMonitoringJson.php,
DataForSeoDiagnosticsLogger, GreplioAdvancedMonitoringHealthCommand,
GreplioAdvancedMonitoringWatchdogCommand.

TESTS:
GreplioAdvancedMonitoringHealthTest, GreplioAdvancedMonitoringWatchdogTest,
AdvancedMonitoringHistoryTablesTest.
--------------------------------------------------

--------------------------------------------------
PAGE: Subscriptions

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/subscriptions

CUSTOMER PURPOSE:
Manage plan/status, change plan, cancel, add discount, update payment details.

WHAT CUSTOMER SEES:
Subscription list/detail with plan, status, usage; actions (Change plan,
Cancel, Add discount); Paddle update-payment-details page.

CURRENT WORKFLOW:
SaaSykit flow (unchanged): change/cancel/add discount → provider webhooks
update state.

AUTOMATIC WORK:
Webhook subscription state updates; seat sync; local trial/expiry cleanup.

CUSTOMER ACTIONS:
Plan decisions.

PROVIDER DATA / WRITES:
Lemon Squeezy (and Stripe/Paddle/Creem/Polar backends configured in admin).

MAIN FILES:
app/Filament/Dashboard/Resources/Subscriptions/*,
SaaSykit SubscriptionService.

TESTS:
Filename tests under Filament/Dashboard/Resources/SubscriptionResourceTest,
Livewire checkout tests.
--------------------------------------------------

--------------------------------------------------
PAGE: Orders

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/orders

CUSTOMER PURPOSE:
View order history.

WHAT CUSTOMER SEES:
Order list/detail.

CURRENT WORKFLOW:
View only.

MAIN FILES:
app/Filament/Dashboard/Resources/Orders/*.

TESTS:
Filename OrderResourceTest.
--------------------------------------------------

--------------------------------------------------
PAGE: Payments (Transactions)

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/transactions

CUSTOMER PURPOSE:
View payment transactions.

WHAT CUSTOMER SEES:
Transaction list.

CURRENT WORKFLOW:
View only.

MAIN FILES:
app/Filament/Dashboard/Resources/Transactions/*.

TESTS:
Filename TransactionResourceTest.
--------------------------------------------------

--------------------------------------------------
PAGE: Setup Greplio

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/setup-greplio

CUSTOMER PURPOSE:
Guided first-time setup checklist (add location, connect Google, configure
monitoring).

WHAT CUSTOMER SEES:
Checklist of required/optional steps with state, links to each step, dual
provider setup info.

CURRENT WORKFLOW:
1. Add location.
2. Connect Google.
3. Configure defaults; monitoring starts.

AUTOMATIC WORK:
Checklist state derived from workspace/locations.

CUSTOMER ACTIONS:
Complete steps.

MAIN FILES:
app/Filament/Dashboard/Pages/SetupGreplio.php,
GreplioOnboardingChecklistService.

TESTS:
GreplioOnboardingChecklistServiceTest, GreplioOnboardingUxTest,
GreplioOnboardingDashboardTest.
--------------------------------------------------

--------------------------------------------------
PAGE: How Greplio Works

URL:
https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8/greplio-documentation

CUSTOMER PURPOSE:
Plain-language product guidance for day-to-day use.

WHAT CUSTOMER SEES:
Static documentation page (blade), help entries.

CURRENT WORKFLOW:
Read only.

MAIN FILES:
app/Filament/Dashboard/Pages/GreplioDocumentation.php,
resources/views/filament/dashboard/pages/greplio-documentation.blade.php,
Support/HasPageHelp.php.

TESTS:
GreplioDocumentationPageTest, PageHelpTest.
--------------------------------------------------

## Other hidden/support resources (summary)

- **Review Reply Drafts** (`/review-reply-drafts`): full draft lifecycle
  (view/edit/approve/reject/regenerate) behind the Reviews workflow.
- **Review Reply Approvals** (`/review-reply-approvals`): magic-link approval
  records (approve/reject/result routes).
- **Review Sync Runs / Business Profile Sync Runs / Google Live Checks /
  Business Profile Snapshots**: support/audit tables.
- **Location Monitoring Settings**: per-location monitoring/reply-mode
  configuration (auto-safe-only ratings, reply mode manual_only / auto_safe_only /
  approval_required).
- **AI Reply Settings**: model/approval thresholds.
- **Industry Onboarding Settings**: industry packs (business types, keywords,
  compliance packs).
- **Social Destinations**: deterministic Bundle destination records.
- **Location SEO Event Opportunities / Event Post Ideas / Event Posts**:
  legacy raw-discovery surfaces kept routable.
- **Admin panel** (`/admin`): SaaSykit product/plan/payment/email/blog/user
  administration.

---

# 5. Review Lifecycle

Exact current flow from a Google review to a published owner reply.

## Flow

```
Google review
  → DataForSEO collection (task_post → tasks_ready polling / pingback)
  → DataForSeoReviewProvider.fetchReviews
  → ReviewSyncService.upsertReviews (dedup by external_review_id per location)
  → Review model (+ ReviewAnalysisSource / ProviderRawPayload / ReviewSyncRun)
  → ReviewIntelligenceService.analyze → ReviewAnalysisResult
      ├─ ReviewRiskClassifier → ReviewRiskAlert (open/acknowledged/resolved/dismissed)
      ├─ ReviewReportabilityService → ReviewReportabilityAnalysis
      └─ ReviewReplyDraftService → ReviewReplyDraft (draft/pending_review/…)
  → customer UI (Reviews & A.I. Replies)
  → human edits / approves (publish_status ready_to_publish)
  → BundleReviewReplyPublisher
      ├─ exact verified LocationSocialDestination (BundleGoogleBusinessConnectionService)
      ├─ ReviewProviderMapping (exactly-writable review identity)
      ├─ owner-reply detection (bundleReview.reviewReplyComment)
      └─ BundleGoogleReviewClient.reply → verify (reviewReplyComment returned)
  → local published state + published_at
  → future sync detects owner reply (owner_reply_text / is_answered) → no duplicate
```

## Automatic vs manual

- AUTOMATIC: DataForSEO task submission and result polling/pingback, review
  upsert, risk classification, analysis, reportability analysis, draft
  generation (when enabled), alerts, reply-state derivation.
- MANUAL: generating a draft per row (Phase 1), reviewing/editing, approving,
  and explicitly publishing. Auto-publish modes exist as configuration
  (`auto_safe_only`, `approval_required`) but the live customer default is
  human-in-the-loop; nothing auto-publishes without configuration.

## Services

- Collection: `DataForSeoReviewProvider`, `DataForSeoClient`,
  `DataForSeoReviewPingbackUrlService`, `ReviewSyncService`.
- Analysis: `ReviewIntelligenceService`, `ReviewAspectExtractor`,
  `ReviewAnalysisSourceService`, `ReviewRiskClassifier`, `ReviewRiskAlertService`,
  `ReviewRiskTriageService`, `ReviewReportabilityService` (+ analyzers),
  `GoogleReviewCategoryGate`.
- Replies: `ReviewReplyDraftService`, `ReviewReplyGenerators` (OpenAI + local),
  `ReviewReplyGeneratorResolver`, `ReviewReplyQualityEvaluator`,
  `ReviewReplyPublishPreparationService`, `BundleReviewReplyPublisher`,
  `ReviewReplyManualPublishService`.

## Jobs

- `DataForSeoReviewSyncJob` (queue `dataforseo`, tries 3, backoff 60/300/900).
- `GreplioCheckDataForSeoReviewTasksCommand` (every 5 minutes) dispatches sync
  jobs for ready tasks.
- Pingback controller `/api/greplio/dataforseo/reviews/pingback` marks runs
  ready.
- `GreplioAnalyzeReviewsCommand`, `GreplioDraftReviewRepliesCommand`,
  `GreplioRegenerateReviewRepliesCommand`, `GreplioProcessReviewRiskAlertsCommand`,
  `GreplioAnalyzeReportableReviewsCommand` (CLI).

## Models / states

- `Review`: provider_slug, external_review_id, rating, review_text, sentiment,
  is_risky, risk_score, owner_reply_text/is_answered/has_owner_answer,
  reviewed_at, synced_at.
- `ReviewSyncRun`: pending/running/completed/failed (+ raw_task_id).
- `ReviewAnalysisResult`, `ReviewAnalysisSource` (evidence provenance).
- `ReviewReplyDraft`: draft/pending_review/needs_approval/approved/rejected/
  needs_changes/archived; publish_status not_ready/ready_to_publish/
  publish_blocked/published/failed; events in `ReviewReplyDraftEvent`.
- `ReviewRiskAlert`: open/acknowledged/resolved/dismissed; severity; category.
- `ReviewReportabilityAnalysis`: not_checked/likely/possibly/insufficient/
  unlikely/not_reportable/needs_human_review; report_status
  not_reported/reported_manually/rejected_by_google/appealed/removed/no_action.
- `ReviewProviderMapping`: eligible/needs_review/archived; binds the Greplio
  review to the exact Bundle review id for writes.
- `BundleReviewImportRun`: pending/running/completed/failed/rate_limited.

## Failure handling

- Sync: sync run failed with safe error message; job retries with backoff;
  task polling re-dispatches; pingback not ready keeps run `running`.
- Draft generation: customer-safe error; fallback rule-based generator when
  OpenAI fails or is not configured.
- Publish: blocked unless exactly writable mapping + verified destination +
  no existing owner reply; Bundle exceptions surface as customer-safe
  notifications; submitted ≠ confirmed; verification before local published.

## Duplicate prevention / binding integrity

- Review upsert dedupes by `external_review_id` + location (no duplicate review
  rows).
- Owner-reply detection prevents replying to an already-answered review.
- One active verified Google binding per GBP (`verified_binding_key` unique);
  cross-tenant destinations impossible; `ReviewProviderMapping.isExactlyWritable`
  gates review identity.

## Tenant / location isolation

Every query and write in the chain is tenant-scoped and location-scoped
(`LocationAccessService`, policies, resource scoping).

---

# 6. Google Posts Lifecycle

## Flow

```
Ideas & Sources (customer idea)  OR  Suggestion (Greplio-discovered)  OR  Manual
  → Google Posts composer (?idea_id / ?suggestion_id provenance)
  → grounded post context (source/suggestion + BusinessProfileSnapshot +
      business type + approved Business Facts + brand voice + review evidence)
  → AI text (GooglePostTextGenerator, Responses API) or manual copy
  → image selection: upload (Spatie, <=5MB, JPEG/PNG/WebP) / AI generation
      (GooglePostImageGenerator, gpt-image-2 default) / source photo /
      Greplio-hosted URL
  → optional CTA (BOOK/ORDER/SHOP/LEARN_MORE/SIGN_UP/CALL + URL), Event/Offer
  → language default from location; schedule in location timezone
  → Preview (exact text + image + timing)
  → explicit Publish now (confirmation) or Schedule
  → Bundle media upload (multipart POST /api/v1/upload, upload id stored)
  → Bundle post creation (POST /api/v1/post, status SCHEDULED + now UTC for
      immediate, provider_post_id stored)
  → status submitted/scheduled/publishing
  → reconciliation (greplio:reconcile-google-posts every 5 minutes, GET
      /api/v1/post/{id}) → Published / Scheduled / Publishing / Needs attention
```

## Proven live

On 2026-08-27 the **first real Google Business post** was published
end-to-end through this exact runtime path:

- Post 3114 (LocationSeoSuggestion), tenant 2, Dental Clinic Demo Postify
  (loc 30), type update, language `ro`.
- Source: suggestion 2571 (seasonal_content from scheduled pipeline).
- Text: OpenAI (`gpt-5.6-terra` metadata model, language ro).
- Image: OpenAI gpt-image-1, 1024x1024 PNG, 1.7 MB, multipart upload to Bundle
  (HTTP 200, upload id stored).
- Bundle create-post 2026-08-27 10:00:51 (HTTP 200, provider_post_id
  `2bf05481-...`).
- Reconciliation confirmed published 10:10:02 (~9m11s); visible in Google
  "From the owner" ~5 minutes after publication per the user.
- Destination trace: tenant 2 → loc 30 → primary SocialWorkspace 6 → Bundle
  team → connected Google account → verified LocationSocialDestination 4 →
  GBP accounts/113955601912219533478/locations/5052982974503891187.

## Mocked / tested only

- Event/Offer/CTA post types: schema verified against authoritative Bundle
  docs; not live-published yet.
- Scheduled (future-date) posts: tested with mocks; the live proof was an
  immediate publish.
- Failed/rejected post flows: tested with mocks only.

## Auto/manual boundary

- Automatic: grounding assembly, AI on click, media upload and post creation
  once the human confirms, reconciliation.
- Manual: choosing source, generating/editing text/image, choosing CTA/type/
  language/timing, and the final publish/schedule confirmation. **Auto Google
  posting is OFF.**

---

# 7. Google Profile Health

## Data source and latest-snapshot semantics

- `LocationSeoSnapshot` rows are created daily by the Location SEO pipeline
  (DataForSEO business profile + business updates providers).
- Health uses only the **latest snapshot per location** (highest synced_at);
  older snapshots are historical.
- No snapshot → no issue (grounded-only; never invented).

## What is checked

- Missing profile fields: hours, phone, website, address, description,
  category (from `missing_profile_fields`).
- Logo present (`logo_present`), main image present (`main_image_present`),
  photo inventory (`total_photos` < 5 → "Add current photos").
- Posting cadence: `posts_count == 0` or `days_since_latest_post >= 45` →
  "No Google posts yet" / "Publish a current business update".
- Profile completeness score (low completeness shown only when no specific
  issues exist — generic row suppressed when specifics exist).

## days_since_latest_post semantics (Step 5.2)

- Canonical helper `LocationSeoSnapshot::effectiveDaysSinceLatestPost()`:
  elapsed calendar days between `latest_post_at` and the snapshot time,
  rounded, **never negative**; future timestamps clamp to 0.
- Historical negative rows remain as audit evidence; consumers normalize at
  runtime.

## Health issue generation

`GoogleProfileHealthService` derives issues deterministically. Actions:
missing field → "Fix in Google"; photos/main image → "Add photos"; logo →
"Add logo"; cadence → "Publish a current business update" + real "Create
Google post" button (opens the composer).

## Diagnostic vs content (Step 5 / 5.1 separation)

- Profile Health = diagnostics (missing/stale/incomplete profile hygiene).
- Content Suggestions = publishable topics.
- Cadence-meta instructions (e.g. "start a consistent posting routine") are
  excluded from Content Suggestions entirely; real cadence-generated topics
  remain content.

---

# 8. Content Intelligence

## The four surfaces

| Surface | Data | Who creates it | Purpose |
| --- | --- | --- | --- |
| Ideas & Sources | `location_content_ideas` + photos | Customer | Approved truths, photos, ideas Greplio may use |
| Business Facts | `location_growth_plans` | Customer | Long-term approved services/products/offers/events (guardrails) |
| Suggestions | `location_seo_suggestions` (content types) | Greplio (rule + optional AI) | Curated publishable topics with why-now |
| Google Posts | post-type suggestions + media + Bundle ids | Customer (composer) | Actual content reviewed/scheduled/published |

## Generation

- `LocationSeoSuggestionService::generateForLocation` orchestrates
  `RuleBasedLocationSeoGenerator` and `OpenAiLocationSeoGenerator`
  (`location_seo_ai_enabled`, `location_seo_model`).
- Inputs (`safeInput`): profile snapshot fields, review themes (anonymized),
  local events, seasonal calendar, growth-plan facts, content ideas, posting
  cadence (effective days).
- Suggestion types: google_post, review_driven_content, seasonal_content,
  local_event_content, offer, event, product_service, article,
  profile_optimization, photo, event_post_draft.

## Curation (Step 4 + 5.1)

- `LocationSeoSuggestionQueueService.contentQueue()`: per-location ranking,
  dedup (normalized topic key; canonical review-theme token key), freshness
  (drop stale/past/completed/dismissed/handled), cap 3–5, permissions.
- Cadence-meta exclusion (multilingual phrase + structural classifier).
- Verify-first: uncertain events/offers marked `needs_verification` and
  surfaced with a warning; never treated as established fact.

## Source provenance and deduplication

- Provenance retained through composer (`post_source` idea/suggestion,
  `source_id`, `suggestion_id`).
- Dedup keys: events + seasonal + content collapse; recurring review themes
  collapse; identical missing-field sets collapse; one photo per location.
- Customer-provided data (Ideas & Sources, Business Facts) boosts relevance
  (+20/+25) in ranking.

## How a suggestion becomes a post

Suggestions "Create Google post" → composer with location preselected,
provenance, evidence grounding, verify-first warning → AI text/image →
review → publish/schedule (human) → Bundle → reconciliation → Published.

---

# 9. Review Growth

## Existing implementation

- **QR**: ReviewRequestAsset + public-key scan route (`/r/{publicKey}`) that
  records `ReviewRequestAssetScanEvent` and redirects to the resolved Google
  review URL; printable sizes/templates; scan metrics.
- **Review request campaigns**: ReviewRequestCampaign (channel email/SMS,
  status draft/ready/scheduled/sending/completed/failed/cancelled, schedule +
  timezone, counts), recipients (ReviewRequestRecipient +
  ReviewRequestCampaignRecipient with pending/sent/skipped/failed/opted_out).
- **Recipients**: manual add or CSV import (validation, dedup, consent
  snapshot, GDPR fields); sample CSV + export.
- **Email**: tenant SMTP (or app mailer) via ReviewRequestEmailSender +
  ReviewRequestMail; unsubscribe/opt-out link.
- **SMS**: Twilio via ReviewRequestSmsSender; STOP webhook with signature
  verification.
- **Templates**: ReviewRequestTemplate + renderer with tokens; default
  templates; compliance validator (neutral solicitation: no gating, no
  incentives, review-link token required, opt-out required).
- **Sending settings**: SMTP/Twilio/Slack/Teams config, readiness checks, test
  sends.
- **Delivery/tracking**: per-recipient status snapshots, sent/skipped/failed
  counts, last_sent_at. No open/click tracking.

## Automatic vs customer-started

- AUTOMATIC: scheduled sends (every-minute command), template rendering,
  opt-out handling, counts refresh.
- CUSTOMER MUST START: creating the campaign, importing/adding recipients,
  configuring sending, and explicitly sending/scheduling.

## Compliance rules

- No review gating (all experiences asked), no incentives, no "only if happy",
  neutral default message, consent + opt-out, GDPR fields, SMS STOP.

---

# 10. Operations

## Staff Tasks

- Types: reply_to_reviews, approve_reply_drafts, print_review_qr_sign,
  upload_google_photos, confirm_business_hours, publish_google_post,
  send_review_requests, review_risk_alerts.
- Statuses: open / in_progress / completed / overdue / skipped.
- Automatic creation: `ReputationTaskService::createRecommendedTasksForLocation`
  on the daily monitoring pass; overdue detection; hourly reminders; escalation
  with cooldown.
- Manual: create/assign/complete (with proof/note)/reopen/skip.

## Staff Schedules

- Per-user weekly availability (timezone, per-day windows); notification and
  reminder routing respects working hours.

## Alerts / Notifications

- `GreplioAlertService` creates alerts from reviews, risk alerts, reply
  drafts, sync runs, snapshots, tasks, scorecards, no-new-reviews.
- Alert types: new_review_detected, new_low_rating_review, risky_review,
  negative_review_detected, unanswered_review (+threshold), reply_draft_
  needs_approval, review_sync_failed, business_profile_sync_failed,
  business_profile_changed, rating_drop_detected, low_average_rating,
  profile_missing_website/phone/hours, profile_low_photo_count,
  stale_business_profile, location_score_high_risk, task_overdue/assigned/
  escalated, weekly_report, profile_issue, no_new_reviews_detected,
  low_score_drop, custom.
- Routing: `GreplioNotificationRoutingService` → recipients by location/event/
  preferences → `GreplioNotificationDeliveryService` (email/SMS/Slack/Teams)
  → `AlertNotificationDelivery` records (in-app inbox, sent/failed/skipped,
  retry).

## How review/risk/profile signals feed operations

- New/low/risky review → alert + notification + (optionally) task.
- Risk alert → blocked review state + risk alert record + alert feed.
- Sync failure → alert.
- Profile changes/missing fields → profile alerts.
- Scorecard high risk → alert.

---

# 11. HQ and Multi-location

## Model

- Tenant (workspace) owns users, roles, locations, subscriptions.
- Users assigned to locations directly or via teams; roles (admin, user,
  regional manager, location manager, staff user, read-only executive,
  compliance reviewer) gate permissions.
- Every customer resource is location-scoped via `LocationAccessService` +
  policies (`VIEW_LOCATIONS`, `VIEW_REVIEWS`, `MANAGE_REVIEWS`, etc.).

## Cross-location surfaces

- Overview: ranking + scorecards + totals across accessible locations.
- HQ Reports: daily/weekly/monthly/custom, all/single/selected locations,
  delivery via email/Slack/Teams.
- Dashboard widgets: location performance table, attention, review ops.
- Locations table: per-location scorecard columns for all locations.
- Alerts: cross-location feed with location filter.

## What a 3/5/10/25-location customer can do today

- Monitor all locations (reviews/profile/SEO) automatically.
- See per-location scorecards, health, suggestions (3–5 each), posts, QR,
  campaigns, tasks, alerts.
- Filter every list by location; generate HQ reports scoped to all/selected.
- Assign users/teams to subsets of locations with permission checks.
- Publish posts/replies per location through exact verified destinations.

## Weekly reports

Generated Mondays 08:00 (or manually), scoped by
`HqReportLocationScopeService`, delivered per configured channels; metrics and
recommended actions are deterministic.

---

# 12. External Providers

Config lives in `config/services.php` (keys below; secret values are never
shown in this document).

## DataForSEO

- PURPOSE: Read source for Google reviews (business_data/google/reviews),
  business profile info (my_business_info), business updates/posts
  (my_business_updates), local event discovery, and diagnostics/SERP debug.
- READS: review task_post/task_get/tasks_ready; my_business_info;
  my_business_updates; local event search; organic SERP (debug).
- WRITES: none to Google. Creates tasks and expects pingbacks.
- CLIENT/SERVICE: `DataForSeoClient`, `DataForSeoReviewProvider`,
  `DataForSeoBusinessProfileProvider`, `DataForSeoBusinessUpdatesProvider`,
  `DataForSeoLocalEventDiscoveryProvider`.
- AUTH CONFIG NAMES: `services.dataforseo.login`, `.password`,
  `.base_url`, `.pingback_base_url`, `.debug`, `.log_channel`.
- BACKGROUND JOBS: `DataForSeoReviewSyncJob`, `DataForSeoBusinessProfileSyncJob`,
  `SyncLocationSeoDataJob`, `DiscoverLocationSeoEventsJob`,
  `GreplioCheckDataForSeoReviewTasksCommand` (5 min),
  `GreplioCheckDataForSeoBusinessProfileTasksCommand` (5 min).
- RETRIES: jobs tries 3 with backoff [60,300,900]; task polling re-dispatches.
- FAILURE BEHAVIOR: sync run marked failed with safe message; alerts on sync
  failure; diagnostics logged.
- CUSTOMER-VISIBLE EFFECT: reviews/profile/SEO data freshness; Advanced
  Monitoring health; profile health and suggestions derive from it.
- TEST/MOCK COVERAGE: broad (DataForSeoReviewSyncTest, DataForSeoBusinessProfileSyncTest,
  DataForSeoReviewPingbackTest, DataForSeoLiveSyncReadinessTest,
  DataForSeoReviewProviderTest, DataForSeoTaskIdempotencyTest).
- LIVE-VERIFIED CAPABILITIES: real review/profile collection in DEV
  (logs exist in storage/logs/greplio-dataforseo-*.log); no production claims.

## Bundle.social

- PURPOSE: Google Business Profile connection/OAuth, exact verified
  destination routing, review import/identity, review-reply publishing, Google
  post media upload + creation + status reconciliation.
- READS: workspaces/teams, connected accounts, GBP profiles, reviews, review
  identity, post status.
- WRITES: review replies, post media upload, post creation.
- CLIENT/SERVICE: `HttpBundleSocialClient` / `ArrayBundleSocialClient` /
  `BundleSocialClientSelector`, `BundleSocialPortalService`,
  `SocialConnectionService`, `BundleGoogleBusinessConnectionService`,
  `LocationSocialDestinationResolver`, `BundleGoogleReviewClient`,
  `BundleGoogleReviewImportService`, `BundleReviewReplyPublisher`,
  `BundleSocialPostClient`, `BundleGooglePostPublisher`,
  `GoogleBusinessBindingIntegrityService`, `SocialAuditLogger`,
  `SocialWebhookService`.
- AUTH CONFIG NAMES: `services.bundle_social.base_url`, `.api_key`,
  `.webhook_signing_secret`, `.enabled`, `.redirect_url`, `.client_mode`.
- BACKGROUND JOBS: `EnsureTenantSocialWorkspacesJob`, `ReconcileSocialWorkspaceJob`,
  `ProcessSocialWebhookEventJob`, `GreplioReconcileGooglePostsCommand` (5 min).
- RETRIES: post reconciliation bounded backoff 5 min, max 48 attempts;
  webhook processing retries.
- FAILURE BEHAVIOR: publish gates fail-closed (no fuzzy fallback); posts map to
  failed_retryable/needs_attention/rejected with stored reason; customer-safe
  copy; audit events.
- CUSTOMER-VISIBLE EFFECT: connection state, publish state, replies, posts.
- TEST/MOCK COVERAGE: extensive (BundleGbpConnectionUxTest,
  GoogleProfileBindingStep37Test, BundleReviewReplyLocationScopingTest,
  BundleGoogleReviewImportServiceTest, SocialWebhookFoundationTest,
  GooglePostRuntimeStep36Test, GoogleBusinessPostWorkflowTest).
- LIVE-VERIFIED CAPABILITIES: real OAuth profile discovery; real media upload;
  real post creation + confirmation; real review-reply path implemented but
  not live-published (deferred for customer approval).

## OpenAI

- PURPOSE: AI text (review replies, Google post copy, SEO suggestions) and AI
  image generation (Google post images).
- READS: none external; sends grounded prompts.
- WRITES: none to Google; generates content stored locally.
- CLIENT/SERVICE: `OpenAiReviewReplyGenerator`, `OpenAiLocationSeoGenerator`,
  `GooglePostTextGenerator`, `GooglePostImageGenerator`,
  `OpenAiReviewReportabilityAnalyzer` (optional), risk triage (optional).
- AUTH CONFIG NAMES: `services.openai.api_key`,
  `services.greplio.openai_api_key`, `.greplio_openai_model`,
  `.openai_reply_model`, `.location_seo_model`, `.google_post_text_model`,
  `.google_post_image_model`, `.google_post_image_output_format`,
  `.google_post_image_size`, timeouts/retries/reasoning effort flags.
- BACKGROUND JOBS: generation is triggered by scheduled suggestion generation
  (OpenAI SEO) or by user clicks; no batch reply AI job by default.
- RETRIES: configurable attempts (reply 3, post text 2, image 2, location SEO
  retries 1), exponential delays.
- FAILURE BEHAVIOR: rule-based fallback generators; customer-safe errors;
  diagnostics logged internally.
- CUSTOMER-VISIBLE EFFECT: drafts, suggestions, post text/images.
- TEST/MOCK COVERAGE: extensive mocked suites (AiReplyGeneratorBoundaryTest,
  GooglePostRuntimeStep36Test, LocationSeoSuggestionServiceTest,
  GoogleContentStep2Test).
- LIVE-VERIFIED: real text generation and real image generation in DEV
  (Step 3.6); the live post used real OpenAI text + image.

## Email provider

- PURPOSE: transactional + review-request + notification email.
- READS/WRITES: sends via configured provider (SMTP, Mailgun, Postmark, SES,
  Resend) or tenant SMTP settings for campaigns.
- CLIENT/SERVICE: Laravel mail, `ReviewRequestEmailSender`,
  `GreplioNotificationDeliveryService.deliverEmail`, SaaSykit EmailProvider
  admin resources.
- AUTH CONFIG NAMES: `services.mailgun.*`, `services.postmark.token`,
  `services.ses.*`, `services.resend.key`, tenant `ReviewRequestSendingSetting`
  SMTP fields (encrypted password).
- BACKGROUND JOBS: queued mailables; notification delivery.
- FAILURE BEHAVIOR: delivery records failed; retry action.
- TEST/MOCK COVERAGE: Mail::fake-based tests.

## SMS provider (Twilio)

- PURPOSE: review-request SMS + SMS notifications + phone verification.
- READS/WRITES: sends messages; STOP webhook.
- CLIENT/SERVICE: `ReviewRequestSmsSender`, `TwilioProvider`,
  `ReviewRequestTwilioWebhookSignatureVerifier`.
- AUTH CONFIG NAMES: `services.twilio.sid/.token/.from`,
  `TWILIO_VALIDATE_REVIEW_REQUEST_WEBHOOK_SIGNATURE`.
- FAILURE BEHAVIOR: delivery status failed; safe errors.
- TEST/MOCK COVERAGE: mocked (GreplioNotificationSmsDeliveryTest,
  ReviewRequestSendingTest); no real SMS claimed.

## Lemon Squeezy (billing)

- PURPOSE: subscription billing/payments for the SaaS.
- READS/WRITES: checkout, subscription lifecycle via webhooks.
- CLIENT/SERVICE: `LemonSqueezyProvider`, `LemonSqueezyWebhookHandler`,
  `LemonSqueezyConstants`, SaaSykit Subscription/Order/Transaction services.
- AUTH CONFIG NAMES: `services.lemon-squeezy.api_key/.store_id/
  .signing_secret/.is_test_mode`.
- BACKGROUND JOBS: webhook handling; local subscription status cleanup;
  seat sync.
- LIVE STATE: billing flows are SaaSykit-frozen; Stripe/Paddle/Creem/Polar are
  also available as admin-configured providers.

## Google (Places / Maps / Business Profile)

- PURPOSE: add-location search, Google place details, optional direct GBP API
  config (disabled by default; Bundle is the actual GBP write path).
- CLIENT/SERVICE: `LocationOnboardingService`,
  `GoogleMapsCidService`, `GooglePlaceIndustryInferenceService`,
  `DataForSeoLocationParameterBuilder` (CID-based reads).
- AUTH CONFIG NAMES: `services.google.maps_browser_key/.places_api_key`,
  `services.google_business_profile.*` (GBP API disabled by default).

## Other important integrations

- Slack / Teams notification webhooks (tenant-saved, encrypted URLs).
- SaaSykit auth providers: Google/Facebook/Twitter/GitHub/LinkedIn/Bitbucket/
  GitLab OAuth (admin-configured; login only).
- Spatie Media Library (public disk) for idea/post images.
- Laravel Horizon (Redis queue) for jobs.

---

# 13. Current AI Inventory

Every meaningful AI use in the repository (verified against code/config):

| AI FEATURE | SERVICE | MODEL/CONFIG | TRIGGER | INPUTS | OUTPUT | STRUCTURED | GROUNDING | SAFETY | FAILURE FALLBACK | COST/FREQUENCY |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Review reply drafts | `OpenAiReviewReplyGenerator` (+ local fallback) | `GREPLIO_AI_REPLY_PROVIDER`/`openai_reply_model`; Responses API | on import (when enabled) and per-row Generate | review text, rating, brand voice, business facts, reply settings | reply draft text + metadata | JSON via Responses structured output | brand voice, facts, language | never auto-publish; risk blocks | rule-based fallback; customer-safe error | per draft generation |
| Google post text | `GooglePostTextGenerator` | `google_post_text_model` (default location_seo/openai model) | user click Generate/Improve | post context, source/suggestion, profile snapshot, business facts, review evidence | post text <=1500 | JSON schema envelope (strict) | sources/facts/verified events | no invented claims | retry then customer-safe error | per generation |
| Google post image | `GooglePostImageGenerator` | `google_post_image_model` = gpt-image-2 (configurable; legacy gpt-image-1 assets preserved), output_format png, size 1024x1024, quality high | user click Generate / Content Manager auto prep | post copy, business type, visual profile, location mood, concept archetype, source context | durable PNG image | n/a | copy/business type/visual profile/location mood/archetype | benefit-first human/lifestyle imagery; no fake premises/equipment/staff/people, no before/after, no baked-in text/logo/signage | retry then customer-safe error | per generation |
| Location SEO suggestions | `OpenAiLocationSeoGenerator` (+ `RuleBasedLocationSeoGenerator`) | `location_seo_model`, `location_seo_ai_enabled` | scheduled daily chain + CLI | snapshot, review themes, events, seasonal, growth plan, ideas, cadence | suggestions with title/type/reason/evidence/verify-first | JSON | safeInput grounded fields | no fabrication; verify-first | rule-based fallback | daily per location |
| Reportability analysis (optional) | `OpenAiReviewReportabilityAnalyzer` | `review_reportability_ai_enabled`, `review_reportability_model` | on import when enabled | review text, policy categories | analysis + category + confidence | JSON | Google policy gate | never auto-reports | deterministic analyzer | per analyzed review (optional) |
| Risk triage (optional) | review risk triage service | `risk_triage_ai_enabled`, `risk_triage_model` | CLI / processing | risk alert data | triage guidance | JSON | review/risk data | never auto-resolves | deterministic guidance | optional |
| Event/source enrichment | `OpenAiLocationSeoGenerator` sources (business_profile, local_event, seasonal, growth_plan, post_cadence) | same as suggestions | scheduled | provider + customer data | content suggestions | JSON | source provenance | verify-first for events | rule-based | daily |

No other AI uses exist. There is no autonomous agent, no auto-publishing AI,
and no AI that writes to Google without a human publish action.

---

# 14. Background Jobs and Automation

## Jobs (app/Jobs/Greplio)

| JOB | PURPOSE | TRIGGER | INPUT | OUTPUT / TABLE CHANGED | AI CALL | PROVIDER CALL | IDEMPOTENCY / DUPLICATE GUARD | FAILURE / RETRY | CUSTOMER RESULT |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| DataForSeoReviewSyncJob | Fetch + upsert reviews | daily monitoring / task-ready polling / manual | location, identity, depth | ReviewSyncRun + Review + analysis + drafts + alerts | YES (draft gen when enabled) | YES (DataForSEO) | cache lock; dedup by external_review_id; terminal-run skip | tries 3, backoff 60/300/900 | fresh reviews + replies |
| DataForSeoBusinessProfileSyncJob | Fetch profile snapshot | daily monitoring / manual | location, identity | BusinessProfileSyncRun + BusinessProfileSnapshot | NO | YES | cache lock | tries/backoff | official profile data |
| BootstrapLocationMonitoringJob | Initial setup sync | location bootstrap | location | sync runs + alerts | NO | YES | location state checks | retry | onboarding data |
| SyncLocationSeoDataJob | Snapshot + provider tasks | daily chain (03:00) | locations | LocationSeoSnapshot, provider tasks | NO | YES (DataForSEO) | per-location guards | retry | SEO/health data |
| DiscoverLocationSeoEventsJob | Event discovery | daily chain (+20 min) | locations | LocationSeoEventOpportunity | NO | YES (DataForSEO/local) | provider task guards | retry | event ideas |
| GenerateLocationSeoSuggestionsJob | Suggestion generation | daily chain (+40 min) | locations | LocationSeoSuggestion | YES | NO (reads provider data) | duplicate/dedup on write | retry | curated suggestions |
| EnsureTenantSocialWorkspacesJob | Provision Bundle workspaces | tenant/location setup | tenant | SocialWorkspace | NO | YES (Bundle read) | primary uniqueness | retry | connection readiness |
| ReconcileSocialWorkspaceJob | OAuth/state reconciliation | post-OAuth + scheduled | workspace | connection/destination state | NO | YES | idempotent by design | retry | verified destinations |
| ProcessSocialWebhookEventJob | Webhook intake | webhook | event | SocialWebhookEvent | NO | NO (verifies) | dedup by event id | retry | state updates |
| SendReviewRequestCampaignJob | Deliver campaign | campaign send/schedule | campaign | recipient statuses | NO | YES (email/Twilio) | per-recipient status guard | retry per recipient | review requests |

## Scheduled commands (routes/console.php)

| COMMAND | SCHEDULE | PURPOSE | AI | PROVIDER |
| --- | --- | --- | --- | --- |
| `app:generate-sitemap` | everyOddHour | public sitemap | NO | NO |
| `app:metrics-beat` | daily 00:01 | SaaS metrics | NO | NO |
| `greplio:reconcile-google-posts` | every 5 min | post status reconciliation | NO | YES (Bundle GET) |
| `greplio:monitor-daily` | daily 02:00 | dispatch review/profile/SEO jobs + recommended tasks | partial | YES |
| `greplio:sync-location-seo-data --all-tenants` | daily 03:00 | Location SEO snapshots | NO | YES |
| `greplio:discover-location-seo-events --all-tenants` | daily 03:20 | event discovery | NO | YES |
| `greplio:generate-location-seo-suggestions --all-tenants` | daily 03:40 | suggestion generation | YES | NO |
| `greplio:check-dataforseo-review-tasks` | every 5 min | dispatch ready review tasks | NO | YES |
| `greplio:check-dataforseo-business-profile-tasks` | every 5 min | dispatch ready profile tasks | NO | YES |
| `greplio:send-scheduled-review-request-campaigns` | every minute | fire due campaigns | NO | YES |
| `greplio:send-overdue-task-reminders` | hourly | overdue task reminders | NO | NO (email/notifications) |
| `greplio:advanced-monitoring-watchdog ...` | hourly | monitoring health watchdog | NO | NO |
| `greplio:send-weekly-reports` | weekly Monday 08:00 | HQ report delivery | NO | NO |
| `app:local-subscription-expiring-soon-reminder` | daily 00:01 | billing reminders | NO | NO |
| `app:cleanup-local-subscription-statuses` | hourly | billing cleanup | NO | NO |
| `app:sync-seat-based-subscription-quantities` | hourly | seats | NO | NO |

## Events / listeners / observers

- Events: Order/Subscription/Tenant/User/Referral/Team (SaaSykit) +
  SitemapChanged.
- Listeners: GenerateSitemap, subscription/order/user listeners.
- Eloquent observers: SocialWorkspace primary uniqueness, LocationSeoSuggestion
  tenant/location binding, ReviewRequestCampaign tenant derivation, asset
  public keys, reportability event recording.

## Queue / Horizon

- Redis queue via Horizon; jobs on `dataforseo` queue and default queue;
  publishing queue used for post publish/reconcile; Horizon dashboard `/horizon`
  gated.

---

# 15. Domain Model / Database Map

Grouped by domain (key models; not every column):

## Tenant / users / permissions

- `Tenant` (workspace), `User`, `TenantUser`, `Team`, `TeamTenantUser`,
  `Role`, `Permission` (Spatie), `Invitation`, `PendingInvitationLocationAssignment`,
  `LocationUserAssignment`, `LocationTeamAssignment`.

## Locations

- `Location` (name, city, status, Google place fields, scorecard inputs),
  `ExternalLocationIdentity` (Google place identity for reads).

## Google connections / destinations

- `SocialWorkspace` (primary/secondary per location), `SocialConnection`,
  `SocialDestination`, `LocationSocialDestination` (status candidate/mapped/
  verified/needs_review/archived), `SocialProviderIdentity`, `SocialAuditEvent`,
  `SocialWebhookEvent`.

## Reviews

- `Review` (provider_slug, external_review_id, rating, text, sentiment,
  owner-reply fields, language fields), `ReviewSyncRun`, `ReviewAnalysisSource`,
  `ReviewAnalysisResult`, `ReviewProviderMapping` (eligible/needs_review/
  archived), `BundleReviewImportRun`.

## Review replies

- `ReviewReplyDraft` (+ status/publish_status/provider fields/events),
  `ReviewReplyDraftEvent`, `ReviewReplyApproval` (magic-link),
  `AiReplySetting`, `BrandVoiceSetting`, `LocationMonitoringSetting` (reply
  mode, auto-safe-only ratings).

## Risk

- `ReviewRiskAlert` (open/acknowledged/resolved/dismissed, severity, category,
  triage fields), `ReviewAnalysisResult` backing.

## Reportability

- `ReviewReportabilityAnalysis` (status, category, confidence, success chance,
  report status, suggested note/response), `ReviewReportabilityEvent`.

## Google profile snapshots / health

- `BusinessProfileSnapshot` (official profile: rating, review_count, categories,
  phone, website, hours, photos, is_claimed), `BusinessProfileSyncRun`,
  `LocationSeoSnapshot` (SEO fields incl. missing_profile_fields, photos,
  posts_count, days_since_latest_post, completeness), `LocationBusinessPost`
  (DataForSEO post read model), `LocationSeoProviderTask`.

## Content sources

- `LocationContentIdea` (+ `idea_photos` media), `LocationGrowthPlan`
  (Business Facts guardrails), `LocationSeoEventOpportunity` (raw discovery),
  `LocationSeoEventPostIdea`.

## Suggestions

- `LocationSeoSuggestion` (type, status, queue/cadence/evidence fields,
  publish fields, Bundle ids, media `post_image`), `LocationSeoSuggestionEvent`.

## Google Posts

- Post rows are `LocationSeoSuggestion` with `post_source`, `post_text`,
  `post_image_*`, CTA/event/offer fields, `publish_status`,
  `provider_post_id`, `bundle_upload_id`, `bundle_media_url`,
  `published_at`, `provider_confirmed_at`, `provider_rejected_reason`,
  `next_reconcile_at`.

## Review requests / QR / campaigns

- `ReviewRequestCampaign`, `ReviewRequestCampaignRecipient`,
  `ReviewRequestRecipient`, `ReviewRequestTemplate`,
  `ReviewRequestSendingSetting`, `ReviewRequestAsset` (+ public_key,
  scan_count), `ReviewRequestAssetScanEvent`.

## Tasks

- `ReputationTask` (type, status, assignee, due, completion audit,
  escalation fields).

## Alerts / notifications

- `GreplioAlert` (type, status, severity, alert_key, linked records),
  `AlertNotificationDelivery` (channel, status, read state, payload),
  `AlertNotificationPreference`.

## Reports

- `WeeklyReport` (period, scope, metrics, summary, recommended_actions),
  `WeeklyReportDelivery`.

## Billing (SaaSykit)

- `Product`, `Plan`, `PlanPrice`, `PlanMeter`, `Subscription`, `Order`,
  `OrderItem`, `Transaction`, `Invoice`, `Discount`, `DiscountCode`,
  `PaymentProvider`, `EmailProvider`, `SubscriptionUsage`, versions tables.

## Staff

- `StaffWorkingSchedule` (per-user weekly availability).

---

# 16. Customer States

Customer-facing and important internal statuses, and where pages interpret
them:

| Domain | States | Where surfaced |
| --- | --- | --- |
| Reviews | Needs reply / Ready to publish / Blocked / Published / Not needed (customer states derived from draft + publish + provider fields) | Reviews table primary action; Review detail |
| Reply drafts | draft / pending_review / needs_approval / approved / rejected / needs_changes / archived; publish_status not_ready / ready_to_publish / publish_blocked / published / failed | Reviews page (hidden Reply Status column), Review Reply Drafts (hidden) |
| Risk | open / acknowledged / resolved / dismissed; severity low/medium/high/critical | Risk Alerts; Reviews blocked handoff |
| Reportability | not_checked / likely / possibly / insufficient / unlikely / not_reportable / needs_human_review; report_status not_reported / reported_manually / rejected_by_google / appealed / removed / no_action | Reportable Reviews; Reviews More menu |
| Profile health | Needs attention (derived issue rows); no separate status column | Google Profile Health |
| Suggestions | suggested / planned / needs_verification / completed / dismissed / archived | Suggestions queue |
| Google posts | draft / ready / submitted / scheduled / publishing / published / rejected / needs_attention / failed_retryable / archived | Google Posts badge + filters |
| Campaigns | draft / ready / scheduled / sending / completed / failed / cancelled | Review Requests list |
| Recipients | pending / sent / skipped / failed / opted_out | Campaign recipients |
| QR assets | active / inactive | QR Review Assets |
| Tasks | open / in_progress / completed / overdue / skipped | Staff Tasks |
| Alerts | pending / acknowledged / resolved / dismissed | Alerts |
| Notifications | pending / skipped / sent / failed (+ read state) | Notifications inbox |
| Locations | active / inactive / archived; connection connected / needs_google_connection / needs_location_mapping / needs_reconnect / read_only / needs_attention | Locations table |

## Known same-state-different-meaning points (documented, NOT fixed)

- `scheduled` on a Google post (provider SCHEDULED with future date) vs
  `scheduled` on a campaign (human-chosen send time) are different domains but
  share the word.
- `needs_attention` on Google posts (reconcile failure) vs location connection
  `needs_attention` (binding conflict) are different semantics surfaced with
  the same label.
- `published` on a review reply (Bundle-verified) vs `published` on a Google
  post (Bundle post status) are verified differently (reply re-fetch vs post
  status mapping) but share the label.
- `ready` campaign status (validated, waiting to send) vs `ready` Google post
  status (validated, waiting to publish) share the label.
- Profile Health "No Google posts yet" derives from LocationSeoSnapshot while
  Google Posts list shows Greplio-created posts; a location can show "No
  Google posts yet" even after Greplio publishes (different data sources) —
  documented, not fixed.

---

# 17. Safety and Compliance

Existing safeguards (all verified against current code):

## Review solicitation

- `ReviewRequestComplianceValidator`: neutral solicitation — no review gating
  (asking only happy customers), no incentives/guarantees, review-link token
  required, opt-out required, SMS STOP requirement.
- Recipient consent snapshot + GDPR fields; opt-out route + Twilio STOP
  webhook with signature verification.

## AI reply / content safety

- AI replies are drafts only; never auto-published without configuration
  (`auto_safe_only` restricts to safe ratings; approval modes exist; live
  default is human-in-the-loop).
- Reply grounding: review text, rating, brand voice, business facts; quality
  evaluator; risk blocks.
- Google post text grounding: sources/facts/profile; no invented services,
  prices, events, claims, testimonials; uncertain facts omitted.
- Google post image safety: no fake customer/patient identities, no invented
  testimonials, no medical before/after, no false depiction of events, no
  baked-in text.
- No financial promises, no guarantees, no steering language in generated
  content.

## No automatic Google writes

- Google posts: explicit publish confirmation; auto posting OFF by default.
- Review replies: explicit publish; verification before local published.
- Reportability: reporting is always manual on Google; Greplio records outcome.

## Exact GBP destination

- `LocationSocialDestinationResolver::resolvePrimaryDestination` — primary
  workspace → connected account → verified destination; no fuzzy name match,
  no first-available fallback.
- `GoogleBusinessBindingIntegrityService` + unique `verified_binding_key`:
  one active verified binding per GBP; conflicts fail closed; cross-tenant
  destinations impossible; synthetic team/account ids rejected.

## Cross-tenant isolation

- Every resource tenant-scoped; location access via `LocationAccessService` and
  policies; permission names like `tenancy: view reviews`; tenant owner access
  repair/audit commands.

## Duplicate writes

- Review upsert dedup; owner-reply detection; post duplicate-submit guards;
  per-recipient send guards; job cache locks.

## Provider mapping

- `ReviewProviderMapping.isExactlyWritable` gates review identity before reply
  publish; `SocialAuditLogger` records provider actions.

## Synthetic/demo protection

- Synthetic team ids rejected by the publish gate; demo profiles are never
  treated as publishable.

## Secret handling

- Secrets only in `.env`/encrypted config; never logged; diagnostics omit keys,
  tokens, headers, prompts, image bytes; customer UI never shows provider
  credentials or raw payloads (`show_raw_provider_payloads` default false).

## Customer confirmation

- Publish now (posts) and reply publish require confirmation; Connect Google
  requires explicit "Use this profile"; campaign send requires readiness +
  send action.

---

# 18. Current Done-for-you Capability

For every major domain: what happens automatically, what is prepared for the
customer, what the customer must initiate, approve, or do outside Greplio.

| Domain | AUTOMATIC TODAY | PREPARED FOR CUSTOMER | CUSTOMER MUST INITIATE | CUSTOMER MUST APPROVE | CUSTOMER MUST DO OUTSIDE |
| --- | --- | --- | --- | --- | --- |
| Reviews | import, risk, analysis, reportability, draft generation (when enabled), alerts | drafts, customer states | generate per-row draft, publish reply | publish reply | reply if not using Greplio |
| Risk | classification + alerts | triage guidance | triage/resolve | resolution | legal review if needed |
| Reportability | analysis (deterministic/AI-optional) | report note + response copy | report now / resolve | report decision | submit report to Google |
| Profile Health | snapshots + issue derivation | issue list + actions | fix in Google / create cadence post | content creation | fix fields in Google |
| Content Suggestions | generation + curation | curated topics + why-now | create post | content + publish | — |
| Google Posts | AI text/image on click, upload, reconcile | draft posts | create/generate | publish/schedule | — |
| Review Growth | scheduled sends, opt-out | campaigns/templates/QR | create + send campaigns | send/schedule | printing QR signs, recipient acquisition |
| Tasks | recommended tasks, overdue detection, reminders, escalation | task list | create/assign/complete | completion | physical tasks |
| Notifications | alert generation + routing + delivery | inbox | read/act | actions | — |
| HQ Reports | weekly generation + delivery | reports | generate custom | share | — |
| Competition | none (only competitor-comparison signals in reportability) | none | n/a | n/a | n/a |

---

# 19. Future Small Manager Opportunities

DO NOT IMPLEMENT. Each candidate is small and domain-focused, sits at the top
of an existing page, and reuses existing services/data.

## Dashboard → HQ / Operations Manager

- STATIC/REACTIVE TODAY: metric widgets only.
- BACKGROUND: summarize workspace state, detect anomalies, prepare daily
  briefing.
- DATA: dashboard metrics, alerts, tasks, reviews, posts.
- REUSE: GreplioDashboardMetricsService, GreplioAlertService.
- NEW DATA: none required.
- PREPARE WITHOUT APPROVAL: summary text, anomaly detection, briefing.
- REQUIRES APPROVAL: creating tasks/posts/replies.
- NEVER AUTOMATE BY DEFAULT: publishing, sending, external writes.
- BOX WOULD SAY: "3 reviews need replies, 1 post ready, 2 locations need
  attention — here is today's priority."

## Reviews → Review Manager

- STATIC/REACTIVE: work-first list, per-row actions.
- BACKGROUND: prioritize needs-reply queue, group themes, draft replies with
  risk notes.
- DATA: Review + drafts + risk + reportability + brand voice.
- REUSE: ReviewReplyDraftService, ReviewRiskClassifier, ReviewIntelligenceService.
- PREPARE WITHOUT APPROVAL: queue summary, draft texts, priority suggestions.
- REQUIRES APPROVAL: creating drafts at scale, publishing.
- NEVER AUTOMATE: auto-publishing replies.
- BOX: "14 reviews need replies; 3 are risky; I prepared drafts for the 5 most
  recent — review before publish."

## Google Profile Health → Profile Manager

- STATIC/REACTIVE: deterministic issue list.
- BACKGROUND: rank gaps by impact, track fixes over snapshots, prepare cadence
  post.
- DATA: LocationSeoSnapshot, health service output.
- REUSE: GoogleProfileHealthService, LocationSeoSuggestionService.
- PREPARE WITHOUT APPROVAL: issue summary, impact notes, fix checklist.
- REQUIRES APPROVAL: creating posts, reminders to fix fields.
- NEVER AUTOMATE: editing Google profile fields.
- BOX: "Phone missing at 2 locations — this blocks calls; add it in Google.
  Dental Clinic has no post in 45 days; I drafted a cadence post for approval."

## Suggestions / Google Posts → Content Manager

- STATIC/REACTIVE: curated queue + composer.
- BACKGROUND: rank best next topics, prepare 1–2 grounded drafts with images,
  track pipeline state.
- DATA: suggestions, sources, facts, profile snapshot, posts.
- REUSE: LocationSeoSuggestionQueueService, GooglePostTextGenerator,
  GooglePostImageGenerator, BundleGooglePostPublisher.
- PREPARE WITHOUT APPROVAL: drafts (copy+image) and pipeline summary.
- REQUIRES APPROVAL: creating/publishing posts.
- NEVER AUTOMATE: publishing without human confirmation.
- BOX: "Best next post: seasonal August update (grounded). Draft ready for
  review. Scheduled: 2, needs attention: 1."

## Review Requests → Review Growth Manager

- STATIC/REACTIVE: manual campaigns.
- BACKGROUND: propose campaign timing/segments from review velocity, draft
  neutral copy, report results.
- DATA: campaigns, recipients, QR scans, review counts.
- REUSE: ReviewRequestCampaignService, ReviewRequestTemplateRenderer,
  QrScanMetricsService, ReviewRequestMetricsService.
- NEW DATA (if wanted): open/click tracking.
- PREPARE WITHOUT APPROVAL: campaign draft, timing suggestion.
- REQUIRES APPROVAL: sending/scheduling.
- NEVER AUTOMATE: sending review requests without approval.
- BOX: "Review velocity low at Location X; QR sign has 12 scans but no
  campaign. I drafted a neutral email campaign — approve to schedule."

## Staff Tasks → Staff Coach / Operations Manager

- STATIC/REACTIVE: task list with reminders.
- BACKGROUND: suggest assignments from workloads, group overdue, draft
  completion notes.
- DATA: tasks, schedules, alerts, notifications.
- REUSE: ReputationTaskService, ReputationTaskEscalationService.
- PREPARE WITHOUT APPROVAL: workload summary, assignment suggestions.
- REQUIRES APPROVAL: creating/assigning tasks.
- NEVER AUTOMATE: pretending work is done.
- BOX: "5 tasks overdue; Maria is free Tuesday; suggested assignments ready —
  approve to assign."

## HQ Reports → HQ Manager

- STATIC/REACTIVE: metric reports.
- BACKGROUND: narrative weekly summary from metrics/recommended actions.
- DATA: WeeklyReport metrics.
- REUSE: WeeklyReportService, ReputationReportService.
- PREPARE WITHOUT APPROVAL: draft narrative.
- REQUIRES APPROVAL: sending to stakeholders.
- NEVER AUTOMATE: sending external reports without approval.
- BOX: "Weekly: rating held at 4.5, 12 new reviews, 2 locations improved —
  draft report ready to send."

## Competitor / Visibility Manager (future, data-limited today)

- Today there is no rank/competitor tracking; the manager would need new
  provider data (see Section 22) before it can summarize competition.

---

# 20. Competitor / SEO Current State

Repository search results for competitor/competition/local ranking/SERP/maps
ranking/keyword/SEO/search visibility/nearby businesses/rank tracking:

## WHAT EXISTS

- "Competitor" appears only in review reportability analysis: competitor or
  comparison reviews (`competitor_or_comparison`) are classified as potential
  spam/off-topic and gated through `GoogleReviewCategoryGate` ("Low quality
  information" suggestion). No competitive intelligence feature.
- Local SEO content: `LocationSeoSnapshot` (profile fields, photos, posts,
  cadence, completeness), event discovery, suggestions, growth plans — these
  improve presence but are not ranking measurements.
- SERP debug: `DataForSeoClient::getGoogleOrganicSerpTask` exists for debug
  commands (not a customer product feature).
- SEO keywords: no stored keyword/ranking table; no rank tracking UI.

## WHAT DATA WE ALREADY STORE

- BusinessProfileSnapshot (rating, review_count, categories, address, phone,
  website, hours, photos).
- LocationSeoSnapshot (photos, posts_count, days_since_latest_post,
  missing_profile_fields, completeness).
- Reviews (themes/aspects via analysis) — used for content suggestions, not
  SERP.
- LocationBusinessPost (DataForSEO post read model).

## WHAT PROVIDER SUPPORT EXISTS

- DataForSEO offers SERP/organic endpoints (client method exists) and local
  search/event endpoints; **not wired to a customer-facing rank or competitor
  feature**.

## WHAT IS NOT IMPLEMENTED

- No maps/SERP rank tracking, no keyword positions, no competitor list/comparison,
  no nearby-business discovery, no share-of-voice, no visibility score, no
  rank history table, no competitive alerts.

## STEP 4A EVIDENCE FOUNDATION (implemented)

As of Step 4A (2026-08-30), the first local visibility EVIDENCE layer IS
implemented: grounded tracked terms, DataForSEO Google Maps SERP Live
Advanced normalization, target matching, append-only visibility snapshots,
and local result evidence — see `STEP 4A — LOCAL VISIBILITY & COMPETITOR
EVIDENCE FOUNDATION` above. The Competitor / Local Visibility MANAGER UI,
share-of-voice, visibility scores, and competitive alerts remain future.

---

# 21. Revenue / Business Outcome Current State

Measurability of business outcomes:

| Outcome | CURRENTLY MEASURED | POSSIBLE FROM EXISTING PROVIDER BUT NOT IMPLEMENTED | NOT AVAILABLE |
| --- | --- | --- | --- |
| Website clicks | NO | DataForSEO profile data could expose some signals; not stored | — |
| Calls | NO | Phone presence only (missing-phone health); no call tracking | — |
| Directions | NO | Not collected | — |
| Bookings | NO | Not collected | — |
| Leads | NO (only review-request recipients/sends) | — | — |
| CRM / POS | NO | — | Not integrated |
| Revenue attribution | NO | — | Not integrated |
| Review request conversion | PARTIAL: recipients sent/skipped/failed counts; QR scans; NO link from request → resulting review | Could correlate review creation after send timestamps | — |
| Rating change | YES: rating delta visible in profile snapshots/alerts (rating_drop_detected) | — | — |
| Review velocity | YES: new_review counts, no-new-reviews alerts, report periods | — | — |
| Response rate/time | PARTIAL: answered/unanswered counts; NO SLA/time-to-respond metric | — | — |
| Google visibility/ranking | NO | DataForSEO SERP endpoints exist (debug) | Not implemented |

No ROI is fabricated anywhere in the product or this document.

---

# 22. Known Current Issues

Evidence-based only.

## Known test failures / gaps

- `MetricServiceTest` ARPU may fail (expected 6.67 vs actual 10.0) — known
  unrelated baseline (AGENTS.md).
- `LocationSeoExpertSuggestionServiceTest` OpenAI timeout cap (25 vs 45) —
  known pre-existing unrelated failure (review.txt Step 5.2 gate).
- `ManualReviewReplyWorkflowTest` requires DataForSEO credentials env —
  pre-existing at HEAD.
- `FilamentReviewUiFoundationTest` source/namespace assertions had
  pre-existing failures at Phase 1 gate; later restored/fixed.

## Support-only clutter / technical pages

- Hidden technical resources remain routable (sync runs, live checks,
  snapshots, sending settings, drafts, approvals, event opportunities).
- Legacy `Location SEO Event Posts` route remains for support.

## Duplicate logic

- Two reply-generator families coexist (`ReviewReplies/` and
  `ReviewReplyGenerators/`) with a resolver for each — historical duplication.
- Suggestion generation has rule-based + OpenAI paths sharing `safeInput`
  (intentional fallback, but dual code paths).
- Health signals exist both as `LocationSeoSnapshot` fields and legacy
  suggestion rows (profile_optimization/photo) still stored.

## Old routes still available

- `/google-content` compatibility page, `/location-seo-event-posts`,
  hidden resources above — intentional, but adds support surface.

## Provider limitations

- Bundle media schema was initially provider-unverified; now verified against
  the authoritative contract and proven live (multipart upload + create-post).
- Event/offer/CTA post types schema-verified but not live-published.
- Review-reply live publish deferred (no real write yet).
- No email open/click tracking; no SMS delivery receipts.
- Two independent apps may publish to the same GBP (user-reported); Greplio
  does not coordinate with the other app.

## Parts verified only with mocks

- Scheduled (future-date) posts, rejected/failed provider paths, reportability
  AI analyzer, risk triage AI, SMS sending, email campaign delivery,
  review-reply publishing, webhook processing — all mocked in tests.

## Known customer UX issues from review.txt / history

- Technical provider columns previously visible (Review Origin, Reply Status)
  were hidden by default after customer feedback.
- Suggestions previously mixed profile health with content (fixed in Steps
  5/5.1); cadence-meta leak and near-duplicates fixed in 5.1.
- `days_since_latest_post` negative-sign bug fixed in 5.2; historical negative
  rows remain as audit evidence.
- Dashboard/onboarding widget copy issues in GreplioOnboardingUxTest were
  pre-existing and not chased.

## Intentionally deferred

- Facebook/social platforms beyond Google Business.
- Bundle webhooks for Google connection/publishing (explicit reconciliation
  only).
- Auto-posting of Google posts (OFF by design).
- Live review-reply publication (waits for customer approval).
- Local media-library upload inside Ideas/Sources was wired via Spatie; the
  composer image selection uses upload/AI/source photo/URL.

---

# 23. Test Coverage

Summarized from the repository (tests/Feature + tests/Unit). No claim is made
that tests were re-run in this documentation task beyond what is cited from
existing gate reports.

| Group | Representative tests |
| --- | --- |
| Review import/sync | DataForSeoReviewSyncTest, DataForSeoReviewSyncJobTest, DataForSeoReviewPingbackTest, ReviewSyncFoundationTest, ReviewIntelligenceServiceTest, DataForSeoTaskIdempotencyTest |
| Reply drafts/quality | ReviewReplyDraftServiceTest, AiReplyGeneratorBoundaryTest, ReviewReplyDraftApprovalWorkflowTest, AiReviewReplyDraftsTest, AiReplySettingsTest, BrandVoiceSettingsTest |
| Risk | ReviewRiskClassifierTest, ReviewRiskAlertServiceTest, ReviewRiskAlertResourceTest, GreplioRiskAlertTriageTest, RiskAlertNotificationRoutingTest |
| Reportability | ReviewReportabilityServiceTest, ReviewReportabilityAnalysisTest, ReviewReportabilityResourceTest, ReviewReportabilityTabsTest, GreplioReportableReviewsTest |
| Google Posts | GooglePostsStep3Test, GooglePostRuntimeStep36Test, GoogleProfileBindingStep37Test, GoogleBusinessPostWorkflowTest, GoogleContentStudioPostTest, GreplioBundleTestGbpPostCommandTest |
| Suggestions/Content | LocationSeoSuggestionCurationStep4Test, ContentSuggestionsProfileHealthStep5Test, ContentSuggestionQualityStep51Test, LocationSeoSuggestionResourceTest, LocationSeoSuggestionServiceTest, LocationSeoExpertSuggestionServiceTest |
| Profile health | ProfileHealthCadenceStep52Test, ContentSuggestionsProfileHealthStep5Test, LocationSeoSnapshotServiceTest |
| Review requests | ReviewRequestCampaignTest, ReviewRequestCampaignProfessionalFlowTest, ReviewRequestSchedulingTest, ReviewRequestCsvUploadTest, ReviewRequestRecipientImportTest, ReviewRequestComplianceTest, ReviewRequestGdprOptOutTest, ReviewRequestSendingTest, ReviewRequestSendingSettingsTest, ReviewRequestBulkSendingTest, ReviewRequestReadinessTest |
| QR | ReviewRequestAssetFoundationTest, ReviewRequestAssetScanEventTest, QrScanMetricsServiceTest |
| Tasks | ReputationTaskFoundationTest, ReputationTaskDashboardUxTest, ReputationTaskEscalationServiceTest, OverdueTaskReminderCommandTest |
| Notifications | GreplioNotificationInboxTest, GreplioNotificationDeliveryServiceTest, GreplioNotificationRoutingServiceTest, email/SMS/Slack/Teams delivery tests |
| HQ reports | WeeklyReportServiceTest, WeeklyReportScheduledCommandTest, WeeklyReportDeliveryChannelsTest, HqReportExportTest, HqReportLocationScopeTest |
| Tenant/location access | LocationAccessServiceTest, LocationScopedResourceAccessTest, UsersLocationAccessTest, GreplioPermissionVisibilityTest, TenantPermissionServiceTest |
| Provider/connection | BundleGbpConnectionUxTest, BundleGoogleBusinessConnectionReconciliationTest, BundleGoogleReviewImportServiceTest, BundleReviewReplyLocationScopingTest, SocialWorkspaceFoundationTest, SocialWebhookFoundationTest |
| Monitoring/health | GreplioDailyMonitoringServiceTest, GreplioMonitoringHealthTest, GreplioMonitoringWatchdogTest, GreplioAdvancedMonitoringHealthTest, GreplioAdvancedMonitoringWatchdogTest |
| SaaSykit/billing | Services/* (Subscription, Order, Checkout, PaymentProviders), Filament Admin resource tests, Livewire checkout tests |

## Known latest gate results (from review.txt)

- Google Profile Growth epic: 83 related tests pass.
- Step 3.6 runtime: 25 tests / 121 assertions; related gate 181 tests green.
- Step 3.7 binding: 29 tests / 68 assertions; related gate 292 tests green.
- Step 3.9 live verification: 61 tests / 203 assertions pass.
- Step 4 curation: focused suite passes (details in review.txt).
- Step 5: 26 tests / 55 assertions; related gate 262 tests / 895 assertions.
- Step 5.1: 25 tests / 45 assertions; related gate 287 tests / 940 assertions.
- Step 5.2: 13 tests / 31 assertions; related gate 335 passed / 1153 assertions
  with only the known unrelated LocationSeoExpertSuggestionServiceTest failure.
- Reviews Phase 1: 15 tests / 57 assertions; related gate 205 passed / 1110
  assertions with pre-existing unrelated failures.

---

# 24. Real-world Verified Capabilities

Everything actually proven against real external services (from review.txt +
logs). Nothing else is claimed as live.

| Capability | Date / context | PROVEN | NOT PROVEN |
| --- | --- | --- | --- |
| Real OpenAI text generation | Step 3.6 DEV | HTTP 200; Romanian grounded Google post text | production load |
| Real OpenAI image generation | Step 3.6 DEV | gpt-image-1 1024x1024 PNG durable, HTTP 200 | — |
| Real Bundle media upload | 2026-08-27 10:00:51 | multipart POST /api/v1/upload HTTP 200, upload id stored | other media modes (from-url) |
| Real Bundle post creation | 2026-08-27 10:00:51 | POST /api/v1/post HTTP 200, provider_post_id stored | Event/Offer/CTA variants |
| Real Google visible post | 2026-08-27 | post 3114 published + confirmed 10:10:02; visible in Google "From the owner" ~5 min | scheduling/future-dated publish |
| Google profile connection | 2026-08-16 onward | real Google accounts discovered through Bundle OAuth; verified binding for Dental Clinic (2026-08-27 09:16:42) | — |
| Review collection | DEV | real DataForSEO review/profile collection in DEV logs | production |
| Review reply publishing | not yet | publish path + verification implemented and tested with mocks | NO live review-reply write |
| Email/SMS campaign delivery | not yet | services + tests with mocks | NO live campaign sends |

---

# 25. Important Source Files (Appendix)

Primary files another engineer should inspect per domain (not exhaustive).

## Dashboard / Overview

- app/Filament/Dashboard/Pages/Dashboard.php, Overview.php
- app/Filament/Dashboard/Widgets/*
- app/Services/Greplio/GreplioDashboardMetricsService.php
- app/Services/Greplio/LocationScorecardService.php
- app/Services/Greplio/Reporting/LocationScorecardService.php

## Locations / connections

- app/Filament/Dashboard/Resources/Locations/*
- app/Services/Greplio/LocationOnboardingService.php
- app/Services/Greplio/LocationBootstrapService.php
- app/Services/Greplio/LocationConnectionHealthService.php
- app/Services/Greplio/LocationDeletionCleanupService.php
- app/Services/Greplio/GoogleBusinessProfileReadinessService.php
- app/Services/Greplio/Billing/LocationEntitlementService.php

## Reviews / AI replies

- app/Filament/Dashboard/Resources/Reviews/*
- app/Services/Greplio/ReviewSyncService.php
- app/Services/Greplio/ReviewProviders/DataForSeo/*
- app/Services/Greplio/ReviewIntelligenceService.php
- app/Services/Greplio/ReviewReplyDraftService.php
- app/Services/Greplio/ReviewReplyGenerators/*
- app/Services/Greplio/ReviewReplies/*
- app/Services/Greplio/ReviewReplyPublishPreparationService.php
- app/Services/Greplio/ReviewReplyManualPublishService.php
- app/Services/Greplio/ReviewReplyQualityEvaluator.php
- app/Services/Greplio/ReviewReplySeoContextService.php
- app/Services/Greplio/ReviewReplyLanguageResolver.php

## Risk / reportability

- app/Services/Greplio/ReviewRiskClassifier.php
- app/Services/Greplio/ReviewRiskAlertService.php
- app/Services/Greplio/ReviewRiskTriageService.php
- app/Services/Greplio/ReviewReportability/*
- app/Services/Greplio/ReviewReportabilityService.php
- app/Services/Greplio/GoogleReviewPolicySourceService.php
- app/Services/Greplio/GooglePolicyValidationService.php
- app/Filament/Dashboard/Resources/ReviewRiskAlerts/*
- app/Filament/Dashboard/Resources/ReviewReportabilityAnalyses/*

## Google posts

- app/Filament/Dashboard/Resources/GooglePosts/*
- app/Services/Greplio/BundleGooglePostPublisher.php
- app/Services/Greplio/GooglePostTextGenerator.php
- app/Services/Greplio/GooglePostImageGenerator.php
- app/Services/Greplio/BundleSocial/BundleSocialPostClient.php
- app/Console/Commands/GreplioReconcileGooglePostsCommand.php
- app/Console/Commands/GreplioGooglePostPublishCommand.php

## Content / suggestions / profile health

- app/Filament/Dashboard/Resources/LocationContentIdeas/*
- app/Filament/Dashboard/Resources/LocationSeoSuggestions/*
- app/Filament/Dashboard/Pages/GoogleProfileHealth.php
- app/Services/Greplio/LocationSeoSuggestionService.php
- app/Services/Greplio/LocationSeoSuggestionQueueService.php
- app/Services/Greplio/LocationSeoSuggestions/*
- app/Services/Greplio/GoogleProfileHealthService.php
- app/Services/Greplio/LocationSeoSnapshotService.php
- app/Services/Greplio/LocationSeoEvent* (opportunity/draft/idea services)
- app/Services/Greplio/LocationSeoEvents/*
- app/Services/Greplio/GoogleContentSummaryService.php

## Bundle / social

- app/Services/Greplio/BundleSocial/* (all)
- app/Services/Greplio/BundleGooglePostPublisher.php

## Review requests / QR

- app/Filament/Dashboard/Resources/ReviewRequestCampaigns/*
- app/Filament/Dashboard/Resources/ReviewRequestAssets/*
- app/Services/Greplio/ReviewRequest* (all)
- app/Jobs/Greplio/SendReviewRequestCampaignJob.php
- app/Http/Controllers/Greplio/ReviewRequestAssetScanController.php
- app/Http/Controllers/Greplio/ReviewRequestOptOutController.php
- app/Http/Controllers/Greplio/ReviewRequestTwilioStopWebhookController.php

## Operations / notifications

- app/Filament/Dashboard/Resources/ReputationTasks/*
- app/Filament/Dashboard/Resources/StaffWorkingSchedules/*
- app/Filament/Dashboard/Resources/GreplioAlerts/*
- app/Filament/Dashboard/Resources/AlertNotificationDeliveries/*
- app/Filament/Dashboard/Resources/AlertNotificationPreferences/*
- app/Services/Greplio/ReputationTaskService.php
- app/Services/Greplio/Tasks/ReputationTaskEscalationService.php
- app/Services/Greplio/GreplioAlertService.php
- app/Services/Greplio/AlertNotificationDispatcherService.php
- app/Services/Greplio/Notifications/*
- app/Services/Greplio/InAppNotificationService.php

## Reports

- app/Filament/Dashboard/Resources/WeeklyReports/*
- app/Services/Greplio/WeeklyReportService.php
- app/Services/Greplio/ReputationReportService.php
- app/Services/Greplio/WeeklyReportDeliveryService.php
- app/Services/Greplio/HqReportLocationScopeService.php

## Monitoring / health / commands

- app/Filament/Dashboard/Pages/AdvancedMonitoring.php
- app/Services/Greplio/GreplioDailyMonitoringService.php
- app/Services/Greplio/DataForSeoDiagnosticsLogger.php
- app/Services/Greplio/DataForSeoConnectionCheckService.php
- app/Console/Commands/Greplio* (monitoring, doctor, audit, export)
- routes/console.php (scheduler)
- bootstrap/app.php (queue/schedule wiring)

## Billing / SaaSykit

- app/Filament/Dashboard/Resources/Subscriptions/*, Orders/*, Transactions/*
- app/Services/PaymentProviders/*
- app/Services/SubscriptionService.php, OrderService.php, CheckoutService.php
- app/Services/Greplio/Billing/LocationEntitlementService.php

## Support / hidden resources

- app/Filament/Dashboard/Resources/ReviewReplyDrafts/*
- app/Filament/Dashboard/Resources/ReviewReplyApprovals/*
- app/Filament/Dashboard/Resources/BusinessProfileSnapshots/*
- app/Filament/Dashboard/Resources/ReviewSyncRuns/*
- app/Filament/Dashboard/Resources/BusinessProfileSyncRuns/*
- app/Filament/Dashboard/Resources/GoogleLiveChecks/*
- app/Filament/Dashboard/Resources/LocationSeoEventOpportunities/*
- app/Filament/Dashboard/Resources/LocationSeoEventPosts/*
- app/Filament/Dashboard/Resources/SocialDestinations/*
- app/Filament/Dashboard/Resources/LocationGrowthPlans/*

## Key models

- app/Models/Review.php, ReviewReplyDraft.php, ReviewRiskAlert.php,
  ReviewReportabilityAnalysis.php, ReviewProviderMapping.php
- app/Models/Location.php, BusinessProfileSnapshot.php, LocationSeoSnapshot.php,
  LocationSeoSuggestion.php, LocationContentIdea.php, LocationGrowthPlan.php
- app/Models/SocialWorkspace.php, SocialConnection.php, SocialDestination.php,
  LocationSocialDestination.php
- app/Models/ReviewRequest*.php (Campaign, Recipient, Asset, Template,
  SendingSetting, ScanEvent)
- app/Models/ReputationTask.php, GreplioAlert.php,
  AlertNotificationDelivery.php, AlertNotificationPreference.php,
  StaffWorkingSchedule.php, WeeklyReport.php

---

# 26. Current DEV URLs (Appendix)

Reference tenant UUID: `49d2c5a6-157a-406a-a547-84cc376fd2c8`.
Base: `https://dev.greplio.com/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8`

## Customer pages

- Dashboard: `/dashboard/49d2c5a6-157a-406a-a547-84cc376fd2c8`
- Locations: `.../locations`
- Add location (Google): `.../locations/add-from-google`
- Add location (manual): `.../locations/create`
- Location detail: `.../locations/{location}`
- Connect Google: `.../locations/{location}/connect-google`
- Overview: `.../overview`
- HQ Reports: `.../weekly-reports`
- Alerts: `.../greplio-alerts`
- Google Profile Health: `.../google-profile-health`
- Ideas & Sources: `.../location-content-ideas`
- Suggestions: `.../location-seo-suggestions`
- Google Posts: `.../google-posts` (+ `/create`, `/{record}/edit`)
- Reviews & A.I. Replies: `.../reviews` (+ `/{record}`)
- Risk Alerts: `.../review-risk-alerts`
- Reportable Reviews: `.../review-reportability-analyses`
- QR Review Assets: `.../review-request-assets`
- Review Requests: `.../review-request-campaigns` (+ `/create`,
  `/{record}/edit`, `/{record}/import-leads`)
- Staff Tasks: `.../reputation-tasks`
- Staff Schedules: `.../staff-working-schedules`
- Notifications: `.../alert-notification-deliveries`
- Users: `.../users`
- Invitations: `.../invitations`
- Teams: `.../teams`
- Roles: `.../roles`
- Brand Voice: `.../brand-voice-settings`
- Notification Preferences: `.../alert-notification-preferences`
- Advanced Monitoring: `.../advanced-monitoring`
- Subscriptions: `.../subscriptions`
- Orders: `.../orders`
- Transactions: `.../transactions`
- Setup Greplio: `.../setup-greplio`
- How Greplio Works: `.../greplio-documentation`
- Referrals: `.../referrals`
- Referral Rewards: `.../referral-rewards`

## Hidden / support URLs

- Business Facts: `.../location-growth-plans`
- Business Profile Snapshots: `.../business-profile-snapshots`
- Business Profile Sync Runs: `.../business-profile-sync-runs`
- Review Sync Runs: `.../review-sync-runs`
- Google Live Checks: `.../google-live-checks`
- Location Monitoring Settings: `.../location-monitoring-settings`
- AI Reply Settings: `.../ai-reply-settings`
- Review Reply Drafts: `.../review-reply-drafts`
- Review Reply Approvals: `.../review-reply-approvals`
- Review Request Templates: `.../review-request-templates`
- Review Request Recipients: `.../review-request-recipients`
- Review Request Sending Settings: `.../review-request-sending-settings`
- Social Destinations: `.../social-destinations`
- Location SEO Event Opportunities: `.../location-seo-event-opportunities`
- Location SEO Event Post Ideas: `.../location-seo-event-post-ideas`
- Location SEO Event Posts: `.../location-seo-event-posts`
- Google Content (compat): `.../google-content`
- Tenant Settings: `.../tenant-settings`
- Create Workspace: `.../create-workspace`
- Admin panel: `https://dev.greplio.com/admin`
- Horizon: `https://dev.greplio.com/horizon`

## Public / support routes

- Safe review artifacts: `https://dev.greplio.com/review/latest.txt`,
  `.../review/doc.txt`, `.../review/greplio-current-system-latest.txt` (this
  document), plus the ~22 step artifacts listed in routes/web.php.
- QR scan: `https://dev.greplio.com/r/{publicKey}`
- Opt-out: `https://dev.greplio.com/review-requests/opt-out/{token}`
- Approval magic link: `https://dev.greplio.com/review-reply-approvals/{approval}`
- Twilio STOP webhook: `https://dev.greplio.com/webhooks/twilio/review-requests/stop`
- DataForSEO pingbacks: `https://dev.greplio.com/api/greplio/dataforseo/reviews/pingback`,
  `https://dev.greplio.com/api/greplio/dataforseo/business-profiles/pingback`
- Bundle webhook: `https://dev.greplio.com/api/greplio/bundle-social/webhook`
- Payment webhooks: `https://dev.greplio.com/api/payments-providers/{provider}/webhook`

---

# 27. Verification Notes

- This document was produced by reading AGENTS.md, review.txt,
  original-review.txt, docs/, routes, Filament resources, services, jobs,
  commands, scheduler, config, models, constants, and tests.
- Claims about live verification are sourced from review.txt Step 3.6/3.9
  entries and stored logs; no new external writes were performed.
- No code, migration, provider, or customer behavior was changed to produce
  this document.

---

# 28. AI Provider Architecture

## PROVIDER-AGNOSTIC MANAGERS

Greplio managers (Review Manager, Content Manager, Profile Manager, Review
Growth Manager, Next Best Action, future Competitor/HQ managers) are
provider-agnostic. Managers request a business task through the shared
`GreplioAiRouter` (`app/Services/Greplio/Ai/GreplioAiRouter.php`) and receive
a normalized `GreplioAiResult` (`provider`, `model`, `protocol`, `content`,
optional `structured` payload, request id, token usage, latency, finish
status). They never contain `if DeepSeek ...` / `if OpenAI ...` branches and
never instantiate provider clients.

Business tasks are defined in `App\Constants\GreplioAiTask`:
`google_post_copy`, `review_reply`, `manager_reasoning`,
`business_issue_analysis`.

How a future manager calls AI:

```php
$result = $router->run(
    task: GreplioAiTask::GOOGLE_POST_COPY,
    input: [
        'system' => '...',
        'messages' => [['role' => 'user', 'content' => '...']],
    ],
    options: [
        'structured' => true,
        'schema_name' => 'google_post',
        'schema' => [...],
        'max_output_tokens' => 1200,
        'reasoning_effort' => 'low',
    ],
);
```

Provider-specific adapters own endpoint, authentication, protocol mapping,
request format, response normalization, usage, and provider errors:

- `DeepSeekTextProvider` — DEV text provider (DeepSeek Flash).
- `OpenAiTextProvider` — production/configurable text provider.

Provider selection is configuration-driven
(`services.greplio.ai_manager`), with optional per-task provider/model
overrides reserved for the future. There is intentionally NO automatic
fallback chain: a configured provider failure fails safely and visibly.

## DEV

DeepSeek Flash (`deepseek-v4-flash`) through the configured DeepSeek
OpenAI-compatible endpoint and protocol (`DEEPSEEK_PROTOCOL=responses`).
Model identifier is configurable via `DEEPSEEK_MODEL`.

## PROD

OpenAI / configurable. Production sets `GREPLIO_AI_MANAGER_PROVIDER=openai`
to route manager text tasks to OpenAI using existing Greplio OpenAI
configuration.

## TEXT

Provider routed (DeepSeek in DEV, OpenAI in production) via
`GreplioAiRouter`. Structured output uses the provider's json-schema support
when requested; generated output must still pass deterministic business
validation (provider success is not business success).

## IMAGE

Existing OpenAI image pipeline currently retained
(`GooglePostImageGenerator`, `gpt-image-1`). DeepSeek Flash is text/reasoning
only; image generation is not routed through it. A future image provider can
be introduced deliberately without forcing one provider to handle every
modality.

## PAGE LOAD

Zero AI calls on ordinary page render. Managers render stored/deterministic
state; AI belongs in background jobs, explicit generation actions, or
scheduled bounded preparation.

## AI TASKS

Background or explicit action only, with idempotent bounded preparation:
no uncontrolled regeneration per scheduler cycle, bounded retries on genuine
failure only, stored/reused successful results, and explicit distinction
between manual regenerate and automatic generation.

## SECURITY

Keys are server-side only (`DEEPSEEK_API_KEY`, `GREPLIO_OPENAI_API_KEY`).
Never log, print, commit, or expose keys, tokens, Authorization headers, or
raw authentication config. Observability logs record task, provider, model,
protocol, success/failure, latency, token usage, and request id — never
secrets.

## STEP 20D — TRUTH-CONSTRAINED VISUAL SYNTHESIS V1

Research rationale and architecture are recorded in
`docs/step20d-research-record.md`. The Step 20D V1 pipeline is a STAGE
UPGRADE of the existing single image pipeline, not a second provider stack:

POST -> SEMANTIC KERNEL -> TRUTH ENVELOPE -> SPECIFICITY BUDGET -> VISUAL DNA
-> MULTIPLE TEXTUAL CONCEPTS -> gpt-image-2 (max 2 generations) ->
MULTI-STAGE PIXEL GATE -> BEST SAFE HIGH-RELEVANCE IMAGE.

### Semantic kernel

`GreplioVisualSemanticKernelService` deterministically extracts
POST_PURPOSE, PRIMARY_IDEA, PRIMARY_ACTIVITY, BENEFIT, EMOTIONAL_TONE,
SAFE_SUBJECTS, SAFE_OBJECTS, SEASON, SETTING_CLASS, SOCIAL_CONTEXT,
VISUAL_ENERGY and KEY_SEMANTIC_ANCHORS from the post (EN and RO). The kernel
is specific about the IDEA and never contains business names, addresses or
venue reality.

### Truth envelope

`GreplioVisualTruthEnvelopeService` classifies VERIFIED_BUSINESS_FACTS,
SAFE_GENERIC_FACTS, UNSUPPORTED_BUSINESS_DETAILS and
FORBIDDEN_REALITY_CLAIMS per category. Actual premises, interiors, staff,
customers, dishes, drinks, products, views, rooms, vehicles, listings and
signage are always unsupported for AI generation in V1.

### Specificity budget

`VisualSpecificityLevel`: TOPIC_SPECIFIC + CATEGORY_SPECIFIC are allowed;
BUSINESS_REALITY_SPECIFIC is forbidden for AI unless an explicit approved
reference/media workflow exists (not present in V1).

### Visual DNA

`GreplioBusinessVisualDnaService` derives STYLE ONLY from approved
business/location visual settings through a whitelisted style vocabulary.
Room layout, building shape, signage, identity, products and geometry never
enter the DNA.

### Concept planning and progressive generation

`GreplioVisualConceptPlanner` plans exactly three textual concepts that
differ in subject, composition, activity, camera distance and setting
abstraction, then pre-scores them (SEMANTIC_RELEVANCE, TRUTH_COMPLIANCE,
REALITY_RISK, DISTINCTIVENESS, MARKETING) before any image call.
`GreplioTruthConstrainedVisualSynthesisService` generates concept #1, accepts
immediately when the gate passes, and otherwise tries a materially different
concept #2 (hard max: 2 gpt-image-2 calls per post). Rejected candidates are
deleted; the fallback order is approved relevant real media -> deterministic
branded editorial graphic when appropriate -> NO IMAGE. A technically safe
but ugly or irrelevant image is never attached.

### Multi-stage scoring

`TruthConstrainedPixelJudge` (actual pixels only) returns structured scores
for semantic alignment, topic relevance/specificity, business reality risk,
unsupported detail, aesthetic/composition/professional quality, physical
realism, anatomy, artifacts, text/logo hallucination, visual-DNA alignment,
too-generic, customer-publishable and Google reality safety. The evaluator
is never told the expected verdict.

`TruthConstrainedVisualGateDecisionService` enforces hard gates:

- business reality risk must be LOW;
- unsupported business detail / premises / recognizable location / skyline /
  signage / fake identity / fake staff / unverified product => reject;
- topic relevance must be STRONG (MODERATE no longer passes);
- semantic alignment >= 8, aesthetic/composition/professional >= 8,
  artifact-free >= 7, DNA alignment >= 6;
- TOO_GENERIC = reject; customer-publishable must be YES;
- google reality safety must be PASS.

### Semantic scorer contract

`VisualSemanticSimilarityScorer` + `LocalSigLIP2VisualSemanticScorer`
implement the local SigLIP2 contract with an availability probe. V1 records
the local encoder as not operationally deployable in this environment and
never fakes a score; the VLM judge is the primary scorer
(`semantic_score_source=vlm_judge_v1`).

### Golden Set and calibration

`GreplioVisualGoldenSet` stores only human-reviewed Step 20C outcomes
(FAILED fake-operatory/hardware dental set and the accepted human-first
lifestyle set). `GreplioVisualCalibrationService` reports human/evaluator
agreement, false accepts and false rejects with sample-size limitations.

### Five-location pilot and review surface

Posts 4207-4211 keep their copy; the Step 20D command generates NEW candidate
images only, preserves every previous image under
`storage/app/greplio/review/step20d/evidence/`, attaches a candidate only
after the new gate passes, and persists kernel/envelope/dna/concepts/scores
in post metadata (`metadata.step20d_*`). The signature-protected review
gallery at `/greplio-review/step20d-truth-constrained-visual-synthesis`
shows OLD vs NEW per location; the deterministic contact sheet is composed
with GD (no AI call). Page render performs no provider calls.

## STEP 20E — SEMANTIC-HOOK VISUAL SYSTEM V1

Human review found Step 20D = FAIL (beautiful but interchangeable images;
0/5 human accepts vs 5/5 automated accepts). Step 20E supersedes Step 20D
selection logic while reusing its infrastructure. Research record:
`docs/step20e-research-record.md`.

### Visual semantic hook

`GreplioVisualSemanticHookService` returns PRIMARY_VISUAL_HOOK,
SECONDARY_VISUAL_ANCHORS, MUST_BE_VISIBLE, MUST_NOT_DOMINATE, REALITY_RISK
and a UNIQUE_IDEA_TEMPLATE from the semantic kernel + truth envelope.
Adjective-only answers (professional/friendly/premium/warm/welcoming/
quality) are rejected as non-visual. Every concept records
HOOK_VISIBILITY (PRIMARY/SECONDARY) and a one-sentence UNIQUE_VISUAL_IDEA.

### Representation modes

`VisualRepresentationMode`: REAL_MEDIA, PHOTOREAL_EDITORIAL,
EDITORIAL_ILLUSTRATION, MACRO_DETAIL, BRANDED_GRAPHIC, NO_IMAGE.
`GreplioVisualRepresentationModeService` matches mode to reality risk:
reality-sensitive contextual scenes route to premium EDITORIAL_ILLUSTRATION
or MACRO_DETAIL instead of another generic photorealistic person.
BRANDED_GRAPHIC fallback requires a real logo; no synthetic logo/text is
ever AI-rendered.

### Concept diversity

`GreplioVisualConceptPlanner` now produces three concepts differing in
VISUAL IDEA and REPRESENTATION MODE (photoreal / illustration / macro across
the set), removes the default people bias (people appear only when the post
benefits), flags generic smiling-person/diner concepts as
CONCEPT_TOO_GENERIC, and runs a diversity hard gate (subject type, activity,
composition, representation mode, semantic hook) before any image call.

### Evidence-based judge and gate

`SemanticHookPixelJudge` requires VISIBLE_EVIDENCE for positive semantic
claims, scores SEMANTIC_ANCHOR_COVERAGE (NONE/WEAK/GOOD/STRONG), detects
STOCK_PHOTO_CLICHE and interchangeability. `SemanticHookVisualGateDecision
Service` accepts only when: semantic hook visible, anchor coverage STRONG,
interchangeability LOW, reality risk LOW, customer-publishable YES,
aesthetic/composition/professional >= 8. A beautiful interchangeable image
is a FAIL.

### Pairwise and blind matching

`PairwiseImageRankingService` compares candidates for one post (hook,
quality, safety, distinctiveness, publishability). `BlindPostImageMatching
Service` presents post kernels and images WITHOUT pairing (shuffled), asks
the evaluator to match them, and returns a confusion matrix,
MATCH_ACCURACY and CROSS_BATCH_VISUAL_SIMILARITY.

### Golden Set and recalibration

Golden Set expanded to 13 items: the five Step 20D final images are human
REJECT with BEAUTIFUL_BUT_INTERCHANGEABLE / HOOK_MISSING / STOCK_CLICHE /
WEAK_VISIBLE_EVIDENCE reason codes (automated 9/10 scores are never treated
as human truth). Recalibration requires >= 4/5 Step 20D images rejected by
the new judge before a real pilot; the pilot command blocks otherwise.

### Step 20E pilot and review surface

Posts 4207-4211 keep copy; Step 20D images are preserved as evidence under
`storage/app/greplio/review/step20e/evidence/`; candidates attach only after
the semantic-hook gate passes. Review surfaces: signature-protected gallery
(`/greplio-review/step20e-semantic-hook-visual-system`), one large
individual review page per post, and a full-width GD contact sheet
(STEP20D FAILED row vs STEP20E NEW row, non-overlapping labels).
Page render performs no provider calls.

## STEP 20F — REAL END-TO-END 5-LOCATION GENERATION PROOF

Executed the canonical Greplio product flow for real on the five active
locations of user tomtoe6600@gmail.com (tenant 49d2c5a6-...):

- Entrypoint: `greplio:step20f-real-end-to-end` (internal command composing
  the same canonical services as the controlled content runs:
  LocationAccessService, GooglePostCopyContextBuilder, GreplioAiRouter with
  the configured real text provider, GooglePostCopyValidator, canonical
  draft persistence, then GreplioStep20EVisualPilotService for images).
- Five new Google Post drafts (ids 4372-4376, marker
  STEP20F_REAL_END_TO_END_20260904), one per active location, distinct from
  the Step20C/D/E evidence posts (maximum measured copy Jaccard similarity
  0.32 against prior posts; zero near-duplicates).
- Real text: 7 DeepSeek (deepseek-v4-flash) calls via GreplioAiRouter
  (max 2 attempts/location, empty-response retry handled). Real images:
  gpt-image-2 high 1024x1024 through the Step 20E semantic-hook pipeline
  with actual-pixel judge (8 generations, 5 final attachments, 3
  rejected/replaced candidates).
- Pipeline defect found and fixed during the run: the semantic kernel's
  English "care" token collided with Romanian "care" ("which/that"),
  misrouting two hospitality posts to the oral-wellness direction. Kernel
  banks are now language-scoped with a bounded loanword list, and oral
  routing requires dental category or a strong dental marker score.
  Regression tests cover both Romanian "pe care o oferim" and English
  service copy.
- All five posts remain DRAFT/PENDING APPROVAL, scheduled 2026-09-06 through
  2026-09-10, published_at NULL; historical Step20C/D/E pilot drafts were
  moved to the safe `archived` state (evidence preserved) so the customer
  Google Posts list clearly shows the five new Step20F drafts.
- Blind post<->image matching: 5/5 correct (accuracy 1.0);
  CROSS_BATCH_VISUAL_SIMILARITY reported HIGH (three hospitality table
  scenes) - flagged for human review; no publication.

## STEP 20G — PREMIUM ABSTRACT / BRANDED-EDITORIAL IMAGE SYSTEM V1

Human review of Step 20F = FAIL: visually repetitive hospitality/table
scenes, still too photographic, stock/editorial feel, weak brand
distinction. Step 20G replaces scene recreation with premium conceptual /
branded-editorial creative when no approved real business photo exists.

- New visual priority: CUSTOMER_SELECTED_REAL_MEDIA ->
  APPROVED_RELEVANT_LOCATION_MEDIA -> APPROVED_RELEVANT_BUSINESS_MEDIA ->
  PREMIUM_BRANDED_EDITORIAL -> PREMIUM_CONCEPTUAL -> NO_IMAGE. People are
  optional, never the default; PHOTOREAL_GENERIC_PEOPLE is not a fallback.
- New representation modes: PREMIUM_BRANDED_EDITORIAL (AI visual background
  + deterministic Greplio typography overlay) and PREMIUM_CONCEPTUAL
  (high-end editorial/conceptual creative, no branding). AI backgrounds are
  text-free (no words/letters/business name/logo/signage/pseudo-text);
  AI_GENERATED_TEXT = 0.
- GreplioVisualMotifLibrary: motif families by POST INTENT (CELEBRATION,
  HOSPITALITY, SERVICE_EXPERIENCE, CUSTOMER_FEEDBACK, VISIT_PLANNING,
  PREVENTIVE_CARE, INTRODUCTION, COMMUNITY, GENERAL) with SAFE_MOTIFS /
  SAFE_MATERIALS / SAFE_ACTIONS / VISUAL_ENERGY / ABSTRACTION_LEVEL /
  UNSAFE_LITERAL_INTERPRETATIONS.
- GreplioPremiumEditorialPlanner: style families rotated deterministically
  (EDITORIAL_MINIMAL, CINEMATIC_ABSTRACT, TACTILE_STILL_LIFE,
  LUXURY_GEOMETRIC, SOFT_GRADIENT_EDITORIAL, MATERIAL_MACRO,
  PREMIUM_ILLUSTRATIVE); each concept carries abstraction level, layout,
  TEXT_SAFE_AREA and a deterministic short headline derived from the semantic
  kernel.
- GreplioPostGraphicComposer: deterministic GD compositor (no AI call)
  overlays headline / optional business name / AI_STYLE_PALETTE accent on the
  text-free background, using system fonts (DejaVu/Liberation). Real uploaded
  logos only; when no logo exists none is created. Outputs version A
  (no text) and version B (headline) with background/overlay/final-composite
  provenance; final size 1024x1024.
- Premium pixel judge + gate: topic cue visible, STRONG relevance,
  premium/agency quality, no overdesign/template/random-abstract, no fake
  business reality, customer-publishable; headline is composed
  deterministically, never AI-generated.
- Five existing Step 20F posts (4372-4376) reused; Step 20F finals preserved
  as evidence under storage/app/greplio/review/step20g/evidence/; new Step 20G
  composites attached after the premium gate passed. Motif families ended
  distinct per post (CELEBRATION, SERVICE_EXPERIENCE, CUSTOMER_FEEDBACK,
  VISIT_PLANNING, PREVENTIVE_CARE). Blind-match audit 2/5 (celebration and
  dental clear; hospitality trio ambiguous) — honestly flagged for human
  review.
- Review surfaces: signature-protected gallery (STEP20F vs STEP20G background
  vs final composite), two contact sheets (F-vs-G and no-text-vs-headline),
  large print/PDF pages. No provider calls on render.

## STEP 20I — SIMPLE PROMPT EXPERIMENT

Hypothesis: GPT-Image-2 may interpret the Google Post better when Greplio
supplies POST + QUALITY + RELEVANCE + BUSINESS NON-SPECIFICITY instead of
pre-planning the visual. After the Step 20G human review (FAIL) and the
read-only prompt audit (CURRENT_TOO_COMPLEX — Step 20G prompts were 151-164
words with a repeated ~56-word STRICT block and a shared generic kernel idea
across the hospitality posts), Step 20I is a controlled comparison:
CURRENT_COMPLEX_PROMPT (Step 20G) vs SIMPLE_POST_PROMPT (this step).

- GreplioSimpleGooglePostImagePromptCompiler: a fixed, stable quality/truth
  wrapper (148 base instruction words) around the UNCHANGED exact Google Post
  text. It deliberately does not interpret the post and injects no semantic
  kernel, truth-envelope prose, specificity budget, visual hook,
  representation mode, motif library, materials, palette, season, visual
  energy, abstraction level, Visual DNA, shot grammar, headline or text-safe
  area. The only typography instruction is "no readable text".
- GreplioStep20ISimplePromptExperimentService +
  `greplio:step20i-simple-prompt-experiment`: POST -> SIMPLE PROMPT ->
  gpt-image-2 (high, 1024x1024) -> RAW REVIEW CANDIDATE. Exactly one image
  call per post; no concept planner, no automated judge gate, no retry, no
  automatic regeneration and NO attach to the post. Step 20E/20F/20G remain
  untouched; no production image migration.
- Provenance is persisted per image under
  storage/app/greplio/review/step20i/{run}/ and current/ (manifest.json):
  POST_ID, POST_TEXT_HASH, PROMPT_VERSION STEP20I_SIMPLE_V1,
  EXACT_FINAL_PROMPT, MODEL gpt-image-2, QUALITY high, SIZE 1024x1024,
  GENERATED_AT, IMAGE_SHA256.
- Review surfaces: signature-protected page/print route
  /greplio-review/step20i-simple-prompt-experiment, Step 20I-only contact
  sheet (5 images, large), STEP20F/STEP20G/STEP20I SIMPLE comparison contact
  sheet, and "Step 20I Simple Prompt Human Review PDF" (one A4 page per
  location: location, post id, full post text, exact prompt, large raw
  image, blank human-review checklist). Render performs no provider calls.
- Real run 2026-09-04: 5/5 raw candidates generated for posts 4372-4376
  (Rooftop Bars NYC, Berăria Veche, La Umbreluțe, RoofTop at Exchange Place,
  Dental Clinic Demo Postify). Posts remain draft with the Step 20G
  composites still attached; CUSTOMER_DRAFT_IMAGES_CHANGED: 0;
  GOOGLE_PUBLICATIONS: 0. Human visual review is authoritative; the
  automated judge may only inspect candidates for information, never
  reject/regenerate/attach.

## STEP 20K — SAFE VISUAL FOCUS EXPERIMENT

Hypothesis: after Step 20I showed the simple-photo direction is materially
better, some posts still contain multiple ideas (e.g. La Umbreluțe:
atmosphere + team + service + appreciation + feedback), and the raw
gpt-image-2 output can land on a broadly relevant scene that is too close to
business reality. Step 20K tests a controlled chain:
POST -> ONE SAFE VISUAL FOCUS -> ONE NEUTRAL PHOTO BRIEF -> gpt-image-2.
Greplio stops asking the image model to visualize the whole post and instead
selects ONE part that is genuinely present, visually understandable, specific
enough to be relevant, and photographable without recreating the business.

- GreplioSafeVisualFocusGenerator (text, through GreplioAiRouter, task
  safe_visual_focus): reads the exact Google Post and returns one 2-6 word
  focus. Deterministic backstops reject vague concepts (great service,
  atmosphere, friendly staff, premium experience, welcoming hospitality),
  overlong/empty output, and any focus containing the business/location name.
- GreplioSafeVisualPhotoBriefGenerator (text, task safe_photo_brief):
  receives ONLY the focus (never the post, business name, city or address)
  and returns one generic photographic scene sentence.
- GreplioStep20KSafeVisualFocusExperimentService +
  `greplio:step20k-safe-visual-focus-experiment`: compiles the final image
  prompt from the photo brief ONLY (fixed Step 20K template: professional
  editorial photograph, generic/non-identifiable, no signage/logos/readable
  text/landmarks/staff/branded products, no abstract art/illustration/
  graphic design), then makes exactly ONE gpt-image-2 call (high,
  1024x1024) per post. No concept planner, no automated judge gate before
  generation, no attach and no publication.
- Provenance is persisted under
  storage/app/greplio/review/step20k/{run}/ and current/ (manifest.json):
  POST_ID, POST_TEXT_HASH, SAFE_VISUAL_FOCUS, FOCUS_SOURCE_TEXT, PHOTO_BRIEF,
  PROMPT_VERSION STEP20K_SAFE_VISUAL_FOCUS_V1, EXACT_FINAL_PROMPT, MODEL
  gpt-image-2, QUALITY high, SIZE 1024x1024, GENERATED_AT, IMAGE_SHA256.
- Review surfaces: signature-protected page/print route
  /greplio-review/step20k-safe-visual-focus-experiment (location, full post,
  focus, source text, brief, exact prompt, raw image, blank 13-question
  human checklist), Step 20K-only contact sheet, the key STEP20I SIMPLE vs
  STEP20K SAFE FOCUS comparison sheet, and the "Step 20K Safe Visual Focus
  Human Review PDF" (one A4 page per location). Render performs no provider
  calls.
- Real run 2026-09-05: 5/5 raw candidates generated for posts 4372-4376.
  Actual AI-selected focuses: 4372 planning a party, 4373 hourglass with
  falling sand, 4374 writing feedback, 4375 calendar with marked date,
  4376 calendar and clock. 4375/4376 both landed on calendar/time planning
  concepts (4376 expected everyday oral care) — flagged honestly for human
  review, not auto-corrected. Posts remain draft with Step 20G composites
  attached; CUSTOMER_DRAFT_IMAGES_CHANGED: 0; GOOGLE_PUBLICATIONS: 0.
  Human review is authoritative; the automated judge may only inspect
  candidates for information, never reject/regenerate/attach.

## STEP 20L — SANITIZED FULL-MEANING PHOTO EXPERIMENT

Experiment lineage: STEP20I preserved too much business identity; STEP20K
removed too much semantic/category meaning (safe but collapsed: hourglass for
a restaurant, calendar for dental). STEP20L keeps the whole useful meaning —
category + primary message + important secondary message — while removing
business identity, location identity and business-specific reality.

- GreplioSanitizedVisualMeaningGenerator (text, through GreplioAiRouter, task
  sanitized_visual_meaning): input = FULL Google Post + canonical GBP
  primary category (bar / restaurant / Lounge bar / dental_clinic) + post
  language. Output = ONE concise sanitized meaning sentence (15-35 words
  preferred) that keeps the category and the post's message. Deterministic
  validation before generation checks BUSINESS_NAME_PRESENT NO,
  CITY_PRESENT NO, CATEGORY_CONTEXT_PRESENT YES, PRIMARY_MESSAGE_PRESENT YES,
  WORD_COUNT 12-45, no ownership wording, and no isolated generic
  object/metaphor collapse; at most ONE correction text call is allowed.
  deepseek-v4-pro is used only when configured; otherwise the canonical
  configured DeepSeek model (deepseek-v4-flash) is used and reported.
- GreplioStep20LSanitizedFullMeaningExperimentService +
  `greplio:step20l-sanitized-full-meaning-experiment`: the final GPT image
  prompt receives ONLY the sanitized meaning plus the fixed Step 20L
  photography instruction (category + message must both read; generic
  non-identifiable details; no staff/customers/signage/logos/readable text/
  exact products/landmarks/unique views). Exactly ONE gpt-image-2 call
  (high, 1024x1024) per post. No concept planner, no automated judge
  rejection/regeneration, no attach, no publication.
- Provenance is persisted under
  storage/app/greplio/review/step20l/{run}/ and current/ (manifest.json):
  POST_ID, POST_TEXT_HASH, BUSINESS_CATEGORY, LANGUAGE_CODE,
  SANITIZED_VISUAL_MEANING, MEANING_CALLS/CORRECTION_USED,
  PROMPT_VERSION STEP20L_SANITIZED_VISUAL_MEANING_V1, EXACT_FINAL_PROMPT,
  MODEL gpt-image-2, QUALITY high, SIZE 1024x1024, GENERATED_AT,
  IMAGE_SHA256.
- Review surfaces: signature-protected page/print route
  /greplio-review/step20l-sanitized-full-meaning-experiment (location, full
  post, category, sanitized meaning, exact prompt, large raw image, blank
  14-question human checklist), Step 20L-only contact sheet, the
  STEP20I vs STEP20K vs STEP20L comparison sheet, and the "Step 20L
  Sanitized Full-Meaning Human Review PDF" (one A4 page per location).
  Render performs no provider calls.
- Real run 2026-09-05: 5/5 raw candidates generated for posts 4372-4376.
  Sanitized meanings preserved category + message for all five (e.g. dental
  = dental care/visit planning instead of calendar; La Umbreluțe = bar
  atmosphere/service/feedback). A deterministic validator defect (two-letter
  state code "IS" substring-matched the English word "is") caused manual
  reruns of posts 4374/4376 before the boundary-match fix; final accepted
  meanings each used one call. Posts remain draft with Step 20G composites
  attached; CUSTOMER_DRAFT_IMAGES_CHANGED: 0; GOOGLE_PUBLICATIONS: 0.
  Human review is authoritative; the automated judge may only inspect
  candidates for information, never reject/regenerate/attach.

## STEP 20M — CATEGORY + POST THEME PHOTO EXPERIMENT V1

Experiment lineage: STEP20I kept too much business identity; STEP20K removed
too much semantic/category meaning (restaurant -> hourglass, dental ->
calendar); STEP20L kept category + whole-message meaning but the sanitized
natural-language rewrite still recreated business roles ("attentive staff",
"diners", "guests", "bar", "dental clinic", "patients"), encouraging
business scenes. STEP20M tests the smallest model that still keeps category:
POST -> CATEGORY_CONTEXT + POST_THEME -> gpt-image-2. No business story is
written and no object is chosen; GPT-Image-2 itself chooses people, hands,
objects, composition and environment from exactly TWO inputs.

- GreplioPostCategoryContextService (deterministic, no AI call): normalizes
  the canonical GBP/business primary category (bar / restaurant / Lounge
  bar / dental_clinic) into ONE broad visual category phrase
  ("hospitality / nightlife", "restaurant hospitality", "lounge /
  hospitality", "dental wellness / oral care"). CATEGORY_CONTEXT is NOT a
  scene: it never says "inside a restaurant", "inside a bar" or "at a
  rooftop".
- GreplioPostThemeGenerator (text, through GreplioAiRouter, task
  post_theme): reads the exact FULL Google Post and returns ONE concise
  central communication phrase (approximately 3-10 words, English).
  Deterministic validation rejects business/location names and city,
  scene/role wording (diners, patients, staff, waiters, dentist, "guests
  at", "at the bar", premises phrases) and isolated object collapse
  (hourglass, calendar, clock, phone, paper/paperwork, pencil, glass,
  table, toothbrush, ...). At most ONE correction text call is allowed.
- GreplioStep20MCategoryPostThemeExperimentService +
  `greplio:step20m-category-post-theme-experiment`: compiles the final
  image prompt from the fixed Step 20M wrapper + CATEGORY_CONTEXT +
  POST_THEME ONLY (never the raw post, business name, city or address),
  then makes exactly ONE gpt-image-2 call (high, 1024x1024) per post. No
  concept planner, no semantic kernel, no motif, no palette, no visual DNA,
  no automated judge rejection/regeneration, no attach and no publication.
- Provenance is persisted under
  storage/app/greplio/review/step20m/{run}/ and current/ (manifest.json):
  POST_ID, POST_TEXT_HASH, BUSINESS_CATEGORY, CATEGORY_CONTEXT, POST_THEME,
  THEME_CALLS/CORRECTION_USED, PROMPT_VERSION STEP20M_CATEGORY_POST_THEME_V1,
  EXACT_FINAL_PROMPT, MODEL gpt-image-2, QUALITY high, SIZE 1024x1024,
  GENERATED_AT, IMAGE_SHA256.
- Review surfaces: signature-protected page/print route
  /greplio-review/step20m-category-post-theme-experiment (location, full
  post, original category, category context, post theme, exact prompt,
  large raw image, blank 14-question human checklist from the Step 20M
  contract), Step 20M-only contact sheet, the STEP20I vs STEP20K vs
  STEP20L vs STEP20M comparison sheet, and the "Step 20M Category + Post
  Theme Human Review PDF" (one A4 page per location). Render performs no
  provider calls.
- Real run 2026-09-07: 5/5 raw candidates generated for posts 4372-4376.
  Themes (one call each, no corrections): 4372 "party planning and valuing
  customer feedback", 4373 "customer patience and feedback appreciated",
  4374 "Appreciating customer feedback and improving service quality",
  4375 "guest feedback on service and booking", 4376 "requesting dental
  care details before scheduling a visit". Category contexts retained
  hospitality/nightlife, restaurant, bar/nightlife, lounge, and dental
  wellness meaning. Posts remain draft with Step 20G composites attached;
  CUSTOMER_DRAFT_IMAGES_CHANGED: 0; GOOGLE_PUBLICATIONS: 0. Human review
  is authoritative; the automated judge may only inspect candidates for
  information, never reject/regenerate/attach.

Failures learned:
- STEP20I: too much identity (raw post with business name, city, rooftop,
  clinic, restaurant, business relationships).
- STEP20K: too little category/meaning (isolated safe object: hourglass,
  calendar, clock).
- STEP20L: natural-language sanitized rewrite still recreated business
  roles/scenes (attentive staff, diners, guests, bar, dental clinic,
  patients).
- STEP20M: category + message only; GPT-Image-2 composes the generic
  photo itself.

## STEP 20M.1 — CONSUMER-SIDE PERSPECTIVE FINAL REFINEMENT

Human review of Step 20M: posts 4372-4375 ACCEPTABLE; 4376 Dental Clinic
Demo Postify FAIL because the image still showed an apparent dental
treatment/clinic environment in the background and could be mistaken for
actual business premises. The Step 20M architecture is approved and
preserved; Step 20M.1 adds ONE missing principle to the image wrapper:
when AI generates an image without approved real business media, prefer the
customer/consumer side of the message, not the provider/business side.

- Step 20M.1 keeps POST -> CATEGORY_CONTEXT + POST_THEME -> gpt-image-2.
  CATEGORY_CONTEXT extraction, POST_THEME extraction (GreplioAiRouter task
  post_theme, DeepSeek), gpt-image-2, quality high, 1024x1024, single
  generation per post, and the absence of semantic kernel/motif/Visual DNA
  are unchanged. No new AI planning call was added.
- GreplioStep20M1ConsumerSideExperimentService +
  `greplio:step20m1-consumer-side-experiment`: the final image prompt is the
  Step 20M wrapper plus ONE concise principle — when the category normally
  involves business premises, professional staff or a service environment,
  prefer the customer/consumer side of the topic rather than the provider's
  workplace or service delivery — followed by "Use everyday lifestyle,
  planning, preparation, use, reflection, relevant generic objects,
  close/partial framing and softly blurred environments where appropriate."
  Provider-side scenes (employee serving customer, dentist treating
  patient, doctor examining patient, hotel receptionist, mechanic,
  salon stylist, real-estate agent, bartender at an invented venue) are
  avoided when no approved real business media grounds them.
- Provenance is persisted under
  storage/app/greplio/review/step20m1/{run}/ and current/ (manifest.json)
  with PROMPT_VERSION STEP20M1_CONSUMER_SIDE_V1, category context, post
  theme, theme calls, exact prompt, model/quality/size, image sha256.
- Review surfaces: signature-protected page/print route
  /greplio-review/step20m1-consumer-side-experiment (location, full post,
  category context, post theme, exact prompt, large raw image, blank
  9-question human checklist), Step 20M.1-only contact sheet, the STEP20M vs
  STEP20M.1 comparison sheet, and the "Step 20M.1 Consumer-Side Human Review
  PDF" (one A4 page per location). Render performs no provider calls.
- Real run 2026-09-07: 5/5 raw candidates generated for posts 4372-4376
  with the consumer-side wrapper (one call per post, no corrections).
  Themes: 4372 "valuing guest feedback and planning celebrations", 4373
  "appreciation for patience and feedback", 4374 "Appreciating customer
  feedback to improve service", 4375 "feedback on service and booking",
  4376 "requesting dental care details before scheduling". Posts remain
  draft with Step 20G composites attached; CUSTOMER_DRAFT_IMAGES_CHANGED:
  0; GOOGLE_PUBLICATIONS: 0. Human review determines acceptance; no
  automated judge rejection/regeneration, no production change in this
  step.

## STEP 20M.2 — PRIMARY POST THEME FINAL REFINEMENT

Human review of Step 20M.1: 4373/4374/4375/4376 ACCEPTABLE; 4372 Rooftop
Bars NYC REGENERATE because its POST_THEME ("valuing guest feedback and
planning celebrations") combined two different ideas and GPT-Image selected
the easiest broad visual (people socializing in nightlife), losing PLANNING.
The Step 20M.1 architecture is approved and preserved; Step 20M.2 changes
only the theme task: POST_THEME becomes PRIMARY_POST_THEME — ONE primary
visual message, not a summary of every idea in the post. CATEGORY_CONTEXT
already preserves the business/category world, so the theme does not need to
describe category or combine unrelated ideas with "and".

- GreplioPrimaryPostThemeGenerator (text, through GreplioAiRouter, task
  primary_post_theme): reads the exact FULL Google Post and returns ONE
  concise phrase of approximately 3-8 words. Deterministic validation
  checks ONE_DOMINANT_IDEA YES, MULTIPLE_INDEPENDENT_IDEAS NO (planning/
  celebration/booking ideas joined with feedback/service/patience ideas are
  rejected), OBJECT/SCENE NO, BUSINESS_IDENTITY NO, CATEGORY_DUPLICATION NO
  (the category phrase and category-world words such as nightlife/
  hospitality/restaurant/lounge must not be repeated in the theme). At most
  ONE bounded text correction is allowed.
- GreplioStep20M2PrimaryThemeExperimentService +
  `greplio:step20m2-primary-theme-experiment`: the final image prompt is
  the Step 20M.1 consumer-side wrapper with POST_THEME replaced by
  PRIMARY_POST_THEME (nothing else changed). Exactly ONE gpt-image-2 call
  (high, 1024x1024) per post; no semantic kernel, visual hooks, safe-focus
  or sanitized-meaning services, motif library, Visual DNA, representation
  modes, abstraction or three-concept planning; no attach and no
  publication. --themes-only extracts and reports the five themes with no
  image calls.
- Provenance is persisted under
  storage/app/greplio/review/step20m2/{run}/ and current/ (manifest.json)
  with PROMPT_VERSION STEP20M2_PRIMARY_POST_THEME_V1, category context,
  primary post theme, theme calls, exact prompt, model/quality/size and
  image sha256.
- Review surfaces: signature-protected page/print route
  /greplio-review/step20m2-primary-theme-experiment (post, category
  context, OLD POST_THEME, NEW PRIMARY_POST_THEME, OLD IMAGE, NEW IMAGE,
  exact prompt, blank 8-question human checklist), Step 20M.2-only contact
  sheet, STEP20M.1 vs STEP20M.2 comparison sheet, and the "Step 20M.2
  Primary Post Theme Human Review PDF" (one A4 page per location). Render
  performs no provider calls.
- Phase 1 (themes only, no image calls) 2026-09-07: 4372 "planning a
  party", 4373 "patience during busy periods", 4374 "customer feedback",
  4375 "current visit and booking information", 4376 "planning dental
  care" — all validated with one call each, no corrections.
- Real image run 2026-09-07: 5/5 raw candidates generated for posts
  4372-4376 with the primary themes: 4372 "planning a celebration", 4373
  "patience during busy periods", 4374 "appreciating customer feedback",
  4375 "planning and booking a visit", 4376 "planning dental care" (one
  theme call per post, no corrections). Posts remain draft with Step 20G
  composites attached; CUSTOMER_DRAFT_IMAGES_CHANGED: 0;
  GOOGLE_PUBLICATIONS: 0. Human review determines acceptance; production
  image generation is NOT changed in this step.

## STEP 20M.3 — THEME-FIRST PHOTOGRAPHIC HIERARCHY

Human review of Step 20M.2: 4373 "ACCEPTABLE but theme expression weak",
4374 PASS, 4375 PASS, 4376 PASS, and 4372 FAIL — theme "planning a
celebration" but the image showed people raising/drinking glasses, i.e. the
CATEGORY/occasion rather than the PRIMARY THEME/ACTION of PLANNING. Root
cause: the prompt said "clearly combines the category context with the post
theme", giving category and theme equal visual weight, so GPT-Image often
chose the easier category cliche (nightlife -> drinks, restaurant -> diner,
dental -> clinic). Step 20M.3 adds a FINAL VISUAL HIERARCHY: PRIMARY_POST_
THEME MUST DRIVE THE MAIN SUBJECT/ACTION; CATEGORY_CONTEXT ONLY PROVIDES
SECONDARY SUPPORTING CONTEXT.

- Step 20M.3 preserves POST -> CATEGORY_CONTEXT + PRIMARY_POST_THEME ->
  gpt-image-2, the consumer-side rule, gpt-image-2 high 1024x1024 and one
  generation per post. PRIMARY_POST_THEME extraction is unchanged (approved
  Step 20M.2 themes are reused from the Step 20M.2 manifest by default;
  --theme-source=extract exercises the normal primary_post_theme path).
- GreplioStep20M3ThemeFirstExperimentService +
  `greplio:step20m3-theme-first-experiment`: the image prompt replaces the
  "clearly combines" sentence with: "The MAIN subject or visible action of
  the photograph must clearly represent the POST THEME. Use the CATEGORY
  CONTEXT only as subtle supporting context so the image still feels
  appropriate to the type of business. Do not substitute a generic category
  scene for the theme." No other rules were added; no semantic kernel,
  visual hooks, motif library, Visual DNA, representation modes,
  abstraction or three-concept planning.
- Provenance is persisted under
  storage/app/greplio/review/step20m3/{run}/ and current/ (manifest.json)
  with PROMPT_VERSION STEP20M3_THEME_FIRST_V1, category context, primary
  post theme, theme source, exact prompt, model/quality/size and image
  sha256.
- Review surfaces: signature-protected page/print route
  /greplio-review/step20m3-theme-first-experiment (category context,
  PRIMARY_POST_THEME, M.2 image vs M.3 image, exact prompt, blank
  8-question human checklist), Step 20M.3-only contact sheet, STEP20M.2 vs
  STEP20M.3 comparison sheet, and the "Step 20M.3 Theme-First Human Review
  PDF" (one A4 page per location). Render performs no provider calls.
- Real run 2026-09-07: 5/5 raw candidates generated for posts 4372-4376
  reusing the approved Step 20M.2 themes (theme_source
  step20m2_current_manifest; 0 new theme calls): 4372 "planning a
  celebration", 4373 "patience during busy periods", 4374 "appreciating
  customer feedback", 4375 "planning and booking a visit", 4376 "planning
  dental care". Posts remain draft with Step 20G composites attached;
  CUSTOMER_DRAFT_IMAGES_CHANGED: 0; GOOGLE_PUBLICATIONS: 0. Human review
  determines acceptance; production image generation is NOT changed in this
  step. If human review gives 4/5 or 5/5 publishable AND 4372 finally
  clearly depicts planning/preparation rather than generic celebrating,
  Step 20M.3 should become the canonical Greplio AI-image strategy.

## STEP 20N — M.3 CANONICAL PRODUCTION RUN

Step 20N promotes Step 20M.3 from the experimental candidate path to the
canonical Greplio AI-image generation strategy and runs the real
multi-location Google Post production flow for the exact user
tomtoe6600@gmail.com (tenant 49d2c5a6-157a-406a-a547-84cc376fd2c8).

### Canonical image strategy

POST -> CATEGORY_CONTEXT + PRIMARY_POST_THEME -> GPT-IMAGE-2, with:
- PRIMARY_POST_THEME drives the MAIN foreground subject/action;
- CATEGORY_CONTEXT is secondary supporting context;
- CONSUMER-SIDE is preferred over provider-side/service-delivery imagery;
- BUSINESS IDENTITY stays non-specific (no premises, staff, business-role
  customers/patients, signage, logos, exact products, landmarks, distinctive
  views).

Customer-selected real media remains the highest priority; approved relevant
location/business media comes next; Step 20M.3 GPT-Image generation is used
only when no relevant approved real media is selected and AI images are
enabled.

### Canonical code path

- GreplioCanonicalM3PostImageService: real-media priority, AI policy check,
  category context normalization, PRIMARY_POST_THEME extraction (canonical
  GreplioAiRouter task primary_post_theme, bounded correction), fixed
  theme-first consumer-side prompt, gpt-image-2 high 1024x1024, at most 2
  generations per post limited to hard-failure retries, and production
  attach (generated_image_path/post_image_url/manager.image metadata with
  image_strategy STEP20M3_THEME_FIRST, pixel_gate HUMAN_REVIEW).
- GooglePostImageGenerator default prompt resolution now prefers the
  canonical Step 20M.3 prompt whenever a post carries canonical category
  context + primary theme metadata; legacy rows without that metadata keep
  the historical business-generic visual intent default.
- GreplioStep20NRealM3ProductionRunCommand (`greplio:step20n-real-m3-
  production-run`): thin operator command composing the canonical product
  services — LocationAccessService (authorization), GooglePostCopyContext-
  Builder + GreplioAiRouter (google_post_copy) + GooglePostCopyValidator
  (copy), canonical draft persistence/scheduling, GreplioCanonicalM3Post-
  ImageService (images). Marker STEP20N_REAL_M3_PRODUCTION_20260907 in post
  metadata makes reruns idempotent (0 new posts, 0 extra images).

### Retired experimental routing

Step 20G premium-abstract default, Step 20K safe-focus object collapse,
Step 20L sanitized-full-meaning rewrite and older motif/abstraction visual
experimental selection are no longer used by the active Step 20N production
path. Their historical classes/tests/artifacts remain as evidence only.
ACTIVE_EXPERIMENTAL_IMAGE_ROUTES: 0 for the Step 20N canonical path.

### Real run (2026-09-07)

- 5 active authorized locations: Rooftop Bars NYC (9), Berăria Veche (10),
  La Umbreluțe (11), RoofTop at Exchange Place (12), Dental Clinic Demo
  Postify (30).
- 5 NEW production Google Post records 4836-4840 (one per location), all
  DRAFT/PENDING APPROVAL, scheduled 2026-09-09..2026-09-13 09:00.
- Real copy: deepseek / deepseek-v4-flash through GreplioAiRouter
  (google_post_copy), 5 text calls, one accepted call per location.
- Real themes: primary_post_theme deepseek calls 7 (4 accepted in run + 2
  transient validation failures for post 4839 + 1 manual accepted retry).
- Real images: 5 gpt-image-2 high 1024x1024 generations (one final image per
  post, attempts 1, image_strategy STEP20M3_THEME_FIRST, pixel gate left to
  HUMAN_REVIEW).
- Historical Step 20C-M experimental drafts in the customer's active view
  were archived (4372-4376 and any other STEP20 pilot drafts still active);
  customer Google Posts list now shows only the five new real posts.
- Idempotence verified: a second identical run created 0 posts and 0 extra
  images (marker rows 5/5).
- Review surfaces: signature-protected gallery/print
  /greplio-review/step20n-real-m3-production-run, Step 20N contact sheet,
  customer-quality Step 20N review PDF, provenance manifest under
  storage/app/greplio/review/step20n/current/manifest.json. Nothing was
  published; REAL_GOOGLE_POST_PUBLICATIONS: 0.

## STEP20N.1 — CONTENT DIVERSITY + DYNAMIC FACT HYGIENE

Step 20N engineering passed (five real posts 4836-4840), but four of five
posts were principally feedback/review/service/guest-experience themed.
Review evidence is individually reasonable yet weak as a recurring customer
content strategy. Step 20N.1 corrects the real Content Manager topic-selection
layer without touching the frozen M.3 image architecture
(IMAGE_CODE_CHANGES: 0).

### Evidence-first diversity

- GreplioContentFamilyDiversityService maps every candidate to a broad
  CONTENT_FAMILY (REPUTATION / CUSTOMER_FEEDBACK, SERVICE_EDUCATION,
  BUSINESS_INFORMATION, VISIT_PLANNING, FAQ / CUSTOMER_GUIDANCE, SEASONAL /
  TIMELY, PRODUCT_OR_SERVICE_HIGHLIGHT, COMMUNITY / LOCAL, EXPERTISE /
  EDUCATIONAL, BUSINESS_STORY / DIFFERENTIATOR, PROFILE_UPDATE, EVENT /
  OFFER only when factual evidence exists).
- Location-level RECENT_FAMILY_MEMORY reads published/scheduled/active-draft
  posts before selection. A recent same-family occurrence applies a
  deterministic penalty, never a quota and never random rotation.
- Selection priority remains: factual evidence -> customer usefulness ->
  timeliness -> non-duplication -> content-family diversity. A strong
  grounded review candidate still wins when it is the best available
  evidence; review themes may also support non-feedback families (visit
  guidance, FAQ, expectations, education) where factually appropriate.
- Batch concentration is detected (LOW / MEDIUM / HIGH) with dominant family
  count; diversification only replaces a pick when an alternate strong
  factual candidate exists (score within a bounded range).
- Step20N operator candidate ranking now uses the same diversity layer.

### Dynamic fact hygiene

- GooglePostDynamicFactPolicy annotates profile dynamic facts (rating,
  review_count, work_hours) with DYNAMIC_FACT, SOURCE_TIMESTAMP and
  FACT_FRESHNESS, and flags the default policy: exact current rating/
  review-count numbers are NOT repeated in post copy (the Google profile
  already displays them). Fresh useful dynamic metrics may be allowed only
  explicitly when a post is genuinely about that fact.
- GooglePostCopyValidator strips exact rating/review-count phrases by default
  (allowExactDynamicMetrics opt-in); full postal addresses are not repeated
  automatically.
- Copy system prompts now instruct: do not repeat exact rating/review counts;
  prefer "Thank you for the feedback you continue to share"; do not
  automatically repeat full postal addresses.
- Hours may appear only when the post is actually about hours/holiday
  schedule/visit planning and canonical hours data is fresh.

### Dry run (no posts, no copy, no images, no AI)

`greplio:step20n1-content-diversity-dry-run` for the same five locations
reported one next candidate per location without persisting anything:
FAQ / CUSTOMER_GUIDANCE (Rooftop Bars NYC), VISIT_PLANNING (Berăria Veche),
SEASONAL / TIMELY (La Umbreluțe), VISIT_PLANNING (RoofTop at Exchange Place),
EXPERTISE / EDUCATIONAL (Dental Clinic Demo Postify). Unique families 4,
BATCH_CONTENT_FAMILY_CONCENTRATION MEDIUM, REVIEW_FEEDBACK_FAMILY_COUNT 0.
Existing Step 20N posts 4836-4840 were not changed.

## STEP20N.1 — CONTENT DIVERSITY + FINAL IMAGE REALITY GUARDS

Human review of the real Step 20N batch: 4836 Rooftop Bars NYC IMAGE PASS,
4838 La Umbreluțe IMAGE PASS, 4840 Dental Clinic Demo Postify IMAGE PASS;
4837 Berăria Veche IMAGE REGENERATE (generated visible rating stars and a
specific-looking plated dish); 4839 RoofTop at Exchange Place IMAGE
REGENERATE (generated visible rating stars) + COPY EDIT (copy contained
"4.2-star rating from over 3,600 reviews"). The M.3 image architecture is
APPROVED AND FROZEN: CATEGORY_CONTEXT + PRIMARY_POST_THEME + theme-first
subject/action + category secondary + consumer-side + business anonymity.

### M.3 micro output guards (only prompt wording, no architecture change)

- AI-generated images must not depict rating stars, review scores, review
  interfaces or quantitative reputation indicators (these could imply real
  quantitative reputation data; real rating graphics would be rendered
  deterministically from verified fresh data, never invented by GPT-Image).
- AI-generated specific dish/cocktail/retail-product visuals must not be a
  prominent hero subject that could imply "this is what the business sells";
  generic incidental blurred category objects remain allowed.
- Customer-selected/approved real media is unaffected and may accurately
  show real dishes/drinks/products/venue.
- GreplioCanonicalM3PostImageService::regenerate() performs bounded
  regeneration after a human hard-failure flag, preserves the previous image
  as review evidence (metadata manager.image.previous_image_* +
  step20n corrections) and uses the same canonical prompt with the micro
  guards; at most 1-2 attempts, no artistic retry.

### Real bounded corrections (2026-09-07)

- 4837 regenerated (1 gpt-image-2 call): restaurant hospitality +
  appreciating customer feedback retained; previous image preserved.
- 4839 regenerated (1 gpt-image-2 call): lounge/hospitality + appreciating
  guest feedback retained; no rating stars/review UI/cocktail-hero; previous
  image preserved.
- 4839 copy corrected with one bounded deepseek correction through the
  canonical GreplioAiRouter + GooglePostCopyValidator: the dynamic
  rating/review-count sentence was removed while useful verified business
  information was preserved; previous copy stored as metadata
  copy_corrections.
- 4836, 4838, 4840 unchanged (same images/copy/shas). Step20N review gallery
  and PDF now show OLD vs CORRECTED for 4837/4839.
- Real call budget used: 2 gpt-image-2 + 1 deepseek copy correction; no other
  AI calls. NEW_POSTS: 0; GOOGLE_PUBLICATIONS: 0.

### Content diversity (previous Step20N.1 layer retained)

Evidence-first content-family diversity, location-level recent-family memory
and batch concentration detection remain in place; the next-post dry run for
the five locations still reports FAQ / CUSTOMER_GUIDANCE, VISIT_PLANNING,
SEASONAL / TIMELY, VISIT_PLANNING, EXPERTISE / EDUCATIONAL (4 unique
families, MEDIUM concentration, 0 CUSTOMER_FEEDBACK).

## STEP20N.2 — CONTENT FAMILY SEMANTIC INTEGRITY

Final human review: Step20N production images 5/5 PASS (4836-4840); the M.3
image architecture is FROZEN and Step20N.1 image reality guards are approved.
The remaining question was whether CONTENT_FAMILY labels are semantically
true — whether the family reflects what the customer-facing post is actually
about, not which evidence source produced the candidate.

### Semantic classification correction

- CONTENT_FAMILY assignment now classifies from FINAL TOPIC SEMANTICS (the
  candidate title only). SOURCE TYPE, raw evidence metadata, summary and
  reason never influence the family label — those fields describe where the
  idea came from and how it was grounded, and routinely contain denial/
  analytics language ("no events planned", "planned services", "review
  topics") that would corrupt the label. A review_driven_content source may
  produce CUSTOMER_FEEDBACK, CUSTOMER_GUIDANCE, VISIT_PLANNING,
  SERVICE_HIGHLIGHT, SERVICE_EDUCATION or FAQ depending on the actual topic.
- Added a repository-native SERVICE_HIGHLIGHT family so "Highlight service,
  food, price, and atmosphere" is not forced into VISIT_PLANNING; "review-
  theme" topics are labeled CUSTOMER_FEEDBACK rather than FAQ merely to
  improve diversity; profile/cadence topics are not labeled VISIT_PLANNING.
  Bare planning stems ("plan", "planning", "planific") are not VISIT cues:
  "Plan a ... post" / "Plan content for ..." scaffolding is not customer
  visit intent, and the EVENT cue "event" matches only at a word start so
  "preventiv"/"prevent" cannot produce EVENT / OFFER.
- Truth over diversity: no quotas, round-robin or random rotation; a
  strongly grounded repeated-family candidate can still win.
- GreplioContentFamilyDiversityService now also exposes the service-highlight
  family and deterministic first-match classification for the next-topic dry
  run; tenant/location isolation is preserved.

### Reclassification check (five previously reported dry-run topics)

Rooftop Bars NYC "Highlight the guest experience with a review-theme post":
was FAQ / CUSTOMER_GUIDANCE -> semantic CUSTOMER_FEEDBACK (review-theme
social proof) — corrected.
Berăria Veche "Lansați o serie de postări Google...": was VISIT_PLANNING ->
semantic BUSINESS_INFORMATION/PROFILE_UPDATE (posting-routine update) —
corrected.
La Umbreluțe "Ziua Mondială a Alimentației": SEASONAL / TIMELY — correct.
RoofTop at Exchange Place "Highlight service, food, price, and atmosphere":
was VISIT_PLANNING -> semantic SERVICE_HIGHLIGHT — corrected.
Dental Clinic Demo Postify "Postare educativă generală despre întrebările
dentare": EXPERTISE / EDUCATIONAL — correct.

### Acceptance verification run (2026-09-08)

Re-running the read-only dry run against live data found three residual
semantic false labels and fixed them deterministically (tests added):

- "Plan a food-focused World Food Day post" / "Plan a menu-verified World
  Food Day food post" were labeled VISIT_PLANNING only because of the bare
  "plan" scaffolding cue; they are SEASONAL / TIMELY topics.
- "Răspunde preventiv la tema timpilor de așteptare" (wait-time guidance)
  was labeled EVENT / OFFER because "preventiv" contains the substring
  "event"; it is VISIT_PLANNING/expectation guidance.
- Raw evidence metadata (e.g. a growth-plan denial "nu sunt indicate ...
  evenimente planificate") could flip an uninformative title to EVENT / OFFER
  or VISIT_PLANNING; family classification now reads the final topic title
  only, so candidate metadata can never drive the label.

Next-topic dry run (read-only, 2026-09-08, no posts/copy/images/AI): Rooftop
Bars NYC "Highlight the guest experience with a review-theme post"
CUSTOMER_FEEDBACK; Berăria Veche "Address wait-time expectations
constructively" VISIT_PLANNING; La Umbreluțe "Răspunde preventiv la tema
timpilor de așteptare" VISIT_PLANNING; RoofTop at Exchange Place "Create a
service-and-food review appreciation post" CUSTOMER_FEEDBACK; Dental Clinic
Demo Postify "Postare educativă generală despre întrebările dentare"
EXPERTISE / EDUCATIONAL. UNIQUE_CONTENT_FAMILIES 3,
CUSTOMER_FEEDBACK_FAMILY_COUNT 2, BATCH_CONTENT_FAMILY_CONCENTRATION MEDIUM,
customer-feel repetition BORDERLINE (two CUSTOMER_FEEDBACK + two
VISIT_PLANNING labels; copy intent differs but the two rooftop and two
wait-time topics sit close together — human review decides actual variety;
no diversity forcing applied). Step20N posts 4836-4840 unchanged; no new
posts, images or copy generated.

## STEP21A — TRIAL-TO-VALUE + SALES DEMO EXPERIENCE V1

Goal: a new customer reaches real value quickly (business -> connect Google ->
async initial sync -> real findings -> first prepared action -> Go Live), and
a prospect who is not ready to connect Google can explore a clearly labeled
DEMO workspace that shows the real product. No new onboarding wizard was
built: Step 21A evolves and connects the existing Setup Greplio, Setup &
Go-Live, location creation, Google connection, dashboard, manager layers and
Next Best Action. Step20N.2 content + image loop remains FROZEN/APPROVED
(zero image/copy/post changes).

### Canonical activation journey (GreplioActivationJourneyService)

The journey is DERIVED from persisted product truth on every call — it never
writes on render and never produces a fake percentage. Stages:
ACCOUNT_READY -> BUSINESS_CREATED -> GOOGLE_CONNECTION_PENDING ->
GOOGLE_CONNECTED -> INITIAL_SYNC_RUNNING -> INITIAL_SYNC_COMPLETE ->
REAL_FINDINGS_AVAILABLE -> FIRST_ACTION_PREPARED -> READY_TO_GO_LIVE -> LIVE.

Every completed checkpoint is backed by real state:
- business/location rows (Location, status active),
- verified Google Business destination (BundleGoogleBusinessConnectionService),
- sync evidence (ReviewSyncRun completed/success or BusinessProfileSnapshot)
  and LocationInitialSetupSyncRun recent dispatch for the running state,
- real findings (unanswered critical/risky reviews, open risk alerts),
- prepared action (pending review-reply draft or draft/ready Google post),
- Go-Live readiness (GreplioGoLiveReadinessService; notifications are now
  OPTIONAL and never block Go Live),
- LIVE = canonical tenant go_live_state live/live_with_exceptions.

Each state exposes ONE primary CTA ("Add your business", "Connect Google",
"See sync status", "Check for findings", "Review your first finding",
"Review your prepared action", "Go Live") plus concise "what Greplio will do
after that" copy. The Dashboard "GET GREPLIO WORKING" section renders from the
same journey for owner users; existing activated customers (READY_TO_GO_LIVE/
LIVE, or demo workspaces) no longer see the onboarding card. Initial sync
reuses the existing LocationInitialSetupSyncService/jobs — provider work is
async and never blocks the browser. Failure/retry semantics reuse the
existing run records and 15-minute duplicate guards.

### Entitlements / SaaSykit / notifications

SaaSykit remains canonical for auth, tenants, subscription, trial, plan and
billing lifecycle (no duplicated trial/subscription/billing state; no
subscription writes from activation or demo). Step18A-style location
entitlements are consumed only for copy. Notifications (Email, Web Push,
ntfy Mobile App, client-owned SMS) are optional at every stage; no channel is
required for activation or Go Live.

### Sales demo (GreplioDemoBusinessService + GreplioDemoGuardService)

"Explore the demo" (Sales Demo page under Documentation) provisions, on an
explicit button click, a per-user isolated DEMO tenant named "Sample Business
(Demo)" with `tenants.is_demo = true`. The demo portfolio persists 4 clearly
fictional "- Demo" locations through real product models (locations, Google
profile snapshots, review sync runs, reviews with greplio-demo- ids, a
prepared review-reply draft, a draft Google post) so the real pages render:
- Fern & Ember Bistro — Demo: strong rating + unanswered critical review
  (NEEDS YOU: prepared reply draft),
- Cedarline Dental Studio — Demo: profile/cadence gap,
- Golden Harbor Taproom — Demo: prepared Google post draft,
- Aster Lane Pet Clinic — Demo: strong performer benchmark.

Demo workspaces are clearly labeled (tenant name, dashboard DEMO/SAMPLE DATA
banner with "Set up my real business" CTA, "- Demo" location names). The demo
tenant never contains real customer data and never touches the user's real
tenants. GreplioDemoGuardService blocks every potentially external write at
the canonical service boundary — Google post publish, review reply
publish/automation, review request sends, external notification channels —
with "This is sample data. Connect your real business to use this action."
Google connect/add-location-from-Google pages are also disabled inside demo
workspaces. Provisioning is deterministic and idempotent (repeated
provisioning returns the existing demo tenant); safe reset is available
through the existing demo reset tooling. No provider reads/writes, emails or
SMS are possible from demo data (verified by tests and browser QA).

### Key files

- app/Services/Greplio/Activation/GreplioActivationJourneyService.php
- app/Constants/GreplioActivationStage.php
- app/Services/Greplio/Demo/GreplioDemoBusinessService.php
- app/Services/Greplio/Demo/GreplioDemoGuardService.php
- app/Exceptions/GreplioDemoWriteBlockedException.php
- app/Filament/Dashboard/Pages/SalesDemo.php
- app/Filament/Dashboard/Widgets/GreplioDemoBannerWidget.php
- app/Services/Greplio/GoLive/GreplioGoLiveReadinessService.php (notifications
  optional)
- database/migrations/2026_09_08_000000_add_demo_flag_to_tenants_table.php

Tests: GreplioActivationJourneyStep21ATest (12 tests / 40 assertions) and
GreplioSalesDemoStep21ATest (9 tests / 35 assertions) cover every activation
state, tenant isolation, demo idempotency/labels/persistence, write guards and
the SaaSykit billing no-change invariant. Browser QA (Chromium) passed with 0
console errors, 0 page errors, 0 5xx and no overflow at 1440px and 390px.

## STEP21A.1 — SALES DEMO DEPTH FINAL ACCEPTANCE

Step 21A.1 deepens the Step 21A sales demo workspace without touching the
approved activation architecture, demo tenancy, external-write guard, billing,
entitlements, or notification design. Everything stays synthetic, persisted,
clearly labeled sample data, tenant isolated, and rendered by the existing real
product pages. The Step 20N.2 content + image loop remains frozen: no AI copy,
no image generation, no new Google post content was created.

### Demo portfolio story (persisted, idempotent)

Per-user demo tenant `bb63457c-3e69-49b5-bc77-38ab1abe82cd` ("Sample Business
(Demo)") now carries four fictional "- Demo" locations plus Profile Health,
Local Visibility, Outcome, and notification sample state:

- Fern & Ember Bistro — Demo (Austin): unanswered critical review + prepared
  reply draft; wait-time business issue with a prepared operational task; Local
  Visibility priority "bistro austin" strong near the venue (#2) but much
  weaker at the market reference (#28, moved from #24).
- Cedarline Dental Studio — Demo (Denver): profile gaps (phone, website, logo,
  photos, no posts) and a market-reference visibility gap ("dentist denver" not
  found in the market sample) -> Profile Health human-review opportunity.
- Golden Harbor Taproom — Demo (Portland): prepared Google post draft plus a
  market-declining visibility opportunity ("bar portland" #5 -> #7) retained
  for the next eligible content cycle; no duplicate work is created.
- Aster Lane Pet Clinic — Demo (Austin): strong healthy comparison (found #1/#2
  at both measured origins), recent positive review context, and one resolved,
  stable historical wait-time issue with a completed operational action.

### Local Visibility sample state

Persisted through the real Step 4A/4A.1/4A.2/4B.1/4B.2/4C models: 8 grounded
tracked terms, 19 near-premises + market-reference snapshots (plus one
like-for-like historical market snapshot for trend context), and 132 normalized
result rows with stable fictional competitor identities. The real Local
Visibility page renders measured observations, like-for-like origins, the
deterministic manager decisions, and the Step 4C action states:
needs_attention (Cedarline, profile completeness, human review), opportunity
(Fern & Ember content relevance, deferred until the background chain runs;
Golden Harbor content relevance, retained), and healthy (Aster Lane, monitor).
No precision is faked: all values are clearly synthetic sample observations
with no real provider request and no guaranteed-outcome wording.

### Outcome sample state (Step 17A semantics)

Persisted durable business issues + reputation tasks produce a real
Issue -> Action -> Outcome chain:

- Aster Lane Pet Clinic — Demo: wait-time issue (baseline 2 mentions) ->
  completed wait-time investigation (2026-07-04) -> 0 mentions in the post
  window -> improving with sustained temporal association -> resolved and
  stable for 60 days with no recurrence. Causality stays not_claimed.
- Fern & Ember Bistro — Demo: current wait-time issue with an open prepared
  operational task (needs you), outcome window not yet available.

The real Growth & Issues page shows "Outcome history" with baseline/post
signals, association strength, and the not-claimed causality boundary; HQ
Intelligence shows "Outcomes & learning" (1 resolved & stable, 1 action with
outcome data). Data maturity remains an honest derived band, not a score.

### Notifications sample state

The demo seeds a small in-app-only history (3 alerts + 3 in_app delivery rows):
critical review alert, prepared reply awaiting approval, and Google profile
issue. No external channel row exists and no send is possible; GreplioAlert and
AlertNotificationDelivery surfaces render useful sample history. Notification
preferences and Step 20A/B channel architecture are unchanged.

### Two-minute demo path

Sales Demo entry -> Demo Dashboard (one attention item) -> Reviews (critical
review + positive context) -> Google Profile Health (issues + healthy
comparison) -> Google Posts (prepared draft) -> Local Visibility (opportunity,
strong comparison, manager actions) -> Manager / Next Best Action -> HQ
Intelligence -> Outcomes (Growth & Issues). The Sales Demo entry page lists
this recommended path with direct links once the workspace is provisioned and
keeps the single restrained CTA "Set up my real business" / "Start with my
business" that enters the real Step 21A activation path.

### External-write safety

No real provider reads, Google writes, post publications, review reply writes,
review request sends, emails, web push, ntfy, SMS, or subscription changes are
possible from demo data. GreplioDemoGuardService boundaries are unchanged and
re-verified by tests and browser QA. Real tenant
`49d2c5a6-157a-406a-a547-84cc376fd2c8` row counts were identical before and
after demo provisioning for every demo-touched table. Provisioning re-runs are
idempotent: second runs add 0 tenants, 0 locations, 0 duplicate reviews, posts,
visibility, outcome, or notification rows.

### Key files

- app/Services/Greplio/Demo/GreplioDemoBusinessService.php (demo depth seeding)
- app/Services/Greplio/Outcomes/GreplioOutcomeIntelligenceService.php
  (days-without-recurrence display fix: resolved_at -> now, never negative)
- app/Filament/Dashboard/Pages/SalesDemo.php +
  resources/views/filament/dashboard/pages/sales-demo.blade.php (path copy)
- tests/Feature/GreplioSalesDemoDepthStep21A1Test.php (10 tests / 60 assertions)

Tests: new suite 10 passed / 60 assertions; Step 21A activation + demo suites,
Step 17A Outcome, Local Visibility page/manager/foundation/action-bridge
regressions 120 passed / 447 assertions; Local Visibility Step 4A/4A.1/4A.2/
4B.2, Competitive Step 15A, NBA Step 5A, Profile Health, and Google Business
Post regressions 186 passed / 592 assertions (6 pre-existing
environment-gated GreplioDemoDataCommand failures require DataForSEO
credentials; unrelated baseline). Pint pass; PHPStan 0 errors on all new/
touched non-legacy files. Browser QA (real Chromium) passed on all 11 demo
surfaces at 1440px and 390px: 0 console errors, 0 page errors, 0 5xx, no
overflow, demo banner visible on every demo page.

## STEP21A.1 — FINAL ACCEPTANCE RE-VERIFICATION (2026-09-09)

A literal re-verification run was executed at
HEAD 177f1f09b62ed876c023a4e109f96c901d88d5c8 (the approved Step21A.1
implementation, already committed). No code, activation architecture, demo
tenancy, external-write guard, billing, or notification design changed; this
run re-verified persisted state truth and refreshed demo evidence on the
live dev database.

### Current DB truth (demo tenant bb63457c-3e69-49b5-bc77-38ab1abe82cd, id 43)

- Demo locations: 4 (Fern & Ember Bistro — Demo, Cedarline Dental Studio —
  Demo, Golden Harbor Taproom — Demo, Aster Lane Pet Clinic — Demo).
- Reviews: 19 persisted synthetic rows (1 critical unanswered review with a
  pending_review reply draft + positive/normal context).
- Profile Health: 4 synthetic LocationSeoSnapshot rows (Cedarline missing
  phone/website/logo/photos/posts; Fern & Golden posting-cadence stale;
  Aster complete/healthy) plus the matching BusinessProfileSnapshots.
- Google Posts: 1 prepared demo draft for Golden Harbor (Step 20N.2 content +
  image loop untouched).
- Local Visibility: 8 grounded tracked terms, 19 snapshots, 132 normalized
  results; manager decisions needs_attention (Cedarline profile completeness),
  opportunity + content relevance (Fern & Ember and Golden Harbor), healthy
  (Aster Lane).
- Outcomes: 2 BusinessIssues + 2 ReputationTasks; Aster Lane resolved and
  stable 60 days with a completed action followed by improving signal
  (baseline 2 -> post 0, causality not_claimed); Fern & Ember action prepared.
- Notifications: 3 in-app-only GreplioAlerts + 3 in_app deliveries (critical
  review alert, prepared reply awaiting approval, profile issue).

### Deterministic reseed and idempotence

The demo provisioning service was run twice against the live dev database for
the reference operator (user id 4). Both runs returned the existing demo
tenant (id 43), added 0 new tenants and 0 new rows on every demo-touched table
(locations, profile snapshots, review sync runs, reviews, analysis results,
reply drafts, SEO snapshots/suggestions, visibility terms/snapshots/results,
issues, tasks, alerts, deliveries). Real tenant
49d2c5a6-157a-406a-a547-84cc376fd2c8 (id 2) row counts were identical before
and after for all of those tables and stayed non-demo.

Operational note: scheduled background profile snapshot rows (internal
read-model rows, no external write) written on 2026-09-09 had become newer
than the demo's seeded cadence snapshot, which temporarily hid the
content-relevance manager evidence. The deterministic reseed refreshes the
seeded synthetic snapshot as the latest row (update, not insert), restoring
the intended Local Visibility demo evidence without any row-count change.

### Verification evidence

- Local Visibility, Growth & Issues (Outcomes), HQ Intelligence, Google Posts,
  Profile Health, Reviews, notification history, and the Sales Demo entry all
  render non-empty real product content at
  https://dev.greplio.com/dashboard/bb63457c-3e69-49b5-bc77-38ab1abe82cd/...
  with the DEMO/SAMPLE banner visible on every demo page.
- Tests: GreplioSalesDemoDepthStep21A1Test 10/60 PASS; combined Step21A +
  Step21A.1 + Step17A Outcome + Local Visibility + NBA Step5A + Competitive
  Step15A + Profile Health + Google Business Post focused run 191/677 PASS.
- Pint PASS; PHPStan 0 errors on Step21A/21A.1 new non-legacy files
  (GreplioOutcomeIntelligenceService keeps its pre-existing legacy baseline).
- Browser QA (real Chromium, fresh run 2026-09-09): 11 demo surfaces at
  1440px and 390px, 0 console errors, 0 page errors, 0 5xx, no horizontal
  overflow, demo banner present on every demo page.
- External-write safety re-proven: 0 provider calls, 0 Google writes,
  0 review reply writes, 0 review request sends, 0 emails/web push/ntfy/SMS,
  0 subscription changes; page render makes 0 AI/provider calls.

## STEP22A — FIRST 30 DAYS CUSTOMER SUCCESS & RETENTION LOOP V1

STEP21A: FROZEN. Step22A composes existing managers, schedules, notification
semantics, and persistence. It does NOT build another agent, chatbot, task
system, dashboard engine, notification engine, scheduler, billing lifecycle,
or onboarding wizard. It also does not reopen Step 20 content/image loops or
Step 21A activation/demo architecture.

### Post-Go-Live audit (current behavior reused)

CURRENT_DAILY_WORK: greplio:monitor-daily (02:00) for review + profile sync;
location-seo sync (03:00) and suggestions (03:40); operations refresh (03:30);
portfolio operating cycle (05:30) coordinating issues, review growth,
autonomy, outcomes, and executive aggregation; agency aggregation when
enabled; advanced-monitoring watchdog hourly; autonomy loop hourly; review
request campaign sends every minute; overdue task reminders hourly.
CURRENT_WEEKLY_WORK: HQ executive weekly report + delivery (Mon 08:00);
local visibility weekly scan when the feature gate is enabled.
CURRENT_EVENT_DRIVEN_WORK: review sync pings, Google post reconciliation
(every 5 minutes), DataForSEO task polling (every 5 minutes), alert-driven
dispatch through the Step 20A/B notification core.
CURRENT_PERIODIC_PROVIDER_READS: DataForSEO review/profile task checks
(provider reads), Google post status reconciliation, local visibility scans
when enabled.
CURRENT_SAFE_AUTOMATIC_PREPARATION: review reply drafts, Google Post drafts,
BusinessIssues, ReputationTasks, manager decisions, campaign preparation,
autonomy execution under policies, outcome follow-up/trust records.
CURRENT_HUMAN_APPROVAL_POINTS: review replies, Google Posts, profile changes,
review growth campaigns, autonomy exceptions, assignment decisions.
CURRENT_CUSTOMER_SUMMARY_SURFACES: Greplio Manager widget, Overview,
Growth & Issues, HQ Intelligence (incl. "Outcomes & learning"), Trust
Activity, weekly HQ reports, proof-of-value counts.
CURRENT_OPERATIONAL_FAILURE_HANDLING: review/profile sync failure alerts,
advanced monitoring watchdog, portfolio run failure isolation, autonomy
trust failures.
CURRENT_GAPS: no persisted customer-facing weekly brief or first-month
summary; lifecycle presentation was not windowed; no "since Go Live"
compact dashboard story; no material fingerprint for customer summaries.

### Lifecycle windows (canonical age)

GreplioCustomerLifecycleService derives the age from persisted factual truth
only: tenants.go_live_at first, then activation_completed_at, then the
earliest ACTIVATION_COMPLETED trust record. Never from logins/visits.
Windows: DAY_0_1, DAY_2_7, DAY_8_14, DAY_15_30, ESTABLISHED. Windows steer
presentation emphasis only; they never manufacture work.

### Customer success loop composition

GreplioCustomerSuccessLoopService is a small read-only composition service:
WHAT CHANGED (from the persisted brief), WHAT GREPLIO PREPARED, NEEDS YOU
(reuses Step 13A GreplioNeedsYouService + stale-approval read model),
WHAT HAPPENS NEXT (NBA priority), and GREPLIO OPERATIONAL HEALTH vs BUSINESS
HEALTH (GreplioOperationalHealthService). No manager is replaced.

### Weekly brief + first-month summary (persisted)

One canonical WEEKLY GREPLIO BRIEF per tenant/week and one FIRST MONTH WITH
GREPLIO summary per tenant are persisted as weekly_reports rows (period_type
customer_weekly / first_month) with a deterministic material fingerprint over
the factual subset. Customer language is deterministic (V1: no AI prose);
unchanged facts cost 0 AI calls and 0 duplicate notifications. Sections only
render when meaningful and only for entitled features (Step 18A).
Notifications use the Step 20A/B WEEKLY_REPORT alert semantics and respect
recipient preferences, quiet hours, dedupe, and severity; critical events
stay immediate and are never delayed to a brief.

### Needs You + stale approvals

NEEDS YOU reuses the Step 13A single-priority aggregation; resolved,
cancelled, rejected, superseded, and completed work never appears there.
GreplioStaleApprovalService detects meaningful aging (important reply
drafts waiting, prepared Google Posts past their planned window) from real
timestamps/severity without daily nagging.

### Customer absence + 30-day fixture

Backend-only command greplio:customer-success:run --all-tenants (scheduled
07:30 daily, demo tenants excluded) generates weekly briefs and month-one
summaries without any customer login or page render. The test fixture proves
Day 0 Go Live -> Day 7 weekly brief -> Day 14 week-two brief -> Day 30
first-month summary with CUSTOMER_LOGINS_REQUIRED_FOR_WORK: 0 and no invented
causality/ROI.

### UI surfaces

- Dashboard "Since Greplio went live" compact widget for LIVE (and demo)
  tenants with lifecycle window, key facts, Needs You, operational health,
  and a link to the full summary.
- "Your summary" page (Reputation Overview -> Your summary): persisted weekly
  brief + first-month summary, mobile friendly, demo-safe (SAMPLE label).
- Sales demo seeds clearly labeled SAMPLE weekly + first-month summaries from
  the existing Step 21A.1 synthetic data with zero notifications.

### SaaSykit / entitlements / demo behavior

SaaSykit remains canonical for trial/billing/subscription (read-only here;
DUPLICATED_BILLING_LIFECYCLE: NO). Step 18A entitlements gate which sections
appear. Demo behavior: sample summaries only, no external notifications, demo
guard unchanged.

### Re-verification (2026-09-10)

Re-verified against the live environment without code changes. The scheduled
`greplio:customer-success:run --all-tenants` job (daily 07:30) had already
produced a persisted customer weekly brief for the reference tenant with zero
customer logins, `ai_used = 0`, lifecycle window DAY_8_14, and in-app-only
delivery (external channels skipped by preference). Focused Step22A tests
(12 tests / 92 assertions) and the related regression set (94 tests / 387
assertions) pass; real-Chromium QA on live and demo dashboard + summary
surfaces at 1440px and 390px shows 0 console errors, 0 5xx, and no horizontal
overflow. STEP21A stays FROZEN.

### Re-verification + weekly-brief idempotence fix (2026-09-11)

Re-verified against the live environment. Live evidence: the scheduled
`greplio:customer-success:run --all-tenants` job (daily 07:30, driven by
`schedule:run`) persisted customer weekly brief 145 for the reference tenant
on 2026-09-11 07:30:06 with zero customer logins, `ai_used = 0`, lifecycle
window DAY_8_14 and material fingerprint `a1df403b…`, plus exactly one
`weekly_report` alert for that week/fingerprint and in-app-only delivery
(external channels skipped by preference). The live "Your summary" surface
renders that persisted brief, and Greplio operational health surfaces the
current expired Google connection as a critical reconnect item while sync
freshness and background monitoring stay `ok`; business health remains a
separate manager concern.

One in-scope idempotence defect was found and fixed. The first-month windows
use a rolling week-to-date `period_end`, and `period_end` was part of the
brief identity, so every daily run inside the same week created a second
`weekly_reports` row for that week (live rows 144 and 145, same
`period_start` 2026-09-08). Brief identity is now tenant + `period_type` +
`period_start` + location scope: the newest row is canonical, the
week-to-date `period_end` is refreshed in place, and older pre-fix duplicate
rows are kept as history but marked `superseded`. Unchanged material facts
still cost 0 new briefs, 0 AI calls and 0 notifications. Two regression tests
cover same-week daily runs and legacy duplicate consolidation. Focused
Step22A tests are now 14 tests / 112 assertions, the combined related
regression run is 153 tests / 671 assertions, Pint passes and PHPStan reports
0 errors on the touched service directory. STEP21A stays FROZEN.

## STEP23A — EXECUTIVE MONTHLY VALUE REVIEW + RENEWAL PROOF V1

STEP22A: FROZEN. Step23A composes existing reporting, managers, outcomes,
notifications and persistence. It does NOT build another dashboard, agent,
notification engine, scheduler, billing lifecycle, outcome engine, weekly
brief or fake ROI calculator. The Step 20 content/image loop stays frozen and
the M3 image architecture is unchanged.

### Post-Go-Live reporting audit (reused)

CURRENT_MONTHLY_REPORTING: `ReputationReportService::generateMonthlyReport`
(generic `weekly_reports` rows of period type `monthly`) and the weekly HQ
executive report are the only periodic reports; there was no customer-facing
executive monthly value review.
CURRENT_EXECUTIVE_SURFACES: HQ Intelligence ("Outcomes & learning"),
Growth & Issues, Manager widget, Trust & Activity, weekly HQ reports and the
Step22A "Your summary" page.
CURRENT_SHAREABLE_REPORTING: authenticated HQ report detail with an existing
dompdf PDF download/email action (`WeeklyReports` resource) — no public
unauthenticated reports.
CURRENT_HQ_REPORTING: `GreplioWeeklyExecutiveReportBuilder` +
`GreplioHqIntelligenceService` (portfolio scoring, attention and evidence).
CURRENT_OUTCOME_PROOF: Step 17A Outcome Intelligence issue stability and
action-outcome associations, always `causality = not_claimed`.
CURRENT_REPORT_PERSISTENCE: `weekly_reports` rows persisted with metrics,
summary text and (since Step22A) facts, material fingerprint and status.
CURRENT_DUPLICATION_RISK: report identity keyed on `period_end` produced one
row per daily run inside the same period (closed for Step22A briefs); the
generic `weekly`/`monthly` report types stay owned by
`ReputationReportService`.
CURRENT_GAPS: no client-ready monthly value review, no monthly history
surface, no monthly renewal-proof notification, no monthly material-change
idempotence.

### Monthly identity, boundary rule and persistence

One canonical review per tenant + `monthly_value_review` + period_start +
location scope, persisted as a `weekly_reports` row (no schema change needed:
`facts`, `material_fingerprint`, `status`, `ai_used` already exist).
`period_end` is never part of the identity — a repeated generation can never
create a second current review; older pre-fix duplicates are kept as history
but marked `superseded`.

MONTH_BOUNDARY_RULE: the previous **tenant-local calendar month**. The tenant
timezone is `tenants.timezone` when present, otherwise the earliest active
location timezone, otherwise `config('app.timezone')`. Local month edges are
converted to UTC instants for querying and stored as local date strings, so
UTC and tenant-local dates are never mixed.

### Fact bundle and sections (deterministic first)

The report is built as a deterministic, persisted fact bundle before any
narrative: MONITORING COVERAGE, REPUTATION (Google owner metrics from
`business_profile_snapshots`, never averaged review rows), PROFILE HEALTH,
GOOGLE POSTS, LOCAL VISIBILITY (omitted when no real observations exist),
ISSUES / TASKS, Step 17A OUTCOMES, NEEDS YOU, separate OPERATIONAL HEALTH and
NEXT MONTH (Next Best Action + runner-up). Only sections with supported data
render. V1 is fully deterministic: `ai_used = false`, zero AI calls, no
render-time AI or provider work. The persisted facts are the historical
snapshot, so a monthly review keeps its meaning even if source records later
change.

### Monitoring honesty + operational vs business health

COVERAGE: confirmed monitoring days are derived from completed review/profile
sync runs per tenant-local day; interruption days are the remainder of the
month. An interrupted month says so explicitly ("Monitoring coverage:
interrupted for N of M day(s)") and never claims continuous monitoring.
Operational health (Google connection, sync freshness, background jobs,
failures) stays a separate section from business health (reviews, profile
issues, visibility, outcomes); an expired Google connection is reported as a
critical operational item with reconnect language.

### Notifications, schedule and idempotence

`greplio:monthly-value-review:run --all-tenants` runs daily at 07:45 (after
the Step22A customer-success job) and materializes the previous tenant-local
calendar month for live tenants; demo tenants are never touched by the
command. Notification uses the Step 20A/B architecture with the new
`monthly_report` alert type (routed through the existing *reports*
preferences and quiet hours/dedupe rules) and a fingerprint-scoped alert key,
so unchanged facts cost 0 new rows, 0 notifications and 0 AI calls. Critical
events remain immediate and are never delayed to the monthly review.

### UI, history, export and demo

- Dashboard: the Step22A "Since Greplio went live" widget shows a compact
  "Your :period Greplio review is ready" CTA when a persisted review exists.
- Reputation Overview → "Monthly review": report history (one row per month)
  plus a customer-ready detail page with the executive summary, what Greplio
  watched/found/prepared, your team completed, results observed, Needs You,
  operational health and Next month, with deep links into Reviews, Google
  Posts, Profile Health, Local Visibility, Growth & Issues and manager work.
- CLIENT_READY_EXPORT: the detail page is print-friendly and reuses the
  existing dompdf stack for a "Download PDF" action; no new PDF stack and no
  public unauthenticated report.
- Sales demo: the demo workspace keeps a clearly labeled SAMPLE monthly
  value review (period, monitoring, found/prepared/completed/needs-you/next),
  with zero notifications and zero external writes.

### Authorization, SaaSykit and entitlements

The resource is tenant-scoped and permission-gated (`view reviews`), so
altering the URL UUID cannot read another tenant's review. SaaSykit remains
canonical for trial/subscription/billing (read-only here) and Step 18A
entitlements gate the outcome and visibility sections.

================================================================
STEP24A — REAL CUSTOMER PRODUCTION PILOT + OPERATIONAL READINESS V1
================================================================

STEP23A: FROZEN. Step 20 content/image, Step 21A activation/trial-to-value,
Step 21A.1 sales demo, Step 22A first-30-days and Step 23A monthly value review
are unchanged. Step 24A hardens and proves the existing system; it adds no new
dashboard, manager, report, notification, scheduler or billing system.

### Runtime architecture (current production execution)

- Scheduler: Laravel scheduler in `routes/console.php`. Daily provider reads at
  02:00 (`greplio:monitor-daily`), Location SEO snapshot/events/suggestions at
  03:00/03:20/03:40, Content Manager automation at 03:50 (gate), DataForSEO
  task polling every 5 minutes, Google post reconciliation every 5 minutes,
  advanced monitoring watchdog hourly, operations refresh 03:30, portfolio
  cycle 05:30, autonomy hourly (gate), customer-success briefs 07:30, monthly
  value reviews 07:45, weekly reports Monday 08:00.
- Queue workers: Laravel Horizon (`greplio-horizon.service`) supervises queues
  `default`, `dataforseo`, `seo`; `QUEUE_CONNECTION=redis`, `CACHE_STORE=redis`.
  One additional host-managed `queue:work redis` service may run; retry
  semantics stay owned by the job classes.
- Every scheduled command now carries `withoutOverlapping()`; the duplicate
  `greplio:send-overdue-task-reminders` registration was removed so each
  command is scheduled exactly once.
- Provider reads are dispatched as canonical jobs
  (`DataForSeoReviewSyncJob`, `DataForSeoBusinessProfileSyncJob`,
  `SyncLocationSeoDataJob`, `DiscoverLocationSeoEventsJob`,
  `GenerateLocationSeoSuggestionsJob`) with `tries`/`timeout`/`backoff`,
  uniqueness where implemented, per-location cache locks, and pending-task
  guards that suppress duplicate scans.

### Provider-read readiness and freshness

- Reads: DataForSEO owner/business profile snapshots and recent review rows.
  Official rating/review count is read from the latest
  `business_profile_snapshots` row; synced review rows are recent activity only
  and are never averaged into the rating.
- Write/reply binding: Bundle.social Google OAuth + explicit reconciliation;
  `LocationConnectionHealthService` reports `connected` / `read_only` /
  `needs_reconnect` / `needs_location_mapping` per location from persisted
  state only.
- Freshness contract: confirmed review or profile sync within 30 hours is fresh
  (`GreplioOperationalHealthService::SYNC_STALE_HOURS = 30`). Older or missing
  data is reported as delayed/unknown and never presented as current. The
  customer summary, monthly review and manager decisions reuse this contract.

### Canonical pilot write gate (kill switch)

`App\Services\Greplio\Operations\GreplioExternalWriteGate` is the single
operator-level lock for real external writes during a pilot. It is **closed by
default** (`GREPLIO_EXTERNAL_WRITES_ENABLED=false`,
`services.greplio.external_writes.enabled=false`), with optional
`GREPLIO_EXTERNAL_WRITE_TENANTS` allowlist and
`GREPLIO_EXTERNAL_WRITE_PAUSED_TENANTS` pause list (ids or UUIDs).

Coverage (tenant-aware at the service boundary, global lock at the transport):

- Google post publication: `BundleGooglePostPublisher::publish` and
  `BundleSocialPostClient::createPost`.
- Review reply publication: `BundleReviewReplyPublisher::publish` /
  `publishAutomation` and `BundleGoogleReviewClient::reply` / `deleteReply`.
- Review request email/SMS: `ReviewRequestEmailSender`,
  `ReviewRequestSmsSender`.
- Profile writes: no profile write path is implemented in this repository, so
  nothing can bypass the gate.

Blocked attempts throw `GreplioExternalWriteBlockedException`, log
`greplio.external_write.blocked` (tenant, workflow, reason — no secrets) and
persist a `social_audit_events` row (`external_write_blocked`) when the tenant is
known. Human approval, Step 10A autonomy, review-request readiness and provider
readiness still apply on top; the gate is additive and not demo-specific.

### Failure, recovery and cost visibility

- Provider timeout/429/auth failure: one HTTP attempt per try, sanitized
  failure persisted on the sync run, job retried with bounded backoff; no tight
  loop, no duplicate work.
- DeepSeek/OpenAI text failure: no silent provider fallback; the failure is
  visible and retryable, and partial content is never published.
- AI cost: task/model/count visibility exists through persisted generation and
  draft rows; exact token/monetary cost is not persisted, so readiness reports
  counts as `ATTENTION` rather than inventing a cost.
- Provider cost: request identity is persisted (`*_sync_runs`, provider tasks,
  sanitized raw payload retention), but DataForSEO/Bundle do not expose
  per-request monetary cost in this repo — reported as `NOT_AVAILABLE`.
- Page renders perform zero provider and zero AI calls (proven by tests); all
  customer surfaces read persisted state.

### Operator command and pilot readiness

`php artisan greplio:production-readiness [--tenant=<id|uuid>] [--json]
[--refresh]` is read-only by default. `--refresh` is the only opt-in provider
path and requires `--tenant`; it dispatches one bounded canonical read cycle
through `GreplioDailyMonitoringService`. Dimensions:
CONNECTION, BACKGROUND_JOBS, PROVIDER_READS, INTERNAL_PREPARATION,
EXTERNAL_WRITE_SAFETY, NOTIFICATIONS, REPORTING, TENANT_ISOLATION; each is
PASS / ATTENTION / BLOCKED with a factual detail string. `PILOT_READY = YES`
only when no dimension is BLOCKED and CONNECTION, PROVIDER_READS,
EXTERNAL_WRITE_SAFETY and TENANT_ISOLATION are PASS.

`docs/greplio-production-pilot-runbook.md` documents preflight, connect,
daily operator check, disconnect/provider-failure/failed-job handling, pause,
resume, write-gate policy and backup expectations.

================================================================
STEP24A — AT-A-GLANCE EXECUTIVE DASHBOARD V1
================================================================

STEP23A: FROZEN. The Step 22A customer-success loop, Step 23A monthly value
review, Step 21A activation, Step 21A.1 sales demo, Step 20 content/image
production, Reviews, Google Posts, Profile Health, Local Visibility, Outcome
Intelligence, Next Best Action, HQ Intelligence, Portfolio Autopilot, Agency
Command Center, notifications, billing and entitlements are unchanged.

PRODUCTION PILOT: DEFERRED TO STEP25A. The read-only readiness tooling added
earlier (`php artisan greplio:production-readiness`,
`GreplioExternalWriteGate`) remains in the codebase and unchanged; the formal
real-customer pilot epic is deferred.

### Purpose and information architecture

The home dashboard is an executive cockpit, not an analytics report. A first
time customer must be able to answer, within about five seconds: is anything
wrong, what needs me, what changed, and what has Greplio done. The hierarchy is:

1. LEVEL 1 — status hero (one dominant state + at most one primary CTA), four
   headline KPI cards, one global trend period selector.
2. LEVEL 2 — at most two primary charts (Google rating trend, review
   activity), then “What Greplio did for you”, locations needing attention
   (or single-location signals), and one compact monthly-review/summary entry.
3. LEVEL 3 — detailed analytics live behind existing drill-down surfaces, not
   on the home page.

### Dashboard composition (single story, no duplicated summaries)

`App\Services\Greplio\GreplioExecutiveDashboardService` composes existing
canonical sources and owns no facts and no new scoring:

- overall status from `GreplioManagerBriefService` (action required /
  attention needed / healthy / onboarding) plus the Step 22A operational
  health items, with an operational Google connection problem outranking
  ordinary growth work;
- period facts (what changed, what was prepared, Needs You) from the Step 22A
  `GreplioCustomerSummaryService::factsFor()` for the selected period;
- current owner metrics and per-location attention counts from
  `LocationPerformanceTableService::executiveSummary()` (the same canonical
  snapshot/review math as the full matrix, without running the matrix);
- the Step 23A `GreplioMonthlyValueReviewService::currentReview()` entry.

The previous “Since Greplio went live” block, the standalone “Greplio
Manager” block and the five-period performance matrix are gone from the home
dashboard; their underlying services and widgets still exist and are used by
Overview, HQ, Customer Summary and the monthly review. `GREPLIO_EXECUTIVE_DASHBOARD_ENABLED=false`
restores the previous widget layout without a deploy.

### Status hero, KPIs and primary CTA

- States: ACTION REQUIRED, ATTENTION NEEDED, MONITORING NORMALLY, SETUP
  REQUIRED, CONNECTION PROBLEM. No opaque score, no AI, no invented ranking.
- Exactly one primary CTA when action is needed (the canonical Needs You /
  Next Best Action link); zero primary CTAs in the calm healthy state, which
  instead says “Everything important is under control”.
- Maximum four headline KPIs: Google rating (canonical
  `business_profile_snapshots` owner metric, never averaged from review rows),
  new reviews in the selected period, low-star / important reviews in the
  period, and either “X / Y locations monitored” (multi-location) or “Last
  Google sync” (single location).
- A subtle factual freshness line (“Google data updated 12 min ago”) is shown
  from the persisted profile snapshot; provider internals are never exposed.

### Trend period and charts

One compact selector replaces the simultaneous 1d/7d/3m/6m/12m periods:
7 days, 30 days (default), 90 days. It affects trend charts and period KPI/
work facts only; current-state facts (Needs You, connection health, pending
approvals) never change with it.

Two Filament chart widgets (reusing the project’s existing Chart.js stack):

- Google rating trend — line chart from persisted `business_profile_snapshots`
  observations. Buckets without a real observation stay empty and an
  insufficient-history state is shown instead of a fabricated curve.
- Review activity — bar chart of synced review volume with a small low-star
  (1–2★) series.

### Work, attention and reports

- “What Greplio did for you” lists up to four period-labelled, high-value facts
  (replies prepared, Google posts prepared, posts published, issues resolved,
  actions completed) and never surfaces raw SEO/notification volume.
- “Locations needing attention” shows at most three locations using the
  manager brief’s canonical unhealthy locations and location-named findings,
  each with one action; ordering reuses existing evidence, not a new score.
  Single-location tenants see “Signals to look at” with manager signals and no
  portfolio or HQ wording.
- One compact report entry per dashboard: the monthly value review when it
  exists, otherwise the latest customer summary. “View detailed analytics”
  links to Overview.

### Progressive disclosure destinations (nothing removed)

- Detailed 1d/7d/3m/6m/12m matrix, star breakdown and per-location historical
  detail: Overview (`LocationPerformanceTableWidget` registered as its footer
  widget).
- Location comparison / portfolio intelligence: HQ Intelligence.
- All locations: Locations.
- Monthly review: Monthly value reviews. Weekly/first-month summary: Customer
  Summary. Reviews, Profile Health, Google Posts, Local Visibility and Growth
  & Issues keep their own pages.

### Mobile, accessibility and performance

- At 390px the status hero, the primary action and a two-column KPI grid
  (four cards) are visible in the first viewport; charts resize, attention
  rows stack, and no horizontal scrolling is introduced.
- Status is never colour-only (icon + text label), headings are semantic,
  links/buttons are keyboard focusable, and the chart widgets keep their
  accessible data-table fallback.
- `PAGE_RENDER_AI_CALLS: 0` and `PAGE_RENDER_PROVIDER_CALLS: 0`: the cockpit
  reads only persisted data, and the heavy analytics queries no longer execute
  on the home page (they moved behind Overview).

================================================================
STEP24A.1 — EXECUTIVE DASHBOARD FINAL VISUAL CLARITY + NAVIGATION
================================================================

The Step 24A architecture is approved and unchanged: one status hero, exactly
one dominant CTA, maximum four headline KPIs, one 7/30/90-day period selector,
maximum two charts, the value block, locations needing attention, progressive
disclosure, single/multi-location adaptation, activation precedence and demo
reuse. Step 24A.1 is a focused visual/semantic correction.

### Google rating source and semantics (KPI vs trend)

- Headline KPI: latest `business_profile_snapshots` row per accessible
  location, weighted by that row's `review_count` (canonical owner rating).
  Sampled review rows are never averaged into it.
- Trend chart: the same canonical owner metric, plotted as-of each observation
  bucket. For every bucket the chart takes the latest snapshot per location at
  or before the bucket end, so a location contributes exactly once per point.
  Previously every snapshot inside a bucket was averaged, which double-counted
  locations that synced twice in a two-day bucket (the reported 4.34 KPI vs
  4.29 chart end). The trend end point now equals the headline rating whenever
  the latest snapshot falls inside the final bucket; buckets without a real
  observation stay empty (no fabricated points), and fewer than two
  observations shows an honest "not enough history" state.

### Rating chart scale and chart sizing

- The rating axis is a stable reputation range, not a zoomed window: 3.0–5.0
  when the lowest plotted rating is at least 3.5, otherwise 1.0–5.0, with
  0.5 steps. A 0.07 movement therefore renders as a 0.07 movement. The range
  is stated in the chart description (e.g. "Last 30 days · rating axis
  3.0–5.0").
- Both charts are capped at 210px of chart content on desktop (155px at
  390px), so they stay readable and clearly secondary to the action. Legend,
  axis ticks and the 7/30/90-day series remain legible; review activity keeps
  the low-star series.

### Removed duplication

The compact "Greplio did: …" line above the KPI cards was removed. The
"What Greplio did for you" block is the single authoritative place for those
period-labelled facts; the KPI header is simply "At a glance" plus the trend
period control.

### Customer navigation hierarchy

The sidebar now answers customer jobs instead of exposing every subsystem:

- Top level: Dashboard, Locations.
- Reputation: Reviews (renamed from "Reviews & A.I. Replies"; the page itself
  explains AI reply assistance), Google Profile Health.
- Growth: Google Posts, Local Visibility.
- Reports: Your summary, Monthly review, HQ Reports.
- Portfolio (multi-location only): HQ Intelligence, Location Groups.
- Collapsed: More (Alerts, Risk Alerts, Reportable Reviews, Trust & Activity,
  Staff Tasks, Staff Schedules, Greplio Notifications, Growth & Issues,
  Ideas & Sources, Suggestions, Customer Data Sources, Review Sources, QR
  Review Assets, Review Requests, Overview), Team Management, Settings
  (Setup & Go-Live, Brand Voice, Autonomy, Notification Preferences, Advanced
  Monitoring), Billing and Documentation.

Every route is unchanged and still reachable; hidden diagnostic resources keep
their internal grouping. No page or capability was removed.

### Attention badges and single attention language

The Dashboard status hero is the single "what needs me?" surface. The six
customer-visible sidebar badges were removed because they rendered historical
volume rather than the current decision:

| Badge (before) | Source | Meaning | Actionable |
| --- | --- | --- | --- |
| Alerts 471 | `greplio_alerts.status = pending` | lifetime pending alert backlog | no (historical) |
| Reviews & A.I. Replies 107 | all unanswered `reviews` rows | lifetime unanswered sample | no (dashboard names the 17 decisions) |
| Reportable Reviews 15 | reportability rows still needing action | possible report decisions | partly; folded into the dashboard count |
| Risk Alerts 81 | distinct reviews with open risk alerts | open alert backlog | partly; folded into the dashboard count |
| Staff Tasks 326 | open/in-progress/overdue tasks | task backlog | no (historical) |
| Greplio Notifications 2,619 | unread in-app notifications | delivery history backlog | no (historical) |

The underlying counts remain canonical product facts (for example
`ReviewResource::unansweredReviewCount()`,
`ReviewRiskAlertResource::openAlertReviewCount()`,
`ReviewReportabilityAnalysisResource::actionableCount()`,
`ReputationTaskResource::openTaskCount()`) and are covered by tests; only the
competing navigation badges were removed.

### Single vs multi-location navigation

Single-location workspaces see 9 destinations and no Portfolio group;
multi-location workspaces see 11 destinations including HQ Intelligence and
Location Groups. Access rules are unchanged: HQ Intelligence and Location
Groups register in navigation only when the user can access more than one
location.

================================================================
STEP24A.2 — REPUTATION DISTRIBUTION + LOCATION INTELLIGENCE V1
================================================================

Step 24A / 24A.1 are frozen: the status hero, one dominant CTA, four headline
KPI cards, the 7/30/90 selector, two compact primary charts, the value block,
the attention list, the simplified navigation and progressive disclosure are
unchanged, and the first viewport keeps the approved layout. The new
reputation and location intelligence sits BELOW the executive cockpit.

### Authoritative metric sources

| Metric | Source | Owner or sample | As-of semantics |
| --- | --- | --- | --- |
| Current Google rating | `business_profile_snapshots.rating` (latest row per location) | Owner | Latest confirmed Google profile sync |
| Historical owner rating | earlier `business_profile_snapshots` rows | Owner | Latest row at or before the period start |
| Total review count | `business_profile_snapshots.review_count` | Owner | Latest confirmed sync |
| Historical total review count | earlier `business_profile_snapshots` rows | Owner | Latest row at or before the period start |
| New reviews | `reviews` rows created in the period | Sample activity | Recent synced rows only |
| 1★–5★ counts | `business_profile_snapshots.rating_distribution` | Owner | Latest confirmed sync |
| Location monitoring status | latest profile snapshot + `LocationConnectionHealthService`/operational health | Owner-derived state | 30h freshness contract |

The business rating is never derived by averaging incomplete review samples,
and the star distribution never comes from synced review rows.

### KPI enrichment and semantic colours

The four cards keep their identities and gained restrained context only:

- Google rating: absolute delta for the selected period (`+0.04`, `-0.10`,
  "No change"), never a percentage. Materiality step 0.05; increases are
  positive (green), decreases attention (yellow), no change neutral (gray).
- New reviews: the synced-review count plus owner-total review growth
  `(end_total - start_total) / start_total × 100`, rounded to one decimal.
  Growth up = green, no change = gray, decline = yellow. Missing or zero start
  totals render "No earlier total to compare" instead of dividing by zero.
- Low-star reviews: 1★ + 2★ in the period plus the share of that period's new
  reviews ("26% of new reviews"), with the number emphasised in amber when
  greater than zero.
- Monitoring: `X / Y` locations with current Google profile data, green when
  all current, yellow when partial, red when a critical connection problem
  exists.

Every state carries an arrow glyph (▲/▼), a screen-reader word and a tooltip
("Change in your Google rating during the selected period.", "Growth in total
Google reviews during the selected period."), so colour is never the only
signal.

### Current review distribution (secondary visualisation)

"Current review distribution" shows the canonical all-time owner distribution
as a CSS donut (5★ green, 4★ soft green, 3★ yellow, 2★ orange, 1★ red) with the
total review count in the centre, plus five labelled bars showing star, count
and percentage. A small line adds the selected-period context ("Last 30 days:
26% of new reviews were 1–2★"). The distribution is all-time owner truth and
does not change with the period selector. It is a secondary visualisation: the
primary chart count stays 2.

### All locations and per-location detail

`GreplioAllLocationsWidget` renders one Filament table from array records
(no model query, no N+1, no 1d/7d/3m/6m/12m matrix): Location, Rating, Rating
change (absolute), Total reviews, New reviews, Review growth %, Low-star,
Status and one Open action. It is paginated (10/25/50), sortable and
`stackedOnMobile()`; lower-priority columns only appear from `md`/`lg`.
Default order is attention-first: Action required → Monitoring issue → Needs
attention → Healthy, then low-star count and name.

Status reuses existing evidence only (no new location score): an open risk
alert is "Action required"; a missing or >7-day-stale profile snapshot is
"Monitoring issue"; an unhealthy manager location or unanswered reviews is
"Needs attention"; otherwise "Healthy".

Below the table, every location has a collapsed-by-default `<details>` panel
with grouped facts: REPUTATION (rating, rating change, total reviews, new
reviews, growth, compact 5★→1★ bars), CUSTOMER ATTENTION (low-star, reviews
needing replies, open alerts, replies awaiting approval) and GREPLIO WORK
(replies prepared, posts prepared, posts published). Nothing is expanded by
default and the content uses data already loaded for the table (plus two
grouped period-count queries), so no per-location detail table is rendered
while collapsed.

### Single vs multi-location

Single-location workspaces keep the distribution and hide the portfolio table
(a one-row portfolio table adds no value); multi-location workspaces get the
portfolio distribution and the all-locations table. The top attention block
remains the immediate decision surface in both cases.

================================================================
STEP24A.2.1 — DASHBOARD METRIC SEMANTIC RECONCILIATION
================================================================

The Step 24A.2 visual design is frozen and unchanged. This step corrects metric
semantics so every surface tells the same truthful story.

### The reconciled 20 vs 18 discrepancy (proven, not guessed)

- The headline KPI previously read `important_new_reviews` (rating ≤ 2 **or**
  `is_risky = true`) and was labelled "Low-star reviews" → 20.
- The distribution period context and the All Locations column read strict
  1★ + 2★ rows in the period → 18.
- The two extra rows were review ids 296 and 358: both RoofTop at Exchange
  Place, both 5★, both flagged `is_risky = true`, created 2026-08-28 and
  2026-09-12. Same tenant, same accessible location scope, same date window —
  no duplicates, no archived location, no timezone or boundary difference.
- Resolution: the headline now uses the strict 1★+2★ metric. The risk signal
  is not lost — it remains canonical manager evidence in the hero
  needs-you/decision language.

### Owner totals vs observed period reviews (two distinct measures)

- OWNER TOTAL REVIEWS: `business_profile_snapshots.review_count` from the
  latest Google profile snapshot per location. Authoritative.
- PERIOD OBSERVED REVIEWS: `reviews` rows created in the selected period
  (recent synced provider activity; the provider fetch is depth-limited, so it
  is a sample of activity, not the complete Google history).
- REVIEW GROWTH: `(end_total_reviews − start_total_reviews) / start_total_reviews
  × 100` using owner totals (start = latest snapshot at or before the period
  start). Portfolio growth sums the owner totals first and never averages
  per-location percentages.

Presentation decision (Option A, owner metric first): the headline card shows
the owner-total delta (`+63`) with the label "Total review growth" and the
context `+0.9% · last 30 days`. The observed count (`76`) is never presented as
the cause of that percentage; it stays in the Review activity chart ("Observed
reviews"), the distribution's period context and the table's "Reviews
observed" column.

### One canonical period low-star metric

PERIOD_LOW_STAR_REVIEWS = 1★ + 2★ rows observed in the selected period, scoped
to the accessible dashboard locations, using the canonical deduped review
identity. The same value drives the headline KPI, the KPI percentage, the
distribution period context and the All Locations column, so:

- headline low-star count = Σ location low-star count (18 = 15+2+1+0+0);
- percentage = period low-star / period observed reviews, from the same query
  (18/76 = 24%);
- per period: 30 days 18/76 = 24%, 7 days 4/20 = 20%, 90 days 67/256 = 26%.

### Period boundary contract

One canonical boundary for all period-based dashboard metrics:
start = `now()->subDays(days)->startOfDay()` (7/30/90) in the application
timezone (UTC in this deployment), end = now, review date field = `reviews.
created_at` (a UTC instant), boundary `[start, end)`. A row created exactly at
the start instant is included; one second earlier is excluded. The 7/30/90
selector therefore cannot mean different windows in different widgets.

### Current star distribution and coverage

The portfolio donut/bars remain the all-time owner distribution from
`business_profile_snapshots.rating_distribution` (latest snapshot per
location), unchanged by the period selector. The section now states coverage
honestly ("Based on 4 of 5 locations with Google review distribution.") instead
of implying full portfolio coverage. Σ(5★…1★) equals the owner total review
count for the covered locations (7,081 = 4,483 + 1,419 + 523 + 221 + 435).

### Location table labels and detail cleanup

- Columns: Location · Rating · Rating change · Total reviews · Reviews observed
  · Total review growth · Low-star reviews · Status · Open. The two activity
  columns carry tooltips that state their source explicitly, so "Reviews
  observed" (synced activity) can never be mistaken for "Total review growth"
  (owner totals).
- Location detail accordion headers now show only the location name and its
  status pill; rating and review counts are no longer repeated from the table.
  The collapsed drill-down keeps the full grouped detail (reputation, customer
  attention, Greplio work, compact star bars).
- Status consistency: the attention block and the location table both read the
  same canonical manager evidence map (decision-grade finding → "Action
  required"; manager attention finding or manager-unhealthy → "Needs
  attention"; missing or >7-day-stale snapshot → "Monitoring issue"; otherwise
  "Healthy"). The strongest finding for a location wins, so a location can
  never read "Healthy" while another dashboard surface marks it as action
  required. Archived locations are excluded from dashboard intelligence.

## STEP24B — COMPLETE PRODUCT SURFACE + NAVIGATION AUDIT

RESEARCH / DISCOVERY ONLY. No navigation, product-feature or schema code was
changed. The full evidence base lives in
`docs/greplio-product-surface-audit.md`.

- The customer dashboard exposes **40 primary-navigation destinations** in 9
  named groups (2 ungrouped + Reputation, Growth, Reports, Portfolio, More,
  Team Management, Settings, Billing, Documentation) plus **24 hidden-but-
  routable customer surfaces** (hub pages, per-domain history resources,
  approval/config resources, and location sub-pages).
- A second Filament panel (`/agency`, 5 pages) provides the agency/franchise
  surface. SaaSykit owns the account/commercial surfaces (checkout,
  subscription, orders, payments, users, invitations, teams, roles, tenant
  settings, 2FA).
- Sidebar badges are currently absent (Step24A.1); large counts (Alerts 472,
  Staff Tasks 326, Greplio Notifications 2,619, Risk Alerts 81) appear only
  inside page tables and are historical/volume measures, not current-attention
  signals.
- Major duplication found: Dashboard vs Overview (Overview is titled
  "Dashboard" and renders a 10-table/175-row legacy matrix), the three-inbox
  reporting set (Your summary / Monthly review / HQ Reports), the four
  review "inboxes" (Reviews / Reportable Reviews / Risk Alerts / Alerts), the
  content pipeline (Google Posts / Ideas & Sources / Suggestions / local-event
  surfaces), and the setup pair (Setup & Go-Live / Setup Greplio).
- One pre-existing customer-panel defect: `/review-reply-drafts` returns HTTP
  500 (`Class "Filament\Resources\Components\Tab" not found`), the same root
  class as the known `GreplioNavigationSmokeTest` failure. Hidden from
  navigation; deferred, not fixed in this audit.
- Recommended direction (not implemented): eight product destinations
  (Dashboard, Locations, Reviews, Google Profile, Google Posts, Get More
  Reviews, Reports, Settings) plus a separate account/billing area.

STEP24A / STEP24A.1 / STEP24A.2 / STEP24A.2.1: FROZEN.
PRODUCTION PILOT: DEFERRED UNTIL THE KISS NAVIGATION EPIC (post-Step24B).

================================================================
STEP24F — PRODUCT-WIDE UI/UX CONSISTENCY + MOBILE QUALITY V1
================================================================

SCOPE
-----
Presentation only. Navigation group membership/order, routes, schema, AI and
provider architecture, approval workflows, review/risk/reportability state
machines, Google Posts, review requests, QR assets, dashboard metrics, reports,
HQ functionality, RBAC and SaaSykit billing are unchanged.

Reference documents:
- `docs/greplio-ui-ux-system.md` — the shared UI grammar and token contract.
- `docs/greplio-ui-ux-page-audit.md` — per-page audit matrix (40 destinations).

UI GRAMMAR
----------
- Page header: every product page renders inside `<x-filament-panels::page>`,
  giving exactly one H1 from `getTitle()`, a one-sentence customer-facing
  subtitle from `getSubheading()`, and header actions.
- Help: one canonical treatment — the `HasPageHelp` trait plus the inline
  "How it works?" trigger after the subtitle, opening the shared help modal.
  The trigger now uses Filament's panel color (`fi-color-primary` +
  `text-custom-600`), replacing a hardcoded `#2563eb` blue that had been
  applied on 38 pages.
- Buttons: `GreplioActionStyle` primary/secondary/tertiary/danger, Filament
  semantic colors for success/warning/danger/info, gray for neutral.
- Tables/forms/empty states: native Filament patterns; empty states state what
  is missing, when it appears, and the next step.

PAGE ARCHETYPES
---------------
EXECUTIVE_DASHBOARD (Dashboard), MANAGER_WORKSPACE (Reviews, Google Profile
Health, Google Posts, Review Requests), DATA_TABLE (Locations, Risk Alerts,
Reportable Reviews, Suggestions, QR Review Assets, Staff Tasks, Alerts, Greplio
Notifications), REPORT (Local Visibility, Growth & Issues, Your Summary,
Monthly Review, HQ Reports, HQ Intelligence, Trust & Activity),
CONFIGURATION_TABLE/FORM (Ideas & Sources, Location Groups, Staff Schedules,
Customer Data Sources, Review Sources, Brand Voice, Autonomy, Notification
Preferences, Advanced Monitoring), SETUP_CONSOLE (Setup & Go-Live),
BILLING_ACCOUNT (Plan And Usage, Subscriptions, Payments, Orders),
HELP_GUIDE (Setup Greplio, How Greplio Works, Explore the demo),
ACCOUNT_SURFACE (Users, Invitations), LEGACY (Overview — retained, pending
human decision on deprecation).

CHANGES IN THIS STEP
--------------------
- Shared help trigger de-hardcoded to the panel color token (38 pages).
- Inline help added to Monthly Review, Location Groups, Trust & Activity,
  Setup & Go-Live, Customer Data Sources, Review Sources, Autonomy and
  Plan And Usage.
- Canonical Filament page wrapper added to Trust & Activity, Setup & Go-Live
  and Autonomy, which previously rendered no H1/subtitle/help at all.
- H1s aligned with navigation labels: Monthly Review, Your Summary,
  Customer Data Sources, Review Sources, Staff Schedules, Overview (which
  previously read "Dashboard").
- Staff Schedules help copy corrected: schedules are consumed by
  `AlertNotificationDispatcherService` to time notifications for each person
  (the help previously claimed the feature was not wired up yet).
- Hardcoded SVG teal in the legacy Overview chart replaced with a theme token.

RESPONSIVE CONTRACT
-------------------
Verified with real Chromium: 1440×900 desktop (40/40), 390×844 mobile (40/40),
768×1024 tablet spot-check (9/9), 360×800 small-mobile spot-check (12/12).
Zero page-level horizontal overflow; zero failed page loads; 0 console errors
reported by the capture run.

SCREENSHOTS
-----------
`.browser-qa/screenshots/step24f/` — full-resolution desktop and mobile
captures of all 40 destinations plus `manifest.json`.
`.browser-qa/reports/step24f/` — group contact sheets
(`01-start` … `11-help`, desktop and mobile).

STATUS
------
READY_FOR_FINAL_HUMAN_VISUAL_REVIEW. Structure and responsive behaviour are
verified programmatically; final visual approval remains a human decision.

================================================================
STEP24H.1 — KISS ACTIVATION + RESPONSIBILITY (PHASE 1)
================================================================

Implemented the first phase of the approved Step24G.1 KISS plan: the natural
first-time location flow plus responsible-person clarity. No navigation change,
no schema change, no new onboarding subsystem.

CUSTOMER FLOW
-------------
ADD LOCATION → Greplio is starting monitoring → CONNECT GOOGLE → CONFIRM
RESPONSIBLE PERSON → CREATE QR REVIEW SIGN (recommended) → GO LIVE.

IMPLEMENTATION (all reuse, no duplicate concepts)
-------------------------------------------------
- `App\Services\Greplio\Activation\LocationActivationSummaryService` — read-only
  presentation model over `GreplioGoLiveReadinessService`,
  `LocationUserAssignment`, QR assets and the Google connection state. Provides
  per-location status (Ready / Needs setup / Waiting for data / Connection
  issue / Paused), required/recommended/optional steps, next action, and
  responsible people.
- Locations table: new "Greplio status", "Responsible person" and "Next step"
  columns; heavy analytics columns hidden by default so the row tells one
  story. The table uses a memoized per-tenant summary (no per-row provider
  work).
- Location detail: new "Activation" section rendering the lifecycle card
  (required checklist, recommended QR, responsible people, Google connection).
- Location page header action "Responsible person": assigns the responsible
  person on the existing `LocationUserAssignment` model (role, receives_alerts,
  receives_tasks, receives_reports, is_primary). Tenant-scoped; foreign users
  are refused.
- QR deep link: the existing QR asset create form now accepts `?location_id=`
  and prefills only locations the user can access.
- Dashboard: additive `GreplioActivationStatusWidget` (lifecycle-aware) shows a
  compact activation card for the first incomplete location and disappears once
  every location is ready. The existing onboarding widget is unchanged.

READINESS SEMANTICS
-------------------
Unchanged and safer-by-default: required conditions remain location exists,
Google connection, review data, operations owner, background jobs. QR is
recommended, never a blocker. "Go live" is unchanged.

OWNER DEFAULT
-------------
Existing readiness resolution already defaults the responsible owner: tenant
default operations owner → location manager → workspace admin with
review-management permission. Solo workspaces therefore resolve to the owner.

SETUP & GO-LIVE
---------------
Retained as a visible destination. Parity reached for readiness, responsible
owner, notification setup and autonomy; still blocked for navigation retirement
by bulk location import, owner/organization profile apply, and the activation
action. See `docs/greplio-activation-flow.md` for the full parity ledger.

SAFETY
------
DATABASE_SCHEMA_CHANGED: NO · MIGRATIONS: 0 · PAGE_RENDER_AI_CALLS: 0 ·
PAGE_RENDER_PROVIDER_CALLS: 0 · REAL_EXTERNAL_WRITES: 0.

================================================================
STEP24H.4 — FINAL CORE PRODUCT POLISH
================================================================

Navigation reached its final target: 20 visible destinations.

DONE
----
- Ideas & Sources left primary navigation and is contextual from Google Posts →
  Sources (route preserved).
- Suggestions ↔ Google Posts ownership rule enforced: Suggestions excludes rows
  with `metadata->prepared_as_post_id`; creating a post from a suggestion marks
  the source as prepared, so one row has exactly one owner.
- Team Review Routine implemented: per-location opt-in
  (`team_review_routines`, one minimal tenant-scoped table), a daily command
  (`greplio:team-review-routine:dispatch`), working-day + assignment +
  preference/quiet-hour aware, one idempotent reminder per location per working
  day with the review link or QR guidance, delivered through the canonical
  alert pipeline. Locations row action "Review reminders" toggles it.
- Dashboard onboarding (workspace checklist) and location activation
  (per-location card) verified as clearly separate surfaces; the activation card
  is now actually registered on the Dashboard page.

NOT IMPLEMENTED
---------------
Customer-editable report automation (cadence/recipients + external report-only
emails). It needs a new `report_schedules` table plus skip-guards in the two
canonical report schedulers (otherwise enabled schedules double-send), and an
external email delivery path outside `WeeklyReportDelivery` (non-nullable
user_id + unique recipient index). Detailed plan:
`docs/greplio-final-core-polish-h4.md` §3.

SCHEMA
------
DATABASE_SCHEMA_CHANGED: YES (1 table: team_review_routines) · MIGRATIONS: 1 ·
PAGE_RENDER_AI_CALLS: 0 · PAGE_RENDER_PROVIDER_CALLS: 0 ·
REAL_EXTERNAL_WRITES: 0.

================================================================
STEP24H.4.1 — REPORT AUTOMATION COMPLETION
================================================================

The last open item from Step24H.4 is implemented: customer-editable automatic
report scheduling with recipients, reusing the canonical report engine.

WHAT SHIPPED
------------
- Reports → **Automatic reports** section: add/edit/enable/disable/delete,
  human-readable cadence summary, recipient count, next delivery, status.
- Cadence: Daily, Weekly, Monthly, Selected weekdays; each maps to the canonical
  report artifact (selected weekdays reuses the weekly artifact).
- Scope: all locations, one location, or a location group, always intersected
  with the tenant's (and user's) accessible locations; inactive/deleted targets
  are skipped with a reason, never cross-tenant.
- Recipients: responsible people (`receives_reports`), selected workspace
  members, and external report-only email addresses. Emails are normalized and
  deduplicated, so one inbox receives one copy per occurrence.
- External emails reuse the canonical `HqReportMail` rendering (PDF, no
  authenticated links) and never create a user, membership or access.
- Runner `greplio:report-schedules:dispatch` (hourly, `withoutOverlapping`),
  timezone-correct, retry-safe, idempotent per occurrence and per recipient.
- Legacy duplicate guards: an enabled weekly/selected-weekday schedule suppresses
  the legacy weekly email; an enabled monthly schedule suppresses the legacy
  monthly notification while generation continues. Disabling or deleting all
  custom schedules resumes the defaults automatically.

SCHEMA
------
DATABASE_SCHEMA_CHANGED: YES — `report_schedules`,
`report_schedule_recipients`, `report_schedule_occurrences`
(MIGRATIONS: 1, `2026_09_14_130000_create_report_schedules_tables`).
Unique (report_schedule_id, occurrence_key) is the occurrence guarantee;
unique (report_schedule_id, recipient_key) prevents duplicate recipients.

FULL CONTRACT
-------------
docs/greplio-report-automation.md · core summary:
docs/greplio-final-core-product.md

SAFETY
------
PAGE_RENDER_AI_CALLS: 0 · PAGE_RENDER_PROVIDER_CALLS: 0 ·
REAL_EMAILS: 0 (tests use Mail::fake) · REAL_EXTERNAL_WRITES: 0.

================================================================
STEP24H.3 — KISS CONSOLIDATION WAVE (PHASE 2)
================================================================

Customer navigation reduced from 39 to 21 visible destinations by composing
existing functionality into hubs. No feature rewritten, no data model merged,
no route removed.

FINAL NAVIGATION
----------------
Dashboard, Locations
Reputation: Reviews, Google Profile Health, Risk Alerts, Reportable Reviews
Growth: Google Posts, Local Visibility, Suggestions, Ideas & Sources
Get More Reviews: Review Requests, QR Review Assets
Reports: Reports
Team: Members, Staff Tasks
Settings: Integrations, Brand Voice, Autonomy, Notification Preferences
Account: Plan & Billing
Help: Help & Setup

Groups removed: Portfolio, Activity, Billing. Group added: Account.

HUBS
----
- Reports (`/reports`) — Latest, What changed, Outcomes, Multi-location,
  History and Delivery sections over the canonical report artifacts
  (`WeeklyReport`, `ReputationReportService`, `GreplioCustomerSuccessLoopService`,
  `GrowthAndIssuesSummaryService`, `GreplioHqIntelligenceService`), plus a
  Generate action reusing `ReputationReportService`.
- Members (`/members`) — Users + Invitations composition; identity untouched.
- Integrations (`/integrations`) — Customer data sources and review sources as
  distinct sections; per-location Google connection stays in Locations.
- Plan & Billing (`/plan-and-billing`) — hub over canonical SaaSykit screens.
- Help & Setup (`/help-and-setup`) — setup guide, product guide, lifecycle-aware
  demo.

RETIREMENTS / CONTEXTUALIZATION
-------------------------------
Overview redirects to Dashboard. Alerts, Greplio Notifications, Trust & Activity,
Advanced Monitoring, Staff Schedules, Customer Data Sources, Review Sources,
Plan/Subscriptions/Payments/Orders, Setup Greplio, How Greplio Works, Explore the
demo, Users, Invitations, Growth & Issues, HQ Intelligence, Location Groups,
Monthly Review, Your Summary and HQ Reports left primary navigation but remain
routable. Dashboard gained a visible "View all attention items" link to the full
Alerts workspace; Notifications gained a Working hours link; Locations gained a
Location groups action.

REPORT SCHEDULING
-----------------
REPORT_SCHEDULE_SCHEMA_REQUIRED: YES. Customer-editable cadence/recipients and
external email recipients are NOT implemented in this wave; Reports surfaces the
existing automatic cadence and recipient rules. See
`docs/greplio-kiss-consolidation-phase2.md` for the recommended narrow follow-up.

SAFETY
------
DATABASE_SCHEMA_CHANGED: NO · MIGRATIONS: 0 · PAGE_RENDER_AI_CALLS: 0 ·
PAGE_RENDER_PROVIDER_CALLS: 0 · REAL_EXTERNAL_WRITES: 0.
Approval boundaries (reply publish, post publish, campaign send) unchanged.

================================================================
STEP24H.2 — COMPLETE ACTIVATION PARITY + SETUP RETIREMENT
================================================================

Phase 1 finalized. The three Step24H.1 blockers now have natural contextual
homes and Setup & Go-Live left primary navigation (route kept, page kept,
services kept).

NEW CONTEXTUAL HOMES (all reuse canonical services)
--------------------------------------------------
- **Import locations** — new resource page `/locations/import`
  (`Resources/Locations/Pages/ImportLocations`) reachable from the Locations
  header ("Import locations"). Reuses `GreplioBulkLocationImportService`
  preview + import, with the same CSV columns, capacity limits, tenant scoping
  and error reporting. Requires create-locations permission.
- **Business settings** — Locations header action (More actions) opening a modal
  that applies workspace defaults through `GreplioSetupProfileService::apply`
  (profile + default operations owner + explicit Autopilot confirmation).
  Customer-facing outcome language; no "apply setup profile" jargon.
- **Go live** — Locations header action calling the canonical
  `GreplioActivationService::activate`. Hidden once the tenant is
  live/activating, and hidden while any accessible location is hard-blocked by
  readiness. "Live with exceptions" semantics are preserved.
- **Notification defaults** — Settings → Notification Preferences gained a
  "Use recommended defaults" action calling
  `AlertNotificationPreferenceService::createDefaultInAppPreferences`.

NAVIGATION
----------
`SetupGoLive::$shouldRegisterNavigation = false`. Visible sidebar destinations:
40 → 39. The route stays routable for bookmarks and deep links.

DUPLICATE ONBOARDING
--------------------
Two Dashboard surfaces are intentionally distinct rather than duplicated:
- `GreplioGettingStartedWidget` (existing) = workspace configuration checklist
  ("Finish setup", business type, Brand Voice, QR, team).
- `GreplioActivationStatusWidget` (Step 24H.1) = activation of the first
  incomplete location ("Activate" + Connect Google / responsible person /
  Go live), and it disappears once every location is ready.
The activation card no longer uses "Finish setting up" language and shows
"Go live" as the primary CTA once all required steps pass.

LIFECYCLE DISTINCTION
---------------------
An already-live tenant that loses its Google connection reads as
"Needs setup → Connect Google" on the location, never as brand-new onboarding.
The onboarding checklist completes independently of operational issues.

SAFETY
------
DATABASE_SCHEMA_CHANGED: NO · MIGRATIONS: 0 · PAGE_RENDER_AI_CALLS: 0 ·
PAGE_RENDER_PROVIDER_CALLS: 0 · REAL_EXTERNAL_WRITES: 0.
