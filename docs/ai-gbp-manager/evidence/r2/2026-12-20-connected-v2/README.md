# Greplio R2 connected-owner follow-up evidence

Date: 20 December 2026

Implementation revision: `a7211a9c03bd32a2a70b60770b25172d06b6ad52`

This folder contains actual application-generated, sanitized evidence for the
R2 connected-owner follow-up. Live Google OAuth and a real DEV HTTPS
deployment were not available in this environment. The connected location is
a clearly labelled simulated managed profile; the application rendering,
browser interactions and persisted database state are real.

## What changed

- Claimed free-audit connections now survive the temporary OAuth window while
  abandoned unclaimed teams are still disconnected.
- Claiming validates the authenticated user, workspace, team, channel, report
  identity and prior claim ownership under an exclusive lock.
- Team-scoped owner decisions are adopted onto the claimed location.
- Public standalone and inline connected conversions both continue into an
  authenticated path.
- A valid authorization whose profile read fails stays in the connecting
  state instead of being presented as current.
- Opportunity, question and content eligibility share the confirmed/declined
  lifecycle, and measurement-only opportunities are no longer prepared as
  service changes.
- Approval succeeds on an unchanged diff, rejects a stale diff, preserves
  existing services and renders a manual handoff while external publishing is
  disabled.

## Status

- Targeted R2 tests: see `test-logs/r2-targeted.txt`.
- Full regression suite: see `test-logs/full-suite.txt`; the only failure is
  the pre-existing unrelated `MetricServiceTest` ARPU assertion recorded in
  `BASELINE-TESTS.md`.
- No live Google writes, review replies, messages or charges were performed.
- Independent R2 acceptance, live OAuth, DEV HTTPS and an observed owner
  session remain open.
