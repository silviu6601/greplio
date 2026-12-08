# Greplio — UI/UX Inventory

Method: programmatic layout/function checks (zero horizontal overflow, element
presence, valid PDF) are reported as verified. Image-level visual acceptance is
NOT claimed (Codex/DeepSeek cannot interpret screenshots); it is pending
independent ChatGPT review. Screenshots are full-resolution for independent
inspection in `screenshots/`.

## Screens and status

| Screen | Route | Status | Evidence |
| --- | --- | --- | --- |
| Homepage | `/` | IMPLEMENTED, programmatic layout verified | `screenshots/home-*.png` |
| Prospect access (DEV code gate) | `/prospect-access` | IMPLEMENTED | `screenshots/prospect-access-*.png` |
| Public audit entry | `/free-business-analysis` | IMPLEMENTED, autocomplete verified | `screenshots/public-search-*.png` |
| Business selection | same page | IMPLEMENTED | `screenshots/public-selection-*.png` |
| Audit processing (Livewire progress) | same page | IMPLEMENTED | `public-journey` scripts |
| Completed public report | `/prospect/report/{token}` | IMPLEMENTED, 0 overflow | `screenshots/report-*.png` |
| PDF | `/prospect/report/{token}/pdf` | IMPLEMENTED, valid `%PDF-` | `reports/*.pdf` |
| Login / register | `/login`, `/register` | IMPLEMENTED (SaaSykit) | `screenshots/login-*.png`, `register-*.png` |
| Checkout | `/checkout/plan/{slug}` | IMPLEMENTED BUT UNVERIFIED (no plan) | route 302 |
| Customer dashboard | `/dashboard/{tenant}` | IMPLEMENTED (UI) | `screenshots/dashboard-*.png` |
| Location management | `/dashboard/{tenant}/locations` | IMPLEMENTED | `screenshots/locations-*.png` |
| Connect Google | onboarding | IMPLEMENTED | `screenshots/connect-google-*.png` |
| Profile optimization | `/dashboard/{tenant}/locations/{l}/profile` | IMPLEMENTED (UI) | `screenshots/profile-*.png` |
| Profile guard | `/dashboard/{tenant}/locations/{l}/guard` | IMPLEMENTED (UI) | `screenshots/guard-*.png` |
| Admin AI Brain | `/admin/ai-brain` | IMPLEMENTED | `screenshots/ai-brain-*.png` |
| Admin prospect desk | `/admin/prospect-desk` | IMPLEMENTED | `screenshots/prospect-desk-*.png` |

## Verified programmatic properties

- Zero horizontal overflow at 320/390/768/1440 on the public report and the
  historical journey exports (see `tests/` report.json files in `reports/`).
- `issues=[]`, `consoleErrors=[]`, `pageErrors=[]` in the stored
  `free-audit-journey-*` run records.
- Persistent primary action (Activate AI Manager) is sticky in the report sidebar
  on desktop and present on mobile.
- Exactly two customer actions on the report: Activate ($99/mo) and Download PDF.

## Pending visual acceptance

- Typography, colour tokens, dark mode, spacing, icon usage, and accessibility
  details follow `docs/ai-gbp-manager/UI-UX-PRINCIPLES.md` and
  `DESIGN-SYSTEM.md`, but independent visual confirmation has not been performed
  in this environment.

## Existing screenshot coverage (reused, not regenerated)

- `docs/ai-gbp-manager/screenshots/` holds 200+ screenshots across Phase 1-5 and
  the design-system pass at 320/390/768/1440.
- `storage/app/greplio/exports/free-audit-journey-*` hold rendered public report
  screenshots + PDFs for dental, LA (marketing), roto (plumbing) and v15-report
  (Blue Bottle coffee).
- Curated copies are in `screenshots/`.
