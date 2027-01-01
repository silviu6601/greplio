# REVIEW-INDEX — Phase 1 through Phase 5

Follow the [master roadmap](MASTER-ROADMAP.md) for release order and the
[checkpoint register](RELEASE-CHECKPOINTS.md) for the active decision.
Historical package IDs below retain their original meaning.

Branch: `refactor/ai-gbp-manager`. Date: 2026-12-01.

## AI-ROUTING-01: DeepSeek standard and owner lock (2026-12-30): awaiting review

- On DEV, checked signed in. Private-data AI operations run on DeepSeek since the owner's later decision (see README). Not independently accepted.
- `evidence/ai-routing-01/README.md`. Report: https://dev.greplio.com/ui-review/ai-routing-01-2026-12-30/index.html
- ZIP and checksum: `ai-routing-01-2026-12-30.zip` (signed DEV download).

## Business Twin 03.2: business intelligence foundation (2026-12-30): not complete

- On DEV. Open: unattended daily run, live review reply, administrator view of original responses, part of the task evaluations.
- `evidence/business-twin-03-2/README.md`. Screens: https://dev.greplio.com/ui-review/business-twin-03-2-2026-12-30/index.html

## Business Twin 03.1: business intelligence accuracy (2026-12-30): not complete

- On DEV. Accuracy fixes checked signed in; automatic daily run, live review drafts and the administrator view are open.
- `evidence/business-twin-03-1/README.md`. Screens: https://dev.greplio.com/ui-review/business-twin-03-1-2026-12-30/index.html
- ZIP and checksum: `business-twin-03-1-2026-12-30.zip` (signed DEV download).

## Onboarding 02 and Business Twin 02 (2026-12-29): not complete

- On DEV. No live Google connection or DataForSEO acquisition verified; paid spending is paused on DEV.
- Requirement table: `BUSINESS-TWIN.md`. Screens: https://dev.greplio.com/ui-review/onboarding-02-2026-12-29/index.html
- ZIP and checksum: `onboarding-02-2026-12-29.zip` (signed DEV download).

## Business Twin 01 (2026-12-29): not complete

- On DEV with fixtures and empty-state browser proof. Live Google and DataForSEO verification blocked.
- `evidence/business-twin-01/README.md`

## Welcome screen and sidebar before the first business (2026-12-29)

- Status: on DEV, awaiting owner acceptance.
- Welcome screen uses the normal heading and one white card. The full sidebar shows with no business; each
  item opens `start/{feature}`. Code: `Dashboard`, `BusinessNeeded`, `CustomerNavigation`. Tests:
  `CustomerDashboardTest::test_the_sidebar_is_complete_before_the_first_business` and
  `…test_the_empty_screens_give_way_once_a_business_exists`. Full suite 1408 passed.
- DEV: isolated QA account at 320/390/768/1440 and the businesses-present QA accounts at 390/1440, no
  overflow or console errors.

## Package 01 business onboarding and Google integration (2026-12-29)

- Status: on DEV, awaiting independent and owner acceptance. Package 02 not started.
- Notes, requirement table and provider capabilities: `PACKAGE-01-ONBOARDING-GOOGLE.md`.
- Screens: https://dev.greplio.com/ui-review/package-01-2026-12-29/index.html
- Not proven: real Google sign-in and a real new analysis (paid collection paused).

## Simple vertical layout and typography (2026-12-29)

- Permanent rule, see "Layout and typography" in `docs/ai-gbp-manager/UI-UX-PRINCIPLES.md`. On DEV,
  awaiting independent review. Not accepted.
- Before and after: https://dev.greplio.com/ui-review/simple-layout-2026-12-29/index.html

## White content surfaces (2026-12-29)

- Permanent rule, see "Surfaces" in `docs/ai-gbp-manager/UI-UX-PRINCIPLES.md`. On DEV, awaiting independent
  visual and functional review. Not accepted.
- Before and after: https://dev.greplio.com/ui-review/white-surfaces-2026-12-29/index.html
- Computed colours at 320/390/768/1440: page `#F7F7F8`, no unfilled box or field. Kept tinted: the ranking
  map cells and status messages. 100 of 100 interaction checks, 1389 tests.
- Not reachable with the QA account (403, not inspected): roles, teams, referrals, referral rewards, create workspace.

## UI table standard (2026-12-29)

- On DEV, awaiting owner and independent acceptance. `docs/ai-gbp-manager/UI-TABLE-STANDARD.md`,
  screenshots in `docs/ai-gbp-manager/evidence/ui-table-standard-2026-12-29/`.

## Package 00 UI/UX foundation (2026-12-29)

- Completion round done on DEV; PASS / BLOCKED / NOT VERIFIED per requirement in
  `docs/ai-gbp-manager/PACKAGE-00-UI-FOUNDATION.md`. Awaiting owner and independent acceptance.
- Screenshots and ZIP are in protected storage; signed links are delivered to the owner directly.

## Package 08 Continuous Growth Intelligence (2026-12-28)

Final operational closure: see the OC table in the package document. One approved live check
(USD 0.03375) passed. Open: DEV admin verification, live connected-profile walk-through, knowledge
effect for five modules. Not self-accepted. The lines below record earlier stages.

Final operational acceptance: see the FA table in the package document. Live purchase, DEV admin
and connected-profile checks remain open. Not self-accepted.

- On DEV, no purchases, awaiting owner review. Not accepted.
- `docs/ai-gbp-manager/PACKAGE-08-CONTINUOUS-GROWTH-INTELLIGENCE.md`; signed links are delivered to the owner directly.
- Independent review: final code revision `f1af773f`, no open blockers, one minor wording item open.
- Not verified: DEV admin pages, live paid renewal, connected-profile handoff, genuine historical comparison.

## Business Growth Report execution (2026-12-27)

- Status: ten reports generated on DEV, spending paused, awaiting owner acceptance. Not accepted.
- Checklist and requirement matrix: `docs/ai-gbp-manager/evidence/final-business-growth-report/`
- Reports, reconciliation and signed links are delivered to the owner directly and are not recorded here.

## DataForSEO cost control and adaptive measurement (2026-12-27)

- Status: on DEV, spending paused, closure estimate awaiting owner approval. Not accepted.
- `docs/ai-gbp-manager/evidence/adaptive-geography/` (paid validation, historical comparison, closure estimate, independent review)
- `docs/ai-gbp-manager/GEOGRAPHIC-MEASUREMENT.md`
- Signed links are delivered to the owner directly and are not recorded here.

## DataForSEO cost investigation (2026-12-27)

- Status: DEV paid requests paused; correction on DEV branch, migration not applied; awaiting owner. Not accepted.
- Report: `docs/ai-gbp-manager/evidence/dataforseo-cost/FORENSIC-REPORT.md`
- Task-level breakdown and signed links are in protected storage.

## Business Growth Report — application implementation (2026-12-25)

- Status (27 December, ffcf7f2c): on DEV, not complete and not accepted. Tenth report and new measurements blocked by the data provider balance; retention decision open. Exposed links revoked; reviewed prompts active on DEV only.
- Checklist: `docs/ai-gbp-manager/evidence/final-business-growth-report/README.md`
- Reports and evidence are in protected storage; access links are delivered to the owner directly and are not recorded here.

## FINAL-CANDIDATE-02.3.5 — service validation and report corrections (2026-12-25)

- Status: two agent reviews found no blockers; awaiting owner approval and independent ChatGPT review. Not accepted.
- Checklist: `docs/ai-gbp-manager/evidence/final-candidate-02-3-5/README.md`
- Reports and evidence are in protected storage; access links are delivered to the owner directly and are not recorded here.

## FINAL-CANDIDATE-02.3.4 — customer-facing quality and commercial intelligence (2026-12-25)

- Status: agent reviews found no blockers; minor items open; awaiting owner approval and independent ChatGPT review. Not accepted.
- Checklist: `docs/ai-gbp-manager/evidence/final-candidate-02-3-4/README.md`
- Reports and evidence are in protected storage; access links are delivered to the owner directly and are not recorded here.

## FINAL-CANDIDATE-02.3.3 — commercial intelligence and accuracy, standard 1.7 (2026-12-25)

- Status: agent reviews of the final revision found no blockers; minor items open; awaiting owner approval. Not accepted.
- Checklist: `docs/ai-gbp-manager/evidence/final-candidate-02-3-3/README.md`
- Reports and evidence are in protected storage; access links are delivered to the owner directly and are not recorded here.

## FINAL-CANDIDATE-02.3.2 — assessment standard 1.7 (2026-12-24)

- Status: not accepted. The independent agent review fails the dental and retail reports and passes four with fixes.
- Reports are in protected storage; the access link is delivered to the owner directly and is not recorded here.
- Evidence (private repository): https://github.com/silviu6601/dentalpostify-evidence/tree/main/greplio-final-candidate-02-3-2
- The 02.1, 02.2 and 02.3 public folders were moved to protected storage, so their older links below return 404.

## FINAL-CANDIDATE-02.2 — assessment standard 1.4 (2026-12-24)

- Report: https://dev.greplio.com/design-final-candidate-02-2-vlad-growth-report/index.html
- Review index: https://dev.greplio.com/design-final-candidate-02-2-vlad-growth-report/review.html
- Checklist and gaps: `docs/ai-gbp-manager/evidence/assessment-1.4/README.md`
- Proposed; awaiting independent review and owner approval.

## Business Growth Report Package 1 — production integration (2026-12-23)

- Implemented `resources/views/components/prospects/report-content-v3.blade.php`
  and made the public report route render the owner-first V3.0.1 design from
  existing report-presentation data. The previous detailed technical report
  remains available at the same URL with `?detailed=1`.
- Added deterministic `customerDecisionFactors()` and `v3Headline()` methods in
  `ProspectReportPresentation`, and bumped `ReportSnapshot` presentation
  version to 16.
- Added focused feature tests in
  `tests/Feature/OwnerFirstReportV3Test.php`; 4 tests passed.
- Genuine 10×10 evidence: a fresh application-generated report for Vlad was
  completed by the real pipeline. Browser QA passed at 1440/768/390/320 with
  10 sections, 100 map cells, no overflow or browser errors.
- Remaining mandatory gap: fresh reports for the independent plumber, dental,
  restaurant and performing-well controls are not complete; the benchmark
  pipeline was still processing the second business when this pass ended.
- Evidence:
  `docs/ai-gbp-manager/evidence/package-1-production/2026-12-23-owner-first-integration/`.
- STOP for independent review and owner acceptance. Production replacement is
  not authorized.

## Business Growth Report V3.0.1 — owner-first refinement (2026-12-23)

- Full live V3.0.1 report:
  https://dev.greplio.com/design-v3-0-1-vlad-growth-report/index.html
- V3.0 baseline (unchanged):
  https://dev.greplio.com/design-v3-0-vlad-growth-report/index.html
- V2.2.3 data reference (unchanged):
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/index.html
- Commit-pinned report HTML:
  https://raw.githubusercontent.com/silviu6601/greplio/2e49c3cebefbe92d2aa32f12de91ff7781c80b2c/public/design-v3-0-1-vlad-growth-report/index.html
- Factual verification:
  https://raw.githubusercontent.com/silviu6601/greplio/2e49c3cebefbe92d2aa32f12de91ff7781c80b2c/public/design-v3-0-1-vlad-growth-report/evidence/factual-verification.md
- Browser QA:
  https://raw.githubusercontent.com/silviu6601/greplio/2e49c3cebefbe92d2aa32f12de91ff7781c80b2c/public/design-v3-0-1-vlad-growth-report/evidence/qa-v3-0-1.json
