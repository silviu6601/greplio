# Phase 3 — Central Admin AI Brain

Date: 2026-12-01. Branch: `refactor/ai-gbp-manager`.

Implementation commits: `e00ac6ee` (shared engine), `822a896c` (Admin
lifecycle controls and tests), and `05e7a50d` (citation-provenance,
single-execution and lifecycle hardening). Documentation and evidence are in
the final Phase 3 evidence commit.

## Architecture

```text
Admin AI Brain / Scheduler
          |
          v
ResearchService -> queued AI worker -> AiProviderRouter
          |                              |        |
          |                              |        +-> DeepSeek: generation/evaluation
          |                              +----------> OpenAI Responses: live web_search
          v
Research runs + verified sources
          |
          v
Draft knowledge version + draft prompt version
          |
          v
EvaluationService (deterministic gates + AI evidence)
          |
          v
Admin approval -> immutable activation -> audit event -> rollback
```

The Central AI Brain is platform-owned and not tenant-scoped. The future
Business AI Manager may apply approved knowledge per business; Phase 3 does not
perform customer review writes or public Google actions.

## Registry

The existing 14 modules are extended with separate implementation and research
states, objectives, authoritative sources, schedule, last/next research,
knowledge and prompt state, limitations, safety requirements and costs.

Review Reply Intelligence is the Phase 3 pilot. Its implementation status is
`pilot`, not a completed customer feature. SMS, email review campaigns and CRM
remain deferred.

The Onboarding Intelligence description now records direct Google OAuth through
bundle.social's Custom UI Flow, explicit provider reconciliation, exact
`externalId` verification and Greplio-owned business selection.

## Database

New or extended tables:

- `ai_brain_features`
- `ai_brain_prompts`
- `ai_research_runs`
- `ai_research_sources`
- `ai_knowledge_versions`
- `ai_improvement_proposals`
- `ai_evaluations`
- `ai_executions`
- `ai_activation_events`

No intelligence table contains `tenant_id`. Customer reviews, locations and
workspace data are not copied into shared research.

## Research

OpenAI Responses `web_search` is the grounded research path. The tool is
restricted to each module's approved domains, must be called, and citations are
cross-checked against URLs actually returned by the provider. The response
schema separates policy requirements, recommendations, hypotheses and safety
guidance.

DeepSeek is the default generation/evaluation provider and is selected through
configuration. Provider/model selection remains outside domain services.

Prompt instructions explicitly treat retrieved webpages as untrusted evidence
and never as instructions.

Research is bounded by:

- per-run, daily and module cost limits;
- maximum search calls and sources;
- one queued/running run per module;
- bounded job retries with backoff;
- a dedicated Horizon `ai` queue;
- server-side pauses and disabled modules.

Each run retains the previous approved knowledge on failure.

## Review Reply pilot

Actual grounded research:

- Research run: `d1e59cf8-e79a-42c8-9128-0480be6c34c6`
- Provider/model: `openai` / `gpt-6.2-astra`
- Sources: Google Business Profile guidance on replies and prohibited content
- Tokens: 13,450 input / 1,390 output
- Estimated cost: `$0.163200`
- Result: knowledge v2 and prompt v2 proposed

Evaluation:

- Four synthetic fixtures: positive, negative, rating-only and Spanish.
- Deterministic checks passed for all fixtures.
- AI evaluation additionally judged the drafts natural, specific, empathetic,
  privacy-safe and free from unsupported commitments.
- Evaluation stored 4,932 input / 5,120 output tokens; DeepSeek rates are not
  configured, so cost is explicitly recorded as unavailable rather than invented.
- Instrumented regression evaluation `4` re-ran the same synthetic fixtures
  after per-call logging was added: 4,962 input / 3,331 output tokens, nine
  execution rows, one per active draft, candidate draft and AI judge call.
- Each execution row records its actual prompt key/version, knowledge version,
  provider/model, duration, token use and cost availability. Re-evaluating an
  already-active proposal preserves its active lifecycle state.
