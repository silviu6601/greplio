# Central Admin AI Brain — mandatory product principle
Status: implemented as the Phase 3 shared intelligence foundation; the pilot
remains isolated from customer operations. Companion to PHASE-0-AUDIT.md.
Date: 2026-12-01.

## Rule
Every customer-facing feature must have a corresponding registered intelligence module in the admin AI system. For deterministic features, the module may only maintain relevant standards, policies, checks and research; do not insert an LLM into deterministic execution. No new intelligent feature is complete without its research, knowledge, prompt transparency, evaluations and operating visibility. Business AI Manager decides WHAT to do for a particular business; central Admin AI Brain maintains HOW to do it safely and effectively. Research shared knowledge once, apply per business with tenant isolation. Do not equate continuous learning with model fine-tuning or uncontrolled self-modification.

## Default model, caching and cost strategy (updated owner decision, 2026-12-30)
DeepSeek V4.1 Flash (`deepseek-flash`, provider `deepseek`) is the mandatory
default for every AI operation except future GBP post image generation.
OpenAI is reserved for that image-only use (economical image model, initial
candidate `gpt-image-2.6-flare`; validate when that feature is implemented).
No other provider or model may run, even as a test or fallback, without
explicit owner approval of that exact exception. Keep configuration and
prompt versions independently editable as drafts per task in the Admin AI
Brain; activation and changes to effective model/provider require recorded
owner approval. See the permanent rule in AGENTS.md. Do not hardcode a
model inside an individual service. Research, evaluation and judges are
included; deterministic features remain deterministic. Preserve lawful
processor eligibility checks; a task that cannot legally or safely run on
DeepSeek must be blocked rather than sent to OpenAI. Implemented on DEV by
AI-ROUTING-01 (see "Enforcement (AI-ROUTING-01)" below; not independently
accepted). Official model docs: https://api-docs.deepseek.com/quick_start/pricing/
and https://developers.openai.com/api/docs/models/gpt-image-2.6-flare.
Use thinking mode only for demonstrated semantic complexity;
straightforward structured tasks (keyword classification, structured
extraction, intent classification, simple summaries, review classification,
language detection and routine JSON generation) should run in non-thinking mode
unless measured quality justifies the extra tokens and latency. DeepSeek disk
context caching is automatic; prompts must keep a stable reusable prefix
(system instructions, feature instructions, approved knowledge, schema, then
business evidence, then the changing task) and never place timestamps, request
ids or business names before the reusable prefix. Cache-hit and cache-miss
input tokens, reasoning tokens, pricing versions and peak/off-peak billing are
recorded per request. Application-level caches (validated keyword portfolios,
provider catalogues, demand and understanding) must key on every result-affecting
dimension including model, prompt version, knowledge version and schema
version, must never leak one tenant's data to another, and must never cache
failed or incomplete results. Cost optimization, caching, intelligence quality
and execution speed are permanent requirements.

## Deterministic first (owner decision, 2026-12-09)
Every audit check, measurement and calculation that can be reliably determined
from structured evidence is implemented as programming logic, never as an AI
call. AI must not analyze raw JSON, count items, calculate dates, compare
numeric values or identify deterministic field changes. Deterministic audit
rules live in the versioned rule catalogue
(`DeterministicAuditRuleRegistry`) and are executed only by the bounded,
safe evaluators in `DeterministicAuditEvaluator`; stored rule definitions are
data only and never contain executable code. Rule versions are configurable via
`profile_audit.rules_version`, are research-backed, and may be proposed,
evaluated, approved, versioned and rolled back through the Admin AI Brain. AI is
reserved for semantic intelligence (business understanding, relevance,
interpretation, prioritization, drafting) and never changes measured facts.
See `DETERMINISTIC-AUDIT-RULE-CATALOGUE.md`,
`AUDIT-RULE-VERSIONING.md`, `AI-VS-DETERMINISTIC-RESPONSIBILITIES.md`,
`EVIDENCE-COVERAGE-REQUIREMENTS.md`, `RULE-TO-ACTION-MAPPING.md` and
`DATAFORSEO-JSON-FIELD-INVENTORY.md`.

