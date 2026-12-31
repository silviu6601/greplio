# GROWTH-04.2 — Clean Start, Competitor Intelligence and Actionable Growth Manager

Evidence directory for the clean-start execution of the growth workflow on the connected DEV
business **Dental Clinic Demo Postify — Iași, Romania — Location 106**.

## Status

Work is **not complete**. The live provider run is partially blocked:

- Google Ads keyword endpoints returned DataForSEO `50301` (`3rd Party API Service Unavailable`) for
  `search_volume`, `keywords_for_keywords` and `keywords_for_site`. The collector records this as
  unavailable instead of fabricating demand, and the report continues.
- Nine Google Maps `task_post` tasks for `dental clinic near me` (3×3 screen grid) are still
  `40601` (task handed, not yet enqueued) at the provider. The scheduled recovery pass keeps
  polling them; nothing is repurchased.

## Tested revision

- Application commits: `008b884a` then `3afc14a6` on `feature/customer-dashboard`.
- Pushed to `origin/feature/customer-dashboard`.

## Key results so far

- Clean reset executed for location 106 only: 42 growth opportunities, 79 actions, 15 owner
  questions, 16 growth plans, 1 weekly cycle cleared; 46 business facts, the Google connection and
  all provider/AI audit history preserved.
- New analysis report 677 collected from scratch: 10 API keyword suggestions, 19 competitor Maps
  records, 23 discovery rows, 1 listing read, 0 reviews returned for the demo listing, 10 posts
  observed, website read confirmed as the `Hosting Manage` placeholder.
- Deterministic `competitor_gaps` are now persisted in the observation and rendered on the
  Competitor Intelligence screen (6 gaps on the retained-data US QA location 80).
- Full PHPUnit: 1577 tests, 9189 assertions, 0 failures. Pint clean.
- Local Playwright: Competitor Intelligence renders at 1440 and 390 with 0 page errors.
- Signed-in DEV Playwright journey passes; the new gap section is not yet visible on DEV because
  the deployment lags the pushed branch.

## Files

- [Reset report](RESET-REPORT.md)
- [Execution trace](EXECUTION-TRACE.md)
- [Existing-component reuse matrix](REUSE-MATRIX.md)
- [Limitations](LIMITATIONS.md)
- `html/growth-04-2-competitors.html` — local application-generated Competitor Intelligence page.
- `screenshots/growth-04-2-competitors-*.png` — 1440 and 390 px captures.
