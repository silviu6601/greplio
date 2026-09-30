<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schedule;
use Laravel\Telescope\TelescopeServiceProvider;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

Schedule::command('app:generate-sitemap')->everyOddHour()->withoutOverlapping();

Schedule::command('app:metrics-beat')->dailyAt('00:01')->withoutOverlapping();

Schedule::command('greplio:reconcile-google-posts')
    ->everyFiveMinutes()
    ->withoutOverlapping();

if (config('services.greplio.daily_review_sync_enabled', true) || config('services.greplio.daily_business_profile_sync_enabled', true)) {
    Schedule::command('greplio:monitor-daily')
        ->dailyAt((string) config('services.greplio.daily_sync_time', '02:00'))
        ->withoutOverlapping();
}

if (config('services.greplio.location_seo_daily_enabled', true)) {
    $locationSeoDailyTime = (string) config('services.greplio.location_seo_daily_time', '03:00');

    Schedule::command('greplio:sync-location-seo-data --all-tenants')
        ->dailyAt($locationSeoDailyTime)
        ->withoutOverlapping();

    if (config('services.greplio.location_seo_event_intelligence_enabled', true)) {
        Schedule::command('greplio:discover-location-seo-events --all-tenants')
            ->dailyAt(CarbonImmutable::parse($locationSeoDailyTime)->addMinutes(20)->format('H:i'))
            ->withoutOverlapping();
    }

    Schedule::command('greplio:generate-location-seo-suggestions --all-tenants')
        ->dailyAt(CarbonImmutable::parse($locationSeoDailyTime)->addMinutes(40)->format('H:i'))
        ->withoutOverlapping();

    if (config('services.greplio.content_manager_automation_enabled', false)) {
        Schedule::command('greplio:content-manager:automate')
            ->dailyAt(CarbonImmutable::parse($locationSeoDailyTime)->addMinutes(50)->format('H:i'))
            ->withoutOverlapping();
    }
}

Schedule::command('greplio:check-dataforseo-review-tasks')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('greplio:check-dataforseo-business-profile-tasks')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('greplio:send-scheduled-review-request-campaigns')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('greplio:advanced-monitoring-watchdog --max-review-age-hours=30 --max-profile-age-hours=30 --max-live-check-age-hours=30 --max-policy-cache-age-hours=168 --cooldown-hours=6')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('greplio:send-weekly-reports')
    ->weeklyOn(1, '08:00')
    ->withoutOverlapping();

/*
 * Step 22A — customer-success summaries (weekly brief + first month).
 * Deterministic, persisted, idempotent, zero AI/provider calls. Runs daily so
 * customers who do not log in still get briefs and month summaries on
 * schedule; fingerprint checks prevent duplicate briefs/notifications.
 */
Schedule::command('greplio:customer-success:run --all-tenants')
    ->dailyAt('07:30')
    ->withoutOverlapping();

/*
 * Step 23A — executive monthly value review + renewal proof.
 * Deterministic, persisted, idempotent, zero AI/provider calls. Runs daily
 * shortly after the customer-success job and materializes the previous
 * tenant-local calendar month once it has closed; the material fingerprint
 * prevents duplicate reviews and notifications.
 */
Schedule::command('greplio:monthly-value-review:run --all-tenants')
    ->dailyAt('07:45')
    ->withoutOverlapping();

/*
 * Step 4A.1 — conservative weekly local visibility measurement.
 *
 * Registered ONLY when the feature gate is enabled (production default
 * false). Weekly cadence is sufficient for local ranking trends; no hourly
 * refresh, no search-grid scanning. Each location runs as its own unique,
 * bounded job.
 */
if (config('services.greplio.local_visibility.enabled', false)) {
    Schedule::command('greplio:local-visibility:weekly')
        ->weeklyOn(
            (int) config('services.greplio.local_visibility.weekly_schedule_day', 1),
            (string) config('services.greplio.local_visibility.weekly_schedule_at', '04:00'),
        )
        ->withoutOverlapping();
}

