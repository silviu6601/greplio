# Greplio PR Handoff

## Branch Status

- Branch: `greplio/fix-review-request-non-livewire-csv-upload`
- Latest verified pre-handoff commit: `95f0f84`
- Before opening or merging the PR, confirm the current tip with `git rev-parse --short HEAD`.
- Remote: `origin/greplio/fix-review-request-non-livewire-csv-upload`
- Full suite at release-candidate handoff: `1228 passed`.

## Feature Summary

- Tenant-scoped Greplio locations, external profile identities, business profile snapshots, reviews, review sync runs, reply drafts, risk alerts, reportability analysis, review request templates/campaigns/recipients, QR assets, reputation tasks, notifications, weekly reports, scorecards, onboarding, location assignments, and staging demo data.
- The customer sidebar now uses the hybrid Phase 1 structure: `Command Center`, `Reviews`, `Alerts & Tasks`, `Review Growth`, `Locations`, `Reports`, `Team`, and `Settings`.
- High-frequency workflows are direct sidebar subitems instead of being hidden behind hub cards: Reviews includes `All Reviews`, `Needs Reply`, `AI Drafts`, and `Reportable Reviews`; Alerts & Tasks includes `Alerts`, `Risk Alerts`, `Staff Tasks`, and `Notifications`; Review Growth includes `QR Assets`, `Review Requests`, and `Templates`; Locations includes `All Locations`, `Google Profiles`, `SEO Suggestions`, and `Growth Plans`; Reports includes `HQ Reports`.
- First-use onboarding stays available from the Command Center setup card/link and the direct `Setup Greplio` route. It uses existing tenant data for completion and makes `Connect Google Business Profile` the first action. Manual location add and DataForSEO/debug checks stay secondary under More actions.
- The Command Center shows a compact `Getting started` card next to the welcome card. It links to `Setup Greplio` and `How Greplio Works`.
- The main dashboard also shows `What needs attention`, recent activity, and KPI cards. Google rating and Google total reviews are sourced from the latest Business Profile snapshots, not from the latest synced review rows.
- Reports use simple sections: Performance, reviews, and sources/profile. It uses KPI cards for current values, a line chart for review trends when enough history exists, a horizontal bar comparison for location performance, simple part-to-whole distributions only when data exists, and tables/lists for action items.
- Team is separated from Settings. `Users`, `Invitations`, `Teams`, and tenant `Roles` obey the existing SaaSykit team, invitation, role, and permission configuration.
- Settings is limited to configuration, billing, customer documentation, and gated advanced tools: `Brand Voice`, `AI Replies`, `Industry Setup`, `Notification Preferences`, `Billing`, `How Greplio Works`, and `Advanced` when allowed.
- Existing old pages and route names remain available as direct routes for Phase 1; useful hubs remain as summaries but customers can reach common work directly from sidebar submenus.
- Technical sync pages are hidden from normal tenant sidebar navigation. App admins/debug users can reach Review Syncs, Profile Syncs, Advanced Monitoring Settings, notification audits, and alert internals from Settings > Advanced when existing gates allow it.
- Tenant-facing product help lives at `How Greplio Works` and is linked from Settings. Keep it current when modules, setup order, safety copy, or navigation labels change.
- Phase 2 should combine hub cards into polished tabs/workflows without removing the existing direct routes.
- Connecting a Google location dispatches `BootstrapLocationMonitoringJob`, which bootstraps monitoring through `LocationBootstrapService`: latest 10 reviews, business profile sync, SEO snapshot, local event discovery, SEO suggestions, notification defaults, review request templates, growth plan state, and recommended task generation where existing data supports it.
- Monitoring settings are advanced and hidden from normal tenant navigation. Greplio monitors active connected locations daily by default.
- DataForSEO review/profile processing is safe when pingbacks and `tasks_ready` polling overlap: jobs lock per task/run, skip completed runs, skip non-forced failed runs, and avoid duplicate automatic reply drafts for the same review.
- Staging commands available: `greplio:staging-smoke-test` and `greplio:seed-demo-data`.
- Billing docs: `docs/greplio-location-based-billing-audit.md` and `docs/greplio-location-based-pricing.md`.
- Billing readiness command: `php artisan greplio:billing-readiness` and `php artisan greplio:billing-readiness --tenant=TENANT`.
- Tenant role/access docs: `docs/greplio-tenant-roles-and-access.md`.
- Tenant owner access diagnostics: `php artisan greplio:tenant-access-audit --email=<customer> --tenant=<tenant> --json`.
- Location monitoring diagnostics: `php artisan greplio:location-monitoring-audit --tenant=<tenant> --location=<location> --json`.
- Tenant owner access repair: preview `php artisan greplio:repair-tenant-owner-access --email=<customer>`, apply `php artisan greplio:repair-tenant-owner-access --email=<customer> --execute`.

