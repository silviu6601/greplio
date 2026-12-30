# GROWTH-04.1 / GROWTH-04.1.1 — Automatic Keyword Research

DEV only. Not an independent acceptance. Tested revisions `cadf2125` (automatic start) and
`db03d6f9` (international fix) on branch `feature/customer-dashboard`, 30 December 2026
(Europe/Bucharest).

## What was built

- A connected business starts its first growth analysis automatically when the owner opens a
  location screen; there is no "Start research" click and no typed keyword.
- Search discovery now reads the shared Business Twin context: offered services, declined services,
  objectives, operational constraints and the Google search terms already recorded for the
  connection.
- Discovery stores a business-context fingerprint. An unchanged fingerprint does not pay for a
  second AI discovery run inside its freshness window; the existing purchase ledger still prevents
  any duplicate DataForSEO purchase.
- The advice validator no longer drops correct "approve" wording when the opportunity is an
  approval step, and review language detection now distinguishes Romanian, Spanish and English.

## What was verified on DEV

### Automatic start (connected business)

Signed in on https://dev.greplio.com/dashboard with the permanent DEV QA owner account. Opening
Keyword Research for connected location 106 rendered "I am analyzing your business" without a
"Start research" button, and queued the first analysis.

The only connected DEV business is a Romanian listing. Its first attempt ended in "The analysis did
not finish" because the report builder read only US-style `City, ST ZIP` addresses and hardcoded
United States/English for search demand.

That root cause is now fixed: the collector resolves country and language from the business
evidence, reads international addresses (for example `Strada Neculau 2, 700522 Iași`), requests
DataForSEO in Romanian (`ro`) for Romania, and records map coverage as unavailable when a listing
has no coordinates. The corrected run collected 17 demand rows and 8 measured map searches for the
Romanian clinic and rendered the customer journey without errors.

### International keyword journey (connected Romanian business)

The same DEV owner account was used on connected location 106 (Dental Clinic Demo Postify):

- Keyword Research showed 17 results with Romanian and English searches (for example `dentist`,
  `medic stomatolog`, `cabinet stomatologic iași`), volume, trend, map coverage and status.
- Growth Opportunities and Home rendered the connected journey with 0 overflow.
- 0 console errors, page errors, failed requests or horizontal overflow at 1440 and 390 px.

Evidence: `screens/ro-results.json`, `screens/ro-keywords-1440.png`,
`screens/ro-keywords-390.png`, `screens/ro-opportunities-1440.png`, `screens/ro-home-1440.png`.

### Full keyword, opportunity and Home journey (US retained-data QA)

The same DEV owner account was used on retained-data QA location 80 (Downtown Dental - Loop):

- Keyword Research showed 31 searches with volume, trend, map coverage and status, 0 overflow at
  1440 and 390 px.
- Growth Opportunities showed the same measured searches and 22 opportunity rows.
- Home showed the actionable recommendation list and measured searches.
- Zero console errors, page errors, failed requests or horizontal overflow.

## Tests

Full PHPUnit suite: 1521 tests, 8994 assertions, 0 failures. Pint passed.

## Remaining blockers

- Independent acceptance is required; this is not self-accepted.
- `local_ranking` and `competitor_intelligence` research prompt drafts are corrected and still
  inactive; they need owner approval before any research run or activation.

## Files

- `screens/results.json` — connected-business auto-start and state observations.
- `screens/us-results.json` — US QA keyword/opportunity/Home observations.
- `screens/*.png` — signed-in DEV captures at 1440 and 390 px.
