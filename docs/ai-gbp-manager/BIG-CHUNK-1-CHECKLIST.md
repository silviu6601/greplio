# Greplio — BIG CHUNK 1 Persistent Acceptance Checklist

Owner: Greplio engineering. Update after each work item; do not mark an item
done unless it was actually verified in the running application or test suite.

## Environment

- [x] PHP/Composer/Node/npm dependencies installed and idempotent.
- [x] Chromium installed for Playwright.
- [x] MySQL, Redis, nginx, PHP-FPM and Horizon running.
- [x] DEV application reachable at https://dev.greplio.com.

## Regression

- [x] Full PHPUnit suite green (673 passed, 0 failed) after fixing the test
      bootstrap. Root cause: `ScoringIntelligenceLifecycleTest` used
      `RefreshDatabase`, wiping the shared seeded testing database mid-suite.
- [x] Pint (pass).
- [x] Composer validation (valid).
- [x] Vite production build (pass).

## Intelligence

- [x] Localized commercial keyword discovery (country/language/locality aware).
- [x] AI Brain preference for business-specific search terms with deterministic
      fallback. Adaptive `keyword_discovery` is the primary path through the
      Admin AI Brain local_search module; the category dictionary remains the
      fallback and is validated by `discoverQueries`.
- [x] Country-level keyword demand labelled separately from local Maps demand.
- [x] Evidence-driven 30-day management plan with benefit and approval fields.
- [x] Explainable readiness score with neutral unknowns and no arbitrary photo
      count rewards.
- [x] Bounded geographic ranking scan service, command and heatmap rendering
      implemented and unit-tested.
- [x] Geographic scan provider budget reservation and settlement wired through
      ProspectBudgetService with max point/radius/depth enforcement.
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
- [x] V6 evidence ZIP built and pushed (app c04801ad, evidence e054818) with
      adaptive keyword comparison, geo scan budget reconciliation, full cost
      reconciliation, and the unseen Blue Bottle Coffee report.
- [x] V7 premium UI/UX evidence built and pushed (app a00b7632, evidence
      44f9988) with the connected Dental Clinic Demo Postify report, circular
      readiness gauge, semantic opportunity cards, improved calculator,
      redesigned PDF, and connected search-demand authorization fix.
- [x] V8 actual prepared-work evidence built and pushed (app 6dc05496,
      evidence 627a1f5): business description, services, categories,
      attributes, Google posts, photo shot list and review growth plan are now
      generated and displayed from authorized evidence.
- [x] V8 typography/score pass pushed (app c972bd6a, evidence 66bfa42):
      near-black primary text, 15px body, semibold headings, score-first
      circular gauge with red/amber/green ranges, and 0 overflow at all
      viewports.
- [x] V9 local-visibility-first pass pushed (app dfe2fa1e, evidence 960da4e):
      deterministic Local Visibility percentage, ranking metrics, top-3/top-10
      coverage, provider-failure exclusion, and Profile Optimization retained
      as the secondary diagnostic.
- [x] V10 automatic geographic visibility pass pushed (app 84419896, evidence
      5ec4627): 3-keyword, 9-point geographic scans now run automatically in
      public and connected audits with verified coordinates and budget limits.
- [x] V11 competitive report pass pushed (app 1d2dfa56, evidence 9778a0c):
      removed the speculative revenue calculator from HTML and PDF,
      consolidated the duplicate Local Visibility score into one prominent
      gauge, reduced customer actions to Activate ($99/mo) and Download PDF
      with a sticky desktop business summary, and made prepared work
      category-aware so healthcare phrasing is no longer applied to
      non-healthcare businesses (photo shot list, Google posts and attributes).
- [x] V12 adaptive intelligence and premium layout pushed: PreparedWorkService
      now uses the Admin AI Brain prepared_work_generation prompt as its primary
      path with deterministic grounding/validation and a conservative fallback;
      the report uses a persistent desktop sidebar with a prominent Local
      Visibility gauge and exactly two customer actions; the 30-day plan was
      replaced with a concise service explanation; and the PDF gained a
      prominent semantic-color visibility score.
