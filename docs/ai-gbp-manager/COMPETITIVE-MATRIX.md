# Greplio vs Paige — permanent competitive feature matrix

Date: 2026-12-08. This matrix maps the complete Paige/Merchynt customer
acquisition journey to Greplio. Status is based on actual customer-facing
behaviour in the DEV application, not on the existence of a class or service.

## Resource status

The 13 Paige screenshots uploaded to the Greplio project resources are NOT
present in this development environment (no files match `*paige*` or
`*merchynt*` under `/root/project`). This matrix therefore derives Paige
observations from `COMPETITOR-REFERENCE.md`, which was authored from those
screenshots on 2026-12-07. A true pixel side-by-side requires the screenshots
to be restored.

## Legend

- Verified: exercised in the running DEV application or Playwright.
- Implemented: code path exists and is unit/feature tested.
- Partial: implemented but not yet fully demonstrated in the live journey.
- Missing: not implemented.
- Blocked: cannot be verified until the missing Paige screenshots are restored.

| Paige capability | Paige reference | Greplio implementation | Status | Evidence |
| --- | --- | --- | --- | --- |
| Business discovery and selection | GBP audit tool | Google Places autocomplete → candidate confirmation → generate | Verified | `journey-search-*.png`, public audit flow |
| Automatic business understanding | GBP audit tool | Normalized public observation + comprehensive profile audit + Admin AI Brain | Verified | `prepared-work-*.json` |
| Intelligent keyword discovery | GBP audit tool | Adaptive `keyword_discovery` via Admin AI Brain, deterministic fallback | Verified | `search_intelligence` metadata |
| Recommended target keywords with optional editing | GBP audit tool | Keyword recommendations are shown but not yet customer-editable | Missing | report search section |
| Intelligent geographic audit area with optional adjustment | GBP audit tool | Bounded 3-keyword × 9-point scan; radius configurable but not customer-adjustable | Partial | `search_visibility` heatmap |
| Real progressive AJAX processing | GBP audit tool | Livewire stage list with queued/running/completed states | Verified | connected/public progress views |
| Customer-facing Growth Audit | GBP audit tool | Two-column premium report | Verified | rendered HTML/PDF |
| Clear business performance measurements | GBP audit tool | Local Visibility percentage, rank, top-3/top-10 | Verified | sidebar gauge |
| Simple profile evaluation cards | GBP audit tool | Red/amber/green Profile Optimization component bars | Verified | report |
| Competitor intelligence | GBP audit tool | Nearby comparator table + rating/review charts | Verified | report |
| Relevant market and search opportunities | GBP audit tool | Search-demand + sampled positions | Partial | report search sections |
| Geographic visibility | GBP audit tool | Heatmap from real coordinate observations | Verified | heatmap section |
| Supported AI visibility observations | GBP audit tool | Not implemented (Google-first scope) | Missing | — |
| Actual prepared business improvements | GBP audit tool | Adaptive descriptions, services, posts, photography, review plan | Verified | `prepared-work-*.json`, rendered |
| Unified activation and subscription checkout | GBP audit tool | Activate → SaaSykit plan.start → Stripe test checkout | Partial | route 302, checkout pending authenticated run |
| Transition into paid AI Manager onboarding | GBP audit tool | plan.start onboarding | Partial | checkout pending |

## Weaknesses to close

- Customer-editable keyword selection and geographic audit area are not yet
  exposed (only shown).
- AI visibility observations are out of scope for the current Google-first
  milestone.
- Stripe test-mode checkout through the full authenticated flow has not been
  completed in this environment.
- The 13 Paige screenshots are missing locally, blocking a true side-by-side
  pixel comparison.
