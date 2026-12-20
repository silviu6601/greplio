# Customer-facing screen inventory

Observed by authenticating through the real login and navigating the normal application menus. Two environments were inspected: shared DEV (`https://dev.greplio.com`, QA account, location NeoQRcode) and the local QA app (simulated Radiant Plumbing location).

## Status key

`IMPLEMENTED`, `PARTIALLY IMPLEMENTED`, `NOT IMPLEMENTED`, `EXTERNALLY BLOCKED`, `NOT IN CURRENT NAVIGATION`.

| Owner-requested section | Actual state | Where it lives today |
| --- | --- | --- |
| Dashboard | IMPLEMENTED | `/dashboard/{tenant}/dashboard` |
| Business locations | IMPLEMENTED | Dashboard "Your locations" cards |
| Location management | IMPLEMENTED | "Manage location" menu |
| Business profile / Profile Growth Plan | IMPLEMENTED | `/locations/{location}/profile` |
| Keyword research | PARTIALLY IMPLEMENTED | Inside the free-audit report, not a standalone dashboard page |
| Ranking intelligence | PARTIALLY IMPLEMENTED | Audit report heatmap; no dedicated comparison page |
| Competitor intelligence | PARTIALLY IMPLEMENTED | Audit report section; no standalone dashboard page |
| Growth opportunities | IMPLEMENTED | Audit report + Profile Growth Plan |
| Review Center | IMPLEMENTED | `/locations/{location}/reviews` |
| Review Growth | IMPLEMENTED | `/locations/{location}/review-growth` |
| Content Manager | IMPLEMENTED | `/locations/{location}/content` |
| Photo Manager | PARTIALLY IMPLEMENTED | Photo requests inside Content Manager; no standalone Photo Manager page |
| Profile Guard | IMPLEMENTED | `/locations/{location}/guard` |
| Weekly Manager / Weekly Summary | PARTIALLY IMPLEMENTED | `/locations/{location}/weekly`; manual run only |
| Monthly Growth Strategy | PARTIALLY IMPLEMENTED | `MonthlyGrowthFocusService` exists; no customer page |
| Monthly Performance Report | PARTIALLY IMPLEMENTED | `MonthlyPerformanceReportService` contract exists; no customer page/PDF |
| Reports and downloads | PARTIALLY IMPLEMENTED | Public audit HTML/PDF; monthly owner report missing |
| Settings | IMPLEMENTED | SaaSykit tenant settings, 2FA, users, access |

## Observed DEV states (location NeoQRcode)

- Dashboard shows "I couldn't finish my review yet" while the profile page has a completed review — confirmed assessment-signal mismatch before the fix.
- Profile Guard rendered a real "medium" risk with one item to review.
- Review Growth honestly reported no verified Google review destination.
- Review Center and Weekly Summary rendered honest empty states.

## Observed local states (simulated Radiant Plumbing)

- Profile Growth Plan rendered the simulated connection with a persisted simulated change and six owner questions.
- Content Manager rendered recommended topics and an honest "no confident topic yet" state.
- Profile Guard rendered "low risk, no issue".
- Weekly Summary rendered "No weekly summary yet" until run manually.

## Defect categories

A. Missing customer functionality: monthly owner report/digest, dedicated ranking-comparison page, photo manager page, scheduled daily/monthly/quarterly orchestration.
B. Incomplete workflows: review sync (no connected destination), content publishing (disabled), provider read-back.
C. Broken controls: none observed in this pass beyond the dashboard state mismatch.
D. Incorrect behavior: dashboard BusinessAssessment vs ProfileAudit signal mismatch (fixed in this package).
E. Data/security defects: none newly observed; existing backlog security items preserved.
F. UI/UX improvements completed: dashboard review-state reconciliation.
G. UI/UX improvements deferred: mobile density, report length, material clipping (visual review pending).
H. External blockers: live Google OAuth, authorized mutation destination, Stripe test credentials.
