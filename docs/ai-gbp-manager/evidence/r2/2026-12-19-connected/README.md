# R2 connected AI Business Profile Manager — evidence

This folder contains the implementation and browser evidence for the first R2
connected-owner delivery: an anonymous free-audit connection is claimed into a
tenant location after signup, service decisions are remembered, and the first
safe service-list change is prepared in the authenticated Profile Growth Plan.

## Revisions

- R2 work started from: `ce107d17ca89ec5086277024b46abc409fca38d1`
- Final implementation revision is recorded in Git history after this
  evidence commit.

## What changed

- `free_audit_connections` now stores `tenant_id`, `location_id` and
  `claimed_business_name`.
- New `FreeAuditClaimService` creates or reuses the exact tenant location for
  the connected bundle.social team, grants manager access, re-binds the stored
  growth opportunities and records the claim in the session.
- The `Registered` listener now claims a completed free-audit connection for
  the newly registered user.
- The registration redirect now sends the owner to the claimed location's
  authenticated Profile Growth Plan when available.
- The shared testing budget double-counting defect from the fresh R1 review is
  fixed by excluding AI prospect-ledger rows already counted by BudgetGuard.

## Browser evidence

The browser screenshots use an authenticated local test user and a simulated
bundle.social connection for "Radiant Plumbing, Air Conditioning, & Electrical".
Publishing to Google is disabled. This is application-generated authenticated
UI evidence, not a live Google OAuth session.

- `01-authenticated-profile-page-1440.jpg` — authenticated Profile Growth Plan.
- `02-service-diff-ready-for-approval-1440.jpg` — exact service-list diff.
- `03-service-diff-manual-handoff-1440.jpg` — manual handoff wording with
  publishing disabled.
- `04-authenticated-profile-mobile-390.jpg` — mobile authenticated page.

## Test logs

- `test-logs/free-audit-claim.txt` — claim and connected workflow.
- `test-logs/r2-core.txt` — claim, connected audit, bridge and workspace
  regression selection.