- Complete evidence ZIP (commit-pinned):
  https://raw.githubusercontent.com/silviu6601/greplio/2e49c3cebefbe92d2aa32f12de91ff7781c80b2c/public/design-v3-0-1-vlad-growth-report.zip
- ZIP SHA-256:
  https://raw.githubusercontent.com/silviu6601/greplio/2e49c3cebefbe92d2aa32f12de91ff7781c80b2c/public/design-v3-0-1-vlad-growth-report.zip.sha256
- Tested report commit: `2e49c3cebefbe92d2aa32f12de91ff7781c80b2c` ·
  evidence commit: `2e49c3cebefbe92d2aa32f12de91ff7781c80b2c` ·
  evidence ZIP SHA-256: `5419968286d1fad346c7bb580d44433ace5091f948aff5a9582350b6cf5d230d`
- Preserves the nine V3.0 sections and technical appendix while restoring the
  purple opening, first-mobile-viewport CTA, readable ranking numbers with no
  white marker centres, one shared legend, expandable coordinate maps,
  compact four-part actions, visibly unconfirmed prepared-work suggestions,
  and a visually distinct closing conversion section.
- Mobile 390px page length reduced from 15,918px (V3.0) to 14,648px; initial
  visible words reduced from 2,503 to 2,054 with no factual or section loss.
- Browser QA: 300/300 map cells across three keywords, all service-selection
  states, 7/7 calculator cases and 4/4 internal links pass at
  1440/768/390/320 px with zero browser errors, horizontal overflow, clipped
  or unnamed controls.
- STOP for independent ChatGPT visual/commercial review and explicit owner
  approval before production implementation or replacing the current report.

## Business Growth Report V3.0 — owner-first complete report (2026-12-23)

- Full live V3.0 report (projected DEV path):
  https://dev.greplio.com/design-v3-0-vlad-growth-report/index.html
- V2.2.3 data reference (unchanged):
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/index.html
- Genuine ranking evidence:
  https://dev.greplio.com/design-v3-0-vlad-growth-report/evidence/scan-provenance.json
- Factual verification:
  https://dev.greplio.com/design-v3-0-vlad-growth-report/evidence/factual-verification.md
- Browser QA:
  https://dev.greplio.com/design-v3-0-vlad-growth-report/evidence/qa-v3-0.json
- Complete evidence ZIP:
  https://dev.greplio.com/design-v3-0-vlad-growth-report.zip
- ZIP SHA-256:
  https://dev.greplio.com/design-v3-0-vlad-growth-report.zip.sha256
- Tested report commit: `e12cdc6d2e873ae5a945aa297e9e35533e9b5163` ·
  evidence commit: `b987dbb2a5be5050c36b3a4c8ca20b686b2aaeef` ·
  evidence ZIP SHA-256: `b9cdcf15a8ade0e9b597053bfd034b3f6c24f196976e679421d99bdaaf7d1705`
- Complete V3.0 owner-first report: personalized opening, customer-decision
  factors, genuine 10×10 visibility comparisons with interactive coordinate
  maps, competitor table with the second Vlad listing separate, three
  four-part moves, monthly management table, break-even calculator, shared
  service-selection questionnaire and prepared-work synchronization, get
  started, and an expandable technical appendix.
- Retained V2.2.3 genuine 10×10 measurements are reused; no new provider or AI
  calls were required. V2.2.3 and all previous versions are preserved.
- Browser QA: 300/300 map cells across three keywords, service synchronization
  and calculator cases pass at 1440/768/390/320 px with zero browser errors,
  horizontal overflow, clipped or unnamed controls.
- STOP for independent ChatGPT visual/commercial review and explicit owner
  approval before production implementation or replacing the current report.

## Business Growth Report V2.2.2 — Section 1 personalized growth summary

- Full live V2.2.2 report:
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report/index.html
- V2.2.1.1 baseline (unchanged):
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report/index.html
- Factual verification:
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report/evidence/factual-verification.md
- Browser QA:
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report/evidence/qa-v2-2-2.json
- Complete evidence ZIP:
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report.zip
- ZIP SHA-256:
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report.zip.sha256
- Section 1 only: exact Vlad headline and supporting statement, plain
  introduction, compact semantic visibility bars, "Something worth checking"
  discovery card, three linked growth opportunities and the specified CTA.
- Sections 2–7 and all approved controls are preserved unchanged; retained
  10×10 measurements are reused with no new provider scans.
- STOP after Section 1 for independent ChatGPT review and explicit owner
  approval before Section 2.

## Business Growth Report V2.2.3 — Section 2 be discovered

- Full live V2.2.3 report:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/index.html
- V2.2.2 baseline (unchanged):
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report/index.html
- Factual verification:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/evidence/factual-verification.md
- Browser QA:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/evidence/qa-v2-2-3.json
- Complete evidence ZIP:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report.zip
- ZIP SHA-256:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report.zip.sha256
- Section 2 only: plain-language discovery, preserved interactive 10×10
  coordinate grid, one shared ranking legend, nine unconfirmed website
  service suggestions with live confirmation and Section 5 synchronization.
- Section 1 and Sections 3–7, competitor table, action plan, questionnaire,
  calculator and monthly table are preserved unchanged; retained 10×10
  measurements are reused with no new provider scans.
- STOP after Section 2 for independent ChatGPT review and explicit owner
  approval before Section 3.

## Business Growth Report V2.2.1.1 — baseline corrections (2026-12-23)

- Full live V2.2.1.1 report:
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report/index.html
- V2.2.1 baseline (unchanged):
  https://dev.greplio.com/design-v2-2-1-vlad-growth-report/index.html
- Approved V2.2 baseline (unchanged):
  https://dev.greplio.com/design-v2-2-vlad-growth-report/index.html
- Genuine ranking evidence:
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report/evidence/scan-provenance.json
- Factual verification:
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report/evidence/factual-verification.md
- Browser QA:
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report/evidence/qa-v2-2-1-1.json
- Complete evidence ZIP:
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report.zip
- ZIP SHA-256:
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report.zip.sha256
- Six baseline corrections applied on the accepted V2.2.1 report: two Vlad
  listings distinguished at listing level without assuming ownership,
  `services: null` treated as unknown rather than empty, competitor review
  range computed dynamically as 10–158, share link fixed to V2.2.1.1, Upper
  West Handyman & Repair classification explained, and the redundant
  technical measurement banner removed.
- No new provider scans were required; the genuine 10×10 measurement snapshot
  and all seven sections, competitor table, questionnaire, prepared work,
  calculator and conversion journey are preserved.
- Browser QA: all checks passed, 10/10 questionnaire assertions, 11/11
  calculator cases and 300/300 pipeline map cells at 1440/768/390/320 px.
- STOP for independent review and explicit owner approval before Section 1.

## Business Growth Report V2.2.1 — genuine 10×10 (2026-12-23)

- Full live V2.2.1 report:
  https://dev.greplio.com/design-v2-2-1-vlad-growth-report/index.html
- Approved V2.2 baseline (unchanged):
  https://dev.greplio.com/design-v2-2-vlad-growth-report/index.html
- Genuine ranking evidence:
  https://dev.greplio.com/design-v2-2-1-vlad-growth-report/evidence/scan-provenance.json
- Factual verification:
  https://dev.greplio.com/design-v2-2-1-vlad-growth-report/evidence/factual-verification.md
- Browser QA:
  https://dev.greplio.com/design-v2-2-1-vlad-growth-report/evidence/qa-v2-2-1.json
- Complete evidence ZIP:
  https://dev.greplio.com/design-v2-2-1-vlad-growth-report.zip
- ZIP SHA-256:
  https://dev.greplio.com/design-v2-2-1-vlad-growth-report.zip.sha256
- Complete V2.2 report preserved with single-column storytelling; every
  affected statistic recomputed from the new 10×10 snapshot.
- Genuine 10×10 scans: three keywords × 100 locations = 300 combinations,
  zero provider failures, USD 0.60 provider spend plus USD 0.0054 identity
  read; AI spend USD 0.00.
- Browser QA: 22/22 checks, 10/10 questionnaire assertions, 11/11 calculator
  cases and 300/300 pipeline map cells passed at 1440/768/390/320 px.
- Independent ChatGPT visual/commercial review and owner approval are
  required before the Section 1 package.

## Business Growth Report V2.2 recovery baseline (2026-12-23)

- Recovery working copy:
  https://dev.greplio.com/design-v2-2-recovery-vlad-growth-report/index.html
- Approved V2.2 baseline (unchanged):
  https://dev.greplio.com/design-v2-2-vlad-growth-report/index.html
- Recovery evidence ZIP:
  https://dev.greplio.com/design-v2-2-recovery-vlad-growth-report.zip
- ZIP checksum:
  https://dev.greplio.com/design-v2-2-recovery-vlad-growth-report.zip.sha256
- Evidence index:
  [docs/ai-gbp-manager/evidence/v2-2-recovery/2026-12-23-vlad-baseline](evidence/v2-2-recovery/2026-12-23-vlad-baseline/README.md).
- Complete V2.2 working copy preserves all seven sections, competitor table,
  questionnaire, prepared work, calculator and conversion journey.
- Single-column storytelling applied; direct data comparisons retain permitted
  side-by-side layouts.
- Browser QA: 21/21 checks, 10/10 questionnaire assertions, 11/11 calculator
  cases and 147/147 historical map cells passed; zero browser errors,
  horizontal overflow or clipped controls.
- **Blocked:** genuine 10×10 measurement refresh could not execute because
  sandbox network is disabled, MySQL/Redis are unavailable and DNS/server
  socket access failed. No data was fabricated; no provider calls or spend.
- The working copy visibly labels its ranking data as historical V2.2 7×7
  baseline, not current measurements. It is not acceptance-ready until the
  genuine 10×10 refresh is completed and independently reviewed.

## Active design direction — V2.2 restored (2026-12-23)

- Approved active report:
  https://dev.greplio.com/design-v2-2-vlad-growth-report/index.html
- Active evidence package:
  https://dev.greplio.com/design-v2-2-vlad-growth-report.zip
- Active ZIP checksum:
  https://dev.greplio.com/design-v2-2-vlad-growth-report.zip.sha256
- Owner decision: revert the V2.5 opening direction to the approved V2.2
  design. V2.2 remains unchanged at its original public URL.
- V2.5 opening recovery was archived. It is no longer active public design:
  `public/design-archive/design-v2-5-opening/`.
- V1.3, V2.0, V2.1, V2.3 and V2.4 remain preserved as historical versions.
- No later report section was changed during the V2.5 work or this rollback.

## Design V2.4 — additional commercial validation (2026-12-22)

- Central review index:
  https://dev.greplio.com/design-v2-4-business-validation/index.html
- Complete evidence ZIP:
  https://dev.greplio.com/design-v2-4-business-validation.zip
- ZIP checksum:
  https://dev.greplio.com/design-v2-4-business-validation.zip.sha256
- Cross-business commercial review:
  https://dev.greplio.com/design-v2-4-business-validation/evidence/cross-business-commercial-review.md
- Evidence index:
  [docs/ai-gbp-manager/evidence/v2-4/2026-12-22-additional-commercial-validation](evidence/v2-4/2026-12-22-additional-commercial-validation/README.md).
- Ten new independent business reports cover plumbing, veterinary care,
  restaurant dining, music retail, utilities contracting, cafeteria/deli,
  hotel, salon, auto repair and souvenir retail.
- Preserved regression reports: V2.2 Vlad and the four V2.3 reports. All remain
  at their original URLs.
- Browser QA: 152 checks, 90 questionnaire assertions, 110 calculator cases and
  29 count-matrix checks passed across 1440/768/390/320 px with zero browser
  errors and zero horizontal overflow.
- Evidence validation: zero failures across eleven directories; one expected
  warning per directory because this static design task has no PHPUnit log.
