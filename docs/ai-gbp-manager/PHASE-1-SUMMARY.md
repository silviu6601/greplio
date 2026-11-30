# Phase 1 — Clean Restart and SaaS Foundation

Date: 2026-11-30. Status: **verified complete**. No production data was deleted;
the legacy implementation and its artifacts remain in the encrypted Phase 0
backup and Git history.

## Outcome

The old Greplio product is removed from the active application. What remains is
a small SaaSykit foundation (auth, registration, password recovery, tenancy,
teams, roles, invitations, billing, Filament admin and account surfaces) plus:

- a tenant-scoped `Location` foundation and a minimal location-level access
  model (`location_user` with manager/viewer access);
- a mobile-first welcome screen with one primary action: **Add your first
  location**;
- a minimal Admin **AI Brain** registry and versioned prompt table (no prompts
  or AI features exist yet).

The preserved account `tomtoe6600@gmail.com` keeps its original password hash
and authentication identity. Its old four tenants / twelve locations are not
carried into the new dev database; it now starts in one fresh workspace with
zero locations and sees the same welcome screen as a new customer.

## Before / after

Measured on the active codebase and development database.

| Metric | Before (legacy) | After (Phase 1) |
| --- | --- | --- |
| Application PHP files | 1,015 | 481 |
| Application lines of code | 125,082 | 35,760 |
| Services | 211 | 48 |
| Models | 107 | 56 |
| Console commands | 87 | 8 |
| Jobs | 10 | 0 |
| Filament PHP files | 318 | 166 |
| Migrations | 164 | 91 |
| Test files | 289 | 78 |
| Routes | 293 | 204 |
| Scheduled commands | 15 | 5 |
| Direct Composer dependencies | 51 | 50 (no PHPStan/Larastan) |
| Database tables (dev) | 194 | 75 |
| Test result | 160 failed / 4,681 passed | 415 passed / 0 failed (960 assertions, 36.80s) |

## Removed

- `app/Services/Greplio` (164 files), `app/Jobs/Greplio`,
  `app/Http/Controllers/Greplio`, `app/Support/Greplio`, `app/Mail/Greplio`.
- All Greplio domain models (reviews, locations V1, social, brand voice,
  business profile, reports, reputation, alerts, review requests, AI replies,
  marketing, etc.) and their dead relations on retained models.
- 76 Greplio migrations, 64 Greplio factories, Greplio seeders and legacy views.
- 76 Greplio console commands plus 4 non-prefixed Greplio commands; all legacy
  scheduler entries and queued-job processing paths.
- Greplio Filament dashboard resources/pages/widgets, routes, config
  (`config/greplio.php`, provider credentials, logging channel).
- PHPStan and Larastan (`phpstan.neon`, Composer dependencies, instructions).
- 214 Greplio tests and 5 Greplio-modified test files.
- 37 obsolete Greplio product/operations documents, 4 legacy email templates
  and 2 DataForSEO test fixtures that no retained code references.
- ~700 MB of legacy review/marketing artifacts from `public/review` and
  `storage/app/...` were moved out of the active tree
  (`/root/backups/greplio-phase1-artifacts-2026-11-30/`); the two stray
  `.env.save` copies were securely shredded. They are no longer web-accessible.

## Preserved / reused

- SaaSykit auth, registration, password recovery, tenancy, invitations, teams,
  roles/permissions, billing (plans, products, orders, subscriptions,
  invoices, transactions, discounts), Filament admin/dashboard, blog, roadmap,
  announcements and Livewire auth/checkout components.
- Laravel infrastructure: queues, Horizon, scheduler, mail, Sanctum,
  Socialite, Telescope (dev), deployment config.
- Payment/verification provider clients and SaaSykit services.
- Existing `.env` (backed up), application key and working credentials.
- The preserved test-account password hash, with a fresh workspace.

## New foundation

- `locations` (tenant-scoped) and `location_user` (`manager`/`viewer`) plus
  `LocationAccessService`; tenant admins see all tenant locations, members see
  assigned locations, cross-tenant assignment is rejected.
- Minimal AI Brain: `ai_brain_features` (12 seeded modules) and
  `ai_brain_prompts` (versioned, empty); Admin → AI Brain registry page.
- Dashboard shows the welcome/one-action state when the tenant has no
  locations, and a simple location list when it does.
- `AGENTS.md` completion workflow no longer references removed review-bundle
  commands.

## Database

- New isolated development schema `greplio_clean` (75 tables) migrated from the
  91 current migrations and seeded with SaaSykit essentials + AI Brain modules.
- Test account `tomtoe6600@gmail.com` copied with the identical password hash,
  attached to one fresh tenant ("Tom Toe Workspace", 0 locations).
- Production `greplio` (4 tenants / 12 locations for the test user) and the
  stale `greplio_testing_lv` schema were left untouched.

## Runtime

- Scheduler now contains only 5 SaaSykit commands; no Greplio provider jobs.
- Redis Greplio queues are empty; Horizon is running on current HEAD.
- Obsolete `greplio-ntfy.service` and the redundant plain
  `greplio-queue.service` are stopped and disabled. `greplio-scheduler.timer`
  remains active.

## Verification

- `php artisan test --compact`: **415 passed, 0 failed** (960 assertions,
  36.80s) on the isolated `greplio_testing` schema.
- `vendor/bin/pint --dirty --format agent`: passed.
- Browser audit (real Chromium, 390px and 1440px): login, registration,
  password recovery, preserved user welcome, admin and AI Brain — 12 views, 0 horizontal
  overflow, 0 console/page errors, 0 CSP violations.
- Screenshots and the JSON audit are in `screenshots/` and `evidence/`.

## Known limitations

- "Add your first location" is an informational action; the Google Business
  Profile discovery/connection workflow is Phase 2.
- Team-to-location assignment and location-scoped invitation pre-assignment are
  deferred.
- The exposed `.env.save` remains in Git history; credential rotation and
  history remediation are deferred by owner instruction.
- Off-host backup replication remains manual.

## Remaining security risks

- Git history still contains the exposed legacy `.env.save` until the owner
  performs rotation/remediation. Active-tree copies were removed and future
  `.env.save` files are Git-ignored.
- Provider/debug wording must stay out of customer UI.
