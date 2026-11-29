# Database Audit

Date: 2026-11-30. MySQL 8.4.13 at 127.0.0.1:3306.

## Schemas

| Schema | Tables | Applied migrations |
| --- | --- | --- |
| `greplio` | 194 | 236 (all migration files) |
| `greplio_testing_lv` | 130 | 171 |

`phpunit.xml` points tests at a separate `greplio_testing` database with
`array` cache/queue and `array` mailer, so test runs do not mutate `greplio`.

## Key row counts (`greplio`)

| Table | Rows |
| --- | --- |
| tenants | 58 |
| users | 21 |
| tenant_user | 21 |
| locations | 64 |
| reviews | 442 |
| social_connections | 14 |

## Schema landscape (representative)

SaaSykit foundation: tenants, users, tenant_user, roles, permissions, teams,
invitations, subscriptions, plans, products, orders, invoices, transactions,
discounts, blog, roadmap, announcements, currencies, email/payment/verification
providers, two-factor, one-time-passwords.

Greplio domain (the bulk of the 194 tables): locations, external location
identities, social connections/workspaces/destinations, reviews, review sync
runs, review reply drafts/approvals/events, review risk alerts, reportability
analyses, business profile snapshots/sync runs, Google profile health/issues,
local visibility, content ideas, customer issues/recovery playbooks, alerts and
notification deliveries/preferences, brand voice, autonomy policies, staff
schedules/tasks, weekly/monthly reports, agency tables, and the marketing
platform tables.

## Observations

- The schema is far larger than a clean SaaSykit baseline and carries significant
  accumulated Greplio V1 domain surface that the clean restart intends to
  simplify.
- Both `greplio` and `greplio_testing_lv` hold similar Greplio tables; the
  testing schema is stale (171 vs 236 migrations).
- Historical migrations must not be edited; any cleanup uses forward migrations.
- `failed_jobs` and `jobs` tables exist and may hold pending work; the scheduler
  must be disabled in any isolated runtime before cleanup.

## Preservation

The full consistent dump is in the encrypted backup and was restore-verified
(see BACKUP-VERIFICATION.md). No tables were dropped or truncated during Phase 0.
