# Greplio Operations Readiness

## Production Requirements

- Process ownership is documented in `docs/greplio-process-management.md`.
- Run Laravel scheduler every minute through cron or a systemd timer: `php artisan schedule:run`.
- Run Horizon as a separate long-running process owned by `systemd` or Supervisor. Horizon processes the `default`, `dataforseo`, and `seo` queues.
- Horizon is not started by the Laravel scheduler.
- If Horizon is enabled in the deployment, use the existing Horizon supervisor setup instead of plain `queue:work`. Check it with `php artisan horizon:status`.
- DataForSEO and Location SEO scheduled commands are lightweight selectors; long-running provider work runs in Horizon jobs. See `docs/greplio-dataforseo-queue-readiness.md`.
- When a customer connects a Google location, Greplio automatically bootstraps monitoring by queuing review sync, profile sync, SEO snapshot, local event discovery, and SEO suggestion jobs. Location creation still succeeds if provider settings are missing.
- Location-based billing setup and limits are documented in `docs/greplio-location-based-pricing.md`; audit details are in `docs/greplio-location-based-billing-audit.md`.
- Use `php artisan greplio:failed-jobs-audit --json` for sanitized DataForSEO/SEO failed-job and provider-task diagnostics.
- Use `php artisan greplio:failed-jobs-audit --include-seo-data` for a deeper DataForSEO/SEO queue and provider-task summary.
- Use `php artisan greplio:location-monitoring-audit --tenant=<id> --location=<id> --json` for safe per-location bootstrap/daily monitoring readiness, duplicate active sync-run counts, and latest completed/failed sync timestamps.
- `/horizon is admin-only`; only authenticated SaaSykit admin users should access queue/job details.
- Horizon uses the `web` guard/session stack and then the admin-only Horizon gate; Greplio removes Horizon's Sentinel middleware because `dev.greplio.com` can run with `APP_ENV=local` and otherwise receive a pre-gate 401.
- If `Gate::forUser($admin)->allows('viewHorizon')` is true but the browser shows 401, check web middleware, session domain, APP_URL, secure cookies, browser cookies, and the runtime `horizon` middleware group.
- Recommended staging Horizon master memory: `HORIZON_MEMORY_LIMIT=256`.
- Keep failed job storage and application logs monitored for recurring provider failures.
- Use `docs/greplio-staging-deploy-readiness.md` for staging environment, migration, and manual smoke checks before launch.
- After staging deploy, run `php artisan greplio:staging-smoke-test --json` and optionally `php artisan greplio:staging-smoke-test --tenant=<id-or-uuid> --json`.

## Scheduled Commands

- `greplio:monitor-daily` dispatches daily review sync, business profile sync, SEO snapshot, local event discovery, SEO suggestions, and recommended task generation for active connected locations.
- `greplio:check-dataforseo-review-tasks` polls ready DataForSEO review tasks.
- `greplio:check-dataforseo-business-profile-tasks` polls ready DataForSEO profile tasks.
- `greplio:send-scheduled-review-request-campaigns` sends due review request campaigns.
- `greplio:send-overdue-task-reminders` sends overdue task reminders and escalations.
- `greplio:send-weekly-reports` generates Weekly/HQ report snapshots and delivers selected channels once per report period. Email remains the full PDF delivery channel; SMS, Slack, and Teams send safe summary notices only when explicitly requested with `--channels=email,sms,slack,teams` and enabled by tenant settings/preferences.
- Location SEO sync, event discovery, and suggestion generation run from the configured Location SEO schedule.

## Queued Jobs

- `App\Jobs\Greplio\DataForSeoReviewSyncJob`
- `App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob`
- `App\Jobs\Greplio\BootstrapLocationMonitoringJob`
- `App\Jobs\Greplio\SyncLocationSeoDataJob`
- `App\Jobs\Greplio\DiscoverLocationSeoEventsJob`
- `App\Jobs\Greplio\GenerateLocationSeoSuggestionsJob`
- `App\Jobs\Greplio\SendReviewRequestCampaignJob`
- `App\Mail\Greplio\HqReportMail`

Jobs store tenant or location identifiers through their target records, re-query tenant-scoped records before work, and should be retried by the queue worker rather than manually re-run with edited payloads.
DataForSEO review/profile jobs are idempotent across pingback and `tasks_ready` poller overlap: they lock per task/run, skip completed runs, and skip failed runs unless a deliberate force/retry path is used.

## External Services

- Mail must be configured for review requests, notifications, and HQ report email delivery.
- Inspect mail configuration without sending: `php artisan greplio:mail-diagnostics`.
- Queue a safe diagnostic email: `php artisan greplio:mail-diagnostics --send-test-to=you@example.com`.
- Hand a diagnostic email directly to the mailer: `php artisan greplio:mail-diagnostics --send-test-to=you@example.com --sync`.
- From address must not be `hello@example.com` or any `example.com` sender in staging.
- If a queued mail job is DONE but the inbox never receives it, check SMTP provider logs, spam/junk, allowed sender/from address, SPF, DKIM, DMARC, port/encryption, and sender-domain alignment.
- Twilio must be configured before SMS review requests or SMS notifications are enabled.
- Slack and Teams webhook URLs must be configured only in tenant settings and are never displayed in readiness UI.
- DataForSEO or Google profile sync credentials must be configured before live review/profile syncs are enabled.

## Manual Smoke Test

- Confirm `sudo systemctl status greplio-horizon --no-pager` is active when systemd owns Horizon.
- Confirm `php artisan horizon:status`.
- Run `php artisan schedule:list` and confirm Greplio commands are present.
- Run `php artisan queue:work --once` in a staging environment with fake or sandbox provider settings.
- Send a test email review request with `Mail::fake()` or a non-production mailbox.
- Send SMS, Slack, and Teams checks only against sandbox/fake endpoints.
- Confirm failed notification records show sanitized reasons and no provider secrets.
- Confirm scheduled campaigns do not resend recipients after completion.
- Confirm overdue task reminders skip completed tasks and respect cooldown.
- Confirm weekly reports are sent once per tenant/user/week/channel and assigned managers receive only assigned-location data. Use `--channels=email` for the canonical PDF path and sandbox/fake endpoints for SMS, Slack, and Teams notices.
- After a DataForSEO pingback or poller retry, run `php artisan greplio:location-monitoring-audit --tenant=<id> --location=<id> --json` and confirm duplicate active review/profile sync counts are zero. Older failed runs can remain if a newer completed run exists.

## Known Limitations

- Provider outage alerting is limited to failed jobs, delivery audit records, diagnostics output, and application logs.
- Scheduler and worker process supervision are deployment responsibilities.
