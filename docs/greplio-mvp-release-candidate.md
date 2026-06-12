# Greplio MVP Release Candidate Handoff

## Scope

Greplio is ready for staging release-candidate validation on top of SaaSykit Tenancy. This handoff summarizes supported MVP surfaces, staging setup, safe QA flow, and known limitations. Do not place real SMTP, Twilio, Slack, Teams, DataForSEO, OpenAI, payment, customer, patient, or client secrets in docs, screenshots, logs, issue notes, or demo data.

## Current MVP Feature Map

- Locations: tenant-scoped location records, profile identity links, location view/edit pages, and location assignment scoping.
- Location bootstrap: once a Google location is connected, Greplio automatically queues initial review, profile, SEO, suggestion, notification, template, growth-plan, and task-readiness work.
- Reviews/sync: Google/DataForSEO-oriented review sync runs, tenant/location scoped reviews, provider-safe diagnostics, and raw payload sanitization paths.
- Reply drafts: deterministic/local and configured AI reply draft flows, approval states, publish preparation, and manual-published marking without posting externally.
- Risk alerts: review risk classification, risk alert records, Greplio alerts, notification routing, and resolved/open status handling.
- Reportability: review reportability analysis, policy source readiness, analysis events, and safe diagnostics.
- Review requests: templates, campaigns, recipient import/selection, compliance checks, scheduled campaign sends, and safe opt-out handling.
- QR assets: review request QR/front-desk assets tied to tenant/location review links.
- Tasks/escalation: reputation tasks, overdue reminders, escalation metadata, completion tracking, and assignment routing.
- Notifications/inbox/audit: in-app inbox, delivery audit rows, related-record resolution, sanitized failure reasons, and notification preferences.
- Email/SMS/Slack/Teams delivery: configured through tenant settings/preferences; tests use fakes and staging should use sandbox endpoints only.
- Weekly reports: tenant/location-scoped reports, email PDF delivery, and SMS/Slack/Teams summary notices.
- Location scorecards: Overview, location table, location view, and location edit scorecards based on reviews, risk, tasks, requests, notifications, and profile readiness.
- Onboarding checklist: setup progress for locations, profile identity, sync, request sender, campaigns, QR asset, notification preferences, team, assignments, and completed tasks.
- Location assignments/invitations: assigned manager/read-only scoping, invitation readiness, and tenant membership checks.
- Staging smoke/demo commands: `greplio:staging-smoke-test` and `greplio:seed-demo-data`.

## Role And Access Matrix

| Role | General access |
| --- | --- |
| HQ/admin | Can see all tenant locations and Greplio records, manage settings, review requests, assignments, onboarding, reports, tasks, notifications, and diagnostics. |
| Regional/location manager | Can generally see assigned locations and related reviews, scorecards, tasks, notifications, reports, and safe actions allowed by tenant permissions. |
| Staff | Can generally work assigned tasks and review allowed location data without global tenant administration. |
| Read-only/compliance | Can inspect allowed locations, reviews, alerts, reports, notifications, and audit trails without mutating operational flows. |
| Unassigned tenant user | Should not see location-scoped Greplio records unless granted view-all permissions or explicit assignments. |

## Required Staging Setup

- App/runtime: staging app config, database, cache, session, queue, and HTTPS/DNS owned by the environment.
- Queue worker: run a non-sync worker or Horizon supervisor for review sync jobs, campaign sends, mail, notifications, and reports.
- Scheduler cron: run Laravel scheduler every minute and confirm Greplio scheduled commands are present.
- Storage link: run `php artisan storage:link` if browser-visible QR assets, exports, or public storage files are needed.
- Mail: configure non-production delivery before email review requests, notifications, or weekly report PDFs.
- Twilio: configure sandbox/staging SMS credentials only before SMS paths are enabled.
- Slack/Teams webhooks: configure only through tenant settings and show configured/missing status, not URLs.
- DataForSEO/business profile sync: configure provider categories only when staging should exercise live review/profile sync.
- Missing provider settings should not block location creation; the UI should say monitoring starts once provider settings are ready.

## Staging Command Flow

1. Deploy code and run `php artisan migrate --force`.
2. Run `php artisan storage:link` if public assets are needed.
3. Run `php artisan greplio:staging-smoke-test --json`.
4. Seed demo data with `php artisan greplio:seed-demo-data --create-tenant --email=demo-owner@greplio.test`.
5. Re-run `php artisan greplio:staging-smoke-test --tenant=<id-or-uuid-or-domain> --json`.
6. Confirm `php artisan schedule:list` includes Greplio commands.
7. Confirm queue processing with the staging queue worker or Horizon supervisor.
8. Use `php artisan greplio:seed-demo-data --tenant=<id-or-uuid-or-domain> --dry-run` to preview and `php artisan greplio:seed-demo-data --tenant=<id-or-uuid-or-domain> --reset` to remove only demo-marked data.

## Manual QA Script

- Log in as HQ/admin and open the dashboard.
- Run through onboarding checklist actions and confirm completed/pending states.
- Inspect Overview for onboarding progress, location scorecards, at-risk location, tasks, notifications, review/risk/request data.
- Inspect Location view/edit scorecards for Healthy location, Watch location, and At-risk location.
- Connect a Google location and run `php artisan greplio:location-monitoring-audit --tenant=<id> --location=<id> --json` to confirm automatic monitoring status without secrets.
- Check Reviews, Reply Drafts, Risk Alerts, and Reportability surfaces.
- Create a review request campaign using staging-safe recipients; send only through sandbox/fake channels.
- Inspect QR assets and browser-visible/download behavior if storage is linked.
- Create, complete, reopen/escalate, and review an overdue reputation task.
- Inspect notification inbox and delivery audit rows for sent/skipped/failed sanitized states.
- Test restricted regional/location manager scoping against assigned and unassigned locations.
- Test read-only/compliance visibility and confirm mutation actions are unavailable.
- Run a weekly report for the selected tenant; use email for PDF validation and summary-only sandbox checks for SMS/Slack/Teams.
- Confirm no secrets appear in UI, exports, logs, screenshots, readiness output, notification metadata, or delivery errors.

## Known Limitations

- Staging credentials, DNS, HTTPS, scheduler supervision, queue/Horizon supervision, failed-job monitoring, and log retention remain environment-owned.
- Weekly report PDFs remain email-only; SMS, Slack, and Teams weekly report deliveries are summary notices.
- The demo seed command does not create billing or subscription records.
- Staging demo data is for manual QA only and must not be wired into migrations, deploy hooks, or production seeders.
- Provider outage alerting is limited to failed jobs, delivery audit records, diagnostics output, and application logs.
- Review-request support resources remain intentionally hidden from primary navigation and are reached from campaigns/settings flows.
- Manual browser verification is still recommended for Filament table action menus, modal copy, and responsive layouts.

## Rollback And Safety Notes

- Reset demo data with `php artisan greplio:seed-demo-data --tenant=<id-or-uuid-or-domain> --reset`.
- Keep `.env` and all provider secret values out of git.
- Tests use Mail, HTTP, notification, SMS, Slack, Teams, and provider fakes where external sends are covered.
- During QA, keep external provider sends disabled unless using sandbox credentials and staging-safe recipients/endpoints.
- Prefer `greplio:staging-smoke-test` for read-only readiness checks before enabling provider workflows.

## Related Runbooks

- `docs/greplio-staging-deploy-readiness.md`
- `docs/greplio-operations-readiness.md`
- `docs/greplio-mvp-readiness.md`