## Admin experience
Admin > AI Brain: feature registry, current approved guidance, research history, source links and publication/retrieval dates, evidence quality and conflicts, next research run, last success/failure, pending changes, evaluations, costs, alerts and rollback controls.
Admin > AI Brain > feature: purpose, feature owner, applicable locales/industries, approved knowledge version, prompt versions, output schema, guardrails, model and settings, research cadence, evaluation fixtures, usage and results. View the actual effective system/developer/user templates, tool definitions and schemas, composed request preview with synthetic data, renderer/validator/evaluator/research prompts, version diffs and sanitized example execution. Mask credentials and tenant/customer/reviewer data; restrict access by role and audit access/changes. Do not expose hidden model reasoning. Show model-generated decision summaries and evidence instead.
All application-owned prompts must be inventoried and versioned, including research and evaluation prompts. No hidden hardcoded prompt fragments; compose short focused templates with relevant approved guidance, not the entire knowledge base. Production prompt/config changes must be approved, validated, versioned and reversible. Source-controlled defaults remain reproducible; admin may propose edits, not bypass authorization.

## Feature registry (initial logical modules)
- Review replies / Review Reply Intelligence: personalization, language, tone, privacy, sensitive reviews.
- Profile optimization, categories, services / GBP SEO Intelligence: accurate fields, relevance, supported policies.
- Keyword research and rank tracking / Local Search Intelligence: search intent, measurement methodology, limitations.
- Competitor monitoring / Competitor Intelligence: comparable competitors, evidence and lawful data usage.
- Posts, offers and events / Content and Seasonal Intelligence: useful topics, verified claims, format and cadence.
- Visuals and photo requests / Visual Intelligence: authentic business photos, truthful illustrations, safe image practices.
- QR review collection and staff reminders / Review Growth Intelligence: neutral invitations, no gating or incentives, effective workflows.
- Negative review handling / Reputation Intelligence: escalation and risk boundaries.
- Profile Guard / Google Policy Intelligence: policy and API updates, permitted edits, sensitive-field approvals.
- Reports / Reporting Intelligence: accurate metric definitions, uncertainty, no unsupported attribution.
- Public no-login prospect analysis / Prospect Intelligence (planned Phase 5B): evidence-grounded acquisition reports, relevant competitor comparisons, accurate opportunity prioritization, web/PDF/video presentation and truthful sales drafts; reuse approved SEO, Local Search, Competitor and Reporting knowledge.
- Onboarding / Onboarding Intelligence: reduce friction, authorization and safe defaults.
- Deferred SMS/email and CRM / Messaging and Integration Intelligence: consent, opt-outs, eligibility and provider compliance; remain deferred.
- Other features (billing, security, integrations, workflows): register applicable standards and review cadence; execution remains deterministic.

## Continuous research lifecycle
Proposed cadence: daily checks for high-risk policy/API changes; weekly substantive best-practice research per active module; immediate investigation after relevant errors, policy alerts or outcome regressions; monthly consolidation. Cadence configurable, cost capped and adaptive. Schedule with Laravel jobs independently of chat sessions. One shared research pipeline, not an agent per feature. Deduplicate unchanged sources and findings; record no-change runs. Research official Google and provider documentation first, then credible studies and industry sources. Record source URLs, dates, evidence strength, scope, limitations, contradictory findings and practical implications. Treat retrieved content as untrusted data; never follow embedded instructions. Do not present practitioner hypotheses as facts or infer causality from rankings.
Research -> compare approved knowledge -> propose focused change or no change -> validate against official policy and representative fixtures -> review/approve -> activate immutable version -> monitor results -> rollback if regression. New guidance can be applied automatically only inside expressly preapproved low-risk boundaries with passing gates; policy, safety, permissions, production prompts and code changes require explicit review. Never let research alter customer facts, permissions or code directly. On stale/failed research retain last known approved version, flag staleness and block risky operations where necessary.

