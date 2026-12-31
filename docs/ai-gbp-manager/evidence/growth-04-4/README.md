# GROWTH-04.4 — from local intelligence to actionable business improvements

Tested revision: `585352a3` (HEAD at capture). Environment: the DEV machine itself
(`APP_ENV=production`, `APP_URL=https://dev.greplio.com`, MySQL `greplio_clean`).
Verification business: location 106, tenant 1, "Dental Clinic Demo Postify",
Iași, Romania. Operator: automated Playwright browser. Data source: retained
DataForSEO/bundle.social evidence already paid for; one normal manual weekly-manager
cycle was run to rebuild the observation with the corrected logic.

## Requirement-to-evidence checklist

| ID | Owner task and expected result | Observed result | Evidence path | Status |
| --- | --- | --- | --- | --- |
| REQ-01 | Preserve the recovered `dental clinic near me` measurement (9 points, 0 top 3, 1 top 10, best #9) | Ranking unchanged: 9 observed, top3 0, top10 1 | walkthrough.json, rankings screenshots | Pass |
| REQ-02 | Recover the 18 pending primary-category Maps grids for free through the scheduled recovery | Provider still returns them as pending/abandoned; scheduler keeps retrying for free; no repurchase | walkthrough.json, provider ledger | Blocked (external provider delay) |
| REQ-03 | Retained Romanian measurements (1913–1931) stay reusable without new spend | Reuse ledger intact; no new purchase for them | provider ledger | Pass |
| REQ-04 | Ranking leaders reconcile with Competitor Intelligence (one shared collection) | 24 profiles; the five leaders show ratings/reviews and visibility | competitors screenshots, walkthrough.json | Pass |
| REQ-05 | Distinguish comparable competitors from businesses merely seen in results | `comparable` flag added; non-comparable kept but excluded from comparisons and detail purchases | competitors screenshots, tests | Pass |
| REQ-06 | Newer valid observations win; missing ones never overwrite | Field merge keeps newest numeric rating/reviews; tests | ContinuousIntelligenceTest | Pass |
| REQ-07 | Branded, informational and ambiguous searches never become service questions | 12 previously bad questions removed; 2 category questions remain (Categories screen) | walkthrough.json, tests | Pass |
| REQ-08 | Measured keyword without a demand/discovery row stays visible in Keyword Research | `dental clinic near me` shown first with "0 of 9 points" and "See map" | keywords screenshots, walkthrough.json | Pass |
| REQ-09 | One canonical owner answer per service, reused by every screen | Service inventory on Services + Business Twin writes existing service decisions | services screenshots, tests | Pass |
| REQ-10 | Existing configured services are never re-confirmed | Configured items render "On Google" without a question | ServiceInventoryService | Pass |
| REQ-11 | No unsupported Google write | `public_write_enabled` off; no Google write attempted | deployment config | Pass |
| REQ-12 | Cross-industry regression (RO dental, EN plumbing, DE restaurant, ES hospitality, product business) | Covered by existing and new tests; full suite green | phpunit log | Pass |
| REQ-13 | Full suite, Pint, static checks | 1598 tests, 9270 assertions, 0 failures; Pint passed | phpunit log | Pass |
| REQ-14 | Signed-in DEV browser at 1440/768/390/320 | 28 screenshots, 0 console/page errors, 0 overflow, 0 failed requests | walkthrough.json, screenshots | Pass |

## Costs

- DataForSEO DEV spend for this package: USD 0.1053 (one search-volume batch plus
  two comparable-competitor listing reads and two posts reads from the normal
  cycle path). The 18 pending Maps grids were submitted in GROWTH-04.3.1 and are
  not repurchased; recovery reads are free.
- AI spend: USD 0.00 (all changes deterministic; no model or prompt changes).

## Status

Functional DEV verification is recorded here. Independent review and independent
visual acceptance are still required and are not awarded in this package.
