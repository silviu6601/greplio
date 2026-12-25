# Business Growth Report — implementation checklist

DEV only. No production deployment, billing change, Google write or message. Not accepted; not complete.

## Where it lives

- Pipeline: `app/Services/GrowthReport/` (collector, discovery, assessor, builder, store), `app/Jobs/GenerateGrowthReportJob.php`, `php artisan growth-report:generate {id} [--render]`
- Renderer: `resources/growth-report/render.py`, `template.html`
- Routes: `prospect/report/{token}` (`?view=evidence`, `?detailed=1`), `.../download`, `.../service-check`
- Storage: private disk `growth_reports`, one folder per report. No migration.
- Website reader: runs as `GROWTH_REPORT_BROWSER_USER` from `GROWTH_REPORT_BROWSER_DIR` (install with `scripts/install-website-reader.sh`; rerun when the reader or browser changes). A root worker without that user opens no websites. All browser connections pass a proxy that refuses private addresses. Chromium's sandbox cannot start on this server, so the unprivileged user is the containment.
- Rollback: set `GROWTH_REPORT_ENABLED=false` and restart Horizon; existing built reports keep being served until their folder is removed, after which the previous report shows.

## Requirements

| ID | Behaviour | Pass condition | Proof |
|---|---|---|---|
| GR-01 | Opening order, growth before score | positions ascend on the served page | `GrowthReportTest`, `scripts/qa-growth-report.mjs` |
| GR-02 | Opportunities show demand, market, grid result, meaning, next step | every row has them; unmeasured never called missing | QA script |
| GR-03 | Discovery of searches beyond existing rankings, one wording per intent | stored demand with provenance; duplicates removed | `GrowthReportTest` (selection), evidence view |
| GR-04 | 19 areas, five columns, score method unchanged | 19 rows in order | `GrowthReportTest`, QA script |
| GR-05 | Seven benefits visible | seven open blocks | `GrowthReportTest`, QA script |
| GR-06 | Full-width registration button, small share link, report kept through registration | button fills card; session holds report id | `GrowthReportTest`, QA script |
| GR-07 | Amenities accepted; offers, prices, slogans and claims not listed as services | 70 labelled entries | `scripts/verify-service-entries.php` (70 of 70) |
| GR-08 | Offline copy from the same snapshot, no token, no AI | works with the network off | `GrowthReportTest`, QA script |
| GR-09 | Unavailable or revoked report serves nothing; paid check is capped | 404 and 429 | `GrowthReportTest` |
| GR-11 | Business websites cannot reach private hosts or run as root | redirects to local addresses refused; local test server got no request (checked by hand on DEV) | reader script |
| GR-12 | Report files are deleted on revocation and retention purge | evidence gone after revoke | `GrowthReportTest` |
| GR-13 | Collected text cannot break rendering or fill a placeholder | hostile name renders | `GrowthReportTest` |
| GR-10 | No access link or token can be committed | hook refuses without printing the value | `CommittedSecretsGuardTest` |

## Validation set

Built: handyman, plumber, dental, restaurant, music retail, hotel, auto repair, bakery, florist (nine).
**Blocked:** the tenth (veterinary clinic) — the data provider answered "Payment Required"; its account balance is below zero.

## Reviews

Agent reviews, not independent acceptance. Factual/commercial review: 9 blockers, fixed in shared logic. Integration/security review: 4 blockers, fixed. Visual/functional review: on the final rendering.

Known and not fixed: a report copied from an earlier search of the same listing gets no growth page until it is generated; a failed build is logged but not retried; each public report adds map-scan cost under the existing public budget only; the script template still carries sample figures that are overwritten at render.

## Open for the owner

1. Top up the data provider account.
2. Approve the report prompts in the Admin AI Brain (all are versioned drafts today).
3. Approve revocation of DEV report links exposed in tracked documents (111 still working on 25 December 2026).