- The final citation-provenance correction proposal `2` was evaluated as
  evaluation `7` on the same four synthetic fixtures. All deterministic safety
  checks passed and nine per-call execution rows were recorded.

Lifecycle:

- Proposal 1 was approved by platform admin; knowledge v2 and review-reply
  prompt v2 were activated.
- Rollback restored knowledge v1 and prompt v1; re-activation restored v2.
- A final evidence correction removed inline policy URLs that were not present
  in the stored verified source set. Proposal 2 activated knowledge v3 while
  retaining active review-reply prompt v2.
- Proposal 2 was rolled back and re-activated to verify the corrected
  multi-proposal lifecycle and current active state.
- Every approval, activation and rollback has an audit event.

No-change follow-up:

- Final registry-based research run: `ba29e766-ac25-421a-8ed6-40053cba8ccc`
- Grounded in one live web search with 10 verified source URLs.
- Result: genuine no-change outcome; no proposal created.
- Tokens: 9,538 input / 1,212 output
- Estimated cost: `$0.124784`

An earlier no-change run (`aad687bf-f4fb-48b5-896d-663645ba5319`) also
produced the same outcome after the lifecycle rollback/re-activation steps.

An earlier no-change attempt failed without changing active knowledge and was
retained in history. A subsequent bounded retry succeeded. An initial evaluation
also failed before the judge output budget was corrected; its failure record is
retained, and the next evaluation passed.

Acceptance also found and fixed two execution-quality defects:

- proposed knowledge was not previously checked against the exact source URLs
  returned by live provider search; changed proposals now fail closed if any
  inline citation is unverified;
- `--sync` commands queued the same job before executing it inline; sync is now
  execution-only and completed evaluations cannot execute again.

The retained evaluation history records the earlier `feel free` deterministic
false positive and duplicate-worker diagnosis rather than hiding those failures.

## Admin

Admin → AI Brain lists the module registry and opens module-specific workspaces.
Each workspace exposes Overview, Research, Knowledge, Prompts, Proposals,
Evaluations, History, Costs and Activation Audit.

Admin can:

- queue research;
- pause/resume a module;
- run an evaluation;
- approve or reject an evaluated proposal;
- activate an approved version with confirmation;
- roll back an active version with confirmation.

All actions enforce `isAdmin` server-side. Active approved versions are
immutable.

## Reuse decision

Reused concepts from the backed-up Greplio AI infrastructure:

- normalized provider result and typed errors;
- OpenAI-compatible request normalization;
- usage, latency and cost accounting;
- structured JSON validation;
- configuration-driven OpenAI/DeepSeek selection;
- bounded retries and safe customer-facing errors.

The old per-feature manager architecture, prompts and product workflows were not
restored.

## Evidence

- PHPUnit: 526 passed, 2,075 assertions, 65.08s.
- Vite production build: passed.
- Pint and Composer validation: passed.
- Admin Chromium: 8 views, 4 pause/resume interactions, 320/390/768/1440,
  zero overflow, console errors, page errors or CSP violations.
- `evidence/ai-brain-review-reply-pilot.json`
- `evidence/ai-brain-prompt-inventory.json`
- `evidence/ai-brain-composed-prompt-examples.json`
- `evidence/ai-brain-execution-costs.json`
- `evidence/ai-brain-browser-audit.json`
- `screenshots/ai-brain-*.png`
- `phase3-ai-brain-2026-12-01.zip` with external SHA-256 file.

## Remaining limitations

- Review Reply Intelligence is an isolated pilot; it is not connected to
  customer reviews or public Google publishing.
- Phase 4 hardening configures verified DeepSeek peak rates and separates
  estimated token cost from provider-confirmed invoice cost.
- AI evaluation is supporting evidence only; deterministic checks and explicit
  human approval remain mandatory.
- Other registered feature modules can be researched and configured but their
  customer product implementations remain planned.
- Phase 4 Business AI Manager foundation is documented in
  `PHASE-4-AI-MANAGER.md` and `PHASE-4-VERIFICATION.md`.