- Measurement status: 0 of 10 new reports meet the genuine 10×10 gate. Seven
  retained 7×7 and three retained 3×3 snapshots are labelled; no data was
  fabricated. The live pipeline failed at MySQL before any provider call.
- New V2.4 provider and AI spend: USD 0.00.
- Independent ChatGPT visual/commercial review and owner approval remain
  pending. No production implementation or publishing was enabled.

## Design V2.3 — preserved validation baseline (2026-12-22)

- Review index:
  https://dev.greplio.com/design-v2-3-business-validation/index.html
- Complete evidence ZIP:
  https://dev.greplio.com/design-v2-3-business-validation.zip
- ZIP checksum:
  https://dev.greplio.com/design-v2-3-business-validation.zip.sha256
- Business reports:
  - https://dev.greplio.com/design-v2-3-radiant-growth-report/index.html
  - https://dev.greplio.com/design-v2-3-downtown-dental-growth-report/index.html
  - https://dev.greplio.com/design-v2-3-deljo-growth-report/index.html
  - https://dev.greplio.com/design-v2-3-blue-bottle-growth-report/index.html
- Preserved approved V2.2 report:
  https://dev.greplio.com/design-v2-2-vlad-growth-report/index.html
- Preserved V1.3 report:
  https://dev.greplio.com/design-v1-3-vlad-growth-report/index.html
- Evidence index:
  [docs/ai-gbp-manager/evidence/v2-3/2026-12-22-business-validation](evidence/v2-3/2026-12-22-business-validation/README.md).
- Historical owner decision: V2.3 was restored as the validation package after
  the interim V1.3 rollback. The current owner decision on 23 December 2026
  restores V2.2 as the active design direction. V2.2 remains at its original
  URL. V2.0, V2.1 and V2.5 stay archived under `public/design-archive/`.
- 10x10 functionality remains active with a 10-column/10-row default and a
  100-point maximum. The retained historical sample remains clearly labelled.
- V2.3 browser QA remains preserved in
  `public/design-v2-3-business-validation/evidence/qa-v2.3.json`; no visual
  acceptance is self-awarded.

## R5.1 core completion — implementation record (2026-12-20)

- Starting SHA: `321ae10532e7860ded2f2a647e1785ad26cdeb97`. Tested
  implementation: `a706e8eed84fd520de036c2497b917d97877d251`. Evidence:
  [docs/ai-gbp-manager/evidence/r5/2026-12-20-r5.1](evidence/r5/2026-12-20-r5.1/README.md).
- Scope: authoritative current-vs-historical report scope with explicit
  denominators, period-correct monthly attribution, monthly focus eligibility
  and trace, product-scoped worker-time entitlement, print-material name
  wrapping and the ARPU fixture isolation.
- Full suite: 1074 passed / 4670 assertions. See
  [RELEASE-CHECKPOINTS.md](RELEASE-CHECKPOINTS.md).
- Independent acceptance remains with the reviewer and owner; the implementer
  does not self-accept. Shared DEV, Stripe test lifecycle and visual acceptance
  remain open external gates.

## R2 final functional correction — implementation record (2026-12-20)

- Starting SHA: `6d466c0d`. Evidence:
  [docs/ai-gbp-manager/evidence/r2/2026-12-20-r2-final](evidence/r2/2026-12-20-r2-final/README.md).
- Scope: evidence sanitization, mobile rendering, real location navigation,
  budget reconciliation, profile facts on AI failure, authoritative opportunity
  lifecycle, stale regeneration, one genuine AI content draft and DEV HTTPS
  verification. See
  [RELEASE-CHECKPOINTS.md](RELEASE-CHECKPOINTS.md) and the evidence
  [requirement matrix](evidence/r2/2026-12-20-r2-final/requirement-matrix.md).
- Independent acceptance remains with ChatGPT and the project owner; the
  implementer does not self-accept.

## R2 final safety gate — implementation record (2026-12-20)

- Starting SHA: `bb60d3d3`. Evidence:
  [docs/ai-gbp-manager/evidence/r2/2026-12-20-r2-safety](evidence/r2/2026-12-20-r2-safety/README.md).
- Scope: trusted deployment-tier budget activation, QA command guards,
  lifecycle-state correction, content duplicate prevention, browser stale
  recovery, real DEV desktop/mobile verification and the R3 provider
  capability matrix
  ([R3-PROVIDER-CAPABILITY-MATRIX.md](R3-PROVIDER-CAPABILITY-MATRIX.md)).
- See [RELEASE-CHECKPOINTS.md](RELEASE-CHECKPOINTS.md) and the evidence
  [requirement matrix](evidence/r2/2026-12-20-r2-safety/requirement-matrix.md).

## R1 unified executive plan — implementation record (2026-12-19)

- Candidate SHA: `c4118c47`. Branch: `refactor/ai-gbp-manager`.
- Root cause: the public report had three independent priority sources —
  `GrowthIntelligence::summary()` (opening summary),
  `GrowthOpportunityEngine::generate()` (Growth Opportunities), and
  `PreparedWorkReadiness` / `GrowthActionPlanner` (30-day plan). They could
  legitimately disagree, as observed in the Roto-Rooter, Lincoln Park Zoo and
  Art Institute historical reports.
- Implementation: `App\Services\Prospects\UnifiedGrowthPlan` composes the
  opening summary and the 30-day plan from the same persisted Growth
  Opportunity Engine snapshot. `GrowthOpportunityEngine` now assigns a stable
  `recommendation_class` to every opportunity. The public report presentation
  consumes the unified plan, and the executive summary opportunities also come
  from the same engine snapshot.
- Each plan action and summary priority retains the engine's `opportunity_key`
  so specialist sections, prepared work and the 30-day plan cannot drift apart.
  No filler actions are created when no high-confidence opportunity exists.
- Validation: retained-evidence presentation-only replays were generated for
  Roto-Rooter Plumbing & Water Cleanup, The Art Institute of Chicago and
  Lincoln Park Zoo. HTML and PDF parity was checked for the shared priority
  titles. 320/390/768/1440 screenshots were captured with zero horizontal
  overflow. A fresh unseen-business provider run was attempted but blocked by
  the exhausted total public testing budget; no provider or AI call was made
  for that attempt.
- Targeted tests: `UnifiedGrowthPlanTest` plus the existing Growth Opportunity
  Engine, Business Growth Intelligence, Prospect Report Parity, Content
  Manager and Growth Action tests. 70 passed, 0 failed.
- Full suite: 977 passed, 1 failed. The only failure is the known unrelated
  `MetricServiceTest` ARPU baseline (actual `10.0` vs expected `0.51`),
  documented in `AGENTS.md`.
- Visual acceptance is explicitly not claimed by Codex and remains awaiting
  independent ChatGPT review.

## R1 consolidated remediation record (2026-12-19)

- Review baseline: `8f6904b0cb4c529936372b8bb1db923d783a462f`.
- Remediation candidate SHA: `b137166c5929713c3c9ec3787070f5a839c9992e`.
- Evidence index: `docs/ai-gbp-manager/evidence/r1/2026-12-19-8f070b8c/README.md`.
- R1a fixed by making `GrowthOpportunityEngine::recommendationClass` public and
  adding `selectOpportunities()` / `reconcilePresentation()`. Strength,
  declined, deferred, insufficient-evidence and owner-confirmation rows are no
  longer selected as actionable priorities. The public Growth Opportunities
  section and `UnifiedGrowthPlan` both consume the same reconciled buckets.
- R1b fixed in `UnifiedGrowthPlan::weeks()`. Weeks are bounded to 1–4,
  measurement is shown per action, overflow is deferred into a visible later
  backlog, and no generic Maps measurement is applied to every action.
- R1c fixed by bumping `ReportSnapshot::PRESENTATION_VERSION` to 10 and
  reconciling stored opportunity snapshots on read. Historical measurements
  and evidence are preserved; only the presentation buckets and conclusion are
  recomputed.
- R1d evidence recovered: `greplio-r1-unified-plan-evidence-v2.zip` exists
  locally and has an intact archive with the reported SHA-256
  `afdac38bccf6b68b2d35fea5f401849ec562366e5679f9bcb0e082c13d44b2a5`. A new
  remediation bundle was generated from presentation-only replays of retained
  Roto-Rooter, Art Institute and Lincoln Park Zoo reports with the corrected
  code.
- ARPU correction: the earlier `0.51` reference was not a different test
  assertion. It is the observed full-suite failure output for the existing
  `assertEquals($result, 10.00)` assertion. The test passes in isolation but
  fails in the full suite depending on database state; the failure is
  pre-existing, unrelated to this work, and must not be forced green by
  changing billing calculations.

### Test result

- Targeted tests: 21 passed, 66 assertions
  (`UnifiedGrowthPlanTest`, `GrowthOpportunityEngineTest`).
- Report rendering/parity/revision/PDF tests: 46 passed, 457 assertions.
- Full suite: 984 passed, 1 failed (the order-dependent, pre-existing
  `MetricServiceTest` ARPU assertion), 4377 assertions.

### Validation

- Retained-evidence presentation-only replays: Roto-Rooter Plumbing & Water
  Cleanup, The Art Institute of Chicago, Lincoln Park Zoo.
- Roto-Rooter: 3 shared priorities in opening summary and 30-day plan; weeks
  `[1,2,3,4]`, no week five.
- Art Institute and Lincoln Park Zoo: zero invented priority actions.
- 320/390/768/1440 screenshots regenerated with zero horizontal overflow.

### Open items

- Fresh unseen-business provider run was not executed in the evidence-only
  pass. Public and internal committed usage are now tracked separately:
  public `$1.229832`, internal validation `$96.879128`. See
  `docs/ai-gbp-manager/evidence/r1/2026-12-19-8f070b8c/BUDGET-INVESTIGATION.md`.
- DEV deployment credentials and the signed `dev.greplio.com` evidence URL
  remain unavailable; deployment configuration is not inferred from the
  placeholder `deploy.php`. See
  `docs/ai-gbp-manager/evidence/r1/2026-12-19-8f070b8c/DEPLOYMENT-DEPENDENCY.md`.
- Directly inspectable HTML, PDF, JSON, desktop/mobile/section screenshots,
  browser journey and test logs are committed under
  `docs/ai-gbp-manager/evidence/r1/2026-12-19-8f070b8c/`.
- Visual and independent acceptance remains with ChatGPT and is not claimed
  by Codex.

## R1 fresh real-business validation record (2026-12-19)

- Evidence folder:
  `docs/ai-gbp-manager/evidence/r1/2026-12-19-fresh-validation/`.
- Three previously unseen businesses completed through the real pipeline:
  Radiant Plumbing, Air Conditioning, & Electrical (Austin, TX), S & D Plumbing
  (Giddings, TX), and Terry Black's Barbecue (Austin, TX).
- DataForSEO spend `$1.065680`; settled AI spend `$0.074364`; combined
  accounting commitment `$2.583164`.
- Browser journey passed logged-out search, autocomplete, generation, report
  opening, evidence expansion, calculator interaction and standalone CTA to
  `/register`.
- Radiant and Terry Black's completed with AI. S & D Plumbing used the
  deterministic fallback after the conservative AI output validator rejected
  the generated candidate.
- The shared development `$100` daily ceiling was verified and the AI
  double-counting defect was fixed.

## Package 00 — Growth Audit vNext contract and roadmap (2026-12-14)

- Governing contract: `GROWTH-AUDIT-VNEXT-CONTRACT.md`.
- Ten-package tracker: `FEATURE-ROADMAP.md`, "Growth Audit vNext tracker".
- `AGENTS.md` canonical-roadmap pointer updated; `CLAUDE.md` / `CLAUDE.MD`
  symlinks still resolve to `AGENTS.md`.
