# Greplio Staging Deploy Readiness

## Deploy Scope

This checklist prepares Greplio for a staging deploy only. Do not place real customer, patient, client, SMTP, Twilio, Slack, Teams, DataForSEO, OpenAI, or payment secrets in docs, screenshots, logs, or issue notes.

## Environment And Config

- Set normal Laravel staging values: `APP_ENV=staging`, `APP_DEBUG=false`, `APP_URL`, database, cache, session, and queue settings.
- Configure Greplio subscription product metadata before location-limit QA: `max_locations=5`, `max_locations=15`, `max_locations=30`, or `max_locations=unlimited` for custom enterprise. Greplio billing is monitored-location based, not user-seat based.
- After creating SaaSykit products/plans/prices/provider data, run `php artisan greplio:billing-readiness`. After checkout/webhook activation, run `php artisan greplio:billing-readiness --tenant=TENANT`.
- After checkout, verify tenant owner access with `php artisan greplio:tenant-access-audit --email=<customer> --tenant=<tenant> --json`. If the paid owner sees too few Greplio menu items, preview `php artisan greplio:repair-tenant-owner-access --email=<customer>` and apply with `--execute` only after confirming the planned tenant.
- Use a non-sync queue driver for staging background work when possible. Run the existing Horizon supervisor for queued work.
- Process ownership is documented in `docs/greplio-process-management.md`.
- If Horizon is enabled, `/horizon` is admin-only for authenticated SaaSykit admin users. Run Horizon through `systemd` or Supervisor as `php artisan horizon`, check it with `php artisan horizon:status`, and use `HORIZON_MEMORY_LIMIT=256` for staging unless the host requires a different value. Horizon uses the `web` guard/session stack and the admin-only gate; Greplio removes Horizon's Sentinel middleware so `dev.greplio.com` is not denied before session auth. If `Gate::forUser($admin)->allows('viewHorizon')` is true but the browser shows 401, check web middleware, session domain, APP_URL, secure cookies, browser cookies, and the runtime `horizon` middleware group.
- Configure Mail for non-production delivery. Required keys are the standard `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, `MAIL_FROM_ADDRESS`, and `MAIL_FROM_NAME` values.
- Configure Twilio only with staging/sandbox credentials before enabling SMS review requests, SMS notifications, or SMS weekly report notices. Use `TWILIO_SID`, `TWILIO_TOKEN`, and `TWILIO_FROM`, but never paste their values into UI notes.
- Configure Slack and Teams webhooks only through tenant notification/sending settings. Readiness screens must show configured/missing status, not URLs.
- Configure DataForSEO and business profile sync settings before live review/profile sync checks: `DATAFORSEO_LOGIN`, `DATAFORSEO_PASSWORD`, `DATAFORSEO_BASE_URL`, `DATAFORSEO_PINGBACK_BASE_URL`, `GREPLIO_DAILY_REVIEW_SYNC_ENABLED`, `GREPLIO_DAILY_BUSINESS_PROFILE_SYNC_ENABLED`, and `GREPLIO_DAILY_SYNC_TIME`.
- Configure Greplio AI and Location SEO settings only when staging should exercise those paths: `GREPLIO_AI_REPLY_DRAFTS_ENABLED`, `GREPLIO_REPLY_DRAFT_PROVIDER`, `GREPLIO_OPENAI_API_KEY`, `GREPLIO_LOCATION_SEO_ENABLED`, `GREPLIO_LOCATION_SEO_DAILY_ENABLED`, and related model/timeout keys.
- Run `php artisan storage:link` if public QR assets, exported files, or browser-visible storage links are needed in staging.

## Migration Readiness

- Run `php artisan migrate --force` during deploy.
- If staging is empty and no provider/database snapshot is available, do not use `migrate:fresh`, `db:wipe`, or manual table drops. Preserve a SQL dump first, then run forward-only migrations and idempotent seeders.
- Greplio migrations add tenant/location-scoped tables and nullable/defaulted settings rather than destructive table rewrites.
- Encrypted or secret-bearing settings columns are stored on tenant sending/settings records and should be displayed only as configured/missing status.
- Idempotency constraints are present for scoped reports and delivery records, including weekly report scope uniqueness and per report/user/channel weekly delivery uniqueness.
- Review migration order before deploy if staging has old Greplio data; do not manually edit historical migrations.

## Empty Staging Rebuild Checklist

True database restore requires an external provider snapshot, binlog/PITR backup, or verified SQL dump. If no yesterday backup exists locally, rebuild staging baseline without destructive commands:

1. Put the app in maintenance mode.
2. Create a current DB dump under `storage/app/backups/manual/`.
3. Run `php artisan migrate --force`.
4. Run `php artisan db:seed --class=DatabaseSeeder --no-interaction`.
5. Confirm currencies, USD, payment providers, roles, and permissions exist.
6. Create an app admin without committing or printing reusable secrets; use password reset or an operator-supplied temporary password.
7. Recreate Greplio Starter/Growth/Scale/Enterprise products, monthly flat-rate plans, USD prices, and `max_locations` product metadata.
8. Create any staging test tenant/user intentionally, then run `greplio:repair-tenant-owner-access --execute`.
9. Run `php artisan app:export-configs`, `php artisan greplio:billing-readiness --json`, and `php artisan greplio:staging-smoke-test --json`.
10. Bring the app online only after homepage/login/admin checks pass.

Do not seed provider API secrets. Configure Lemon Squeezy variant IDs manually in the admin after baseline rebuild.

## Scheduler And Commands

- Run scheduler every minute through cron or a systemd timer: `php artisan schedule:run`.
- Cron example: `* * * * * cd /root/project/greplio && /usr/bin/php artisan schedule:run >> /dev/null 2>&1`.
- Do not run both cron and a systemd scheduler timer at the same time.
- Do not start Horizon from the Laravel scheduler.
- Confirm `php artisan schedule:list` includes Greplio commands.
- Key scheduled workflows:
  - `greplio:monitor-daily`
  - `greplio:check-dataforseo-review-tasks`
  - `greplio:check-dataforseo-business-profile-tasks`
  - `greplio:send-scheduled-review-request-campaigns`
  - `greplio:send-overdue-task-reminders`
  - `greplio:send-weekly-reports`
  - location SEO sync/event/suggestion commands when enabled
- Scheduled Greplio commands use overlap protection where repeated runs could collide.

## Queue And Failure Readiness

- Horizon should be owned by `systemd` or Supervisor, not by an SSH session.
- Do not run `php artisan queue:work` as the main worker path when Horizon owns Redis queues; use it only for local/single-job diagnostics.
- Service commands: `sudo systemctl daemon-reload`, `sudo systemctl enable greplio-horizon`, `sudo systemctl start greplio-horizon`, `sudo systemctl status greplio-horizon --no-pager`, `journalctl -u greplio-horizon -f`.
- Queue workers must process DataForSEO sync jobs, Location SEO jobs, review request campaign sends, queued mail, and weekly report mail. Horizon should watch `default`, `dataforseo`, and `seo`.
- Deploy should run `php artisan horizon:terminate`; the process manager restarts Horizon with fresh code.
- Failed external sends must be checked in delivery/audit pages and failed job storage.
- Run `php artisan greplio:failed-jobs-audit --include-seo-data` and `php artisan queue:failed` during staging checks.
- Run `php artisan greplio:location-monitoring-audit --tenant=<id> --location=<id> --json` after connecting a location to confirm active/monitored status, Google identity presence, latest sync statuses, daily eligibility, and next expected action without exposing provider IDs or secrets.
- Mail diagnostics: run `php artisan greplio:mail-diagnostics`, then `php artisan greplio:mail-diagnostics --send-test-to=you@example.com`, and use `php artisan greplio:mail-diagnostics --send-test-to=you@example.com --sync` when you need to isolate SMTP handoff from queue processing.
- From address must not be `hello@example.com` or any `example.com` sender in staging.
- If Horizon shows the mail job as DONE but no email arrives, check SMTP provider logs, spam/junk, allowed sender/from address, SPF, DKIM, DMARC, port/encryption, and sender-domain alignment.
- Successful review request and weekly report sends are idempotent; reruns should not duplicate completed sends for the same recipient/channel/week.
- Tests use Mail/HTTP fakes for email, SMS, Slack, Teams, and provider calls; staging smoke checks should use sandbox recipients/endpoints.

## Manual Staging Smoke Test

- run `php artisan greplio:staging-smoke-test --json` after deploy. A `pass` result means all checked items passed; `warn` means deploy can continue with manual follow-up; `fail` means fix the failed check before launch.
- verify `php artisan horizon:status`, `php artisan schedule:list`, and admin browser access to `/horizon`.
- run `php artisan greplio:staging-smoke-test --tenant=<id-or-uuid> --json` after creating a staging tenant to include tenant-scoped Greplio counts.
- run `php artisan greplio:tenant-access-audit --email=<owner-email> --tenant=<id-or-uuid> --json` and confirm Locations, Reviews, AI replies, Risky alerts, QR assets, Brand Voice, Staff Tasks, Local SEO, and HQ Reports are visible for the tenant owner.
- confirm the customer sidebar shows `Command Center`, `Reviews`, `Alerts & Tasks`, `Review Growth`, `Locations`, `Reports`, `Team`, and `Settings`.
- confirm Reviews shows `All Reviews`, `Needs Reply`, `AI Drafts`, and `Reportable Reviews`.
- confirm Alerts & Tasks shows `Alerts`, `Risk Alerts`, `Staff Tasks`, and customer-safe `Notifications`.
- confirm Review Growth shows `QR Assets`, `Review Requests`, and `Templates`; performance remains in the hub/summary until a dedicated metrics route exists.
- confirm Locations shows `All Locations`, `Google Profiles`, `SEO Suggestions`, and `Growth Plans`.
- confirm Team is separate from Settings and follows the existing Users, Invitations, Teams, and tenant Roles config/permissions.
- confirm the Command Center shows the welcome card plus a compact `Getting started` card with links to `Setup Greplio` and `How Greplio Works`.
- confirm the main Dashboard shows `What needs attention`, recent activity, canonical Google rating, Google total reviews, new reviews, unanswered reviews, open risk alerts, pending reply drafts, open staff tasks, and profile sync status.
- confirm Google rating and Google total reviews come from the latest Business Profile snapshot. If no snapshot exists, confirm the UI says `Waiting for Business Profile sync` or `No synced Business Profile data yet` and does not show `0.00`.
- confirm synced reviews are used for recent reviews, new review activity, unanswered reviews, risks, reply drafts, and tables/lists only.
- confirm Reports uses KPI cards for current values, a line chart for review trends when enough data exists, a horizontal bar chart for location performance, simple part-to-whole distributions only when data exists, and clear empty states when data is missing.
- confirm Billing is reachable from Settings when existing billing config and permissions allow it, and that Orders, Subscriptions, and Payments remain reachable through Billing.
- confirm `How Greplio Works` is reachable from Settings, explains the product in plain business language, and stays aligned with current modules, setup order, safety copy, and navigation labels.
- for a new paid tenant such as `tomtoe6600@gmail.com`, confirm `Setup Greplio` is reachable from Command Center, the dashboard shows a compact `Finish setting up Greplio` summary with working progress and minimize behavior, the first action is `Connect Google Business Profile`, manual add is secondary under More actions, and no provider secrets appear in setup copy.
- on `Connect Google Business Profile`, search by public business/location name, select a Google suggestion, save, and confirm the user returns to Locations. Test `Save and add another location` with a second safe/fake location and confirm the form resets.
- after saving a Google location, confirm the success copy says Greplio is starting review, profile, and SEO monitoring. If provider settings are missing, confirm the copy says monitoring will start once provider settings are ready.
- run `greplio:location-monitoring-audit` for the saved location and confirm review/profile sync, SEO snapshot, SEO suggestions, risk/task/report status, provider-ready yes/no, and daily-monitoring eligibility are status-only with no secrets.
- confirm `Advanced Monitoring Settings` is hidden from normal tenant navigation; app admins/debug users can still inspect it if diagnostics require it.
- confirm Review Syncs, Profile Syncs, Business Profile snapshot internals, DataForSEO/provider/debug labels, and Advanced Monitoring Settings are hidden from normal tenant sidebar navigation and remain available through Settings > Advanced only for admin/debug users where existing gates allow access.
- confirm page subtitles explain the main navigation pages, QR assets are presented as optional/easy first growth, review requests are optional/safe to skip, SEO suggestions are advisory and not auto-posted, and AI replies are drafts requiring human review.
- create tenant and confirm dashboard loads.
- add location and verify Location list/view/edit scorecards.
- add external identity or safe fake business profile identity.
- run or simulate review sync and verify reviews appear under the tenant/location only.
- create review request campaign.
- import leads with a small staging CSV.
- configure sender settings for email, SMS, Slack, and Teams without exposing secrets.
- create QR asset and verify download/open behavior.
- invite user with location assignments.
- verify restricted user scoping for locations, reviews, tasks, notifications, reports, and scorecards.
- trigger task reminder with `greplio:send-overdue-task-reminders` in staging-safe data.
- verify notification delivery/audit records for in-app, email, SMS, Slack, and Teams paths.
- generate weekly report and run `greplio:send-weekly-reports --tenant=<id> --channels=email`.
- test weekly report notices with sandbox `--channels=sms,slack,teams` only after tenant settings/preferences are enabled.
- verify onboarding checklist completion states.
- verify location scorecards and Overview at-risk widgets.
- verify Overview data-source legend, SEO advisory copy, and AI draft/human review copy.
- verify no secrets in UI, exports, logs, delivery metadata, readiness messages, or screenshots.

## Staging Demo Data

Warning: `greplio:seed-demo-data` is for staging/manual QA only. Do not run it in production and do not add it to migrations, deployment hooks, or global seeders.

- Seed an existing staging tenant: `php artisan greplio:seed-demo-data --tenant=<id-or-uuid-or-domain>`.
- Create a clearly named demo workspace when no tenant exists: `php artisan greplio:seed-demo-data --create-tenant --email=demo-owner@greplio.test`.
- Preview without writing records: `php artisan greplio:seed-demo-data --tenant=<id-or-uuid-or-domain> --dry-run`.
- Reset only demo-marked Greplio records for the selected tenant: `php artisan greplio:seed-demo-data --tenant=<id-or-uuid-or-domain> --reset`.
- Use `--json` for CI/readiness logging; output is count/status oriented and must not include secrets.

Recommended browser walkthrough after seeding:

- Open the tenant dashboard Overview and confirm onboarding progress, location scorecards, at-risk location, tasks, notifications, review/risk/request data.
- Visit Locations and verify Healthy location, Watch location, and At-risk location show distinct scorecard states.
- Review Reviews, Review Reply Drafts, Review Risk Alerts, Reputation Tasks, Review Request Campaigns, QR Assets, Notification Deliveries, and Weekly Reports.
- Confirm demo location manager, regional manager, and compliance/read-only assignment scoping.
- Confirm notification settings show safe configured/missing states without real Slack, Teams, SMS, SMTP, DataForSEO, or OpenAI requests.

## Rollback And Residual Risk

- Roll back code using the normal deployment process; avoid manually dropping Greplio tables in staging unless staging data can be lost.
- External provider outages will appear as failed jobs, delivery audit failures, or diagnostics output; there is no separate monitoring product added here.
- Staging credentials, scheduler process supervision, queue worker process supervision, and DNS/HTTPS setup remain deployment responsibilities.
- The smoke-test command is read-only by default and does not send Mail, Twilio, Slack, Teams, or DataForSEO requests.
- The demo-data command creates and resets only explicit Greplio staging demo records for the selected tenant and does not create billing or subscription records.
