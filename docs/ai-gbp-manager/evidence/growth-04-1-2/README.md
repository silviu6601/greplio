# GROWTH-04.1.2 evidence

Tested revision: `6fb7790b` on `feature/customer-dashboard`.
Environment: DEV (https://dev.greplio.com), connected location 106
(Dental Clinic Demo Postify, Iași, Romania), retained report 676.
No new DataForSEO purchase was made for this package; the live pass reused
retained evidence and a free manual intelligence cycle.

## What changed

- One shared, industry-agnostic keyword relevance lifecycle
  (`KeywordRelevanceService`) applied to the recurring cycle and paid
  collection. A term with no business-vocabulary overlap and no trusted source
  is excluded from demand, ranking, discovery and future purchases, while
  report-baseline measurements and provider-suggested terms are preserved.
- AI classification can no longer overwrite measured local search volumes:
  provider measurements are re-attached after classification in every
  portfolio group.
- AI discovery can no longer confirm a service; only business-type category
  terms may be confirmed, and prior demand is treated as market evidence, not
  an offering.
- Business-type searches are no longer asked as service-confirmation questions.
- Competitor Maps website mapping now reads `url` / `domain` (not the
  undocumented `website` field).
- Ranking visualization uses the real geographic points, kilometre units for
  metric markets, top-three/top-ten/best-position summary, and distinct colors
  for top 1-3, 4-10, 11-20, not found and unavailable.
- Provider operation metadata (country, language, duration, returned records)
  is now recorded for async Maps completions, and historical rows were
  backfilled where their retained task parameters allowed.
- Recurring API-first keyword discovery is wired behind the existing
  `continuous_intelligence.paid_refresh_enabled` gate; it reuses the purchase
  ledger and never spends when the switch is off.
- Unresolvable markets now fail explicitly instead of silently becoming the
  United States.

## Test baseline

- Full PHPUnit suite: 1545 tests, 9092 assertions, 0 failures.
- Pint passed on all changed files.

## Live DEV results (authenticated browser)

- 6 customer screens at 1440, 768, 390 and 320 px: 0 horizontal overflow,
  0 console errors, 0 page errors. One aborted request per page is the
  Google Analytics beacon, not an application asset.
- Google Maps Rankings, Keyword Research and Competitor Intelligence show no
  hosting keywords; the ranking view uses metric units for Romania.

## Files

- `browser-results.json` — per-screen browser assertions.
- `screenshots/*.png` — before/after captures.
- `manifest.json` — requirement-to-evidence mapping.
- `report.html` — standalone summary.
