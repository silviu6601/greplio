# Admin AI Brain foundation

Date: 2026-11-30. Phase 1. Status: minimal foundation only.

The full AI Brain (research pipeline, evaluations, activation/rollback) is
**not** implemented. Phase 1 establishes the registry gate required before any
production AI-powered business feature is added.

## What exists

- `ai_brain_features` — one row per intelligence module (14 seeded modules:
  review replies, profile optimisation, local search, competitors, content,
  visuals, review growth, reputation, policy guard, reporting, onboarding,
  communication & engagement, UI/UX & accessibility, plus deferred
  messaging/integrations).
- `ai_brain_prompts` — versioned application-owned prompt registry
  (`feature_id`, `key`, `version`, `title`, `body`, `is_active`). It is empty
  because Phase 1 ships no AI prompts.
- Admin → AI Brain (`/admin/ai-brain`, super-admin only) lists modules, status,
  prompt counts and the current "no prompts" state.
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

`tests/Feature/AiBrainTest.php` covers the admin view, non-admin denial and
seeder idempotency. The Phase 0 specification remains in
`docs/ai-gbp-manager/ADMIN-AI-BRAIN.md`.
