# Greplio Production Pilot Runbook (Step 24A)

Operational runbook for running a real, multi-location customer on Greplio.
It hardens and proves the existing product; it does not add new product
systems. Real external writes stay locked unless a controlled write is
explicitly authorized in a later task.

## 1. Preflight

1. `php artisan greplio:production-readiness --tenant=<tenant-uuid>` and read
   every dimension. `PILOT_READY: YES` requires `CONNECTION`,
   `PROVIDER_READS`, `EXTERNAL_WRITE_SAFETY` and `TENANT_ISOLATION` to be
   `PASS` and no dimension to be `BLOCKED`.
2. Confirm the tenant is real (`tenants.is_demo = 0`) and that every location
   used as evidence is a real location, not a sample/demo record.
3. Confirm Horizon is running (`php artisan horizon:status`) and the queue
   backlog is 0 (`Redis llen queues:default|dataforseo|seo`).
4. Confirm the Laravel scheduler runs. Exactly one scheduler invocation path
   should be active per host (this DEV host historically had both a crontab
   entry and the `greplio-scheduler.timer` systemd timer; see §9).
5. Confirm the pilot write gate is closed:
   `GREPLIO_EXTERNAL_WRITES_ENABLED` unset or `false`, and
   `services.greplio.external_writes.enabled = false`.
6. Confirm storage is writable (`storage/`, `storage/app/public`) and
   `public/hot` is absent for a deployed instance.
7. Confirm provider credentials exist (presence only, never print values):
   DataForSEO login/password, Bundle.social API key, and the configured AI
   provider key.
8. Confirm notification preferences and quiet hours for the tenant; do not
   send a real notification to prove readiness.

## 2. Connect the customer

1. Onboard the workspace through the normal SaaSykit tenancy flow.
2. Add locations; bind each location to its Google Business Profile through
   the canonical Bundle.social OAuth/reconciliation flow. Never invent a
   destination or fall back to a first-available profile.
3. Run the initial setup sync for each location and wait for the first
   completed review and business-profile sync runs.
4. Re-run `greplio:production-readiness --tenant=<uuid>` and confirm
   `CONNECTION` is `PASS` (verified primary destination per real location).

## 3. Verify the initial sync

- Provide reads come from DataForSEO (`business_profile_snapshots`,
  `review_sync_runs`, `business_profile_sync_runs`).
- Official rating/review count comes from the latest
  `business_profile_snapshots` row, never from averaging synced review rows.
- Freshness contract: a confirmed review or profile sync within 30 hours is
  fresh (`GreplioOperationalHealthService::SYNC_STALE_HOURS`). Older data is
  surfaced as delayed, not as current.

## 4. Verify schedules and workers

- `php artisan schedule:list` must include `greplio:monitor-daily`,
  `greplio:check-dataforseo-review-tasks`,
  `greplio:check-dataforseo-business-profile-tasks`,
  `greplio:advanced-monitoring-watchdog`, `greplio:customer-success:run
  --all-tenants` (07:30 daily) and `greplio:monthly-value-review:run
  --all-tenants` (07:45 daily).
- Every scheduled command must carry an overlap lock. The readiness command
  fails the scheduler audit if a command is registered twice or lacks
  `withoutOverlapping()`.
- Workers: Laravel Horizon (`greplio-horizon.service`) is the primary worker
  manager; queues `default`, `dataforseo`, `seo`. If a second standalone
  `queue:work` service is also running, keep worker `--tries`/`--timeout`
  aligned with the job classes to avoid divergent retry behaviour.

## 5. Daily operator check

1. `php artisan greplio:production-readiness --tenant=<uuid>` — all dimensions
   `PASS` or explained `ATTENTION`; no `BLOCKED`.
2. `php artisan greplio:monitoring-health --tenant=<uuid>` — review/profile
   data not stale.
3. `php artisan queue:failed` and `php artisan horizon:status` — no new
   tenant-scoped failures.
4. Dashboard → Customer Summary → operational health: MONITORING NORMALLY /
   ATTENTION REQUIRED / GOOGLE DISCONNECTED / SYNC DELAYED / BACKGROUND WORK
   UNHEALTHY.
5. Confirm approvals waiting on the customer (review reply drafts, Google post
   drafts) and that nothing was published.

## 6. Handling a Google disconnect

1. The location state moves to `needs_reconnect`; operational health reports
   "Google connection needs attention" and managers stop claiming current
   data.
