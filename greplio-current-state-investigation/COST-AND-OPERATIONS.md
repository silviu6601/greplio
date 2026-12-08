# Greplio — Cost and Operations

Reconciliation date 2026-12-08, database `greplio_clean`. Actual settled charges
are distinguished from estimates and configured limits.

## Actual recorded spend

| Ledger | Count | Amount (USD) |
| --- | --- | --- |
| `provider_cost_events` (DataForSEO provider events) | 994 | $27.98 |
| `prospect_usage_days.spent_usd` (sum) | 5 days | $27.98 |
| `prospect_budget_reservations` internal_provider settled | 849 | $2.72 actual / $4.70 reserved |
| `prospect_budget_reservations` internal_ai settled | 141 | $25.19 actual / $138.06 reserved |
| `prospect_budget_reservations` internal_geo_scan settled | 4 | $0.07 actual / $0.48 reserved |

`provider_cost_events` total ($27.98) reconciles exactly with
`prospect_usage_days.spent_usd` ($27.98). The internal_provider + internal_ai +
internal_geo_scan actuals ($2.72 + $25.19 + $0.07 = $27.98) also reconcile.

## AI reservations (worst-case vs estimate)

| Metric | Value |
| --- | --- |
| AI reservations | 416 (364 settled, 52 failed) |
| Reserved (worst case) | $128.89 |
| Estimated | $42.12 |
| Provider-confirmed | $0.00 |

Provider-confirmed AI cost is never populated; AI costs are recorded at
worst-case reservation and estimated pricing. See `cost-ledger/cost-summary.json`.

## Original authorized budget vs configured limits

- The up-to-$100 DEV research budget referenced in project docs maps to
  `PROFILE_AUDIT_INTERNAL_BENCHMARK_TOTAL_USD` (default 100.00) and
  `PROFILE_AUDIT_INTERNAL_BENCHMARK_DAILY_USD` (default 20.00) in
  `config/profile_audit.php`. It is an internal-validation budget, not public
  production spend.
- Public prospect provider spending is currently DISABLED: `public_enabled=false`,
  `rights_confirmed=false`, `daily_cost_limit_usd=0`, `total_cost_limit_usd=0`.
  A new paid public audit cannot be generated until these are authorized.
- `AI_BRAIN_*` limits (per-run, daily, monthly) gate AI Brain research/generation.

## Per-run cost assumptions (configured, `config/services.php`)

| Item | Configured estimate |
| --- | --- |
| business_info live | $0.0054 |
| maps live | $0.002 |
| estimated search | $0.012 |
| estimated detail | $0.0054 |
| estimated maps | $0.002 |
| estimated keywords | $0.012 |
| estimated geo scan | $0.0134 |
| report cost limit | $0.05 |
| keyword AI limit | $0.02 |
| prepared work AI limit | $0.15 |

These are configured estimates, not settled charges. Do not treat configured
limits as additional approved spending.

## Operations

- Queue: Horizon (`QUEUE_CONNECTION=redis`), scheduler active.
- Deduplication: budget reservation by `reference_hash` prevents duplicate
  provider charges for the same operation.
- Rate limits: search 6/min, connect 5/hour, PDF 10/min, convert 10/min.
- Retention: report TTL 14 days, provider content retention 30 days, hourly
  purge jobs (`prospect-intelligence:purge`, `free-audit:cleanup`).
- Monitoring: Telescope (dev), Horizon dashboard, `provider_cost_events` ledger.
- Failure recovery: queue retries via failed-jobs table; AI reservations record
  `failed` status on error; `ProfileRetentionService` purges expired content.

## Most important operational gaps

- No provider-confirmed AI cost capture (estimates only).
- No per-business-cost or per-run report surfaced to admin beyond the ledger
  tables.
- `readiness_score` not backfilled to historical completed reports.
- Legacy `.env` keys obscure the real configuration surface.
