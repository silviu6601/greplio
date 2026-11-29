# Implementation Roadmap

Date: 2026-11-30. Proposed; gated on Phase 0 acceptance.

## Phase 0 (this phase)

Backup, restore verification, security investigation, codebase/database/env/
integration/AI/UI inventory, baseline tests, KEEP/REMOVE/REFACTOR/DEFER
classification, clean-restart plan, docs, sanitized archive.

## Phase 1 — Clean foundation + first value

1. Clean SaaSykit foundation (auth, registration, tenancy, permissions, billing).
2. Location + assignment + invitation foundation.
3. Shared notification/action skeleton (email-first, secure action links).
4. Minimal responsive customer shell and admin shell.
5. Onboarding: Welcome -> Onboarding -> Add location -> identify/confirm GBP ->
   connect GBP -> initial AI business discovery -> initial business assessment.
6. Preserved test user re-onboarded in isolated dev environment.

## Phase 2 — Admin AI Brain foundation

Feature registry, shared research/knowledge/prompt/evaluation services, scheduling,
versioning, rollback, cost/performance monitoring. No new AI features before this
foundation exists.

## Phase 3+ — Feature slices (each with its intelligence module)

- Review replies (Review Reply Intelligence).
- GBP profile optimization / SEO (GBP SEO Intelligence + Local Search Intelligence).
- Content / posts (Content and Seasonal Intelligence).
- Review collection (Review Growth Intelligence).
- Reports (Reporting Intelligence).
- Profile Guard (Google Policy Intelligence).
- Competitor monitoring (Competitor Intelligence).
- Visuals / photo requests (Visual Intelligence).

## Final — deferred messaging/integrations

Customer review-request SMS/email, CRM, POS, booking — only after core is proven.

## Per-feature definition of done

Registered intelligence module; official sources and cadence; versioned
admin-visible prompts; evaluations and safety gates; tenant isolation; deterministic
write checks; admin visibility; commit + sanitized archive.