- Starting revision `33a9cbf74154f87bf56cec681ec181044a4214c9`; final revision
  is recorded in Git history after the Package 00 push.
- No application functionality, production AI prompt, provider configuration,
  paid audit or deployment was changed. Packages 01-10 are Pending; Package 01
  has not started.

## Package 01A — Business Understanding Intelligence investigation (2026-12-14)

- Investigation report: `PACKAGE-01A-BUSINESS-UNDERSTANDING-INVESTIGATION.md`.
- Starting revision `446e3a6d850cdbb11f24ba8f9fee0e2a733ef8d2`; final revision is
  recorded in Git history after this push.
- Investigation only: no application functionality, production AI prompt,
  provider configuration, migration, paid audit or deployment was changed.
- La Umbreluțe retained report `9760257c-82e0-4a85-92d7-937d7f9146f1`
  (database id 306) verified against retained evidence; all 13 historical
  observations confirmed.
- Confirmed root causes: three non-shared business-understanding
  implementations; narrow `BusinessContextService` facts for the paid manager;
  unused review/search/competitor evidence; missing customer-decision
  dimension; dormant `business_growth` feature; gpt-5.2 pin on
  `profile_optimization_audit` v2.
- Recommended Package 01B approach: consolidate on the existing
  `business_understanding` contract, enrich its input, add customer-decision
  dimensions, and reuse it across public, connected and paid paths.

## Package 01B — Business Understanding Intelligence implementation (2026-12-14)

- Implementation report: `PACKAGE-01B-BUSINESS-UNDERSTANDING.md`.
- Starting revision `c8295366c0faf1ffc048711b9ab4bdc6f8ba982a`; final revision is
  recorded in Git history after this push.
- Shared contract consolidated in `BusinessUnderstandingService`; public,
  connected and paid paths now consume the same 12-dimension epistemic schema.
- Enriched public/connected understanding input with review themes, customer
  search terms, competitor comparison and sampled visibility.
- Enriched `BusinessContextService` with the authorized profile; the paid
  assessment now stores shared understanding dimensions on the growth plan.
- Added `business_understanding` v4 and `business_assessment` v2 in the Admin
  AI Brain via migration and seeder.
- Full suite: 910 passed, 1 known unrelated `MetricServiceTest` ARPU baseline
  failure. Live AI generation and the independent 90/100 evaluation are
  deferred to Package 01C. No provider call and no Google write in this pass.

## Package 01C — Business Understanding Intelligence evaluation and HTML acceptance (2026-12-14)

- Acceptance record: `PACKAGE-01C-BUSINESS-UNDERSTANDING-ACCEPTANCE.md`.
- Starting revision `4c6a3847e9654e1bbe001f022fb435aad6dc3496`; final revision is
  recorded in Git history after this push.
- Live generation was run through the real application pipeline for 11 retained
  businesses (La Umbreluțe plus 10 US cross-industry fixtures), with no new
  provider research calls; AI generation cost was measured and recorded.
- Independent evaluation used a separate model (`deepseek-v4-pro`) from the
  generator (`deepseek-flash`): overall average 91.8/100, zero critical
  failures, including a retried Village West Veterinary run.
- Business Overview HTML was improved in
  `ProspectReportPresentation::businessOverview()` and the HTML/PDF report
  templates, preserving analytical parity and using the shared understanding
  contract.
- Full regression: 910 passed, 1 known unrelated `MetricServiceTest` ARPU
  failure (`10.0` expected vs `0.51` actual). No application functionality,
  production AI prompt, provider configuration, budget cap, Google write or
  unrelated section was changed beyond the documented Package 01 scope.
- Verified public report and signed evidence-download URLs are listed in
  `PACKAGE-01C-BUSINESS-UNDERSTANDING-ACCEPTANCE.md` and in `URLS.txt` inside
  `greplio-package-01c-business-understanding.zip`.

## Package 01D — Business Understanding Refinement (2026-12-14)

- Implementation record: `PACKAGE-01D-BUSINESS-UNDERSTANDING-REFINEMENT.md`.
- Owner questions now reuse the shared `business_understanding` contract
  instead of asking a generic offering question when the offerings are already
  known; outdated-review questions were removed and repeated basic-fact
  confirmation questions are suppressed.
- `business_understanding` prompt v5 was registered in the Admin AI Brain,
  requiring explicit observed signals for customer-decision readings and
  forbidding category-only service inference.
- Eleven retained fixtures were regenerated through the real replay pipeline
  and independently evaluated with a separate model. Average 89.0/100, zero
  critical failures; the remaining below-target scores are sparse-evidence
  fixtures with no usable website or written reviews in retained evidence.
- No application functionality outside the documented owner-question and
  prompt-registration scope was modified. No Google write, provider
  configuration change, budget-cap change or Package 02 work was performed.
- Verified report and evidence URLs are listed in the Package 01D record.

## Package 01E — Business Understanding Quality and Regression (2026-12-14)

- Implementation record: `PACKAGE-01E-BUSINESS-UNDERSTANDING-QUALITY.md`.
- Root-caused the 01D score decline to prompt v5 over-restricting some
  fixtures while allowing topic-derived inferences to be marked as observed
  evidence. A controlled v4/v5/v6 comparison is preserved.
- Selected prompt v6 plus deterministic epistemic normalization and a
  24-month review-freshness boundary for business understanding. Null opening
  hours are no longer rendered as "closed".
- The Business Overview presentation was tightened to customer-facing basics
  plus a "What stands out" callout; internal schema fields are no longer
  rendered as raw fact rows.
- Fourteen reports (11 retained plus 3 previously unseen businesses) were
  regenerated and independently evaluated: average 87.2/100, zero critical
  failures. Remaining below-target scores are sparse-evidence fixtures.
- No Google write, provider configuration change, budget-cap change or
  unrelated report-section redesign was performed. Package 01 remains
  awaiting independent acceptance.

## Package 02A — Complete Profile, Category and Service Intelligence (2026-12-14)

- Implementation record: `PACKAGE-02A-COMPLETE-PROFILE.md`.
- Added a reusable, evidence-grounded `service_inventory` and a normalized
  `profile_field_matrix` to both public prospect reports and connected
  profile audits. Confirmed offerings, candidate offerings and preserved
  existing services stay separate, and each field row separates
  applicability, public read, connected read, write support and coverage.
- The shared audit prompt now receives the service inventory and field
  capability matrix, so public and connected paths reason over the same
  deterministic field inventory instead of reconstructing it.
- Improved deterministic service-candidate hygiene: attribute-like existing
  entries (for example "Appointment") no longer become confirmed offerings,
  and website headings/phrases are filtered for testimonials, service areas,
  promotions, slogans and generic labels before they become confirmation
  candidates.
- Complete Profile HTML and PDF now lead with profile recommendations and
  confirmed-versus-candidate offerings, with the exhaustive checklist kept
  as supporting detail.
- Fourteen reports were regenerated through the real replay pipeline and
  independently evaluated by `deepseek-v4-pro`: overall 70/100, zero critical
  failures. Remaining low scores are sparse-evidence businesses with no
  structured services, website pages or written reviews in retained evidence.
- No Google write, provider configuration change, budget-cap change, Package
  01 redesign or Package 03 work was performed. Package 02 remains awaiting
  independent acceptance.

## Package 02B — Evidence Discovery and Actionable Profile Intelligence (2026-12-14)

- Implementation record: `PACKAGE-02B-COMPLETE-PROFILE-EVIDENCE.md`.
- Fixed `DataForSeoClient` Business Info location resolution so fresh
  `my_business_info/live` calls send a valid business-data location name.
  Demonstrated fresh evidence collection for Roto-Rooter and La Umbreluțe.
- `ProfileReadinessScore` methodology advanced to v8: photo credit now
  separates unknown, presence and coverage instead of scoring every positive
  count as 60/100.
- `ServiceDiscoveryService` further filters first-person marketing leads and
  quote/article-title phrases from candidate services.
- Fourteen frozen-evidence reports regenerated and independently evaluated by
  `deepseek-v4-pro`: 90/100, zero critical failures. Full suite: 916 passed,
  one known unrelated `MetricServiceTest` ARPU order-dependent failure that
  passes in isolation.
- No Google write, provider configuration change, budget-cap change or
  Package 03 work was performed. Package 02 remains awaiting independent
  acceptance.

## Package 02C — End-to-End Profile Intelligence Integration (2026-12-14)

- Implementation record: `PACKAGE-02C-END-TO-END-PROFILE.md`.
- Ran one fresh public audit through the normal discovery/queue/build pipeline
  for Roto-Rooter with `reuseExisting=false`; fresh evidence reached
  normalization, service inventory, field matrix and HTML.
- Complete Profile HTML now renders prepared primary category, description and
  services directly with an approval notice. PDF parity preserved.
- La Umbreluțe fresh end-to-end discovery was attempted but the provider
  returned a temporary unavailable error; direct fresh evidence remains in the
  Package 02B archive.
- No Google write, provider configuration change, budget-cap change or
  Package 03 work was performed. Package 02 remains awaiting independent
  acceptance.

## Package 02D — Prepared Work Integrity and Fallback Safety (2026-12-14)

- Implementation record: `PACKAGE-02D-PREPARED-WORK-INTEGRITY.md`.
- Prepared changes now compare current and proposed values; unchanged services
  and descriptions are not rendered as new work.
- Public post drafts use contact/booking language for service-area businesses
  instead of storefront "drop in" language.
- Permanent contract updated with shared fallback and prepared-action
  integrity rules, including the v8 photo heuristic label.
- Two fresh public audits completed with actual AI generation: Roto-Rooter and
  La Umbreluțe.
- Full suite: 916 passed, one known unrelated `MetricServiceTest` ARPU
  order-dependent failure that passes in isolation.
- No Google write, provider configuration change, budget-cap change or
  Package 03 work was performed. Package 02 remains awaiting independent
  acceptance.

## 2026-12-13 — Final audit validation and Feature 2 owner workflow

Application `0ac9428d`; evidence `ad486b58` in `silviu6601/dentalpostify-evidence`,
folder `final-validation-feature-02-2026-12-13`. ZIP:
`greplio-final-validation-feature-02-2026-12-13.zip` (signed route `evidence.download`).
Visual acceptance awaiting independent review; no live Google write.

## Start here

- `COMMUNICATION-PRINCIPLES.md` — canonical first-person AI manager voice.
- `PROFILE-AUDIT-ENGINE-INVESTIGATION.md` — comprehensive GBP field/API
  inventory, live capability observations, shared audit architecture, feature
  discovery, prioritization, owner workflow and phased acceptance plan. This is
  investigation only; implementation requires independent acceptance.
- `PHASE-7A-COMPREHENSIVE-AUDIT.md` — implemented dynamic capability registry,
  exhaustive evidence coverage, controlled website collection, semantic AI
  discovery, connected/public integration, capability drift lifecycle and the
  seven-business live benchmark.
- `OPTIMIZATION-REVIEW-WORKFLOW.md` — mandatory adaptive owner-review addendum:
  focused questions, typed decisions, partial resume, selective approval and
  safe ongoing requests.
- `CUSTOM-OAUTH-ONBOARDING.md` — current direct Google custom UI flow,
  interaction comparison, callback safety and authorization-reuse decision.
- `PHASE-3-AI-BRAIN.md` — shared research, prompt, knowledge, evaluation and
  activation architecture plus the real Review Reply Intelligence pilot.
- `PHASE-4-AI-MANAGER.md` — durable per-location business context, action
  registry, requests, scheduling and operational boundaries.
- `PHASE-4-VERIFICATION.md` — live assessment, provenance, cost, security,
  browser, regression and limitation evidence.
