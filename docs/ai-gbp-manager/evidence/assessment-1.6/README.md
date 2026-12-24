# FINAL-CANDIDATE-02.3.1 — evidence notes (24 December 2026)

Status: awaiting independent owner acceptance. Not accepted.

- Starting revision: 48cda9e603926b2919b26ebb5d4d6928c24b751a
- Live review index: https://dev.greplio.com/design-final-candidate-02-3-1/review.html
- Baseline kept unchanged: https://dev.greplio.com/design-final-candidate-02-3/review.html

## Data and testing boundaries

- Real public business data, retained from the 02.3 collection. No new provider scan was made. No connected Google profile; no owner session.
- AI Manager findings were regenerated on DEV with the existing AI Brain feature.
- Listing images are not downloaded or analysed: Google Maps Platform terms 3.2.3. Photo quality and subjects are reported as not assessed.
- No Google write, publishing, message, call, booking, charge or production change.

## Checks

- Tests: 113 passed, 2604 assertions (ProfileAssessmentTest, ReportIntelligenceTest, ProfileOptimizationScoreTest). Full suite not run.
- Browser QA on the live DEV pages: 520 checks, 0 failed (qa.json).
- Cross-section consistency: no violations (consistency.json). These rules cover only the listed contradiction types.
- AI reviewer of rendered pages, two rounds: independent-review.html. Its second round still failed four reports; the fixes made afterwards were not re-reviewed. It is not owner or ChatGPT acceptance.

## Standard changes (1.6)

- Coverage labelled as weighted, with raw check counts.
- Partly verified areas read "Good so far"; phone differences read "Needs confirmation".
- Public reviews reporting closure become the first priority; an unclaimed listing is a priority.
- Services listed on the Google listing are read and shown as listed.
- URL-encoded phone links are decoded before comparison.
- A search that names neither the trade, "store" nor "near me" does not drive a headline priority.
- Reply coverage counts reviews more than a week old and says so.

## Known gaps

- Review complaint themes were not collected, so recurring problems are not named.
- Competitor comparison and rankings are sampled; distance was not compared.
- Older published pages (02.2, 02.3) still contain descriptions derived from listing images. Removing them needs an owner decision.
