# Phase 2 verification evidence

Date: 2026-11-30. Branch `refactor/ai-gbp-manager`.

## Automated tests

```bash
php artisan test --compact
```

Result: **423 passed, 0 failed, 0 risky** (997 assertions, 47.21s).

New coverage:

- `tests/Feature/WelcomeOnboardingTest.php` — exact approved welcome copy,
  single primary action and add-location navigation.
- `tests/Feature/AiBrainTest.php` — 13-module registry including
  `communication_engagement`.
- `tests/Feature/GoogleBusinessOnboardingTest.php` — tenant-scoped location
  creation and creator assignment; per-location team creation (idempotent);
  hosted portal payload; callback reconciliation; channel selection; safe
  no-configuration state; cross-tenant denial.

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

- Active dev schema `greplio_clean`: 75 tables.
- New forward migration adds Google connection fields to `locations`.
- Preserved test user remains at 1 workspace / 0 locations and sees the new
  welcome screen.
- Temporary Phase 2 QA users/workspaces used for screenshots were deleted.

## Security checks

- Pages and callback enforce tenant membership plus location access.
- Per-location bundle.social team ids are unique.
- No OAuth token is stored in Greplio.
- Provider errors are replaced with clear customer-safe messages.
- Render paths make no provider calls.
- No legacy scheduled jobs, publishing clients or messaging clients are active.

## Verification archive

`phase2-verification-2026-11-30.zip` — sanitized communication/onboarding docs,
screenshots, browser audit, test/runtime metrics and key source files. External
checksum: `phase2-verification-2026-11-30.sha256`.