- `PHASE-5-PROFILE-OPTIMIZATION.md` — authorized/public profile separation,
  capability handling, approval and safe execution architecture.
- `PHASE-5-VERIFICATION.md` — live bundle.social/DataForSEO evidence, profile
  audit, approval, execution-boundary tests and limitations.
- `PHASE-2-SUMMARY.md` — communication identity, welcome screen, AI Brain
  module and the onboarding/Google connection slice.
- `PHASE-2-VERIFICATION.md` — Phase 2 test, browser, security and runtime
  evidence.
- `PHASE-2-FUNCTIONAL-VERIFICATION.md` — requirement-by-requirement acceptance
  matrix and live OAuth handoff steps.
- `PHASE-2-ACCOUNT-ACCEPTANCE.md` — preserved-account permission root cause,
  correction, registration initialization and icon/removal acceptance.
- `ONBOARDING-UX-REDESIGN.md` — research findings, previous/current journey
  comparison and the provider-first automatic onboarding implementation.
- Functional evidence archive:
  `phase2-functional-verification-2026-11-30.zip` with external SHA-256 file.
- `PHASE-2C-VERIFICATION.md` — scoped dashboard teal actions, native
  public/auth/admin colors, rendered light/dark state verification and
  preserved-account cleanup.
- `DESIGN-SYSTEM.md` — shared brand tokens, semantic UI roles, component rules
  and accessibility/interaction verification.
- `PHASE-1-SUMMARY.md` — what changed, before/after measurements, removed and
  reused inventory, known limitations and risks.
- `PHASE-1-VERIFICATION.md` — environment, test, schedule, browser and security
  evidence with commands.
- `PHASE-0-SUMMARY.md` / `PHASE-0-AUDIT.md` — accepted Phase 0 findings.

## Specifications in force

- `ADMIN-AI-BRAIN.md` — mandatory central intelligence principle.
- `AI-BRAIN-FOUNDATION.md` — registry and lifecycle foundation implemented in
  Phase 3.
- `LOCATION-ACCESS.md` — multi-location/multi-user access foundation.
- `UI-UX-PRINCIPLES.md` — KISS, mobile-first, SaaSykit/Filament-first rules.
- `TENANCY-NOTIFICATIONS-MOBILE.md` — tenancy, notifications and mobile spec.
- `TARGET-ARCHITECTURE.md` — target architecture and roadmap.
- `COMPETITOR-REFERENCE.md` — Paige/Merchynt observation, Greplio direction,
  implementation status and scope control.

## Phase 1 evidence

- Tests: `PHASE-1-VERIFICATION.md` and `evidence/phase1-tests.txt`
  (415 passed, 960 assertions, 36.80s).
- Browser audit JSON: `evidence/phase1-browser-audit.json`.
- Screenshots (390 and 1440):
  - `screenshots/mobile-390-login.png`
  - `screenshots/mobile-390-register.png`
  - `screenshots/mobile-390-password-reset.png`
  - `screenshots/mobile-390-welcome.png`
  - `screenshots/mobile-390-admin.png`
  - `screenshots/mobile-390-ai-brain.png`
  - `screenshots/desktop-1440-login.png`
  - `screenshots/desktop-1440-register.png`
  - `screenshots/desktop-1440-password-reset.png`
  - `screenshots/desktop-1440-welcome.png`
  - `screenshots/desktop-1440-admin.png`
  - `screenshots/desktop-1440-ai-brain.png`
- Sanitized archive: `phase1-verification-2026-11-30.zip`.
- Archive checksum: `phase1-verification-2026-11-30.sha256` (external file).

## Phase 3 evidence

- Review Reply Intelligence live pilot:
  `evidence/ai-brain-review-reply-pilot.json`.
- Complete prompt inventory:
  `evidence/ai-brain-prompt-inventory.json`.
- Composed synthetic prompt examples:
  `evidence/ai-brain-composed-prompt-examples.json`.
- Execution tokens and estimated costs:
  `evidence/ai-brain-execution-costs.json`.
- Admin browser audit:
  `evidence/ai-brain-browser-audit.json`.
- Functional matrix: `PHASE-3-VERIFICATION.md`.
- Regression evidence: `evidence/ai-brain-tests.txt`.
- Architecture and limitations: `PHASE-3-AI-BRAIN.md`.
- Final regression: 526 tests, 2,075 assertions, 65.08s.
- Evaluations 4 and 7 each add nine per-call execution records with prompt/key/version,
  knowledge version, provider/model, duration and token metadata.
- Active pilot state: knowledge v3, review-reply prompt v2 and proposal 2.
- Citation-provenance validation requires every inline knowledge source URL to
  match a provider-returned URL after query-string normalization.
- Sanitized archive: `phase3-ai-brain-2026-12-01.zip` with external
  `phase3-ai-brain-2026-12-01.sha256`.

## Phase 4 evidence

- Architecture: `PHASE-4-AI-MANAGER.md`.
- Verification matrix: `PHASE-4-VERIFICATION.md`.
- Live account and assessments:
  `evidence/phase4-account-acceptance.json`.
- Durable facts and provenance:
  `evidence/phase4-business-context.json`.
- Active growth plan and registered actions:
  `evidence/phase4-growth-plan.json`.
- Requests and recipient outcomes:
  `evidence/phase4-business-requests.json`.
- Prompt inventory and effective assessment prompt:
  `evidence/phase4-ai-prompts.json`.
- Provider usage, tokens and estimated costs:
  `evidence/phase4-costs.json`.
- Browser interaction audit:
  `evidence/phase4-business-manager-browser.json`.
- Runtime summary: `evidence/phase4-runtime.txt`.
- Full regression and build results: `evidence/phase4-tests.txt`.
- Secret scan: `evidence/phase4-secret-scan.txt`.
- Review contact sheet: `evidence/phase4-ALL-IMAGES.jpg`.
- Customer/admin before-after comparison:
  `evidence/phase4-BEFORE-AFTER.jpg`.
- Full journey screenshots: 18 files under `screenshots/phase4-*.png`.
- Compact review archive and checksum are recorded in the task handoff and the
  evidence repository under `phase-4-business-ai-manager/`.

## Phase 5 evidence

- Live bundle.social profile and capability matrix:
  `evidence/phase5-bundle-social-profile.json`.
- Public observation and identity decision:
  `evidence/phase5-dataforseo-observation.json`.
- Endpoint/authentication/field/rate-limit matrix:
  `evidence/phase5-integration-matrix.json`.
- Conservative audit, plan, actions and request state:
  `evidence/phase5-profile-audit.json`.
- Exact live customer approval:
  `evidence/phase5-live-approval.json`.
- Active knowledge and prompt inventory:
  `evidence/phase5-ai-prompts.json`.
- AI contract diagnostics and failure limitation:
  `evidence/phase5-ai-diagnostics.json`.
- AI reservations and provider costs: `evidence/phase5-costs.json`.
- Browser audit: `evidence/phase5-browser-audit.json`.
- Shared connected/Phase 5B analysis boundary:
  `evidence/phase5-shared-analysis-engine.json`.
- Review contact sheet: `evidence/phase5-ALL-IMAGES.jpg`.
- Before/after comparison: `evidence/phase5-BEFORE-AFTER.jpg`.
- Final screenshots: 18 files under `screenshots/phase5-*.png`.
- Final regression: 565 tests, 2,240 assertions.
- Focused Phase 3/4/5 regression: 61 tests, 266 assertions.

## Phase 2 evidence

- Communication spec: `COMMUNICATION-PRINCIPLES.md`.
- Onboarding/GBP connection summary: `PHASE-2-SUMMARY.md`.
- Verification: `PHASE-2-VERIFICATION.md`.
- Phase 2C scoped teal verification: `PHASE-2C-VERIFICATION.md`.
- Browser audit JSON: `evidence/phase2-browser-audit.json`.
- Functional browser audit: `evidence/phase2-functional-audit.json`.
- Preserved-account audits:
  `evidence/phase2-preserved-empty-audit.json`,
  `evidence/phase2-preserved-manage-audit.json`,
  `evidence/phase2-preserved-ux-audit.json`.
- Live authorization initiation:
  `evidence/phase2-live-google-initiation.json`.
- Current custom UI contract:
  `evidence/bundle-social-custom-ui-contract.md` and
  `evidence/bundle-social-custom-ui-contract.json`.
- Direct OAuth onboarding verification summary:
  `evidence/direct-oauth-onboarding-verification.txt`.
- Accepted manual direct OAuth journey:
  `evidence/manual-direct-oauth-acceptance-2026-12-01.json` and
  `evidence/manual-direct-oauth-acceptance-2026-12-01.md`.
- Frozen onboarding UX and accepted journey verification:
  `evidence/onboarding-ux-freeze-2026-12-01.txt`.
- Provider selected-target mapping:
  `evidence/bundle-social-external-id-mapping.json`.
- Historical hosted-flow contract:
  `evidence/bundle-social-hosted-flow-contract.md` (superseded by the custom
  UI flow).
- Preserved-account permissions:
  `evidence/phase2-preserved-account-permissions.txt`.
- Direct OAuth browser evidence: 20 preserved-account views and 8 interactions
  across 320/390/768/1440, including the full-width mobile management action,
  direct Google authorization, multiple-business radio selection,
  single-business confirmation, native dropdown collision handling,
  destructive grouping and customer-UI removal.
- First-location browser evidence: 8 views and 4 direct-OAuth interactions
  covering the merged welcome, provider transparency, recovery and restoration.
- Final targeted UX and callback/health summary:
  `evidence/final-locations-ux-verification.txt`.
- Account acceptance tests:
  `evidence/phase2-account-acceptance-tests.txt`.
- Functional test/runtime evidence:
  `evidence/phase2-functional-tests.txt`,
  `evidence/phase2-live-bundle-social-smoke.txt`.
- Live bundle.social smoke: `evidence/phase2-live-bundle-social-smoke.txt`.
- Design/accessibility/interaction audit:
  `evidence/design-consistency-audit.json`.
- Functional management screenshots:
  `screenshots/phase2-functional-admin-1440.png`,
  `screenshots/phase2-functional-manage-access-1440.png`,
  `screenshots/phase2-functional-admin-after-actions-1440.png`,
  `screenshots/phase2-functional-manager-390.png`,
  `screenshots/phase2-functional-viewer-390.png`.
- Preserved-account screenshots:
  `screenshots/phase2-preserved-empty-*.png`,
  `screenshots/phase2-preserved-manage-*.png`,
  `screenshots/phase2-preserved-ux-*.png`.
- Account acceptance archive:
  `phase2-account-acceptance-2026-11-30.zip` with external SHA-256 file.
- Direct OAuth onboarding archive:
  `phase2-custom-oauth-2026-12-01.zip` with external SHA-256 file.
- Screenshots:
  - `screenshots/phase2-mobile-390-welcome.png`
  - `screenshots/phase2-mobile-390-add-location.png`
  - `screenshots/phase2-mobile-390-connect-google.png`
  - `screenshots/phase2-mobile-390-ai-brain.png`
  - `screenshots/phase2-mobile-390-login.png`
  - `screenshots/phase2-mobile-390-register.png`
  - `screenshots/phase2-desktop-1440-welcome.png`
  - `screenshots/phase2-desktop-1440-add-location.png`
  - `screenshots/phase2-desktop-1440-connect-google.png`
  - `screenshots/phase2-desktop-1440-ai-brain.png`
  - `screenshots/phase2-desktop-1440-login.png`
  - `screenshots/phase2-desktop-1440-register.png`
