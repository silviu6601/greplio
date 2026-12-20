# R5 limitations

## External gates (not closed in this package)

- Shared DEV deployment (`https://dev.greplio.com`) resolves to Cloudflare in
  this environment; no authorized SSH origin or deployment credentials are
  provisioned locally, so the Weekly Summary HTTP 500 could not be repaired on
  the shared DEV database. Local migrations and a manual cycle are functional
  proof only. See `deployment-evidence/README.md`.
- No live Google writes, review replies, posts, offers, events, photo
  publication or customer messages were performed. External publication
  remains disabled.
- Stripe test-mode lifecycle and the ARPU root-cause investigation are not
  completed in this package. The order-dependent
  `MetricServiceTest::test_average_revenue_per_user` failure is preserved and
  remains unrelated to this work.
- Visual acceptance requires a vision-capable reviewer; this environment has
  no image-input support, so screenshots were not independently inspected.
- Recurring provider reads are disabled by default
  (`weekly_manager.provider_refresh_enabled=false`) to avoid uncontrolled
  external calls. The orchestration records them as `deferred` honestly.

## Evidence classification

- Radiant 10×10 ranking data: REAL PUBLIC PROVIDER DATA (retained from R4.1).
- Corrected report HTML/PDF: LOCAL APPLICATION QA over retained real data.
- Print materials: SIMULATED CONNECTED PROFILE (Radiant public place id used as
  an isolated QA destination, never claimed as the live NeoQRcode listing).
- Monthly/weekly service tests: SYNTHETIC QA FIXTURE.
