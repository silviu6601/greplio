# GROWTH-04.4 — requirement and acceptance matrix

DEV status on `feature/customer-dashboard`, tested revision `585352a3`.
Statuses are implementation/test/live verification only. Independent acceptance
and independent visual acceptance are separate owner/reviewer decisions.

| # | Acceptance requirement | Status | Evidence |
| --- | --- | --- | --- |
| 1 | Preserve the recovered `dental clinic near me` measurement | Verified live | Rankings unchanged (9/9 observed, 0 top3, 1 top10, best #9) |
| 2 | Recover pending primary-category grids for free | Verified live | 18 tasks recovered for free; both primary-category searches now measured |
| 3 | Retained Romanian measurements reusable without new spend | Verified live | Purchases 1913–1931 untouched |
| 4 | Ranking leaders reconcile with Competitor Intelligence | Verified live | 45 profiles incl. the five leaders with rating/reviews/visibility |
| 5 | Comparable vs merely-seen distinction | Implemented + live | `comparable` flag; non-comparable excluded from comparisons |
| 6 | Newer valid observation wins, missing never overwrites | Implemented + tested | ContinuousIntelligenceTest |
| 7 | Branded/informational/ambiguous searches not asked as services | Verified live | 12 bad questions removed; 2 category questions remain |
| 8 | Measured keyword visible in Keyword Research | Verified live | `dental clinic near me` shown first with map link |
| 9 | One canonical owner answer per offering | Implemented + live | Service inventory on Services and Business Twin |
| 10 | Existing configured services not re-confirmed | Implemented | `On Google` state |
| 11 | Unsupported service-list capability produces no draft | Implemented | `canModifyServiceList` respected by existing cards |
| 12 | Publishing disabled, no Google write | Verified live | `public_write_enabled` off |
| 13 | Cross-industry regression coverage | Verified tests | Full suite incl. RO/EN/DE/ES fixtures |
| 14 | Full suite and Pint | Verified | 1598 tests, 9270 assertions, 0 failures; Pint passed |
| 15 | Signed-in DEV browser 1440/768/390/320 | Verified live | 28 screenshots, 0 errors/overflow |
| 16 | Independent acceptance | Not awarded here | Reviewer must inspect code, screenshots and data |
| 17 | Independent visual acceptance | Pending | ChatGPT vision review required |
