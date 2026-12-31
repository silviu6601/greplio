# GROWTH-04.1.4 delivery record

International, automatic, API-first Keyword Research closure. This is the implementation and
local verification record, not independent acceptance.

## Summary

- Tested branch: `feature/customer-dashboard`
- Starting revision: `4cc357955f708af042d93be03050c64d797858bd`
- Tested revision: see `git rev-parse HEAD` in TEST-RESULTS.md
- Full PHPUnit suite: 1564 tests, 9137 assertions, 0 failures
- Pint: passed on changed files
- Live bundle.social category read: location 106 resolved
  `categories/gcid:dental_clinic` to the official Romanian label
  `Clinică de stomatologie` (region RO, language ro).
- Paid DataForSEO calls made for this package: 0 (none authorized).
- AI calls made for this package: 0.

## What changed

- Canonical Google category identities are now preserved separately from provider labels and
  localized labels (`BusinessCategoryResolver`, `google_category_labels`).
- The business market (country, locality, primary and secondary search languages, source and
  confidence) is resolved explicitly (`BusinessMarketResolver`) with no silent US/en fallback.
- `BusinessIntelligenceContext` now exposes `categories.canonical` and `market`.
- The hardcoded multilingual category dictionary is no longer the authoritative source; it is
  only a documented supplementary seed hint, matched exactly and only for the resolved market
  language.
- `ApiKeywordDiscovery` and the paid provider path consume the resolved market and canonical
  categories.
- Competitor `category_ids` are preserved alongside localized labels.
- A simple location-level search-language preference was added to the Business Profile page.
- Keyword Research and Business Twin surfaces now state the research market and category
  resolution.

## Files

- INVESTIGATION-AND-PLAN.md — written before any code edit.
- BEFORE-AFTER.md — before/after business-context evidence for location 106.
- MARKET-LANGUAGE-MATRIX.md — the separation matrix and industry fixtures.
- ACCEPTANCE-MATRIX.md — requirement-by-requirement status.
- TEST-RESULTS.md — targeted and full-suite results.

## Honest status

- Implemented and fixture-tested locally: category resolution, market resolution, keyword seed
  behavior, context exposure, competitor category identifiers, the search-language preference.
- Verified on the live DEV database: the connected location 106 category and market resolution
  (authorized bundle.social read, no paid provider run).
- Verified against a live DataForSEO provider: not done (no authorization for a paid cycle).
- Authenticated DEV Playwright walkthrough of the new UI: pending deployment.
- Independent acceptance: pending.

This package does not run any paid provider collection and does not change model/provider/prompt
routing.
