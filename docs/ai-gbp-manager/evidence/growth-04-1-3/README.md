# GROWTH-04.1.3 evidence

Tested revision: `f8e4076c` on `feature/customer-dashboard`.
Environment: DEV (https://dev.greplio.com), connected location 106
(Dental Clinic Demo Postify, Iași, Romania), retained report 676.
No new DataForSEO purchase was made; the live pass used retained evidence and
free manual intelligence cycles.

## What changed in this package

- Replaced the binary relevance check with a three-state model:
  `relevant` (business vocabulary or owner/Google-confirmed), `candidate`
  (provider-suggested but unconfirmed) and `irrelevant`.
- Historical report-baseline measurements now participate in relevance
  validation; they are never silently exempt. Unrelated baseline terms move to
  `candidate_keywords` or `rejected` instead of staying active.
- Provider provenance alone no longer makes a keyword relevant. First-party
  Google search terms require business-vocabulary overlap, and obvious
  serialization artifacts (`array`, `demo`, `null`, `undefined`) are filtered.
- Recurring API discovery no longer defaults to US/en and reports
  completed/partial/failed per provider operation; freshness advances only on
  completed runs.
- DataForSeoEvidenceProvider refuses paid work without a resolved country and
  language.
- Owner service-confirmation questions strip price, proximity, city, urgency
  and opening-hours modifiers from the search phrase (`detartraj pret` becomes
  `detartraj`; `preturi implant dentar` becomes `implant dentar`).
- Romanian intent recognition extended for price, emergency, repair,
  installation and informational searches.
- Ranking SVG uses metric-validated colors, a non-covering business marker and
  point titles. A licensed basemap remains open (see matrix).

## Live DEV results

- `array`, `demo`, `hosting space`, `cpanel hosting`, `manage hosting` and
  `centru medical de diagnostic imagistic` are no longer active keyword
  research targets for the dental clinic.
- Growth Opportunities now asks about `detartraj` and `implant dentar`, not
  the raw price phrases.
- 6 customer screens at 1440/768/390/320 px: 0 overflow, 0 console errors,
  0 page errors. The single aborted request per page is the Google Analytics
  beacon, not an application asset.

## Test baseline

- Full PHPUnit suite: 1545 tests, 9092 assertions, 0 failures.
- Pint passed on all changed files.

## Files

- `browser-results.json` — per-screen browser assertions.
- `screenshots/*.png` — live captures.
- `manifest.json` — requirement-to-evidence mapping.
- `report.html` — standalone summary.