- Design-system screenshots: 59 files prefixed `screenshots/design-` covering
  the public home page, authentication, welcome, add-location, connect,
  automatic provider selection, fallback business selection, locations, contextual actions,
  customer dashboard and AI Brain at 320/390/768/1440, plus public,
  authentication, welcome and admin dark-mode views at 390/1440.
- Previous onboarding and locations screenshots are retained with the
  `screenshots/before-` prefix for the redesign comparison.
- Sanitized archive: `phase2-verification-2026-11-30.zip`.
- Archive checksum: `phase2-verification-2026-11-30.sha256` (external file).

## Supporting audit records

- `BACKUP-VERIFICATION.md` — encrypted Phase 0 backup and restore evidence.
- `SECURITY-AUDIT.md` — credential-exposure history and deferred remediation.
- `ENVIRONMENT-AUDIT.md` — sanitized environment inventory.
- `DATABASE-AUDIT.md` — legacy schema/row-count audit.
- `INTEGRATION-AUDIT.md` — provider integration classification.
- `AI-PROMPT-INVENTORY.md` — legacy prompt inventory (now removed).
- `UI-COMPONENT-INVENTORY.md` — reusable UI inventory.
- `KEEP-REMOVE-REFACTOR-DEFER.md` — Phase 0 classification.
- `CLEAN-RESTART-PLAN.md` — clean restart plan.
- `IMPLEMENTATION-ROADMAP.md` — phase roadmap.
- `DECISIONS.md` — accepted decisions.
- `RISKS-AND-BLOCKERS.md` — open risks.
- `integrations/README.md` — provider integration notes.

## Git references

- Phase 1 clean restart: `46584fe3`.
- Phase 1 foundation completion (location access, AI Brain, cleanup):
  `fa33c444`.
- Phase 1 verification evidence/archive: `a73ab8de`.
- Phase 2 implementation: `b8b83d2f`.
- Shared design-system implementation: `3f3c71f8`.
- Targeted locations UX and connection-health UI: `0648d1de`.
- One-time callback attempts and provider connection-health reconciliation:
  `f6223ffc`.
- Phase 2C scoped dashboard teal actions and bold buttons: the commit that
  contains this index.
- Phase 3 shared research and lifecycle engine: `e00ac6ee`.
- Phase 3 Admin AI Brain lifecycle controls and tests: `822a896c`.
- Phase 3 verified-citation, retry and single-execution hardening: `05e7a50d`.
- Phase 3 documentation, screenshots and sanitized evidence: the commit that
  contains this index.
- Phase 4 Central Admin AI Brain hardening and Business AI Manager foundation:
  `8d889851d523fd0e54ead5eb8e30640b6eca4d47`.
- Phase 4 final verification evidence: the commit containing this index.
- Phase 5 profile optimization implementation:
  `851c4218206bd7c769a26ba47ea0cac90fb7896c`.
- Shared tenant-free Phase 5/5B analysis engine:
  `64809d69f101767bc04e98fa6ddf916ef279edc7`.
- Phase 5 final verification evidence: the commit containing this index.
- Final HEAD: the commit that contains this index (see the task handoff).
- `backup/pre-ai-manager-local-evolution-2026-11-30` — preserved legacy
  implementation.
- `backup/pre-ai-manager-2026-11-29`, `backup/pre-ai-manager-main-2026-11-29`,
  `backup/pre-ai-manager-latest-2026-11-29` — pre-existing GitHub snapshots.

## Growth audit acceptance (2026-12-12)

- `greplio-growth-audit-acceptance.zip` (SHA-256 `82bdf2f313f00896f0f093d1ab82c6c6673eca9554ebdc89558e461bdb9baef2`) in
  `silviu6601/dentalpostify-evidence`; app commit `087ef405`. Start with `START-HERE.html` and `KNOWN-LIMITATIONS.md`.

## Final premium audit corrections (2026-12-12)

- `greplio-final-audit-corrections.zip` (SHA-256 `fb0a64220118243316e03e3bdebcb52ae9a5b8db2c5f4c4c73f66735c7c471ae`); app commits
  `43bb5fac`, `d01df71f` (baseline `ca920b00`); evidence commit `708372d` in `silviu6601/dentalpostify-evidence`
  under `final-audit-corrections-2026-12-12/`. Start with `CORRECTIONS-MAP.md` and `KNOWN-LIMITATIONS.md`.

## Notes

- Obsolete Greplio product/operations documents were removed from the active
  tree; they remain in Git history and the encrypted backup.
- Never archive `.env` files, database dumps, credentials or customer data.

## Final audit intelligence validation (2026-12-12)

Selected evidence refresh of report `7589f5dc-1c04-44b6-a0ec-3e63e1d7974e`, not a fresh full audit. Final report `1f707d22-19c9-4595-a30e-973afe959f96`
(native PDF, 20 pages). Evidence is in `silviu6601/dentalpostify-evidence` under `final-audit-validation-2026-12-12/`; start with `README.md`
(it records the `en` scan-language defect and the repeated keyword research spend). Visual acceptance awaits independent review.

## Feature 2: My AI Manager (2026-12-13)

- `greplio-feature-02-ai-manager.zip` (SHA-256 `0d5b9af1b3b3950aadc87f1c69ab15ce2a8e785e250751335c7f5582b69bdcd5`); app commits `a73104e2` to `cf4f41dc`; evidence commit `d2b84c5` in
  `silviu6601/dentalpostify-evidence` under `feature-02-ai-manager-2026-12-13/`. Start with `START-HERE.html`,
  `KNOWN-LIMITATIONS.md` and `COSTS-AND-AI-ROUTING.md` (AI spend went over the authorization).
- Full suite: 851 passed, 1 known MetricService baseline failure. No live Google write. Visual acceptance awaits independent review.

## Growth audit freshness, intelligence and web/PDF parity (2026-12-13)

- `greplio-growth-audit-final-2026-12-13.zip` (SHA-256 `750debf25c7f95ce0f6e4adcad161d0a2a947f5ac1b0c70c5faf900107a1098a`); app commits `cdedd497` and `c94eb7d7`; evidence commit `bed367a` in
  `silviu6601/dentalpostify-evidence` under `growth-audit-final-2026-12-13/`. Start with `README.md` and `KNOWN-LIMITATIONS.md`.
- Full suite: 860 passed, 1 known MetricService baseline failure. No paid call, no Google write. Cache invalidation on prompt, model or
  score-method change is not done. Visual acceptance awaits independent review.

## Growth audit live validation and cache correctness (2026-12-13)

- `greplio-growth-audit-live-validation-2026-12-13.zip` (SHA-256 `ad835e535ebf64971630d488712b7d44f7c62f20f5637f8d905e55c2ae1d5e9f`); app commit `a1912646`; evidence commit `83cba90` in
  `silviu6601/dentalpostify-evidence` under `growth-audit-live-validation-2026-12-13/`. Start with `START-HERE.md`.
- Full suite: 867 passed, 1 known MetricService baseline failure. Paid validation about $0.29 of $0.50. No Google write.
  Version-aware cache invalidation is now in place. Open: `prospect-intelligence:purge` has failed since 11 December
  (pre-existing). Visual acceptance awaits independent review.

## Growth audit methodology, intelligence and parity corrections (2026-12-13)

- `greplio-growth-audit-methodology-2026-12-13.zip` (SHA-256 `e6bbc0b5d2f371c432c749cd7eeda87e7fdc8a6ae50bba3246c6742d0925674d`); app commit `2999cd72`; evidence commit `b3008e8` in
  `silviu6601/dentalpostify-evidence` under `growth-audit-methodology-2026-12-13/`. Start with `START-HERE.md`.
- Full suite: 880 passed, 1 known MetricService baseline failure. No paid call, no Google write.
- Open: fresh replies and themes and a Maps zoom comparison need authorization; Feature 2 was not advanced in this pass.
  Visual acceptance awaits independent review.

## US Maps zoom comparison and competitor distances (2026-12-13)

- `docs/ai-gbp-manager/evidence/maps-zoom-us-2026-12-13/METHODOLOGY.md`: 18 requests, $0.036; zoom stays 10.
- Competitor distances: a new report reused or rebuilt from an older analysis now fills them from stored Maps results, matched on
  name and address. Older report rows are not written. On DEV, 5 of 265 live reports can be filled; the rest lack stored competitor
  or business coordinates. Full suite: 891 passed, 1 known MetricService baseline failure. No paid call for this change.

## Business-owner growth intelligence and recurring management plan (2026-12-14)

- App commit `0fed1c87`. Adds deterministic `GrowthSignals` and AI-judged
  `GrowthIntelligence` shared by the Growth Audit, replacing the generic
  “audit in 30 seconds” opening with a business-owner summary for public
  audits: what is working, the top findings, why they matter, who does the
  next step and what is not available yet.
- Adds a deterministic `RecurringManagementPlan` and two report sections —
  “What I'll manage for you every month” and “How we'll measure progress” —
  rendered in both HTML and PDF with honest availability labels.
- Admin AI Brain gains the `business_growth` feature, prompts, knowledge and
  evaluation fixture; growth intelligence is versioned and selectively
  reusable like the other audit stages.
- Regression: 904 passed, 1 known MetricService ARPU baseline failure.
  Focused growth-intelligence, AiBrain, rendering and parity tests pass.
  No paid call and no Google write in this pass. Visual acceptance awaits
  independent review.

## Competitor research summary (2026-12-14)

- `COMPETITOR-RESEARCH-2026-12-14.md` adds Localo, BrightLocal, Local Falcon
  and adjacent AI GBP managers to the existing Paige reference, with the
  advertised-versus-verified distinction and Greplio lessons. Research only;
  no provider call and no Google write.

## Package 03A — Customer Search and Service Keyword Intelligence (2026-12-15)

- Implementation record: `PACKAGE-03A-CUSTOMER-SEARCH-INTELLIGENCE.md`.
- Adds same-intent keyword collapsing, reusable service-keyword intelligence,
  candidate-service filtering, Google related-keyword discovery, city-level
  demand resolution and a premium Keyword Intelligence HTML section.
- Fresh end-to-end audits with actual AI generation completed for La
  Umbreluțe, Roto-Rooter, Deljo, Downtown Dental, The Godfrey Hotel,
  Cramer-Krasselt, Blue Bottle Coffee, Charles Ifergan Salon and Chicago Music
  Exchange.
- Regression: 918 passed, 1 known unrelated `MetricServiceTest` ARPU baseline
  failure. Visual and independent intelligence acceptance remains pending.

## Package 03A.1 — Search Intent and Service Opportunity Refinement (2026-12-16)

- Implementation record: `PACKAGE-03A.1-SEARCH-INTENT-REFINEMENT.md`.
- Distinct searches now use their own AI explanations instead of shared
  category scope copy; provider navigational/informational labels no longer
  override local-discovery intent.
- Crowded classification now guarantees generated and local "near me" terms a
  slot, classification batches were reduced from 40 to 20 records, and a safe
  deterministic fallback accepts only category-plus-place searches when AI is
  unavailable.
- Generic neighbourhood qualifiers are no longer treated as offerings, and
  candidate offerings are never seeded as confirmed services.
- Twelve fresh end-to-end reports were generated and evaluated, including
  North Center Auto Service, Lou Malnati's Pizzeria and Village West Veterinary
  as unseen industries.
- Targeted tests: 62 passed, 478 assertions. Full suite: 922 passed, one known
  unrelated `MetricServiceTest` ARPU baseline failure. Costs and evidence are
  recorded in the Package 03A.1 implementation record. Independent visual and
  intelligence acceptance remains pending.

## Package 03B — Geographic Ranking Intelligence (2026-12-16)

- Implementation record: `PACKAGE-03B-GEOGRAPHIC-RANKING-INTELLIGENCE.md`.
- Added adaptive scan profiles for storefront, lodging and service-area
  businesses, plus per-keyword and per-offering ranking intelligence.