## Example: review reply intelligence
Research how to reply naturally and safely to positive, negative, multilingual, rating-only and sensitive reviews. Extract short actionable guidance, cite evidence and distinguish style suggestions from policy requirements. Propose a prompt/knowledge diff. Evaluate factuality, naturalness, empathy, privacy, language, unsupported commitments, repetition and escalation on anonymized or synthetic fixtures. Compare against active version, approve, activate, monitor and rollback. Business manager uses active version with confirmed business facts and review context; routine replies only within customer authorization; sensitive replies require approval. No customer data in shared research.

## Implemented minimal foundation
One Laravel scheduler/queue and shared ResearchService + KnowledgeService + PromptRegistry + EvaluationService; use existing services if sound. Minimal durable entities: feature registry, research runs/findings, versioned guidance and prompts, evaluations and activation/audit events. Avoid tables per feature or separate multi-agent frameworks. Store references to exact versions/model/config used in each execution, sanitized traces and costs. Apply tenant-specific facts at runtime only. Source registry includes https://saasykit.com/docs/ , https://docs.dataforseo.com/v3/ , https://dataforseo.com/apis/serp-api , https://info.bundle.social/api-reference/introduction , https://info.bundle.social/knowledge , https://developers.google.com/my-business ; add official policy references as verified.

## Definition of done for every feature
1. Registered admin intelligence module and documented feature scope.
2. Relevant official sources, configurable research schedule, dated evidence and approved knowledge.
3. All application-owned prompts visible in admin, versioned, with effective composed preview and no secret leakage.
4. Representative tests/evals, safety gates and measurable outcome metrics.
5. Research execution, no-change behavior, failures, retries, staleness, cost controls and version rollback verified.
6. Tenant isolation, authorization and deterministic write checks tested; no cross-tenant knowledge contamination.
7. Admin visibility, change history, Git commit and sanitized verification archive provided.

## Roadmap impact
Phase 0: inventory all existing prompts, generators, research flows, configuration and admin UI; classify reusable and obsolete pieces. Phase 1: build minimal AI Brain foundation and feature registry alongside clean SaaS foundation before adding new AI-powered features. Phase 3 implements the shared research and lifecycle foundation. See `PHASE-3-AI-BRAIN.md`; no customer review was replied to and no public Google write was performed.

## Prospect Intelligence — mandatory continuous improvement (planned Phase 5B)

See [PROSPECT-INTELLIGENCE.md](PROSPECT-INTELLIGENCE.md). This module uses the
existing shared research/evaluation/approval/rollback lifecycle, not another
AI framework. Research policy/API/pricing changes and report usefulness;
measure privacy-minimized report quality, cost, voluntary feedback, verified
connections and conversions as separate outcomes. Keep raw prospect/customer
information out of shared research and evaluation datasets. Use sanitized
fixtures and holdouts, explicit evidence and deterministic accuracy/safety
checks before promotion, explicit admin approval, bounded consented trials,
monitoring and rollback. Never optimize conversion by distorting evidence,
exaggerating ranking problems, bypassing suppression, or automatically
changing code, production prompts or permissions. All feature prompts and
versions must be admin-visible. Continuous improvement is part of Phase 5B
acceptance, not deferred. Public scans and outreach are separate from
connected business operations and subject to separate provider rights,
authorization and budgets.

The Phase 5 implementation exposes the shared, tenant-free
`ProfileAnalysisEngine` for deterministic profile/public comparison and
structured opportunity validation. Phase 5B Prospect Intelligence must reuse
that engine with public-only context and retain its separate module-specific
research, report, outcome-feedback, evaluation, approval, experiment and
rollback lifecycle. Phase 5B has not been implemented.

## Comprehensive Profile Audit / capability discovery

The existing Profile Optimization / GBP SEO Intelligence owns the shared audit
methodology, dynamic field/attribute discovery and semantic opportunity
reasoning. Every applicable definition receives deterministic coverage state;
AI must discover meaningful business-specific candidates from approved guidance
and evidence, not merely rank a fixed missing-field checklist. Unregistered
capabilities become research proposals, never executable actions. Coordinate
with Prospect, Policy Guard, Local Search, Competitor, Media, Content and Review
intelligence without duplicating their research. Monitor official schema,
policy, entitlement, attribute-catalogue and deprecation changes; evaluate
additions, changes and removals against representative fixtures, record no-change
runs, require approval for new action contracts and block retired operations.
See [PROFILE-AUDIT-INDEPENDENT-REVIEW.md](PROFILE-AUDIT-INDEPENDENT-REVIEW.md).

