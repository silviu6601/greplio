# Greplio DataForSEO Queue Readiness

## Scheduled Commands Found

- Location bootstrap: after a Google location is connected, `LocationBootstrapService` queues initial monitoring jobs without making provider calls in the request.
- `greplio:monitor-daily`: lightweight daily selector that dispatches review, business profile, SEO snapshot, SEO event, and SEO suggestion monitoring jobs.
- `greplio:check-dataforseo-review-tasks`: lightweight DataForSEO `tasks_ready` poller that dispatches review sync jobs for ready task ids.
- `greplio:check-dataforseo-business-profile-tasks`: lightweight DataForSEO `tasks_ready` poller that dispatches business profile sync jobs for ready task ids.
- `greplio:sync-location-seo-data`: lightweight selector that dispatches per-location SEO snapshot jobs.
- `greplio:discover-location-seo-events`: lightweight selector that dispatches per-location event discovery jobs.
- `greplio:generate-location-seo-suggestions`: lightweight selector that dispatches per-location suggestion jobs.

## Queued Jobs Found

- `App\Jobs\Greplio\DataForSeoReviewSyncJob` on queue `dataforseo`.
- `App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob` on queue `dataforseo`.
- `App\Jobs\Greplio\BootstrapLocationMonitoringJob` on queue `default`.
- `App\Jobs\Greplio\SyncLocationSeoDataJob` on queue `seo`.
- `App\Jobs\Greplio\DiscoverLocationSeoEventsJob` on queue `seo`.
- `App\Jobs\Greplio\GenerateLocationSeoSuggestionsJob` on queue `seo`.

## External Provider Calls Found

- DataForSEO Google Reviews task post/get and tasks-ready polling.
- DataForSEO Google My Business Info task post/get and tasks-ready polling.
- DataForSEO Google My Business Updates task post/get for Location SEO post cadence snapshots.
- DataForSEO Google Organic SERP task post/get for local event discovery.
- OpenAI Responses API for Location SEO suggestions when the OpenAI provider is enabled.

## Queue Status

- Review sync and business profile sync provider work already runs in queued jobs.
- Location SEO snapshots, event discovery, and suggestions now dispatch queued jobs instead of running long provider work inside scheduled commands.
- Bootstrap and daily defaults request the latest 10 reviews unless a location-level advanced monitoring setting overrides review depth.
- The only direct scheduled DataForSEO calls left are `tasks_ready` polling calls. They are intentionally lightweight and only decide which existing provider tasks should be resumed by queued jobs.
- Dashboard metrics do not add provider calls. The dashboard reads existing Business Profile snapshots for official Google rating/review count and existing synced review rows for recent review activity, risks, drafts, and action lists.
- The main Dashboard is the Reputation Command Center and uses existing stored data only: KPI cards, a line/area review growth chart from synced review rows, Business Profile star distribution only when snapshots include distribution data, a location performance table, a review request/QR funnel with availability flags, Google profile health, and generated recommended actions.
- Reputation Overview is the deeper analytics page and uses the same stored data sources for performance charts, reviews, sources/profile, and the data-source legend. It should not show unsupported review sources or derive official rating distribution from the latest review sample.
- If the latest Business Profile snapshot is missing, dashboards should say `Waiting for Business Profile sync` or `No synced Business Profile data yet`, not `0.00`.
- QR scan/link-click funnel stages are empty until real tracking exists. DataForSEO/provider/debug details remain hidden from normal tenant users.

## Queues Used

- `default`: existing application queue.
- `dataforseo`: DataForSEO review and business profile sync jobs.
- `seo`: Location SEO snapshots, local event discovery, and suggestion generation.

Horizon processes `default`, `dataforseo`, and `seo` queues through the existing supervisor.

## Overlap And Idempotency

- Scheduler entries use `withoutOverlapping()` so selectors do not pile up.
- DataForSEO sync jobs carry tenant, location, identity, and sync run ids.
- Location SEO jobs carry tenant and location ids and re-check that both still exist before work.
- Pending DataForSEO Location SEO provider tasks are reused by task id, preventing duplicate task submissions on retry.
- Review/business profile jobs reuse `raw_task_id` from sync runs where available.
- Bootstrap creates pending review/profile sync-run records before dispatch and then skips recent/running review/profile sync runs plus pending SEO provider tasks so retries do not create duplicate active provider tasks.
- DataForSEO pingbacks and `tasks_ready` polling can both dispatch the same review/profile sync run. The queued jobs now take a short lock per provider task or sync run, reload the run, skip completed runs, and skip failed runs unless an explicit force/retry path is used.
- Automatic review reply draft generation uses a per-review lock and reuses an existing draft for the same review unless an intentional regeneration action is used.
- Provider errors are stored or logged in sanitized form; credentials and raw secret-bearing payloads must not be printed.

## Production Process Model

- cron/systemd runs `php artisan schedule:run` every minute.
- The Laravel scheduler triggers lightweight selector commands.
- Horizon runs as a supervised process and processes `default`, `dataforseo`, and `seo`.
- Do not schedule Horizon from Laravel scheduler.
- No direct long-running provider work should live in cron.

## Diagnostics

- Run `php artisan greplio:failed-jobs-audit --json` for the base sanitized failed-job and provider-task summary.
- Run `php artisan greplio:failed-jobs-audit --include-seo-data --json` for DataForSEO/SEO failed job counts, pending/completed/stale Location SEO provider tasks, latest provider runs, and recent sanitized provider errors.
- Run `php artisan greplio:location-monitoring-audit --tenant=TENANT --location=LOCATION --json` for safe location monitoring readiness, duplicate active sync-run counts, latest completed/failed sync timestamps, report count, daily eligibility, and next action.
- Run `php artisan greplio:dataforseo-live-check --tenant=TENANT --operation=all` for a no-HTTP dry run, then add `--execute --confirm-live-provider` in staging only when real DataForSEO verification is intended. See `docs/greplio-dataforseo-inventory.md` and `docs/greplio-dataforseo-live-test-runbook.md`.

## Stale Failed Runs

- Do not delete old failed review/profile sync runs automatically. They are useful audit records.
- If a newer completed run exists for the same location, an older failed run is usually safe to ignore.
- Retry a failed run only through an explicit retry/force action after checking provider readiness and location identity.
- Use `greplio:location-monitoring-audit` after adding a location or after a pingback/poller race to confirm there are no duplicate active runs and that the latest task is already processed.
