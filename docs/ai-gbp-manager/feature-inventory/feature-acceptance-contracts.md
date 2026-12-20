# Greplio feature acceptance contracts

Companion to `feature-registry.json`. Every customer-facing feature must have at least one falsifiable Given/When/Then acceptance criterion before implementation. Vague wording is not an acceptance criterion.

## G1 · Free Growth Audit

**G1-01 Business selection**

Given a logged-out owner, when they search for a business with multiple branches, then the app resolves the exact branch and persists its identity for the whole report.

Negative: when the name is ambiguous or unknown, the app asks for confirmation instead of silently picking a listing.

**G1-03 Keyword and demand**

Given a plumbing business, when the audit measures keywords, then every keyword carries a measured demand value from a dated provider observation and a commercial-intent label.

Negative: when a keyword's intent differs from the service, the demand is never borrowed across intents.

**G1-04 Ranking grid**

Given a full audit, when a 10x10 grid completes, then the report shows 100 point-query pairs with successful points, failures, depth, date and rank coverage.

Negative: when a point request fails, it is recorded as failed and is distinct from a not-found listing.

**G1-06 Profile findings**

Given a profile observation, when a field is not observable, then the report shows unknown rather than inventing a value.

Negative: when a field is empty on Google, the report shows confirmed empty rather than missing evidence.

**G1-10 Growth plan**

Given a completed audit with a measurable service gap, when the report renders, then the top action references the same ID, reason, evidence and next step in summary, plan and prepared-work sections.

Negative: when no high-confidence action exists, no filler task is created.

**G1-13 Report and conversion**

Given a finished audit, when the owner opens the report token, then HTML and PDF agree and the connect CTA lands on registration.

Negative: when the token is expired or wrong, the report is not served.

## G2 · Connected owner

**G2-01 Claim**

Given a completed anonymous audit, when the owner registers, then the audit is bound to a tenant location exactly once and appears in the dashboard.

Negative: when a different user registers, they cannot read the original tenant's audit.

**G2-04 Owner service decision**

Given a real business with a commercially relevant unconfirmed service opportunity, when the owner confirms the service, then the exact decision is preserved for the correct location, the same confirmation is not requested again, and the decision survives reload.

Negative: when the owner declines or defers, the app never publishes anything and never asks again in the same cycle.

**G2-05 Approval and diff**

Given an approved prepared service change, when the owner approves the exact proposed value, then approval is bound to that payload, publishing stays disabled and the approved diff is shown after reload.

Negative: when the source evidence is stale or the payload changes, approval is invalidated.

**G2-07 Access**

Given a location manager, when they assign a viewer, then the viewer can read but cannot change the location.

Negative: when a viewer attempts a change, the app denies it and records no mutation.

## G3 · Execution and measurement

**G3-01 Simulated execution**

Given a simulated connected location, when a change is applied in simulation, then the app records it as simulated and never writes to Google.

Negative: when Google is unavailable, the app keeps publishing disabled rather than claiming success.

**G3-03 Comparison**

Given two ranking scans with the same fingerprint and configuration, when the comparator runs, then it returns changed/improved/declined cells from an exact one-to-one cell pairing.

Negative: when fingerprints differ or cells are missing, the comparator refuses to compare them.

## G4 · Weekly management

**G4-04 Review sync**

Given a connected location, when reviews synchronize, then the review center shows imported reviews and counts with official Google rating/count as the source.

Negative: when sync is disabled or unconnected, the center shows an honest empty state and does not fabricate reviews.

**G4-07 Review growth**

Given a connected location with a verified review destination, when the owner opens review growth, then each material renders with the same neutral invitation and scans are tracked separately from Google reviews.

Negative: when no verified destination exists, the page says so instead of showing a broken link.

**G4-08 Profile Guard**

Given a material profile change, when Profile Guard runs, then the owner sees one short list with the most valuable next action.

Negative: when a read fails, the guard reports the failure and does not emit a false change.

**G4-09 Weekly summary**

Given a week of activity, when the owner runs the summary, then verified, submitted, simulated and manual work are distinguished and an empty week is honest.

Negative: when a provider read fails, the summary does not claim all-clear.

## G5 · Recurring and monthly

**G5-01 Orchestration**

Given an entitled location, when the scheduler runs, then each due operation executes with stable identity, timestamps, result/failure and retry eligibility.

Negative: when an operation fails, it is retried and never silently reported as completed.

**G5-03/04 Monthly report**

Given a completed month, when the monthly report renders, then immutable lifecycle events are counted by their own timestamps and the executive totals reconcile with the detailed rows.

Negative: when no data exists, the report says so instead of showing misleading averages.

**G5-05 Entitlement**

Given an active subscription with a purchased quantity, when recurring work runs, then exactly the explicitly assigned locations are processed.

Negative: when a location is disconnected or quantity is zero, no unrelated location silently receives work.