/*
 * Step 6A — deterministic Review Growth + Issue refresh (gate default false).
 * Detection/outcomes are 0 AI; campaign copy AI stays behind its own gate.
 */
if (config('services.greplio.review_growth.enabled', false)) {
    Schedule::command('greplio:review-growth-and-issues:refresh --all-tenants')
        ->dailyAt((string) config('services.greplio.review_growth.refresh_time', '04:30'))
        ->withoutOverlapping();
}

/*
 * Step 26A — Customer Recovery & Review Policy Playbook refresh.
 *
 * Registered ONLY when explicitly enabled. Greplio never browses per review:
 * this is a periodic digest of trusted sources into a versioned, structured
 * playbook that the shadow engine reads. Raw research content is discarded.
 */
if (config('services.greplio.customer_recovery.playbook_refresh_enabled', false)) {
    Schedule::command('greplio:customer-recovery-playbook:refresh')
        ->cron('0 5 */'.max(1, (int) config('services.greplio.customer_recovery.playbook_refresh_days', 30)).' * *')
        ->withoutOverlapping();
}

/*
 * Step 10A — conservative autonomy loop. The command no-ops whenever the
 * global autonomy gate is off; per-run budget and action gates still apply.
 */
Schedule::command('greplio:autonomy:run --all-tenants --limit=20')
    ->hourly()
    ->withoutOverlapping(30);

/*
 * Step 11A — operations loop (issues, actions, initiatives, reminders,
 * escalation, outcomes). Deterministic; no provider calls.
 */
Schedule::command('greplio:operations:refresh --all-tenants')
    ->dailyAt('03:30')
    ->withoutOverlapping(30);

/*
 * Step 34B — automatic Content Ideas freshness.
 *
 * Reuses the existing fingerprinted refresh: an unchanged context reuses the
 * stored ideas (no paid call), a changed context queues one refresh per
 * location, and an opportunity whose grounded context changed without a
 * refresh inside the grace window stops presenting itself as current.
 * Runs after the daily review and profile sync so it sees fresh signals.
 */
Schedule::command('greplio:content-ideas:queue-stale --all-tenants')
    ->dailyAt('04:15')
    ->withoutOverlapping(60);

/*
 * Step 35B — automatic Profile Health maintenance.
 *
 * Deterministic predicate verification runs on every pass (verified-fixed and
 * reopen detection never wait for AI), then the existing fingerprinted Profile
 * Manager analysis is queued only for locations whose plan is stale. No second
 * scheduler, no provider call on render.
 */
Schedule::command('greplio:google-profile-health:queue-stale --all-tenants')
    ->dailyAt('04:25')
    ->withoutOverlapping(60);

Schedule::command('greplio:send-overdue-task-reminders --cooldown-hours=24')
    ->hourly()
    ->withoutOverlapping(15);

/*
 * Step 24H.4 — lightweight team review routine. One reminder per opted-in
 * location per working day; idempotent by location + working date, and gated by
 * each recipient's notification preferences, quiet hours and working hours.
 */
Schedule::command('greplio:team-review-routine:dispatch')
    ->dailyAt('06:30')
    ->withoutOverlapping(60);

/*
 * Step 24H.4.1 — customer-defined automatic report schedules. Runs hourly so
 * each tenant's chosen local send time is respected; occurrence idempotence is
 * enforced by a unique (schedule, occurrence) index, not by the schedule.
 */
Schedule::command('greplio:report-schedules:dispatch')
    ->hourly()
    ->withoutOverlapping(30);

/*
 * Step 13A — portfolio operating cycle (daily reconciliation after review
 * sync and manager refreshes). One main cycle per tenant; no provider polls.
 */
Schedule::command('greplio:portfolio-cycle:run --all-tenants')
    ->dailyAt('05:30')
    ->withoutOverlapping(60);

/*
 * Step 16A — agency client read-model aggregation (gate default false).
 * Zero provider calls; per-tenant failures isolated inside the job.
 */
if (config('services.greplio.agency.enabled', false)) {
    Schedule::command('greplio:agency:aggregate')
        ->dailyAt('06:30')
        ->withoutOverlapping(30);
}

