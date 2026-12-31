# Step-by-step execution trace

Timestamps are UTC. `report 677` is the clean-start analysis for location 106.

| Step | Operation | Started | Finished | Result |
| --- | --- | --- | --- | --- |
| Reset | `greplio:reset-location-research 106 --force` | 15:13 | 15:13 | Derived rows cleared; facts and connection preserved |
| Start | `LocationAnalysisService::start(106, user 1)` | 15:21:50 | 15:21:50 | Report 677 queued |
| 01 | Profile / reviews / posts / website collection | 15:21:53 | 15:23:24 | Listing, 10 posts, website read; 0 reviews returned for demo listing |
| 03 | API keyword discovery | 15:23:24 | 15:23:24 | 10 autocomplete rows; `keywords_for_keywords` and `keywords_for_site` failed `50301` |
| 04 | Demand measurement | 15:22:01, 15:23:32, 15:25:35, 15:28:14 | — | `search_volume` failed `50301` each attempt; recorded unavailable |
| 06 | Maps ranking | 15:28:16 | pending | 9 `task_post` rows submitted for `dental clinic near me`, still `40601` at the provider |
| 07–08 | Deterministic opportunity composition | 15:23:24 | 15:23:24 | Analysis completed; report status `deterministic_fallback` because demand/maps are missing |

## Provider requests for the fresh run

| Endpoint | Rows | Status | Charged |
| --- | --- | --- | --- |
| `keywords_data/google_ads/search_volume/live` | 4 | failed (`50301`) | $0.0000 |
| `keywords_data/google_ads/keywords_for_keywords/live` | 1 | failed (`50301`) | $0.0000 |
| `keywords_data/google_ads/keywords_for_site/live` | 1 | failed (`50301`) | $0.0000 |
| `serp/google/maps/task_post` | 9 | submitted | $0.0054 |

Provider charged for this run so far: **$0.0054** (maps submissions). Failed Google Ads calls are
recorded at zero cost. No paid task was duplicated; `recover-tasks` only reads the nine submitted
map tasks.

## AI operations for the fresh run

All text AI ran on `deepseek` / `deepseek-flash`, per the approved policy.

| Operation | Status | Input tokens | Output tokens | Estimated cost |
| --- | --- | --- | --- | --- |
| `prospect_opportunity_prioritization` | invalid | 12429 | 6409 | $0.005522 |
| `prospect_opportunity_prioritization` | invalid | 12473 | 5668 | $0.003465 |
| `prospect_business_understanding` | success | 4096 | 2432 | $0.001867 |
| `business_growth_intelligence` | success | 1325 | 1683 | $0.001133 |
| `keyword_discovery` | success | 340 | 70 | $0.000074 |
| `keyword_classification` (×2) | success | 4110 | 1841 | $0.001175 |
| `ranking_interpretation` | success | 399 | 139 | $0.000106 |
| `competitor_interpretation` | success | 1141 | 618 | $0.000410 |
| `prepared_work_generation` | success | 1886 | 2198 | $0.001376 |
| `audit_action_plan` | success | 565 | 643 | $0.000414 |
| `growth_keyword_discovery_v1` | success | 434 | 87 | $0.000080 |

Total AI: **12 calls, $0.015622, 39,198 input / 21,788 output tokens**.

## Cumulative metrics so far

- Total elapsed from reset to first completed analysis: about 2 minutes (report 677 reached
  `completed` at 15:23:24), but the report page/opportunities wait for the queued Maps tasks.
- Time to first useful recommendation: blocked by the Maps queue; the deterministic opportunity
  engine already produced findings from retained-data evidence on QA location 80.
- Number of initial keyword ideas: 10 API + 19 competitor + fallback discovery = 23 discovery rows.
- Measured searches: 0 usable demand rows (Google Ads endpoint down); 9 Maps tasks submitted.
- Discovered competitors: 19 unique Maps records.
- Valid competitor gaps on QA location 80: 6.
- Prepared improvements: not yet demonstrated on the clean location because owner confirmations
  require the completed first cycle.