## Access And Permissions Summary

- HQ/admin can inspect and manage all tenant Greplio data, settings, assignments, requests, reports, tasks, notifications, and diagnostics.
- SaaSykit app admin roles are separate from tenant/customer roles. A paid Greplio tenant owner should not need app admin access for tenant dashboard modules.
- The SaaSykit tenant `admin` role is Greplio's Owner / HQ Admin role and should expose the MVP tenant modules after checkout, including empty-state Locations before any location assignment exists.
- Regional/location managers are scoped to assigned locations unless granted broader tenant permissions.
- Staff users can work allowed tasks and location records.
- Read-only/compliance users can inspect allowed records and audit trails without operational mutation.
- Unassigned tenant users should not see location-scoped records without view-all permissions or explicit assignments.

## Notification Channels

- In-app inbox and delivery audit rows are supported.
- Email, SMS, Slack, and Teams are controlled by tenant settings/preferences.
- Readiness and UI surfaces must show configured/missing or sanitized status, not provider secrets.
- Tests use fakes; staging QA should use sandbox recipients/endpoints only.

## Background Jobs And Scheduler

- Queue workers process DataForSEO review/profile sync jobs, location bootstrap follow-up jobs, SEO jobs, scheduled review request campaign jobs, mail, notifications, and weekly reports.
- Process management details are in `docs/greplio-process-management.md`.
- Horizon should run as a separate `systemd` or Supervisor-owned process and process `default`, `dataforseo`, and `seo`.
- Scheduler must run every minute through cron or a systemd timer and include Greplio monitor, DataForSEO task polling, scheduled campaign sending, overdue task reminders, weekly reports, and optional Location SEO commands.
- Horizon is not started by the scheduler. Run `php artisan horizon:terminate` after deploy so the process manager restarts it with fresh code.
- Horizon can be used where already enabled by the deployment. `/horizon` is admin-only, check it with `php artisan horizon:status`, and prefer `HORIZON_MEMORY_LIMIT=256` for staging. If the Horizon gate passes in Tinker but the browser returns 401, check web middleware, session domain, APP_URL, secure cookies, and browser cookies.
- Mail delivery diagnostics are available with `php artisan greplio:mail-diagnostics`, `php artisan greplio:mail-diagnostics --send-test-to=you@example.com`, and `php artisan greplio:mail-diagnostics --send-test-to=you@example.com --sync`.

## Staging Deploy Command Flow

1. `php artisan migrate --force`
2. `php artisan storage:link` if QR/public storage assets are needed.
3. `php artisan greplio:staging-smoke-test --json`
4. Confirm queue worker or Horizon supervisor is running.
5. Confirm `php artisan schedule:list` contains Greplio scheduled commands.
6. After selecting a tenant, run `php artisan greplio:staging-smoke-test --tenant=<id-or-uuid-or-domain> --json`.

## Empty Staging DB Recovery

If staging data is empty and no verified yesterday backup exists locally, true DB restore is not possible from the app server alone. Do not run `migrate:fresh`, `db:wipe`, or destructive SQL. Preserve a current dump, run forward-only migrations, run `DatabaseSeeder`, recreate only required Greplio billing baseline records, and create staging users/tenants intentionally.

Minimum rebuild commands:

1. `php artisan migrate --force`
2. `php artisan db:seed --class=DatabaseSeeder --no-interaction`
3. Create the app admin with an operator-supplied temporary password or password reset flow.
4. Recreate Greplio products/plans/prices and `max_locations` metadata.
5. `php artisan greplio:repair-tenant-owner-access --email=<owner> --execute --json`
6. `php artisan app:export-configs`
7. `php artisan greplio:billing-readiness --json`
8. `php artisan greplio:staging-smoke-test --json`

Provider secrets and Lemon Squeezy variant IDs must be configured manually in admin or environment-specific configuration, never committed or pasted into docs/logs.

## Demo Data Command Flow

1. Preview: `php artisan greplio:seed-demo-data --create-tenant --dry-run`
2. Seed: `php artisan greplio:seed-demo-data --create-tenant --email=demo-owner@greplio.test`
3. Seed existing tenant: `php artisan greplio:seed-demo-data --tenant=<id-or-uuid-or-domain>`
4. Reset selected demo tenant data only: `php artisan greplio:seed-demo-data --tenant=<id-or-uuid-or-domain> --reset`

## Known Limitations

- Staging credentials, DNS, HTTPS, scheduler supervision, queue/Horizon supervision, failed-job monitoring, and log retention remain environment-owned.
- Greplio billing limits are monitored-location based through product metadata `max_locations`; SaaSykit user-seat billing is not used for Greplio location limits.
- Weekly report PDFs are email-only; SMS, Slack, and Teams weekly reports are summary notices.
- Demo data is staging/manual QA only and creates no billing or subscription records.
- Provider outage alerting is limited to failed jobs, delivery audit records, diagnostics output, and logs.
- From address must not be `hello@example.com` in staging. If a mail job is DONE but not received, check SMTP provider logs, spam/junk, allowed sender/from address, SPF/DKIM/DMARC, port/encryption, and sender-domain alignment.
- Review-request support resources remain intentionally hidden from primary navigation and are reached through campaign/settings flows.
- Manual browser verification is still recommended for Filament table action menus, modal copy, and responsive layouts.
- Manual browser verification should confirm missing profile snapshots show `Waiting for Business Profile sync`, review rows are labeled as synced review data, SEO suggestions are advisory, and AI reply text is presented as a draft requiring human review.

## Manual QA Checklist

