# Greplio vs Paige — permanent competitive feature matrix

Date: 2026-12-08. This matrix maps the complete Paige/Merchynt customer
acquisition journey to Greplio. Status is based on actual customer-facing
behaviour in the DEV application, not on the existence of a class or service.

## Resource status

Codex (DeepSeek) does not inspect the Paige screenshots visually in this
environment; visual analysis, competitive evaluation and independent UI/UX
acceptance are performed by ChatGPT. Codex is responsible for implementation,
functional testing and evidence generation. This matrix derives Paige
observations from `COMPETITOR-REFERENCE.md` and the textual specifications
supplied by ChatGPT. Visual acceptance is marked as awaiting independent
ChatGPT review and is not treated as a Codex implementation blocker.

## Legend

- Verified: exercised in the running DEV application or Playwright.
- Implemented: code path exists and is unit/feature tested.
- Partial: implemented but not yet fully demonstrated in the live journey.
- Missing: not implemented.
- Blocked: cannot be completed until a required external credential or data
  change (for example Stripe test keys or an authorized provider budget) is
  supplied.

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
| Unified activation and subscription checkout | GBP audit tool | Activate → SaaSykit plan.start → Stripe test checkout | Blocked | route 302 verified; Stripe test keys and $99 plan absent in DEV |
| Transition into paid AI Manager onboarding | GBP audit tool | plan.start onboarding | Blocked | depends on checkout above |

## Weaknesses to close

- Customer-editable keyword selection and geographic audit area are not yet
  exposed (only shown).
- AI visibility observations are out of scope for the current Google-first
  milestone.
- Stripe test-mode checkout through the full authenticated flow has not been
  completed: `STRIPE_SECRET_KEY`, `STRIPE_PUBLISHABLE_KEY` and
  `STRIPE_WEBHOOK_SIGNING_SECRET` are empty in the DEV `.env`, and no
  $99/month plan, product or price exists in the DEV database.
- Public provider spending is currently disabled (`public_enabled=false`,
  `rights_confirmed=false`, daily/total limits 0), so a new paid public audit
  cannot be generated until the testing budget is authorized.
- Visual acceptance remains pending independent ChatGPT review; Codex has
  verified zero horizontal overflow at 320/390/768/1440 and generated full
  resolution screenshots but does not claim visual acceptance.
