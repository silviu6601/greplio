# Before-and-after collection architecture

## Before (revision `e3dd93e6`)

- `PurchaseLedger::key()` included the approved run name (`provider_period`), so a renamed resume
  computed a new identity and could re-buy an outstanding Maps task.
- `googleMapsLiveAdvancedBatch()` asserted spending before any read, and its synchronous
  `collectSearches()` held the collection worker while polling queued tasks.
- A `task_post` response with a task id and `50000 Internal Error` was marked failed and its paid result
  was discarded from the ledger's perspective.
- Failures kept only a short Greplio message; the provider's numeric status code was not retained.
- Demand refresh overwrote a valid volume with `null` and marked the keyword checked when the provider
  returned no row.
- A ranking refresh reused the previous scan's language/country and could compare an old-language scan
  with a new market.

## After (revision `b6663a7b`)

- Measurement identity is separate from execution identity: the run name is attribution only. An
  identical execution reuses its existing task id; an explicit fresh run supersedes completed answers
  via `provider_fresh`, and a queued task is always fetched, never re-bought.
- Recurring Maps scans submit and release immediately (`async_maps_wait_seconds`), and the scheduled
  `dataforseo:recover-tasks` command (every minute, `onOneServer`) reads finished tasks for free, marks
  the ledger, and re-queues the affected location's weekly cycle.
- Any `task_post` task id is kept as submitted/recoverable, including `50000` responses.
- `provider_purchases` retains `provider_status_code` / `provider_status_message`.
- Demand refresh distinguishes measured / no_data / missing; missing or no-data never overwrite a valid
  volume and never advance freshness. Cycle status distinguishes completed / pending / partial.
- A pending ranking measurement is remembered in the observation and collected by a later cycle; a
  market language/country change re-baselines the scan and preserves the old scan as history.
- Declined keywords are applied before relevance reconciliation, so a historical baseline, cached
  measurement or confirmed row cannot re-enter them.
- `resolveLocationCode()` is country-aware for autocomplete/Maps, and `autocompleteLive()` receives the
  resolved market country.
- `BusinessCategoryResolver` normalizes `gcid:` identities across provider formats, excludes the primary
  identity from additional categories, and refreshes stale cached localized labels.

No second queue system was introduced; Laravel Horizon, the existing purchase ledger and the scheduler
are reused. Pending tasks survive worker restarts and deployments because they are durable rows keyed by
task id, fetched by free reads.
