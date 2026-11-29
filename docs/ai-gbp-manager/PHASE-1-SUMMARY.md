# Phase 1 — Clean Restart and SaaS Foundation

Date: 2026-11-30. Status: complete pending independent verification. No
production data was deleted; the legacy implementation remains in Git backups.

## Outcome

The old Greplio product was removed from the active application, leaving a clean,
minimal SaaSykit foundation with a mobile-first welcome/onboarding screen. The
preserved test account (`tomtoe6600@gmail.com`) authenticates with its existing
credentials and lands on a fresh "Welcome to Greplio" screen with one primary
action: Add your first location.

## Before / after

| Metric | Before | After |
| --- | --- | --- |
| Application PHP files | 1015 | 476 |
| Application lines of code | 125,082 | 35,654 |
| Services | 211 | 47 |
| Models | 107 | 54 |
| Console commands | 87 | 8 |
| Jobs | 10 | 0 |
| Filament files | 318 | 165 |
| Migrations | 164 | 89 |
| Tests | 289 | 75 |
| Routes | 293 | 203 |
| Scheduled commands | 15 | 5 |
| Composer packages | 51 | 50 |
| Database tables (dev) | 194 | 72 |

## Removed

- `app/Services/Greplio` (164 files), `app/Jobs/Greplio`, `app/Http/Controllers/Greplio`,
  `app/Support/Greplio`, `app/Mail/Greplio`.
- All Greplio domain models (Review*, Location* legacy, Social*, BrandVoice*,
  BusinessProfile*, WeeklyReport*, Reputation*, AlertNotification*, GreplioAlert*,
  StaffWorkingSchedule*, IndustryOnboarding*, AiReply*, BundleReview*, etc.).
- 76 Greplio migrations, 64 Greplio factories, Greplio seeders, and legacy views.
- 76 Greplio console commands (incl. `Greplio/` subdirectory) and 4 non-prefixed
  Greplio commands.
- Greplio Filament dashboard resources, pages, and widgets; Greplio routes,
  schedules, config (`config/greplio.php`, DataForSEO/OpenAI/bundle.social config,
  greplio logging channel).
- PHPStan and Larastan (`phpstan.neon` deleted, composer deps removed).
- 214 Greplio tests and 5 Greplio-modified test files.
- The exposed `docs/old greplio env/.env.save` is kept in history (remediation is
  deferred per instruction) but is not part of the active implementation.

## Preserved / reused

- SaaSykit foundation: auth, registration, password recovery, tenancy,
  invitations, teams, roles/permissions, billing (subscriptions, orders,
  transactions, invoices, plans, products, discounts), Filament admin and
  dashboard, Livewire checkout/roadmap/auth components.
- Laravel infrastructure: queues, Horizon, scheduler, mail, Sanctum, Socialite,
  Telescope, deployment config (`deploy.php`, `docker/`, `infrastructure/`).
- Payment/verification provider clients and SaaSykit services.
- The existing `.env` (backed up, DB_DATABASE switched to the clean dev database).
- The preserved test account identity and password hash.

## New minimal foundation

- `Location` model, migration, and factory (tenant-scoped) for the multi-location
  foundation; a `locations` table with `tenant_id` FK and `name`.
- A clean Filament welcome page (`app/Filament/Dashboard/Pages/Dashboard.php`) and
  mobile-first Blade view showing "Welcome to Greplio" and "Add your first location".
- Simplified page-help registry (`HasPageHelp`) covering only retained pages.
- Reverted Greplio modifications to `TenantService`, `Users`, `InvitationResource`,
  and the dashboard panel provider.

## Database

- New isolated dev database `greplio_clean` (72 tables) migrated from the 89
  SaaSykit + locations migrations and seeded with SaaSykit essentials.
- Test account `tomtoe6600@gmail.com` copied with its original password hash into
  `greplio_clean`, attached to a fresh tenant ("Tom Toe Workspace", 0 locations).
- Production `greplio` and `greplio_testing_lv` schemas were left untouched.

## Verification

- `php artisan test --compact`: 403 passed, 0 failed (931 assertions, ~45s).
- `vendor/bin/pint --dirty`: clean.
- Browser QA (Playwright, real credentials): login, registration, welcome, and
  admin flows rendered successfully at 390px and 1440px. The preserved test user
  landed on `/dashboard/{tenant}/dashboard` containing "Add your first location".
- `composer validate`: valid. `php artisan route:list`, `schedule:list`,
  `migrate:status` verified.

## Screenshots

Under `docs/ai-gbp-manager/screenshots/`: login, registration, welcome, and admin
at mobile-390 and desktop-1440 widths.

## Known limitations

- "Add your first location" shows a "coming soon" notification; the Google
  Business Profile discovery/connection workflow is Phase 2.
- The exposed `.env.save` remains in Git history (remediation deferred by user).
- Off-host backup replication remains a manual step.

## Remaining security risks

- Git history still contains the exposed `.env.save` credentials until manual
  rotation and remediation are performed by the owner.
- Provider/debug wording must remain out of customer UI (enforced going forward).
