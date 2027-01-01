# GROWTH-05.1.1 — delivery evidence

- Branch: `feature/customer-dashboard`
- Environment: `https://dev.greplio.com` (production PHP-FPM)
- Verification business: location 106, tenant 1, "Dental Clinic Demo Postify", Iași, Romania
- Operator: automated Playwright browser using the authorized QA account

## Files

- `REQUIREMENTS.md` — every numbered leaf requirement from the original prompt.
- `ACCEPTANCE-MATRIX.md` and `acceptance-matrix.json` — one row per leaf requirement.
- `INVESTIGATION.md` — root causes and minimum necessary changes.
- `report.html` / `report.pdf` — standalone evidence report.
- `dev-walkthrough/walkthrough.json` — 36 authenticated DEV captures with overflow/error results.
- `dev-walkthrough/screenshots/` — 1440/768/390/320 px screenshots for the nine affected screens.
- `manifest.json` — indexed evidence files.
- `checksums.sha256` — per-file SHA-256.
- `greplio-growth-05-1-1-evidence.zip` — downloadable archive.

## Verification results

- PHPUnit: 1610 tests, 9305 assertions, 0 failures.
- Pint: passed.
- DEV browser: 0 horizontal overflow, 0 console errors, 0 page errors; the only failed request was
  the blocked Google Analytics beacon.
- Real AI test: DeepSeek Flash (`deepseek` / `deepseek-flash`) generated a Romanian description;
  execution history recorded task, prompt version, model, outcome and estimated cost 0.000056.
- Live Google publication: BLOCKED. `services.profile_optimization.public_write_enabled` is off and
  no real Google write was performed.

Published report and ZIP:
https://dev.greplio.com/growth-05-1-1-evidence/