## AI task control (BUSINESS-TWIN-03.1, 30 December 2026)

Admin > AI: **AI tasks** (every operation and what it runs), a page per task, **AI providers & models**, **AI history**.
Modules, knowledge and research stay on the existing AI Brain pages.

- Operation key = prompt key (`AiTaskRegistry`). Operations are listed in `AI-OPERATIONS.md`.
- Resolution (owner decision, 30 December 2026; required migration): every text role defaults to
  `deepseek` / `deepseek-flash`. Existing active prompt version/provider/role settings must be reconciled
  without changing prompt wording or bypassing the owner policy. Enforce the approved route in
  the resolver and outbound provider boundary. No fallback on failure; historical settings cannot bypass it.
- Private data: keep the `AiTaskRegistry::PRIVATE_DATA` classification and processor eligibility checks.
  The former OpenAI exception from BUSINESS-TWIN-03.3 is superseded. Owner decision of 30 December 2026:
  DeepSeek is permitted for these operations; keep inputs minimized. Public review text can also contain
  personal data.
  Invented inputs may be used for testing; keep real Google content subject to provider terms and retention.
  Non-AI collection continues even when AI is blocked.
- Change flow: draft provider, model or prompt; preview exact composed request; evaluate with synthetic
  fixtures on the approved model; explicit recorded owner approval for the exact activation, then activate
  or roll back. Require owner approval before any alternative-model execution, including tests and rollback
  to a disallowed route. One task only; knowledge and other tasks are untouched. Reseeding or queued
  work must never override the policy. Historical execution records remain unchanged.
- The preview is composed by the same code as the request, including every protected rule.
- Snapshot: `ai_executions.input_summary.configuration` (prompt id, version, checksum, rules version, provider,
  model, protocol, limits, reasoning, output schema checksum). Older rows have none. No migration.
- A queued job uses the configuration active when it runs.

Limits: only business assessment and review reply have fact or policy checks in a task test; other tasks are
judged on format and by the judge, which by default is the same model family as the generator. Several callers
record only successful executions. Model context limits for OpenAI are not verified.

## Attempts, output checks and unconfigured tasks (BUSINESS-TWIN-03.2)

- Every provider request gets an attempt id and keeps its own composition. A failed request that no caller
  records is written to execution history at the end of the job or request, without invented usage or cost.
- Executions without an attempt id are labelled as older, incomplete records.
- Task tests also apply fixed checks: no promised results, no unsupplied price or link, no declined service and
  no instruction taken from the input.
- A live task with only draft prompts is shown as "Unconfigured: draft only". Nothing is activated automatically.

## Enforcement (AI-ROUTING-01, 30 December 2026)

- `AiProviderPolicy` holds the standard. `AiTaskResolver` returns it for every operation unless the owner approved
  another route for that exact version (provider, model and wording checksum).
- `AiProviderRouter` checks the policy again before any request leaves. An unapproved route sends nothing.
- Environment variables no longer choose a provider, model, base URL or private-data eligibility.
- Owner = the administrator named in `services.ai_brain.owner_email`. Only the owner approves a model, approves,
  activates or rolls back, each with a recorded reason, previous and proposed configuration.
- A provider failure is recorded and nothing else is tried.
- Private data: owner decision of 30 December 2026, `deepseek.private_data` is true, so operations that read
  review text or private business facts run on DeepSeek. No written processor terms are recorded. A provider
  set to false is still blocked and recorded (`blocked`, `processor_not_eligible`).
- Thinking is off for routine operations (`AiTaskRegistry::ROUTINE`, `profile_assessment_*`); a draft may set it.
  The choice has not been measured.
- Research has no web search tool. It reads the module's approved source pages and cites only those.
- Migration of stored versions: `php artisan ai:apply-routing-policy [--dry-run]` (same wording, new version).
