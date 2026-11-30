# Phase 2C — Turquoise brand and design-system verification

Date: 2026-11-30. Branch: `refactor/ai-gbp-manager`.

## Result

The public website, authentication, customer dashboard and admin panel now use
one exact turquoise palette derived from `#00C9B5`. The palette is maintained in
`config('app.brand_palette')` and mirrored in `resources/css/colors.css`.

Primary buttons use `#00C9B5` with dark teal `#00302D` text in both light and
dark modes. Links use `primary-700` on light surfaces and `primary-300` on dark
surfaces. Hover, keyboard focus, selected navigation, icons and active controls
use coordinated shades from the same palette. Semantic success, warning,
danger and information colours are unchanged.

The existing dark logo artwork was recolored from purple to `primary-700`.
Legacy purple gradients, utility classes and inline fallbacks were removed.

## Verification

- PHPUnit: **431 passed, 0 failed, 0 risky**, 1,330 assertions, 39.96s.
- Pint: passed.
- Composer validation: passed.
- `npm run build`: passed.
- `git diff --check`: clean.
- Chromium: 36 views, 26 interactions, 320/390/768/1440, with dark-mode welcome
  and admin views at 390 and 1440.
- Rendered primary background: `rgb(0, 201, 181)`.
- Rendered primary text: `rgb(0, 48, 45)`.
- Primary button contrast: 6.86:1.
- Keyboard focus: `:focus-visible`, solid 2px outline.
- Horizontal overflow: 0.
- Console errors: 0.
- Page errors: 0.
- CSP violations: 0.

No provider, email, SMS or public publishing action was performed.

## Preserved test account

`tomtoe6600@gmail.com` now has one workspace and zero locations, matching the
fresh Phase 1/2 onboarding requirement. Four unconnected QA locations from
earlier browser passes were removed from the isolated `greplio_clean` database.
The user record and password hash were preserved. The user can immediately see
the welcome screen and **Add your first location** action after login.

Temporary Phase 2C browser users, workspaces and locations were deleted after
the audit.

## Remaining limitations

- Live bundle.social OAuth/team creation still requires an approved test team.
- Manual screen-reader, zoom/reflow and full WCAG 2.2 AA review remain required.
- Credential rotation and Git-history remediation remain owner-deferred.

## Evidence

- `DESIGN-SYSTEM.md`
- `evidence/design-consistency-audit.json`
- `evidence/design-metrics.txt`
- `evidence/design-runtime.txt`
- `evidence/design-tests.txt`
- `evidence/design-secret-scan.txt`
- `screenshots/design-*.png`
- `phase2-verification-2026-11-30.zip`
