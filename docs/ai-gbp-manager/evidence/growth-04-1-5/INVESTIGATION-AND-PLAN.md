# GROWTH-04.1.5 — investigation and implementation plan

Baseline revision `e3dd93e6` (local == remote HEAD on `feature/customer-dashboard`). Written before code edits.

## 1. Root cause

### 1.1 Fresh keyword collection failed (not Greplio's bug)
The three API-first discovery calls returned DataForSEO status **50301 "3rd Party API Service Unavailable."**
(Google Ads API outage) and a task-level error with an empty `status_message` that Greplio recorded as
"Unknown task response". The autocomplete row's stored `error` is empty because `post()` writes
`tasks.0.status_message` verbatim and the provider supplied none. None of the six keyword rows was charged
(`cost_usd = 0`). Root causes here: a genuine provider outage plus Greplio not retaining the numeric
provider status code/message on failure.

### 1.2 Maps tasks never resolved
- `maps_mode=standard` submits `v3/serp/google/maps/task_post` and polls synchronously inside
  `googleMapsLiveAdvancedBatch()::collectSearches()` for at most `standard_wait_seconds` (60s). The
  weekly cycle holds the location lock for that time, then gives up with `pending_at_provider`.
- 9 tasks were marked **failed** at submission with provider "Internal Error" (50000), although each had a
  task id and later completed. `queueSearches()` treats any non-20100 task status as fatal and discards the
  task id, so the paid result was lost from the ledger's point of view.
- Free task_get reads show all **43** Maps tasks are now `20000 Ok` at the provider. The 34 `submitted` rows
  and the 9 `failed` rows are all recoverable without new purchases.

### 1.3 Task identity is tied to the run name
`PurchaseLedger::key()` appends `provider_period` (the approved run name). A resume under a different name
(`growth-04-1-4-fresh` -> `growth-04-1-5-fresh`) computes a different key and would re-buy the same
measurement instead of fetching the outstanding task.

### 1.4 Recurring measurement integrity
- `DataForSeoEvidenceProvider` refreshes a ranking scan using the previous scan's `language` and `country`
  (`configuration`), ignoring the current market; a market change would silently keep the old language.
- Demand refresh writes `volume = null` and `demand_checked_at = now` for a keyword the provider did not
  return, overwriting previously valid demand and marking it measured. Confirmed-zero, no-data, missing,
  pending and failed are not distinguished.
- Cycle completion counts pending provider tasks as ordinary failures and does not progress automatically
  when a queued Maps task finishes later.

### 1.5 International category edge cases (partial)
`BusinessCategoryResolver` does not exclude the primary identity from additional categories, its identity
comparison is not normalized across provider formats, `STATUS_AMBIGUOUS` is never produced, and cached
localized labels never age out.

### 1.6 Provider geography
`resolveLocationCode()` (SERP Maps/autocomplete) matches a city name without a country, so a same-named
city in another country can be selected.

## 2. Plan

2.1 Separate measurement identity from execution identity in `PurchaseLedger`; a Context `provider_fresh`
flag supersedes completed rows only for an explicitly fresh run; submitted rows are always fetched by task id.
2.2 Add provider status-code/message retention to `provider_purchases`; record it on every failure/ambiguity.
2.3 Treat a `task_post` response that has a task id and a 4xxxx/5xxxx status as submitted-and-recoverable,
never as a lost purchase; add `DataForSeoClient::recoverTask()`.
2.4 Add `dataforseo:recover-tasks` (scheduled every minute) that fetches completed results for submitted
and failed-with-task-id rows, marks the ledger, and re-queues the affected location's weekly cycle so the
observation progresses as results arrive. No second queue system.
2.5 Correct demand integrity: measured / no_data / missing / pending / failed states; never overwrite a valid
volume with null; advance freshness only for a definitive answer.
2.6 Correct ranking integrity: when the current market differs from the held scan configuration, keep the old
scan as history and start a correctly scoped baseline; never compare incompatible measurements.
2.7 Complete the international category edge cases and add regression coverage.
2.8 Make `resolveLocationCode()` country-aware and pass the market country from autocomplete discovery.
2.9 Run endpoint-specific live verification, then reconcile + fresh cycle for location 106; deploy to DEV and
perform the signed-in browser walkthrough; independent reviewer reproduces the defects.

## 3. Non-goals
No GROWTH-04.2, no provider/model/prompt/routing change, no second collection engine, no Google writes.
