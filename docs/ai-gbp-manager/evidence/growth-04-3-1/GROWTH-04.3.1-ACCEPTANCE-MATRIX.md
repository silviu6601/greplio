# GROWTH-04.3.1 — requirement and acceptance matrix

DEV status on `feature/customer-dashboard`, tested revision `038ee56a`.
Statuses are implementation/test/live verification only. Independent
acceptance is a separate owner/reviewer decision and is not awarded here.

| # | Acceptance requirement | Status | Evidence and remaining gap |
| --- | --- | --- | --- |
| 1 | Reconstruct current state and explain the diagnostic-vs-dashboard gap | Verified live | `GROWTH-04.3.1-INVESTIGATION.md` from the live DEV database and retained `provider_purchases`. |
| 2 | Primary category search selected automatically, not as a service question | Implemented; fixture + live | `KeywordSeedDiscovery`/`SearchDiscovery`/`KeywordLifecycle`; `clinică de stomatologie` submitted as a new Maps grid. |
| 3 | Maps measurement independent of Google Ads demand | Verified live | Primary-category grids submitted while `search_volume` returned 50301 once; keyword discovery continued. |
| 4 | Standard asynchronous collection remains the normal method | Verified live | 18 `maps/task_post` rows submitted; recovery reads are free. |
| 5 | Failed scans become eligible again | Implemented; fixture + live | `CollectionPlanner` re-plans all-failed scans; the 1945–1953 scan was re-collected for free. |
| 6 | One measurement-state interpretation | Implemented; tested | `MeasurementState`; all-failed scan is `ATTEMPTED`, never `MEASURED`. |
| 7 | Partial measurement with correct denominator | Verified live | Rankings shows 9 of 9 points, top three 0 of 9, top ten 1 of 9. |
| 8 | Provider failure vs valid negative observation | Implemented; tested | `MeasurementState` counts only `observed`; `KeywordLifecycleTest` and `ContinuousIntelligenceTest`. |
| 9 | Pending point never counted as observed | Implemented | `MeasurementState::observedPoints` requires status `observed`. |
| 10 | Worker restart resumes existing provider task | Implemented | Ledger `claim()` reuses `submitted`/`completed` rows; `dataforseo:recover-tasks` every minute. |
| 11 | Repeated collection never buys twice | Implemented; tested | `PurchaseLedger` dedupe; recovery re-read cost USD 0. |
| 12 | Previously observed rating preserved when a new listing lacks it | Implemented; tested | `CompetitorProfiles::refresh` only fills a newer numeric value. |
| 13 | Same competitor at several points is one identity | Implemented | `CompetitorProfiles` keys by place id (cid fallback). |
| 14 | Competitor ratings, review counts and categories displayed | Verified live | Competitor Intelligence shows 4.5/4.6 ★ and review counts; Maps scan competitors carry rating/votes_count. |
| 15 | Keyword Research shows Maps visibility | Implemented; verified live | Rankings column derives from the measured scan. |
| 16 | Home research line truthful per dimension | Verified live | “Local keywords discovered. Monthly search demand is available. Local competitors discovered. Google Maps measurements are available.” |
| 17 | Exact competitor gap opens the exact opportunity | Verified live | Opportunity #1497 opened from the gap link. |
| 18 | Cross-workspace access denied | Implemented; existing tests | Existing `LocationAccessService` tests unchanged and green. |
| 19 | Full suite, Pint | Verified | 1595 tests, 9253 assertions, 0 failures; Pint passed. |
| 20 | Signed-in DEV browser acceptance at 1440/768/390/320 | Verified live | `evidence/growth-04-3-1/dev-walkthrough/walkthrough.json`: 6/6 checks, 0 console/page errors, no overflow. |
| 21 | Independent acceptance | Not awarded here | Reviewer must inspect code, screenshots and measurement mapping. |

## Open items

- The two fresh primary-category grids were submitted and are queued at the
  provider (40601) at capture time; the every-minute
  `dataforseo:recover-tasks` scheduler completes them for free.
- Independent visual acceptance (ChatGPT vision review) is still required.
- The English fallback `dental clinic near me` remains the retained historical
  scan until the fresh Romanian primary grids are recovered.