2. Do not repair by inventing credentials or editing provider rows directly.
3. Use the existing canonical reconnect flow for that location, then
   reconcile.
4. Re-run readiness; do not resume provider-dependent work until
   `CONNECTION` is out of `BLOCKED`.

## 7. Handling provider failure (timeout / 429 / auth / malformed payload)

1. The sync run is persisted as `failed` with a sanitized message; provider
   calls are single-shot per attempt and the job retries with backoff
   (`60/300/900`, `tries=3`, `timeout=180` for review sync).
2. A persistent 429/auth failure is visible to operators via failed jobs and
   the readiness `BACKGROUND_JOBS`/`CONNECTION` dimensions.
3. Never loop the provider manually. If a task stays pending, wait for the
   scheduled `check-dataforseo-*-tasks` commands.

## 8. Handling failed jobs

1. `php artisan queue:failed` to list; classify: historical/resolved, current
   actionable, provider auth, provider timeout, application bug, bad payload.
2. Retry only current actionable jobs (`php artisan queue:retry <id>`).
3. Do not purge failed jobs; do not blind-retry historical entries.

## 9. Pause and rollback

Fast pause of one tenant (preferred order):

1. Close the canonical write gate for every tenant:
   `php artisan config:clear` with `GREPLIO_EXTERNAL_WRITES_ENABLED=false`.
2. Pause a single tenant while other tenants keep running by adding the tenant
   id/UUID to `GREPLIO_EXTERNAL_WRITE_PAUSED_TENANTS`.
3. Stop scheduled provider work for a tenant by disabling its monitoring
   settings (locations keep their data).
4. Do not delete data. Pausing preserves evidence.
5. Rollback a deploy with the normal Deployer rollback; the database schema is
   forward-only.
6. Resolve a duplicated scheduler path (e.g. crontab plus systemd timer) by
   keeping exactly one; the overlap locks prevent double execution in the
   meantime.

## 10. Resume after a pause

1. Fix the credential or dependency through the canonical flow.
2. Reopen the gate only for the intended tenant (allowlist) when a controlled
   write is authorized.
3. Run one bounded catch-up: `php artisan greplio:monitor-daily` (or the
   readiness `--refresh --tenant=<uuid>` opt-in) — never an unbounded
   historical replay.
4. Verify freshness (`PROVIDER_READS`), duplicate suppression (one canonical
   brief/review per period, one canonical sync per run) and that no duplicate
   customer work was created.
5. Re-run readiness and confirm `PILOT_READY: YES`.

## 11. Write-gate policy

- Default: **closed**. `GREPLIO_EXTERNAL_WRITES_ENABLED=false`.
- While closed, Google post publication, review reply publication, profile
  writes, review request emails and review request SMS are blocked at the
  canonical service boundary and at the provider transport boundary.
- The gate is auditable: every blocked attempt is logged
  (`greplio.external_write.blocked`) and stored as a `social_audit_events`
  row (`external_write_blocked`) when the tenant is known.
- The gate does not replace human approval, Step 10A autonomy settings,
  review-request sending readiness or provider readiness. All still apply.
- A future controlled real-write test requires explicit written authorization
  and must name the single write, the tenant and the exact destination.

## 12. Weekly brief and monthly review checks

- Weekly: a `weekly_reports` row with `period_type = customer_weekly` and
  `status = current`; unchanged material facts create no new row and no
  notification.
- Monthly: a `weekly_reports` row with `period_type = monthly_value_review`
  for the previous tenant-local month. The unique scope
  (tenant, period_type, period_start, period_end, location_scope_key)
  prevents duplicates.
- Both are deterministic, zero AI, zero provider calls at render time.
  Interrupted monitoring is disclosed, not smoothed over.

## 13. Backup / recovery awareness

- Database/storage backup responsibility is currently documented as
  external/host-owned (`docs/greplio-staging-deploy-readiness.md`): true restore
  requires a provider snapshot, binlog/PITR backup or a verified SQL dump.
- Minimum production requirement: a daily verified database dump plus an
  off-host copy, and a documented restore test. `storage/app/public` (customer
  media) needs the same coverage. This runbook does not build a backup
  platform.

## 14. Controlled real write (future, not Step 24A)

Documented only. A later stage may authorize exactly one bounded write
(one review reply or one Google post) behind an explicit human confirmation
and a verified `LocationSocialDestinationResolver` destination. Step 24A
performs none.
