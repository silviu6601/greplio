# Greplio — BIG CHUNK 1 Persistent Acceptance Checklist

Owner: Greplio engineering. Update after each work item; do not mark an item
done unless it was actually verified in the running application or test suite.

## Environment

- [x] PHP/Composer/Node/npm dependencies installed and idempotent.
- [x] Chromium installed for Playwright.
- [x] MySQL, Redis, nginx, PHP-FPM and Horizon running.
- [x] DEV application reachable at https://dev.greplio.com.

## Regression

- [x] Full PHPUnit suite green (670 passed, 0 failed) after fixing the test
      bootstrap. Root cause: `ScoringIntelligenceLifecycleTest` used
      `RefreshDatabase`, wiping the shared seeded testing database mid-suite.
- [x] Pint (pass).
- [x] Composer validation (valid).
- [x] Vite production build (pass).

## Intelligence

- [x] Localized commercial keyword discovery (country/language/locality aware).
- [ ] AI Brain preference for business-specific search terms with deterministic
      fallback (reduce hardcoded category translation dependence). Search
      intelligence still uses the deterministic category-term fallback; the
      adaptive discovery path is not yet wired end-to-end.
- [x] Country-level keyword demand labelled separately from local Maps demand.
- [x] Evidence-driven 30-day management plan with benefit and approval fields.
- [x] Explainable readiness score with neutral unknowns and no arbitrary photo
      count rewards.
- [x] Bounded geographic ranking scan service, command and heatmap rendering
      implemented and unit-tested.
- [x] Live bounded geographic scan executed for The Berghoff Restaurant
      (5 coordinate points, 1000m radius) and rendered in HTML and PDF.
- [x] Live Scoring Intelligence research grounded against actually retrieved
      sources (run 157, source_count=1, no_change=true).
- [x] Scoring Intelligence evaluation, approval, activation, rollback and
      re-activation lifecycle recorded.

## Customer-facing report

- [x] Premium HTML growth audit with score, opportunities, prepared
      improvements, competitor comparison, demand charts and calculator.
- [x] Geographic ranking heatmap rendering (renders only when real
      coordinate observations exist).
- [x] Seven representative HTML/PDF reports re-rendered (v5) from real
      snapshots; report rendering verified at 320/390/768/1440 with zero
      overflow and zero console/page errors. Image-level visual inspection
      remains dependent on independent review because this environment cannot
      render images directly.
- [x] ALL-IMAGES.jpg and BEFORE-AFTER.jpg regenerated from actual rendered PDF
      pages.

## Functional acceptance

- [x] Public audit journey script available and parameterized by business.
- [x] Playwright journey at 320/390/768/1440 with valid PDF download verified
      (issues=[], errors=[], overflow=0).
- [ ] Duplicate submission prevention, refresh/resume, failed/expired/revoked
      states verified.
- [ ] Live connected journey (Google consent) verified. Human-dependent gate.

## Delivery

- [x] App and evidence repositories pushed for V5 (app 848dcc3f, evidence 8a3b0a8).
- [x] V5 evidence ZIP built with SUMMARY.txt, ALL-IMAGES.jpg, BEFORE-AFTER.jpg,
      reports, screenshots, sanitized traces, cost ledger, regression results.
- [x] Archive size, SHA-256, integrity and secret-scan results recorded for V5.
