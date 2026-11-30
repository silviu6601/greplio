# REVIEW-INDEX — Phase 1

Branch: `refactor/ai-gbp-manager`. Date: 2026-11-30.

## Start here

- `PHASE-1-SUMMARY.md` — what changed, before/after measurements, removed and
  reused inventory, known limitations and risks.
- `PHASE-1-VERIFICATION.md` — environment, test, schedule, browser and security
  evidence with commands.
- `PHASE-0-SUMMARY.md` / `PHASE-0-AUDIT.md` — accepted Phase 0 findings.

## Specifications in force

- `ADMIN-AI-BRAIN.md` — mandatory central intelligence principle.
- `AI-BRAIN-FOUNDATION.md` — minimal Phase 1 registry that is now implemented.
- `LOCATION-ACCESS.md` — multi-location/multi-user access foundation.
- `UI-UX-PRINCIPLES.md` — KISS, mobile-first, SaaSykit/Filament-first rules.
- `TENANCY-NOTIFICATIONS-MOBILE.md` — tenancy, notifications and mobile spec.
- `TARGET-ARCHITECTURE.md` — target architecture and roadmap.

## Phase 1 evidence

- Tests: `PHASE-1-VERIFICATION.md` and `evidence/phase1-tests.txt`
  (415 passed, 960 assertions, 36.80s).
- Browser audit JSON: `evidence/phase1-browser-audit.json`.
- Screenshots (390 and 1440):
  - `screenshots/mobile-390-login.png`
  - `screenshots/mobile-390-register.png`
  - `screenshots/mobile-390-password-reset.png`
  - `screenshots/mobile-390-welcome.png`
  - `screenshots/mobile-390-admin.png`
  - `screenshots/mobile-390-ai-brain.png`
  - `screenshots/desktop-1440-login.png`
  - `screenshots/desktop-1440-register.png`
  - `screenshots/desktop-1440-password-reset.png`
  - `screenshots/desktop-1440-welcome.png`
  - `screenshots/desktop-1440-admin.png`
  - `screenshots/desktop-1440-ai-brain.png`
- Sanitized archive: `phase1-verification-2026-11-30.zip`.
- Archive checksum: `phase1-verification-2026-11-30.sha256` (external file).

## Supporting audit records

- `BACKUP-VERIFICATION.md` — encrypted Phase 0 backup and restore evidence.
- `SECURITY-AUDIT.md` — credential-exposure history and deferred remediation.
- `ENVIRONMENT-AUDIT.md` — sanitized environment inventory.
- `DATABASE-AUDIT.md` — legacy schema/row-count audit.
- `INTEGRATION-AUDIT.md` — provider integration classification.
- `AI-PROMPT-INVENTORY.md` — legacy prompt inventory (now removed).
- `UI-COMPONENT-INVENTORY.md` — reusable UI inventory.
- `KEEP-REMOVE-REFACTOR-DEFER.md` — Phase 0 classification.
- `CLEAN-RESTART-PLAN.md` — clean restart plan.
- `IMPLEMENTATION-ROADMAP.md` — phase roadmap.
- `DECISIONS.md` — accepted decisions.
- `RISKS-AND-BLOCKERS.md` — open risks.
- `integrations/README.md` — provider integration notes.

## Git references

- Phase 1 clean restart: `46584fe3`.
- Phase 1 foundation completion (location access, AI Brain, cleanup):
  `fa33c444`.
- Phase 1 verification evidence/archive: `a73ab8de`.
- Final HEAD: the commit that contains this index (see the task handoff).
- `backup/pre-ai-manager-local-evolution-2026-11-30` — preserved legacy
  implementation.
- `backup/pre-ai-manager-2026-11-29`, `backup/pre-ai-manager-main-2026-11-29`,
  `backup/pre-ai-manager-latest-2026-11-29` — pre-existing GitHub snapshots.

## Notes

- Obsolete Greplio product/operations documents were removed from the active
  tree; they remain in Git history and the encrypted backup.
- Never archive `.env` files, database dumps, credentials or customer data.
