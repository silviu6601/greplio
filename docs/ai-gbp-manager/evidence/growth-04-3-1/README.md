# GROWTH-04.3.1 — evidence

Tested revision: `038ee56a` on `feature/customer-dashboard` (pushed to GitHub).
Environment: dev.greplio.com (this machine), connected Romanian dental clinic
location 106. Operator: automated browser + implementation CLI. Real DataForSEO
DEV spend was owner-approved in advance; cost reconciliation is below.

## What was verified with real data

- The previously abandoned `dental clinic near me` scan (purchases 1945–1953)
  was re-collected for free from the completed provider tasks. The dashboard now
  shows a real 9-of-9 point measurement: top three 0 of 9, top ten 1 of 9,
  best position #9, on 2026-12-31.
- Competitor ratings, review counts and categories were extracted from the same
  Maps listings and persisted (`rating.value` → rating, `rating.votes_count` →
  reviews), e.g. Dental Zone Clinic Valea Lupului 5 ★ / 209 reviews.
- The primary category `clinică de stomatologie` and the configured
  `dental clinic` were submitted as new 3×3 Standard asynchronous Maps tasks
  (18 tasks, USD 0.0108) without waiting on Google Ads demand. At capture time
  the provider still reported 40601 (processing); the every-minute
  `dataforseo:recover-tasks` scheduler completes them for free.
- Google Ads `search_volume` failed once with 50301 and then succeeded on the
  next attempt; keyword discovery continued throughout from
  `keywords_for_keywords`, `keywords_for_site` and autocomplete.
- Signed-in Playwright at 1440/768/390/320 px across Home, Keyword Research,
  Google Maps Rankings, Competitor Intelligence and Growth Opportunities:
  6/6 machine checks passed, 0 console errors, 0 page errors, 0 horizontal
  overflow, and the exact persisted opportunity navigation (#1497) was
  exercised. One external Google Analytics request was aborted; no application
  request failed.

## Files

- `walkthrough.json` — signed-in DEV walkthrough, screens, checks, errors.
- `screenshots/` — 1440/768/390/320 px captures of the five screens.
- `test-results.txt` — full PHPUnit suite output.
- `provider-trace.json` — sanitized provider purchase trace and a recovered
  listing sample.
- `GROWTH-04.3.1-INVESTIGATION.md` — pre-implementation investigation report.

## Cost reconciliation (this verification session)

| Operation | Result | USD |
| --- | --- | --- |
| `keywords_for_keywords/live` | 1327 rows | 0.09000 |
| `keywords_for_site/live` | 9 rows | 0.09000 |
| `search_volume/live` | 37 rows (retry succeeded) | 0.09000 |
| `my_business_info/live` × 3 competitors | 1 row each | 0.01620 |
| `maps/task_post` × 18 (primary searches) | submitted | 0.01080 |
| failed `keywords_for_keywords` + `search_volume` | recorded, no charge | 0.00000 |

Total new spend: **USD 0.2916** (business ledger 0.716 → 1.00760).
The 18 submitted Maps tasks settle when recovered; their 0.0006/point cost is
already recorded.

## Not complete

- The two fresh primary-category grids are queued at the provider (40601) and
  not yet re-collected; the every-minute recovery scheduler will finish them.
- Independent review/acceptance has not been performed by this agent.
- Visual acceptance awaits an independent vision-capable reviewer (per the
  project's ChatGPT visual-review rule).