- Log in as the paid tenant owner for `tomtoe6600@gmail.com` and confirm the sidebar shows `Command Center`, `Reviews`, `Alerts & Tasks`, `Review Growth`, `Locations`, `Reports`, `Team`, and `Settings`.
- Confirm Reviews shows `All Reviews`, `Needs Reply`, `AI Drafts`, and `Reportable Reviews`.
- Confirm Alerts & Tasks shows `Alerts`, `Risk Alerts`, `Staff Tasks`, and customer-safe `Notifications`.
- Confirm Review Growth shows `QR Assets`, `Review Requests`, and `Templates`; performance remains inside the hub/summary until a dedicated metrics route exists.
- Confirm Locations shows `All Locations`, `Google Profiles`, `SEO Suggestions`, and `Growth Plans`.
- Confirm Team is separate from Settings and that `Users`, `Invitations`, `Teams`, and `Roles` appear only when the existing SaaSykit config and permissions allow them.
- Confirm `Setup Greplio` is not a top-level sidebar entry and remains reachable from the Command Center setup card/link.
- Confirm the Command Center shows both the welcome card and compact `Getting started` card, with links to `Setup Greplio` and `How Greplio Works`.
- Confirm the main Dashboard shows `What needs attention`, recent activity, Google rating, Google total reviews, new reviews, unanswered reviews, open risk alerts, pending reply drafts, open staff tasks, and profile sync status.
- Confirm Google rating and total reviews use the latest Business Profile snapshot. If no snapshot exists, confirm the UI says `Waiting for Business Profile sync` or `No synced Business Profile data yet`, not `0.00`.
- Confirm Reports labels `Business Profile snapshot`, `Synced reviews`, `Advisory`, and `Draft`; trends use a line chart, location comparisons use a bar chart, and missing/insufficient data shows empty-state copy instead of a misleading chart.
- Confirm `Billing` is reachable from Settings when billing config and permissions allow it, and that Orders, Subscriptions, and Payments remain reachable from Billing.
- Confirm `How Greplio Works` is reachable from Settings and explains Greplio in plain customer language, including first steps, QR assets, optional review requests, advisory SEO suggestions, draft AI replies, staff tasks, reports, alerts, and monitored-location billing.
- With no locations, confirm the dashboard shows one compact `Finish setting up Greplio` summary with progress, `Open setup guide`, and minimize behavior. The first setup action is `Connect Google Business Profile`, manual add is secondary, and the plan location limit is shown on the setup guide.
- On `Connect Google Business Profile`, confirm the search field tells the customer to start typing the public business/location name or address. Saving redirects to Locations. `Save and add another location` saves and clears the form for the next location.
- After saving a connected location, confirm the success message says Greplio is starting review, profile, and SEO monitoring. Run `greplio:location-monitoring-audit` and confirm statuses are sanitized and daily monitoring is eligible.
- After DataForSEO pingbacks arrive, run `greplio:location-monitoring-audit --tenant=<id> --location=<id> --json` and confirm duplicate active review/profile sync counts are zero. Older failed runs are usually safe to leave alone when a newer completed run exists.
- Confirm `Advanced Monitoring Settings` is not visible to a normal tenant owner and is available only for intended app-admin/debug diagnostics.
- Confirm Review Syncs, Profile Syncs, Business Profile snapshot internals, DataForSEO/provider/debug labels, and Advanced Monitoring Settings are not visible in normal tenant sidebar navigation but remain accessible to admin/debug users through Settings > Advanced when existing gates allow it.
- Confirm `Setup Greplio` labels required, recommended, optional, and safe-to-skip steps. QR assets are optional/easy first growth, review requests are optional/safe to skip, SEO suggestions are advisory, and AI replies are drafts requiring human review.
- Log in as HQ/admin and inspect Overview, onboarding progress, scorecards, locations, reviews, drafts, alerts, tasks, notifications, reports, and request flows.
- Inspect Healthy, Watch, and At-risk demo locations.
- Create or review a safe review request campaign with sandbox/fake recipients only.
- Inspect QR assets and public storage behavior if storage is linked.
- Complete, reopen, and escalate a reputation task.
- Inspect notification inbox and delivery audit sanitized sent/skipped/failed rows.
- Test regional/location manager assignment scoping.
- Test read-only/compliance visibility and confirm mutation actions are hidden.
- Run a selected-tenant weekly report check; use email for PDF validation and sandbox summary channels for SMS/Slack/Teams.
- Confirm no secrets appear in UI, docs, logs, screenshots, exports, readiness output, notification metadata, or delivery errors.

## Rollback And Safety Notes

- Keep `.env` and all provider secrets out of git.
- Do not commit generated PDFs, screenshots, build artifacts, `node_modules`, or `vendor` changes.
- Reset staging demo data with `greplio:seed-demo-data --tenant=<id-or-uuid-or-domain> --reset`.
- Use `greplio:staging-smoke-test` for read-only readiness before enabling provider workflows.
- Avoid real provider sends during QA unless explicitly using sandbox credentials and staging-safe endpoints.

## Recommended PR Title

Greplio MVP release candidate readiness

## Recommended PR Body

Summary:
- Adds Greplio MVP/staging readiness documentation and PR handoff notes.
- Adds safe staging smoke and demo data command coverage.
- Confirms tenant-scoped Greplio workflows, notification/readiness surfaces, scorecards, onboarding, weekly reports, and role-scoped browser QA paths.

Verification:
- Focused Greplio readiness tests passed.
- `vendor/bin/pint --dirty --format agent`
- `git diff --check`
- Full suite passed at release-candidate handoff.

Safety:
- No `.env` changes.
- No provider secrets committed.
- Demo data is staging/manual QA only.
- No billing/subscription demo records are created.
