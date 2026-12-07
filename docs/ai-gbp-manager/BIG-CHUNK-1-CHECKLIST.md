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
- [ ] Pint (run after every PHP change).
- [ ] Composer validation.
- [ ] Vite production build.

## Intelligence

- [x] Localized commercial keyword discovery (country/language/locality aware).
- [ ] AI Brain preference for business-specific search terms with deterministic
      fallback (reduce hardcoded category translation dependence).
- [x] Country-level keyword demand labelled separately from local Maps demand.
- [x] Evidence-driven 30-day management plan with benefit and approval fields.
- [x] Explainable readiness score with neutral unknowns and no arbitrary photo
      count rewards.
- [ ] Real bounded geographic ranking scan and heatmap (requires a
      coordinate-bearing business and authorized provider budget).

## Customer-facing report

- [x] Premium HTML growth audit with score, opportunities, prepared
      improvements, competitor comparison, demand charts and calculator.
- [ ] Geographic ranking heatmap rendering (blocked on real observations).
- [ ] Six representative HTML/PDF reports re-rendered and visually inspected.
- [ ] ALL-IMAGES.jpg and BEFORE-AFTER.jpg regenerated from real artifacts.

## Functional acceptance

- [x] Public audit journey script available and parameterized by business.
- [ ] Playwright journey at 320/390/768/1440 with valid PDF download verified.
- [ ] Duplicate submission prevention, refresh/resume, failed/expired/revoked
      states verified.
- [ ] Live connected journey (Google consent) verified. Human-dependent gate.

## Delivery

- [ ] App and evidence repositories pushed.
- [ ] Evidence ZIP built with SUMMARY.txt, ALL-IMAGES.jpg, BEFORE-AFTER.jpg,
      reports, screenshots, sanitized traces, cost ledger, regression results.
- [ ] Archive size, SHA-256, integrity and secret-scan results recorded.
