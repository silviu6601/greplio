# GROWTH-04.1 — Automatic Keyword Research

DEV only. Not an independent acceptance. Tested revision `cadf2125` on branch
`feature/customer-dashboard`, 30 December 2026 (Europe/Bucharest).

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

The only connected DEV business is a Romanian listing. Its report data was collected, but the
public-report snapshot builder resolves US-style city/state addresses only, so that listing's
keyword table could not finish. This is recorded as an open limitation; a US connected business is
required for the full connected end-to-end G4-00 check.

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

- A US connected business is needed to verify the full automatic cycle for a connected business
  (the only connected DEV business is Romanian and the public-report snapshot path is US-only).
- Independent acceptance is required; this is not self-accepted.

## Files

- `screens/results.json` — connected-business auto-start and state observations.
- `screens/us-results.json` — US QA keyword/opportunity/Home observations.
- `screens/*.png` — signed-in DEV captures at 1440 and 390 px.
