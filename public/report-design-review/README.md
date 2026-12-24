# Growth report design review (2026-12-24)

Status: awaiting owner comparison and independent visual review. Not self-accepted.

| ID | Requirement | Result | Evidence |
| --- | --- | --- | --- |
| DR-01 | Inspect V2.1, V2.2.3, V3.0.1, Package 1 | Done | index.html |
| DR-02 | Standalone HTML, same verified 10x10 data | Done; no external requests from file:// | package-1.html, v2-2-3.html, qa.json |
| DR-03 | Map, competitors, recommendations, calculator, questionnaire | Exercised at 1440 and 390; Package 1 limits listed in index.html | qa.json, screenshots/ |
| DR-04 | Map counts match retained scans (16/56/23/5, 0/5/7/88, 0/0/0/100) | Pass | qa.json |
| DR-05 | No new provider scans, no PDFs, earlier versions unchanged | Met | git diff |

Regression tests: tests/Feature/OwnerFirstReportV3Test.php (5 passed).
Data provenance: public/design-v2-2-3-vlad-growth-report/evidence/. Package 1 same-data render takes other stored fields from report 665 (20 December) in a rolled-back transaction.
Real DEV data was used; no authenticated customer journey applies to this public report. The BrightLocal percentages in Package 1 were not re-verified.
Rebuild: OUT=<dir> php artisan tinker --execute 'require base_path("scripts/render-report-design-review.php");' then node scripts/package-report-design-review.mjs <dir>.
p1-original-before-fix.html (the pre-fix render) cannot be rebuilt from the fixed code.