Schedule::command('app:local-subscription-expiring-soon-reminder')->dailyAt('00:01')->withoutOverlapping();

Schedule::command('app:cleanup-local-subscription-statuses')->hourly()->withoutOverlapping();

Schedule::command('app:sync-seat-based-subscription-quantities')->hourly()->withoutOverlapping();

/*
 * Step 40A — one bounded dispatcher for internal review reminders. It resolves
 * the location-local weekday/time, the recipient's working hours and the
 * occurrence idempotency key; `--dry-run` stops before any channel delivery.
 */
Schedule::command('greplio:dispatch-review-reminders')
    ->everyFiveMinutes()
    ->withoutOverlapping();

/*
 * Step 42 — ONE autonomous manager cadence.
 *
 * Daily means "check what is due", never "run every manager": each component
 * applies its own source-change timestamps, fingerprints and freshness windows,
 * and components whose cadence is already scheduled are consumed, not
 * re-scheduled. Runs after the daily sync/profile/SEO/Content-Ideas window so it
 * sees fresh evidence; tenant-level locking keeps a long-running tenant from
 * overlapping the next day.
 */
Schedule::command('greplio:manager-run --all-tenants')
    ->dailyAt('06:45')
    ->withoutOverlapping(120);

/*
 * Step 43 — ONE executive business review cadence (30 days primary + 7 days).
 *
 * Deterministic, persisted, idempotent: the closed previous calendar month and
 * the closed previous Monday–Sunday week are materialized once and then kept as
 * immutable historical evidence. Runs after the customer-success (07:30) and
 * monthly value review (07:45) jobs, consumes persisted truth only, and makes
 * zero AI/provider calls — no provider refresh happens for a report.
 */
Schedule::command('greplio:executive-review:generate --all-tenants')
    ->dailyAt('07:50')
    ->withoutOverlapping(120);

/*
 * Step 44 — Telescope retention.
 *
 * Telescope is a local/staging diagnostic tool only (it is registered from
 * AppServiceProvider only when APP_ENV=local), so production never records new
 * entries. Where it does run, this daily prune keeps the database bounded to a
 * 48-hour diagnostic window instead of growing without limit. The guard means
 * the scheduler skips it cleanly on hosts where the command is unavailable.
 */
Schedule::command('telescope:prune --hours=48')
    ->dailyAt('04:40')
    ->when(fn (): bool => app()->environment('local') && class_exists(TelescopeServiceProvider::class))
    ->withoutOverlapping(60);

/*
 * Step 44 — nightly paid-pilot backup (database + customer files) with
 * restore verification and 7 daily / 4 weekly / 3 monthly retention.
 */
Schedule::command('greplio:backup --verify')
    ->dailyAt('01:30')
    ->withoutOverlapping(180);

/*
 * Step 44A — self-healing for killed review syncs.
 *
 * Runs hourly, before the monitoring watchdog, so a sync that was killed
 * mid-flight (worker timeout / deploy) can never leave a location permanently
 * unmonitored: the stale run row is closed and the canonical sync re-dispatched.
 */
Schedule::command('greplio:review-sync-recover --stale-minutes=120')
    ->hourlyAt(50)
    ->withoutOverlapping(30);

/*
 * Greplio corporate marketing.
 *
 * The planner is a lightweight due check only: it never calls an AI provider,
 * it just decides whether a slot is due and dispatches a job for Horizon.
 */
Schedule::command('greplio:marketing:plan')
    ->hourlyAt(5)
    ->withoutOverlapping(20);

/*
 * Bounded analytics refresh. bundle.social deletes analytics after 30 days,
 * so a daily pass over recent published posts is enough and respects rate
 * limits.
 */
Schedule::command('greplio:marketing:sync-analytics')
    ->dailyAt('03:20')
    ->withoutOverlapping(30);

/* Keep the connected-account mirror (and remote post state) fresh. */
Schedule::command('greplio:marketing:sync-social')
    ->everySixHours()
    ->withoutOverlapping(15);
