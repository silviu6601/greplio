# GROWTH-04.3.1 — Investigation report (before implementation)

Date: 2026-12-31 · Branch `feature/customer-dashboard` · HEAD `73f80154`
(previous evidence revision; previous code revision `2800f195`).
Environment: the DEV machine itself (`APP_ENV=production`, MySQL `greplio_clean`,
`APP_URL=https://dev.greplio.com`). Findings below come from the live database,
retained `provider_purchases`, the linked report 677 evidence and source
inspection — not from previous implementation summaries.

## The connected example

- Location 106, tenant 1: "Dental Clinic Demo Postify".
- Google place id `ChIJfx_KMpz7ykARATwionDgu34`, CID `9132139443784924161`.
- Primary category `categories/gcid:dental_clinic` ("Dental clinic"), localized
  label "Clinică de stomatologie". Market resolved: Romania / RO / Iași / ro.
- Linked retained evidence: report 677 (`intelligence.source_report`).

## Answers to the eight questions

### 1. Why the diagnostic found 162 rows across eight points, while the dashboard
has no usable Maps measurement

The diagnostic used the **Live Advanced** endpoint directly and got full
listings. The dashboard's retained scan used **Standard asynchronous**
`maps/task_post` with `CI_ASYNC_MAPS_WAIT_SECONDS=0`, so the report builder
released immediately and later abandoned the tasks after 60 minutes
(`abandoned_at_provider`). Every point was therefore stored as
`provider_failure`. The nine async tasks then completed at the provider
(purchases 1945–1953 are `completed` with 20 listings each), but:

- the failed scan is skipped by `CollectionPlanner` (`usablePoints === 0`), so
  it is never re-planned, and
- `pending_measurements` was not retained across the cycle, so the completed
  tasks were never re-collected.

The provider works; the recovery/status semantics are what are broken.

### 2. Where the raw diagnostic responses were stored

Every paid request is stored on `provider_purchases.result` (gzip/base64 via
`ProviderPurchase::pack`). The nine queued Maps tasks (1945–1953) and the later
Live Advanced diagnostics (1955–1961) all retain their full `tasks[].result`
envelope with `items[]` listings. `diagnostic-provider.json` is only a sanitized
summary.

### 3. Whether existing completed purchases contain recoverable results

Yes. Beyond the nine `dental clinic near me` tasks, purchases 1913–1931 hold
completed 9-point results for the correct Romanian searches `dentist`,
`detartraj pret` and `cabinet stomatologic`. These are directly reusable: the
ledger's `claim()` normalizes `maps/live/advanced` and `maps/task_post` to one
key, so a re-scan reuses them for free instead of buying again.

### 4. Why competitor ratings and review counts are not displayed

The 19 competitor profiles shown today come from `competitor_evidence`, which
carries categories/websites/CIDs but **no rating or review count**. The Maps
listings that do carry `rating.value` / `rating.votes_count` were never
persisted because the scans were abandoned. Independently, `ObservationBuilder`
filters scan competitors by `direct` using `direct_categories`, which is empty
in the observation (`business.direct_categories: []`), so even a successful
scan would drop every competitor.

### 5. Why the retained ranking search is still `dental clinic near me`

Report 677 was built from the report collector's demand-based path. With Google
Ads demand unavailable it used the old English fallback (`{category} near me`,
category "Dental clinic") instead of a localized primary-category search. The
recurring pipeline then inherited that retained scan as the only ranking entry.

### 6. Why Home says research is mostly complete when Maps and demand are
unavailable

`Overview::researchLine()` only checks cycle status and `demandMeasured()`. A
`completed` cycle with no measured demand returns "mostly complete, but search
demand is still not measured", regardless of Maps coverage.

### 7. Which configuration actually prevents automatic measurement

- `continuous_intelligence.paid_refresh_enabled` defaults to **false** and is
  not set in `.env`, so `CollectionPlanner::blocked()` returns
  `paid_refresh_off` and no new paid work is planned.
- `services.dataforseo.maps_mode` defaults to **live** (not standard async).
- The all-failed retained scan is never re-planned (see #1).
- No primary-category search reaches `AWAITING_MAP` without a demand figure,
  so Maps is gated on Google Ads demand.

`spending_paused` is false and no monthly cap is exceeded, so the only real
blockers are the paid-refresh switch plus the broken lifecycle/planner.

### 8. Whether failed measurements are eligible for another attempt

At the ledger level a failed/abandoned request can be bought again after the
reuse period, and a completed task is re-readable for free. At the planner
level a failed scan is currently **permanently ineligible** because
`usablePoints === 0` skips it. That is the defect to fix.

## Root causes to fix

1. `CollectionPlanner` permanently skips all-failed scans.
2. `KeywordLifecycle::state` returns `MEASURED` for an all-failed scan.
3. `direct_categories` is empty, so scan competitors are always filtered out.
4. Scan competitor extraction drops rating/review count, categories, address,
   coordinates and domain when building profiles, and `refresh()` never records
   rating/reviews from Maps for an already-known profile.
5. Primary category is never seeded as a confirmed, demand-independent search.
6. Keyword Research does not surface Maps visibility for measured searches.
7. Home's research line is not per-dimension truthful.
8. "Measured" is `status !== provider_failure`, so malformed/unknown points can
   be counted as successes.

## Scope decision

Reuse the existing provider adapter, ledger, recovery command, Business Twin,
continuous-intelligence cycle, opportunity engine and screens. No new engine,
no architecture decoupling, no AI prompt/model changes. DataForSEO DEV spend
was already owner-approved; the fixes below do not raise ceilings or add
approval gates.
