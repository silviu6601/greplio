# Admin AI Brain foundation

Date: 2026-12-01. Phase 1 foundation extended by Phase 3.

The shared research, evidence, versioning, evaluation, activation and rollback
pipeline is implemented in Phase 3. Review Reply Intelligence is the isolated
pilot. See `PHASE-3-AI-BRAIN.md`.

## What exists

- `ai_brain_features` — one row per intelligence module (14 seeded modules:
  review replies, profile optimisation, local search, competitors, content,
  visuals, review growth, reputation, policy guard, reporting, onboarding,
  communication & engagement, UI/UX & accessibility, plus deferred
  messaging/integrations).
- `ai_brain_prompts` — versioned application-owned prompt registry with
  templates, variables, model settings and output schemas.
- Admin → AI Brain (`/admin/ai-brain`, platform-admin only) lists modules,
  implementation/research status, schedules and current prompt counts, with a
  module workspace for research, knowledge, prompts, evaluations, proposals,
  costs and activation history.
- Communication & Engagement Intelligence covers first-person manager voice,
  personalisation, engagement, notification fatigue, clarity, brand consistency,
  localisation and usability, referencing the canonical
  `COMMUNICATION-PRINCIPLES.md`.
- UI/UX & Accessibility Intelligence maintains the shared SaaSykit/Filament
  design system, responsive layouts, WCAG 2.2 AA checks, keyboard/focus,
  contrast, component consistency and evidence-backed usability, referencing
  `UI-UX-PRINCIPLES.md` and `DESIGN-SYSTEM.md`.

## Rule for the next phases

No production AI-powered customer feature ships until:

1. its module exists in the registry;
2. every application-owned prompt is stored/versioned and visible in Admin;
3. safety gates, evaluations and tenant isolation are tested;
4. research, failure, cost and rollback behaviour is observable.

Deterministic features may register standards and checks without inserting an
LLM into execution. Customer data never enters shared research.

## Verification

`tests/Feature/AiBrainTest.php`, `AiBrainResearchLifecycleTest` and
`AiProviderRouterTest` cover authorization, registry idempotency, research,
evidence validation, budgets, evaluation, immutable versions, approval,
activation, rollback and per-call execution metadata. The live pilot is
recorded in
`evidence/ai-brain-review-reply-pilot.json`.