- Registered the `local_ranking` Admin AI Brain module with a structured
  `ranking_interpretation` prompt; deterministic code owns measurements and the
  AI adds investigations only.
- Fixed the historical report 500 by versioning cached presentation snapshots
  and guarding newer template keys.
- Twelve fresh provider+AI reports and replays were generated and evaluated.
  Full suite: 922 passed plus the known unrelated `MetricServiceTest` ARPU
  failure. Independent visual and intelligence acceptance remains pending.

## Package 03B.1 — Ranking Intelligence Accuracy and Actionability (2026-12-18)

- Implementation record:
  `PACKAGE-03B.1-RANKING-INTELLIGENCE-ACCURACY.md`.
- Fixed verified-offering visibility so `offeringRanking()` consumes canonical
  `service_inventory` rows instead of `service_keyword_intelligence.by_service`
  keyword fragments. Candidate offerings remain separate and unconfirmed.
- Added canonical `id` fields to `confirmed_offerings` and
  `candidate_offerings`; moved `needs_improvement` rows into confirmed
  offerings because they describe an existing profile service.
- Fixed service-area detection for plumbing (`Plumber`, `Plumbing service`)
  and related trade categories; Roto-Rooter now uses a 5 km scan.
- Fixed geographic keyword selection so unverified English venue
  characteristics no longer become tracking priorities; Blue Bottle now
  measures `coffee near me` and local neighbourhood searches instead of
  "new coffee shops" / "coffee shop to work".
- Added deterministic near/far `geographicPatterns()`, versioned the
  `ranking_interpretation` prompt to v2, and wired AI interpretation into the
  rendered report.
- Improved the Geographic Rankings HTML with measured/unmeasured offering
  states, unconfirmed-offering separation, and sampled-direction cards.
- Fifteen fresh end-to-end reports were generated and evaluated. Full suite
  pending in the completion record; independent visual and intelligence
  acceptance remains pending.

## Package 03C — Competitor and Service Gap Intelligence (2026-12-18)

- Implementation record: `PACKAGE-03C-COMPETITOR-INTELLIGENCE.md`.
- Added `CompetitorIntelligenceService` to separate same-category, related-
  service and search-result competitors from the sampled Maps evidence, never
  by category or proximity alone. Candidate offerings never enter verified
  offering visibility or service gaps.
- Added bounded DataForSEO Business Info enrichment for the strongest direct
  and service-specific competitors, with observed/unavailable status kept
  separate and no profile evidence copied into the audited profile.
- Added deterministic per-offering and per-keyword service gaps from canonical
  `service_inventory`, `confirmed_offering` links and sampled scan competitors.
- Registered the `competitor_intelligence` Admin AI Brain module with
  `competitor_interpretation` v1; deterministic code owns competitor counts,
  shares, relationships and gaps while AI only explains evidence and proposes
  investigations.
- Reworked the Competitor Intelligence HTML around the same evidence: direct
  competitors and their public profile signals first, then service gaps and
  investigations, with the full business comparison expandable.
- Generated 11 fresh provider+AI reports (8 named + 3 previously unseen) and
  replayed the retained evidence to apply the deterministic service-gap fix
  without new provider spend. Independent technical, intelligence and visual
  acceptance remains pending.

## Package 03C.1 — Competitor Intelligence Accuracy and Actionability (2026-12-18)

- Implementation record:
  `PACKAGE-03C.1-COMPETITOR-INTELLIGENCE-ACCURACY.md`.
- Fixed competitor identity deduplication with stable Google place IDs and
  CIDs, merging the same listing even when one coordinate observation has a
  CID and another only a place ID.
- Separated other locations of the audited business into a `branches` bucket
  so a same-name legacy row is never presented as a direct competitor.
- Reclassified competitors after profile enrichment using category overlap
  plus confirmed-offering overlap, keeping search-result-only businesses
  separate.
- Added per-keyword competitive comparisons on the same sampled grid, with
  target visibility, leading relevant competitors, branded-search flags and
  measurement coverage.
- Added deterministic audited-versus-competitor profile comparisons and
  per-offering gap opportunities to the Competitor Intelligence HTML.
- Versioned `competitor_interpretation` to v2 with canonical business,
  offering, keyword and profile evidence, and added an Admin AI Brain
  evaluation specification for competitor intelligence.
- Generated 14 fresh provider+AI reports (11 existing fixtures and 3 unseen
  businesses), then replayed once from retained evidence to apply the identity
  fix without new provider spend. Full suite: 932 passed, one known unrelated
  `MetricServiceTest` ARPU baseline failure. Independent technical,
  intelligence and visual acceptance remains pending.

## Package 03C.2 — Competitor Relationship Accuracy and Actionability (2026-12-18)

- Implementation record:
  `PACKAGE-03C.2-COMPETITOR-RELATIONSHIP-ACCURACY.md`.
- Added `CompetitorIdentity` with transitive place-ID/CID/name-address and
  same-domain/same-address merging so duplicate observations collapse while
  genuine separate branches stay separate.
- Retained Maps website, domain, latitude and longitude on competitor rows so
  internal departments and competitor-owned attractions can be identified
  from provider evidence instead of category guesses.
- Introduced `internal` and `co_located` competitor relationships, including
  campus-proximity reasoning for same-category listings on venues that already
  have website evidence of internal listings.
- Consolidated legacy `competitor_comparison` and new competitor intelligence
  into one authoritative presentation structure used by the HTML, benchmarks
  and comparisons.
- Replaced the customer-facing competitor summary with a deterministic
  evidence-composed summary while keeping AI interpretation for strengths and
  investigations; corrected empty-service profile differences and misleading
  same-domain competitor-internal classification.
- Versioned `competitor_interpretation` to v3 with internal, co-located,
  gap-opportunity and unmeasured-offering evidence.
- Generated 17 fresh provider+AI reports (11 established fixtures, the prior
  zoo/deli/theatre unseen fixtures, plus a hospital, a hotel with internal
  businesses, and a museum). Structural evaluation is 100/100; the independent
  DeepSeek judge averaged 57.5/100 across rendered sections, so Package 03C.2
  remains awaiting independent acceptance rather than self-accepting.

## Package 03C.3 — Competitor Intelligence Architectural Correction (2026-12-18)

- Implementation record:
  `PACKAGE-03C.3-COMPETITOR-ARCHITECTURE-CORRECTION.md`.
- Separated listing ownership from commercial relevance and moved commercial
  relevance to the Admin AI Brain (`competitor_interpretation` v5) with
  per-candidate confidence, evidence and abstention. Deterministic code keeps
  identity, counts, shares and arithmetic.
- Hardened `CompetitorIdentity` against merging conflicting stable place IDs or
  CIDs and preserved unresolved identity.
- Removed legacy `competitor_comparison` fallback from analytical paths,
  unified measured/unmeasured offering status, corrected the comparison table
  and profile-field scope note, and made standalone HTML evidence fully
  self-contained.
- Fixed historical 03C.1 report rendering and improved geo-tracking query
  selection. Targeted tests pass; full suite 937 passed with only the known
  `MetricServiceTest` ARPU baseline failure.
- Seventeen existing reports re-analysed and independently evaluated:
  deterministic 100/100, reference classifications 100/100, independent AI
  quality average 81.0/100 (range 74.4-83.8). The 90/100 intelligence gate is
  not yet met and Package 03C.3 is not self-accepted.

## Package 03C.4 — Competitor Intelligence Stabilization (2026-12-18)

- Implementation record:
  `PACKAGE-03C.4-COMPETITOR-STABILIZATION.md`.
- Fixed the release-blocking audited-business zero measurements by bumping the
  presentation snapshot version, so the Full Business Comparison subject row
  is recomposed from `perKeywordRankings`; all 17 frozen fixtures reconcile
  exactly with the rendered HTML.
- Added deterministic `CompetitorIntelligenceService` reconciliation for
  contradicted, abstained and unverified offering-specific classifications,
  and versioned `competitor_interpretation` to v6 with audited business
  context.
- Removed the default owner classification workload; unconfirmed listings stay
  available in an optional expandable disclosure.
- Corrected terminology and evaluation handling: empty reference checks are
  `UNTESTED`, and the independent AI quality gate remains a future acceptance
  requirement rather than a falsely self-accepted result.
- Prepared `BACKLOG.md` and `GROWTH-OPPORTUNITY-ENGINE-PLAN.md`; the next
  substantial package is 04C — Growth Opportunity Engine.

## QA Infrastructure (2026-12-20)

- Permanent evidence: `docs/ai-gbp-manager/evidence/qa/2026-12-20-qa-infrastructure/`.
- Documentation: `QA-INFRASTRUCTURE.md`, `QA-COMMANDS.md`, `CODEX-SKILLS.md`,
  `VISUAL-ACCEPTANCE.md`, `REGRESSION-LIBRARY.md`.
- Adds browser/visual/accessibility/evidence verification commands and ten
  repository-level Codex skills. Independent visual acceptance remains open;
  the current model cannot interpret screenshots, so layout findings await a
  vision-capable reviewer.

## R2 Final Functional Closure (2026-12-20)

- Permanent evidence: `docs/ai-gbp-manager/evidence/r2/2026-12-20-r2-closure/`.
- Resolves the prior R2 review findings: claim expiry under lock, truthful
  profile status, case-insensitive service identity, confirmed-service
  lifecycle labels, no duplicate preparation for approved actions, and content
  topic deduplication.
- QA pipeline now separates historical defect benchmarks from current-package
  acceptance and requires an explicit evidence folder for `qa:verify`.
- Real DEV authentication captured for `tomtoe6600@gmail.com`; the complete
  action journey is labelled simulated connected profile because the live DEV
  location's review is blocked by the monthly AI budget.
- Independent ChatGPT review remains mandatory; no self-acceptance.

## R3 execution and verification (2026-12-20)

- Tested implementation: `8eb209731868b45ddd24f33d5397ff06d63213c5`.
- Permanent evidence:
  `docs/ai-gbp-manager/evidence/r3/2026-12-20-8eb20973/`.
- Adds isolated simulated service-list execution with approval/read-back
  revalidation, a shared QA allowlist guard, duplicate-execution idempotency and
  a deterministic ranking comparison service.
- Real DEV NeoQRcode desktop/mobile verification and two genuine comparable
  DataForSEO Maps scans of Radiant Plumbing are included.
- Live Google write, provider read-back and observed owner acceptance remain
  external gates; no self-acceptance.

## R4 weekly management (2026-12-20)

- Tested implementation: `0df1e0daf757ab6ba79e00c61c436ae74f03a305`.
- Permanent evidence:
  `docs/ai-gbp-manager/evidence/r4/2026-12-20-0df1e0da/`.
- R3 entry fixes: simulation provenance labels and stable one-to-one ranking
  cell pairing (49 matched / 28 changed on retained evidence).
- Adopts 10x10 as the canonical full ranking grid and adds review growth
  materials, Profile Guard finding resolution and a deterministic weekly
  manager cycle.
- Real authenticated DEV browser, two genuine 10x10 DataForSEO scans and live
  provider operations remain external gates; no self-acceptance.

## R4.1 completion pass (2026-12-20)

- Permanent evidence:
  `docs/ai-gbp-manager/evidence/r4/2026-12-20-r41/`.
- Corrects R4-P1-01/02 (ranking comparator, weekly provenance/idempotency),
  completes distinct print materials and secure scoped photo upload, makes
  Profile Guard phone checks country-aware, and performs two genuine 10x10
  DataForSEO scans plus genuine DeepSeek Flash content and review AI output.
- Shared DEV deployment/migration, NeoQRcode review destination and
  independent visual acceptance remain external gates; no self-acceptance.

