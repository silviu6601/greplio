# Phase 2 verification evidence

Date: 2026-11-30. Branch `refactor/ai-gbp-manager`.

## Automated tests

```bash
php artisan test --compact
```

Result: **505 passed, 0 failed, 0 risky** (1,966 assertions, 58.72s).

New coverage:

- `tests/Feature/WelcomeOnboardingTest.php` — exact approved welcome copy,
  visible-location scoping and server-side create permission.
- `tests/Feature/AiBrainTest.php` — 14-module registry including
  `communication_engagement` and `ui_ux_accessibility`.
- `tests/Feature/GoogleBusinessOnboardingTest.php` — direct custom-UI OAuth payload;
  callback reconciliation; channel selection; duplicate Google location
  rejection; safe no-configuration state; cross-tenant and viewer denial.
- `tests/Feature/GoogleLocationLifecycleTest.php` — Google-first data import,
  resume/cancel, duplicate submissions, one-time callback attempts,
  disconnect/reconnect and provider error states.
- `tests/Feature/GoogleBusinessConnectionSelectionTest.php` — exact provider
  identity mapping, fallback selection, duplicate protection and stale
  connection-health reconciliation.
- `tests/Feature/LocationManagementTest.php` — confirmed removal, remote team
  cleanup, manager/viewer assignment and permission enforcement.
- `tests/Feature/BundleSocialClientTest.php` — health, disconnect/delete
  contract, 404, authentication failure and timeout behavior.
- `tests/Feature/DesignSystemTest.php` — native public/admin palette, scoped
  dashboard teal palette, Filament button state mapping, AA contrast, bold
  button labels, semantic roles and welcome typography.

All provider interactions are faked with `Http::fake`; no external call is made.

## Browser audit

Runner: `tests/browser-qa/phase2-onboarding-audit.mjs`.

Real Chromium at 390×844 and 1440×1000:

- login
- registration
- updated welcome (exact copy; exactly one `<h1>`; exactly one primary action)
- add-location onboarding
- Google Business Profile connection screen (temporary QA location, cleaned up)
- Admin AI Brain with Communication & Engagement module

Result: **12 views, 0 horizontal overflow, 0 console errors, 0 page errors,
0 CSP violations**.

## Design consistency, accessibility and interaction audit

Runner: `tests/browser-qa/design-consistency-audit.mjs`.

- 59 page views at 320, 390, 768 and 1440 CSS px: public home, login,
  registration, welcome, Google-first onboarding, Google connection,
  preserved-customer dashboard and AI Brain, plus 390/1440 dark-mode views.
- 67 real interactions: welcome primary action, no-manual-input onboarding,
  pending resumption, confirmed cancellation, light/dark keyboard, hover and disabled states,
  connect-screen navigation and dark-mode switching.
- Rendered primary background: `rgb(0, 201, 181)` (`#00C9B5`); text:
  `rgb(0, 48, 45)`. Measured h1 contrast 19.06:1, body 16.97:1, primary button
  6.86:1.
- Primary action touch target: 44px; zero unnamed interactive elements.
- 0 horizontal overflow, 0 console errors, 0 page errors, 0 CSP violations.
- Provider connection is verified by faked HTTP feature tests and was not clicked
  against a live provider.

Preserved-account browser audits:

- 10 views at 1440 and 390 CSS px.
- 9 interactions: onboarding start, resume, confirmation dismissal, confirmed
  cancellation, management icons, Google disconnect, canceled/confirmed removal
  and final welcome restoration.
- 0 overflow, console errors, page errors or CSP violations.

Evidence: `evidence/design-consistency-audit.json`,
`evidence/phase2-functional-audit.json`, `screenshots/design-*.png` and
`screenshots/phase2-functional-*.png`.

Evidence:

- `evidence/phase2-browser-audit.json`
- `screenshots/phase2-mobile-390-welcome.png`
- `screenshots/phase2-mobile-390-add-location.png`
- `screenshots/phase2-mobile-390-connect-google.png`
- `screenshots/phase2-mobile-390-ai-brain.png`
- `screenshots/phase2-mobile-390-login.png`
- `screenshots/phase2-mobile-390-register.png`
- `screenshots/phase2-desktop-1440-welcome.png`
- `screenshots/phase2-desktop-1440-add-location.png`
- `screenshots/phase2-desktop-1440-connect-google.png`
- `screenshots/phase2-desktop-1440-ai-brain.png`
- `screenshots/phase2-desktop-1440-login.png`
- `screenshots/phase2-desktop-1440-register.png`

## Style / build

- `vendor/bin/pint --dirty --format agent`: passed.
- `npm run build`: passed.
- `composer validate --no-check-publish`: valid.
- No PHPStan/Larastan was added.

## Database and onboarding state

- Active dev schema `greplio_clean`: 76 tables and 96 migrations.
- Forward migrations add `location_onboardings` and the Google-location lookup
  index.
- Preserved test user is at 1 workspace with 1 connected QA location and 0
  incomplete setups; the connected location remains available for live
  reconnect and contextual-action verification.
- Temporary Phase 2 QA users/workspaces/locations used for screenshots were
  deleted.

### Preserved account permission correction

- Root cause: the preserved workspace pivot had zero roles and
  `tenants.created_by` was null after the legacy preservation process.
- Seeded tenant roles were intact; global tenant `admin` had all 30 permissions.
- Forward repair migrations restore missing owner roles without hardcoding an
  email.
- The account now has tenant role `admin`, 30 permissions, default-workspace
  status, one connected QA location, zero pending onboarding and no platform
  super-admin privilege.
- Permission caches were flushed after correction.
- Real registration and workspace creation now assign the admin creator role
  transactionally; invited users retain their invited manager/viewer role.

See `PHASE-2-ACCOUNT-ACCEPTANCE.md` for the acceptance matrix and preserved-
account browser evidence.

## Security checks

- Pages and callback enforce tenant membership, create/manage/delete permissions
  and location access.
- Per-location bundle.social team ids are unique.
- No OAuth token is stored in Greplio.
- Provider errors are replaced with clear customer-safe messages.
- Removal, cancellation and Google disconnect use native Filament confirmation
  modals; removal explains that the public Google profile is not deleted.
- Meaningful Heroicons are paired with text labels for add, connect, reconnect,
  remove, access, disconnect, status and confirmation actions.
- Render paths make no provider calls.
- No legacy scheduled jobs, publishing clients or messaging clients are active.
- Live bundle.social smoke performed only `GET /api/v1` and authenticated team
  listing; no remote write occurred.

The requirement-by-requirement matrix is in
`PHASE-2-FUNCTIONAL-VERIFICATION.md`. Requirement 10 remains blocked for live
Google OAuth consent, so Phase 2 is not yet marked complete.

## Verification archive

`phase2-verification-2026-11-30.zip` — sanitized communication/onboarding docs,
screenshots, browser audit, test/runtime metrics and key source files. External
checksum: `phase2-verification-2026-11-30.sha256`.
