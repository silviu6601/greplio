# Greplio R5.1 — core completion evidence

Implementation record, not an acceptance verdict. Greplio does not self-accept.

- Branch: `refactor/ai-gbp-manager`
- Starting SHA: `321ae10532e7860ded2f2a647e1785ad26cdeb97`
- Tested implementation SHA: see `../` commit after `git commit` (recorded in
  `RELEASE-CHECKPOINTS.md` and `requirement-matrix.md`)
- Evidence date: 2026-12-20

## What changed

1. Ranking/report scope (R5.1-01): the customer-facing report now uses one
   authoritative dated measurement per keyword and grid configuration. The
   "Who appears most" table, the business's own row and the same-category
   comparison all use the canonical 10x10 follow-up (100 points) with explicit
   denominators. Historical 7x7 and the 10x10 baseline remain visible only as
   separate history. Stale pooled figures (153/347, 298/347, five-scan
   competitor scope) are gone from HTML and PDF.
2. Monthly report period semantics (R5.1-04): work is attributed to immutable
   lifecycle event timestamps (prepared, approved, submitted, verified,
   failed) with a separate current-outstanding block; ranking uses as-of-period
   observations.
3. Monthly growth focus (R5.1-02): declined, deferred, superseded and
   insufficient-evidence rows are excluded; owner decisions and prepared
   actions are traced in the selected focus chain.
4. Entitlement (R5.1-05): only the configured Greplio AI Manager product grants
   entitlement; zero quantity grants zero locations; unrelated products never
   grant; dispatch is queued and re-validated at worker execution time.
5. Print materials (R5.1-06): business names are wrapped to measured pixel
   width with shrink-to-fit; long single-token names no longer overflow the
   poster or table-tent PNG.
6. ARPU regression: the order-dependent `MetricServiceTest` fixture is isolated
   without changing billing calculations. Full suite is green.

## Evidence map

- HTML: [radiant-r5.1-report.html](html/radiant-r5.1-report.html)
- PDF: [radiant-r5.1-report.pdf](pdf/radiant-r5.1-report.pdf)
- Recomputable JSON: [radiant-r5.1-measurement.json](json/radiant-r5.1-measurement.json)
- Tests: [test-logs/](test-logs/)
- Costs: [costs.json](costs.json)
- Limitations and external gates: [limitations.md](limitations.md)
- Requirement matrix: [requirement-matrix.md](requirement-matrix.md)

## Data classifications used

- RETAINED REAL PROVIDER DATA: the two genuine Radiant 10x10 scans and the
  three historical 7x7 scans were retained from earlier deliveries; no paid
  provider calls were repeated for this presentation correction.
- LOCAL APPLICATION QA: rendered report HTML/PDF and deterministic service
  tests were produced in the local application.
- SYNTHETIC QA FIXTURE: entitlement, monthly attribution and print wrapping
  tests use isolated factories.

No live Google writes, review replies, posts, offers, events, photo
publications, customer messages, Stripe charges or production changes were
performed.