## R5 implementation (2026-12-20)

- Permanent evidence:
  `docs/ai-gbp-manager/evidence/r5/2026-12-20-r5/`.
- Corrects the R5 entry report measurement-scope inconsistency and the ranking
  comparator unchanged-cell key collision, raises print materials to print
  resolution with name wrapping, makes photo upload token consumption atomic,
  and adds monthly focus/report services, entitled scheduled weekly dispatch
  and due provider-operation orchestration.
- Shared DEV deployment, Stripe test lifecycle, provider refresh enablement
  and independent visual acceptance remain external gates; no self-acceptance.

## Growth report HTML design review (2026-12-24)

Awaiting owner comparison and independent visual review; no version is accepted.
No new provider scans, no PDFs, no production deployment.

- Comparison: https://dev.greplio.com/report-design-review/index.html
- Requirement checklist: public/report-design-review/README.md
- ZIP SHA-256: `de24f55b7682f17dd635a76d91b202ebe51aa66bb22095c03f642759c9594fde`
- Package 1 defects fixed: not-found map points shown as "0", recommendations,
  services and monthly table not reading their data, clipped opening, hardcoded
  search count. Open: no contact-mismatch section, 36-row competitor table,
  long business name, drafts not linked to the questionnaire.

## Design FINAL-CANDIDATE-01 (2026-12-24)

V2.2.3 plus the requested changes only. Awaiting independent visual review and
owner acceptance; nothing replaced. No provider scans, no application code changes.

- Report: https://dev.greplio.com/design-final-candidate-01-vlad-growth-report/index.html
- Comparison and screenshots: https://dev.greplio.com/design-final-candidate-01-vlad-growth-report/review.html
- Requirement checklist: public/design-final-candidate-01-vlad-growth-report/README.md; checks: qa.json (117, 0 failed)
- ZIP SHA-256: `1956ee0c1f080858affbabe75eebef3c3c81a1fbd5a9ca836445f5afa80f152e`

Update (same day, owner request): single hero H1, grid open by default, pricing
merged into the closing section. Earlier state kept as previous.html.

Commercial refinement (24 December): Sections 6 and 7 redesigned, qa.json 140
checks, 0 failed. Previous report: before-commercial-refinement.html. Awaiting
independent review; no application code changed.

Section 1 refinement (24 December): listing comparison first, three searches
explained. qa.json 156 checks, 1 failed (early-cta@320). Previous report:
before-section1-refinement.html. Awaiting independent review.

## Profile Optimization Score V1.0, FINAL-CANDIDATE-02 (24 December 2026) — awaiting review
- Report: https://dev.greplio.com/design-final-candidate-02-vlad-growth-report/review.html
- Specification: docs/ai-gbp-manager/PROFILE-OPTIMIZATION-SCORE.md
- Version 1.1: Vlad 68% on 63.65% coverage (80% minimum removed on owner instruction). 39 tests and 192 browser checks passed.
- ZIP SHA-256: e38e3121a590dea260a6e60efc2a0c5f289f892d7d2c25d4e618cd6f1cb27c0f
- Independent review: pending. Not accepted.

## FINAL-CANDIDATE-02.1 (24 December 2026) — awaiting independent review

- Report: https://dev.greplio.com/design-final-candidate-02-1-vlad-growth-report/index.html
- Comparison: https://dev.greplio.com/design-final-candidate-02-1-vlad-growth-report/review.html
- Scoring standard 1.2 (proposed): 70%, coverage 50.78%. 204 browser checks, 46 tests.
- ZIP SHA-256: 6fbdcc1c61f616e9dfc7359b89032d40ef3f6f5a6b70524df85916153fa84511

## FINAL-CANDIDATE-02.1, revision 2 (24 December 2026) — awaiting independent review

Replaces the entry above: five-column table restored.

- Report: https://dev.greplio.com/design-final-candidate-02-1-vlad-growth-report/index.html
- Comparison: https://dev.greplio.com/design-final-candidate-02-1-vlad-growth-report/review.html
- Scoring standard 1.3 (proposed): 67%, coverage 56%. 232 browser checks, 69 tests.
- ZIP SHA-256: 055b9594b8830740b90419a10600684fe542aa5df11601708430765464a44402

## FINAL-CANDIDATE-02.1, revision 3 (24 December 2026) — awaiting independent review

Full-width headline, numbered sections and assessment rows.

- Report: https://dev.greplio.com/design-final-candidate-02-1-vlad-growth-report/index.html
- ZIP SHA-256: 2d5c39c1aa647cd652209515ceb1ba555417e822552a9248c5f97a50b6700b42

## FINAL-CANDIDATE-02.3 (24 December 2026) — awaiting independent review

- Review index: https://dev.greplio.com/design-final-candidate-02-3/review.html
- Evidence notes: docs/ai-gbp-manager/evidence/assessment-1.5/README.md
- Standard 1.5 (proposed). Six businesses. 99 tests; browser results in the review index.
- Independent review: pending. Not accepted.

## FINAL-CANDIDATE-02.3.1 (24 December 2026) — awaiting independent owner acceptance

- Review index: https://dev.greplio.com/design-final-candidate-02-3-1/review.html
- Evidence notes: docs/ai-gbp-manager/evidence/assessment-1.6/README.md
- Standard 1.6 (proposed). Starting revision 48cda9e603926b2919b26ebb5d4d6928c24b751a.
- Not accepted.

## Business Growth Report, completion pass (25 December 2026) — not complete, awaiting owner

- Commits 9541c628 and 691d3f61. The review index and ZIP are delivered as expiring signed links, not committed.
- Checklist: `evidence/final-business-growth-report/README.md`; matrix: `TRACEABILITY.md` in the same folder.
- Blocked: tenth report (provider balance). Owner approvals: prompt activation, exposed-link revocation.

## Business Growth Report, closure pass (27 December 2026) — not complete, awaiting owner

- Matrix, reviews and open decisions: `evidence/final-business-growth-report/`. Review links are delivered as expiring signed links.

## GREPLIO-BUSINESS-TWIN-03 (30 December 2026) — not complete, awaiting independent review

https://dev.greplio.com/ui-review/business-twin-03-2026-12-30/index.html

| Requirement | Status |
| --- | --- |
| Google connection, automatic first collection | Verified |
| Real public profile response, normalized Twin | Verified |
| Original response in Advanced | Verified on DEV (not published here) |
| Initial reviews up to 100 | Partly: task ran and completed, listing has 0 reviews |
| Daily depth 10 | Verified (live task) |
| Depth 20, new/updated reviews, deduplication | Automated tests only |
| Daily full public profile | Verified once, queued by hand through Horizon |
| Scheduler dispatch | Scheduler runs the command; first real due collection is 31 December 05:22 Bucharest, NOT yet observed |
| Real AI profile intelligence | Verified |
| Real AI reply draft | NOT verified: the business has no reviews |
| Home shows completed work | Partly: suggestions shown; reply count and reconnect wording unchanged |
| Responsive 320/390/768/1440 | Checked: no overflow, no console or server errors |
| Admin view of diagnostics | NOT checked in a browser |
| Recommendation lifecycle (new, approved, rejected...) | NOT built |
| Eligibility by subscription | NOT checked |
| Retention of connected data (Google 30 day limit) | NOT built, owner decision |
| Scenario tests: multiple languages, sensitive reviews, prompt injection, time zones, worker restart | NOT added |
| Independent review | Pending |

## BUSINESS-TWIN-03.1 AI Brain control centre (30 December 2026)

Evidence: `evidence/business-twin-03-1-ai-brain/README.md`. Not complete: scheduler and live review proof open.

## BUSINESS-TWIN-03.3 (30 December 2026)

Evidence: `evidence/business-twin-03-3/README.md`. Awaiting independent acceptance.

## BUSINESS-TWIN-03.3 final closure (30 December 2026)

Report: `evidence/business-twin-03-3/closure/README.md`. Not independently accepted. Unattended run due
31 December 2026 05:22 Europe/Bucharest. ZIP SHA-256 `372feec7a87066f5723681416593dddbfbfc400fccd779607010271868b86232`.


## Project investigation (30 December 2026)

Report: https://dev.greplio.com/ui-review/project-investigation-2026-12-30/index.html
Evidence: `evidence/project-investigation-2026-12-30/`. Investigation; awaiting owner review. Scheduler fix applied afterwards on owner approval (272032c7).

## GROWTH-04.4 — from local intelligence to actionable business improvements (31 December 2026)

Report: https://dev.greplio.com/growth-04-4-evidence/report.html
Evidence: `evidence/growth-04-4/`; ZIP:
https://dev.greplio.com/growth-04-4-evidence/greplio-growth-04-4-evidence.zip
Tested revision `c852679b`. DEV-verified; awaiting independent review and independent visual acceptance.

## GROWTH-05.1 — from intelligence to Google profile improvements (1 January 2027)

Report: https://dev.greplio.com/growth-05-1-evidence/report.html
Evidence: `evidence/growth-05-1/`; ZIP:
https://dev.greplio.com/growth-05-1-evidence/greplio-growth-05-1-evidence.zip
Baseline `c852679b`. DEV-verified; awaiting independent review and independent visual acceptance.

## GROWTH-05.1.1 — service intelligence, categories and publication readiness (1 January 2027)

Report: https://dev.greplio.com/growth-05-1-1-evidence/report.html
Evidence: `evidence/growth-05-1-1/`; ZIP:
https://dev.greplio.com/growth-05-1-1-evidence/greplio-growth-05-1-1-evidence.zip
Implementation `1fea4a38`, evidence `2395646c`. Awaiting independent review and visual acceptance.

## GROWTH-05.1.2 — acceptance closure and profile optimization corrections (1 January 2027)

In progress on `feature/customer-dashboard`. The correction matrix and final evidence packaging
remain open; see RELEASE-CHECKPOINTS.md. Not declared complete.

## GROWTH-05.1.3 — focused profile optimization and acceptance closure (1 January 2027)

Report: https://dev.greplio.com/growth-05-1-3-evidence/report.html
PDF: https://dev.greplio.com/growth-05-1-3-evidence/report.pdf
Matrix: https://dev.greplio.com/growth-05-1-3-evidence/ACCEPTANCE-MATRIX.md
Evidence: `evidence/growth-05-1-3/`; ZIP:
https://dev.greplio.com/growth-05-1-3-evidence/greplio-growth-05-1-3-evidence.zip
SHA-256: https://dev.greplio.com/growth-05-1-3-evidence/greplio-growth-05-1-3-evidence.zip.sha256
Implementation `f41c6b2c`, evidence `1beb9b03`, final evidence update `660254b3`.
DEV deployment behavior verified for the distinctive service-inventory change; the exact served Git
revision has no exposed endpoint. Independent review and visual acceptance remain open.

## GROWTH-05.2 — Google profile optimization execution and verification (1 January 2027)

Report: https://dev.greplio.com/growth-05-2-evidence/report.html
PDF: https://dev.greplio.com/growth-05-2-evidence/report.pdf
Matrix: https://dev.greplio.com/growth-05-2-evidence/ACCEPTANCE-MATRIX.md
Evidence: `evidence/growth-05-2/`; ZIP:
https://dev.greplio.com/growth-05-2-evidence/greplio-growth-05-2-evidence.zip
SHA-256: https://dev.greplio.com/growth-05-2-evidence/greplio-growth-05-2-evidence.zip.sha256
Implementation `afc87b36`, verified-execution follow-up `bfc91a0e`, acceptance corrections
`53e4dc71`, evidence commit `41ee7f6c`. Tested revision recorded in the matrix: `53e4dc71`.
Live publication, independent review, visual acceptance and admin-screen verification remain open.
