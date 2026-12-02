# Phase 6 — AI Profile Guard

Date: 2026-12-03. Profile Guard is a read-only monitoring and review feature.
It does not publish, edit, revert, or schedule Google Business Profile changes.

## Purpose

Profile Guard watches the authorized Google Business Profile for:

- policy-sensitive description length or link-like text;
- malformed primary phone or website values;
- provider capabilities that could not be verified;
- profile values changed since the previous snapshot.

Findings are review prompts, not automatic proof of a policy violation.
Provider failures remain separate from observed profile facts.

## Architecture

```text
Connected location
    -> authorized profile read
    -> previous/current snapshot comparison
    -> deterministic guard rules
    -> versioned Profile Guard knowledge/evidence
    -> customer/administrator read-only review
```

The feature uses the existing Business AI Manager state, profile snapshot,
retention, queue, scheduler, provider-cost and AI Brain infrastructure. It does
not execute the Profile Optimization write path.

## Scheduling and safety

- Initial guard request follows the initial Business AI Manager assessment.
- `profile-guard:dispatch-scans` queues due locations every 15 minutes.
- Jobs are unique; service locks prevent overlapping scans.
- Disconnected or paused locations are skipped and rechecked before save.
- Bounded retries are not used for ambiguous outcomes.
- No external Google modification is exposed by the customer or admin UI.
- Provider-derived scan detail is redacted under the shared 30-day retention
  policy; disconnected locations are redacted immediately.

## AI Brain module

The existing `policy_guard` feature is now represented in Admin AI Brain as
**Profile Guard / Google Policy Intelligence**. It owns:

- daily/weekly configurable research through the shared research scheduler;
- versioned Google policy and identity-safety knowledge;
- `profile_guard_assessment` generation prompt;
- `profile_guard_evaluation` prompt;
- `profile_guard_customer_summary` prompt;
- deterministic evaluation fixtures;
- explicit approval, activation and rollback through the existing lifecycle.

Research cannot modify code, facts, permissions, public profile values or
production behavior.

## Customer experience

The location management menu links to a focused Profile Guard page. It shows:

- current risk level;
- concise first-person summary;
- exact evidence for each finding;
- the next human review step;
- when the next check is scheduled.

All screens use existing Filament/native design patterns and were verified at
320, 390, 768 and 1440 px.

## Scope boundary

Phase 6 stops before Phase 7 competitor/rank expansion and before any
unapproved public Google modification. Future action execution must reuse
Phase 5 exact approval, stale-value, locking and read-back controls.
