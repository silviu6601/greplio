# Greplio — Proposed Implementation Roadmap (for independent review)

This is a proposal only. No steps are started in this investigation. ChatGPT and
the project owner will confirm the final order.

## Step 1 — Close the intelligence gap (P1)

- Objective: keyword discovery and prepared work must produce real, grounded AI
  output with a verified deterministic fallback; backfill readiness scores.
- Reuse: `SearchIntelligenceService`, `PreparedWorkService`,
  `ProfileReadinessScore`, Admin AI Brain prompts.
- Missing: root-cause of empty AI responses; semantic (not just structural)
  evaluation in the public path; readiness backfill.
- Acceptance: a completed public audit records a non-fallback
  `search_intelligence` and semantically evaluated `prepared_work`; all
  completed reports have a readiness score.
- Tests: unit + feature for AI success/fallback and backfill.
- Evidence: before/after `search_intelligence`/`prepared_work` metadata; costs.
- Provider costs: bounded AI call per report (existing limits).
- Exclusions: no new SEO engine; no public writes.

## Step 2 — Complete the conversion path (P1)

- Objective: configure the $99/month plan/product/price and Stripe test checkout;
  exercise authenticated activation end-to-end.
- Reuse: SaaSykit plans/checkout, `plan.start`, `FreeAuditConnectionService`.
- Missing: plan/product/price rows; Stripe test keys; checkout verification.
- Acceptance: a test user can Activate -> register -> Stripe test checkout ->
  subscription created.
- Tests: feature test for checkout with mocked Stripe; manual sandbox smoke.
- External dependency: Stripe test keys.
- Exclusions: no real charges.

## Step 3 — Paige parity on audit inputs (P1)

- Objective: expose customer-editable keywords and geographic audit area.
- Reuse: `SearchIntelligenceService`, `GeographicRankingScanService`.
- Missing: editable keyword UI, radius/area adjustment UI, persistence.
- Acceptance: visitor can edit keywords and adjust area before generation.
- Tests: Livewire/feature tests for edit -> persist -> regenerate.
- Exclusions: no new provider calls beyond bounded existing budgets.

## Step 4 — Exercise the paid manager with a connected location (P2)

- Objective: onboard a real test location and walk the profile-optimization
  approval flow read-only, confirming approval UX and execution gating.
- Reuse: onboarding, `ProfileOptimizationService`, `ProfileChangeExecutionService`.
- Missing: a live connected test location in DEV.
- Acceptance: connected location -> audit -> owner approval -> prepared change
  gated without actual publish.
- External dependency: owner Google authorization (last, and only when approved).
- Exclusions: no actual Google profile modification.

## Step 5 — Cleanup and consolidation (P2)

- Objective: remove obsolete `.env` keys and consolidate duplicate constants.
- Reuse: none; pure cleanup.
- Acceptance: `GREPLIO_*` keys referencing removed subsystems are pruned; one
  canonical constant per domain.
- Tests: config load + regression.

## Step 6 — Independent visual acceptance (P3)

- Objective: ChatGPT/owner review of full-resolution screenshots for the whole
  journey and acceptance sign-off.
- Exclusions: no Codex visual claim.

## Explicitly deferred (per product rules)

- Facebook and other social platforms.
- SMS/email/CRM review-request integrations until core is proven.
- AI visibility observations (Google-first scope).
