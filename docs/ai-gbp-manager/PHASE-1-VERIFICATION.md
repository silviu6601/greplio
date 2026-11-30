# Phase 1 verification evidence

Date: 2026-11-30. Branch `refactor/ai-gbp-manager`.

All checks were executed against the isolated development/test schemas. No
production table was modified, no external provider was called and no public
message or post was sent.

## Environment

| Check | Result |
| --- | --- |
| Active dev database | `greplio_clean` |
| Dev tables | 75 |
| Test database | `greplio_testing` (separate; `phpunit.xml`) |
| Test user | `tomtoe6600@gmail.com` exists |
| Password hash vs legacy dev row | identical |
| Dev tenants for test user | 1 (fresh workspace) |
| Dev locations for test user | 0 (welcome state) |
| Legacy production schema | `greplio` untouched (4 tenants / 12 locations for this user) |

## Automated tests

```bash
php artisan test --compact
```

Result: **415 passed, 0 failed, 0 risky** (960 assertions, 36.80s).

Focused new coverage:

- `tests/Feature/WelcomeOnboardingTest.php` — empty welcome, one-action
  feedback, simple location list, preserved-user onboarding.
- `tests/Feature/LocationAccessTest.php` — multi-location assignment,
  cross-tenant rejection, admin/member visibility, outsider denial.
- `tests/Feature/AiBrainTest.php` — registry rendering, non-admin denial,
  idempotent seeding.
- `tests/Feature/PasswordRecoveryTest.php` — reset request page, reset-link
  notification and a full token-based password reset.
- Existing SaaSykit auth, registration, password recovery, tenant/permission,
  billing, admin and dashboard tests remain green.

## Style and build

- `vendor/bin/pint --dirty --format agent`: passed.
- `npm run build`: passed (Vite 7; existing Filament assets, no new UI
  framework).
- `composer validate --no-check-publish`: `composer.json is valid`.

## Route / schedule / queue safety

| Check | Result |
| --- | --- |
| Routes | 204 |
| Scheduled commands | 5 (SaaSykit sitemap, metrics, subscription reminders/cleanup/seat sync) |
| Greplio provider/AI scheduled commands | 0 |
| Jobs in `app/Jobs` | 0 |
| Redis Greplio queues | empty |
| Horizon | running on current code |
| Obsolete ntfy / plain queue services | disabled |

No DataForSEO, bundle.social, OpenAI or other legacy publishing/messaging
client remains in `app/`, `routes/` or `config/`.

## Browser audit

Runner: `tests/browser-qa/phase1-foundation-audit.mjs`.

Real Chromium, 390×844 and 1440×1000:

- login
- registration
- password-recovery request
- preserved test user welcome / initial experience
- administration home
- Admin AI Brain

Result: 12 views, **0 horizontal overflow, 0 console errors, 0 page errors,
0 CSP violations**. The audit performs no AI generation, publishing, messaging
or billing action. The temporary admin used for the audit was deleted
afterwards; customer credentials are read from `.env` and never printed.

Evidence:

- `screenshots/mobile-390-login.png`
- `screenshots/mobile-390-register.png`
- `screenshots/mobile-390-password-reset.png`
- `screenshots/mobile-390-welcome.png`
- `screenshots/mobile-390-admin.png`
- `screenshots/mobile-390-ai-brain.png`
- `screenshots/desktop-1440-login.png`
- `screenshots/desktop-1440-register.png`
- `screenshots/desktop-1440-password-reset.png`
- `screenshots/desktop-1440-welcome.png`
- `screenshots/desktop-1440-admin.png`
- `screenshots/desktop-1440-ai-brain.png`
- `evidence/phase1-browser-audit.json`

## Security cleanup

- Two `.env.save` copies inside ignored review bundles were shredded.
- `public/review` (~146 MB of web-accessible legacy artifacts) was emptied
  except its `.gitignore`.
- Legacy storage review/marketing artifacts (~550 MB) and review bundles were
  moved out of the active tree to
  `/root/backups/greplio-phase1-artifacts-2026-11-30/`.
- `.gitignore` blocks `.env.save`, `docs/old greplio env/` and `.browser-qa/`.
- The verification archive is secret-scanned before publication; it contains no
  `.env`, database dump, credential, customer data or private screenshot.

## Verification archive

`phase1-verification-2026-11-30.zip` — sanitized docs, measurements,
screenshots and browser audit JSON. External checksum:
`phase1-verification-2026-11-30.sha256`.
