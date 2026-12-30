# Greplio Feature Roadmap

Follow the [master roadmap](MASTER-ROADMAP.md) for release order and the
[checkpoint register](RELEASE-CHECKPOINTS.md) for the active decision.
Historical package IDs below retain their original meaning.

Date: 2026-12-14 (vNext update). The Growth Audit vNext workstream is governed
by `GROWTH-AUDIT-VNEXT-CONTRACT.md`. The six-delivery roadmap below is retained
as the accepted baseline for already-delivered work; where the two differ, the
vNext contract wins.

## Growth Audit vNext tracker

Status vocabulary: Pending, Investigating, Implementing, Awaiting independent
acceptance, Remediation required, Accepted, Blocked.

| Package | Delivery | Status | Notes |
| --- | --- | --- | --- |
| GROWTH-04.1 | Automatic Keyword Research | Awaiting independent acceptance | Automatic first analysis for a connected business without a click; Business Twin feeds search discovery (offered/declined services, goals, Google search terms); context-fingerprint discovery dedupe; approval-wording and review-language quality fixes. Tested `cadf2125`; evidence `evidence/growth-04-1/`. Connected US end-to-end and independent review remain open. |
| R5.1 | R5 core completion | Awaiting independent acceptance | Authoritative report scope with explicit denominators, period-correct monthly attribution, monthly focus eligibility/trace, product-scoped worker-time entitlement, print name wrapping and ARPU fixture isolation. Tested `a706e8eed84fd520de036c2497b917d97877d251`; evidence `evidence/r5/2026-12-20-r5.1/`. Shared DEV, Stripe test lifecycle and visual acceptance remain open. |
| R1-EP | R1 unified executive plan | Awaiting independent acceptance | Added `UnifiedGrowthPlan` so the opening summary, Growth Opportunities and 30-day plan all use the same Growth Opportunity Engine snapshot and stable opportunity keys. Removed no-action filler. Candidate `c4118c47`; see `RELEASE-CHECKPOINTS.md` and `REVIEW-INDEX.md`. |
| R1-RM | R1 consolidated remediation | Awaiting independent acceptance | Fixed R1a eligibility selection, R1b four-week calendar and per-action measurement, R1c legacy snapshot reconciliation via `PRESENTATION_VERSION 10`, and R1d evidence recovery and diagnosis. Added `R1-FEATURE-COVERAGE.md`. See `RELEASE-CHECKPOINTS.md`, `REVIEW-INDEX.md` and `BACKLOG.md`. |
| R2-F | R2 connected-owner follow-up | Awaiting independent acceptance | Claim lifecycle ownership transfer and cleanup survival, secure idempotent claiming, login/registration continuity, truthful connection status, consistent service decision/eligibility state, approval + manual handoff and content eligibility fixes. See `R2-FEATURE-COVERAGE.md` and `RELEASE-CHECKPOINTS.md`. |
| 00 | Development and acceptance contract | Accepted | Provisionally accepted on the submitted completion report; independent remote code inspection still outstanding |
| 01 | Business Understanding Intelligence | Awaiting independent acceptance | 01A investigation complete; 01B implemented the shared contract; 01C generated and independently evaluated live outputs and improved the Business Overview HTML; 01D refined owner questions; 01E resolved the prompt v5 regressions with prompt v6, deterministic epistemic normalization, review-freshness handling and a tightened Business Overview, then re-evaluated 14 businesses (`PACKAGE-01E-BUSINESS-UNDERSTANDING-QUALITY.md`) |
| 02 | Complete Profile Intelligence | Awaiting independent acceptance | 02A established the reusable service inventory, field matrix and premium HTML. 02B fixed fresh DataForSEO Business Info location resolution and scoring v8. 02C integrated prepared changes into HTML. 02D enforced prepared-action integrity, removed service-area "drop in" language, and ran two fresh end-to-end audits with actual AI generation (`PACKAGE-02D-PREPARED-WORK-INTEGRITY.md`) |
| 03 | Local Search Intelligence | Remediation required | 03A implemented customer search and service keyword intelligence; 03A.1 refined search intent. 03B added adaptive geographic scanning, per-keyword and per-offering ranking intelligence, an Admin AI Brain `local_ranking` module, and a premium ranking HTML section. 03B.1 fixed verified-offering integrity, service-area detection, geo keyword selection and directional interpretation. 03C added direct/service-specific/search-result competitor separation, DataForSEO competitor profile enrichment, deterministic per-offering service gaps and a `competitor_intelligence` Admin AI Brain module. 03C.1 fixed stable place-ID/CID deduplication, other-branch separation, canonical evidence in interpretation, per-keyword competitor comparisons and profile-difference presentation. 03C.2 added relationship classification for duplicate listings, branches, internal departments, competitor-owned attractions and co-located businesses; consolidated the authoritative competitor structure; made the summary deterministic; and generated 17 fresh reports (`PACKAGE-03C.2-COMPETITOR-RELATIONSHIP-ACCURACY.md`). 03C.3 separated ownership from commercial relevance, moved relevance to Admin AI Brain `competitor_interpretation` v5, hardened identity merging, removed legacy fallback, unified measurement status and made standalone HTML self-contained (`PACKAGE-03C.3-COMPETITOR-ARCHITECTURE-CORRECTION.md`); independent AI quality average 81/100, below the 90/100 gate. 03C.4 corrected the release-blocking audited-row zero measurements via presentation snapshot invalidation, added deterministic classifier reconciliation, removed owner classification workload, corrected terminology and evaluation-gate handling, and prepared the Growth Opportunity Engine plan (`PACKAGE-03C.4-COMPETITOR-STABILIZATION.md`) |
| GOE | Growth Opportunity Engine (04A-04D) | Awaiting independent acceptance | Integrated implementation of 04A/04B demand-and-service integration, 04C deterministic opportunity composition and prioritization, and essential 04D owner confirmation and business memory. Added persisted `growth_opportunities` and `growth_opportunity_decisions`, the customer-facing Growth Opportunities section, the interactive confirmation workflow, and the 320-1440px document overflow correction (`PACKAGE-04-GROWTH-OPPORTUNITY-ENGINE.md`) |
| AE | Action Engine (Package 05) | Awaiting independent acceptance | Corrected Package 04 commercial-intent separation, snapshot parity, contradictory explanations, service-confirmation consolidation, evidence-coverage ordering and tenant isolation. Added the GrowthActionBridge opportunity-to-action boundary, AI service-description drafting through the existing Brain, source-version linking on `business_actions`, the connected "Recommended improvements" section, and fresh DataForSEO validation for two unseen Austin businesses (`PACKAGE-05-ACTION-ENGINE.md`) |
| CM | AI Content Manager (Package 06) | Awaiting independent acceptance | Completed the critical Action Engine eligibility, version-integrity and idempotency gaps. Moved profile and service description drafting into the centralized AI Brain. Added the authenticated Content Center, deterministic content policy guard, managed GBP post and website article drafting, owner offer/event preparation, photo requests, content history checks, approval/scheduling state and provider capability documentation. External publishing remains disabled and unverified (`PACKAGE-06-CONTENT-MANAGER.md`) |
| 04 | Reputation and Review Intelligence | Awaiting independent acceptance | Package 07 added authorized review ingestion, the authenticated Review Center, centrally managed reply and theme intelligence, sensitive-review safeguards, approval/edit/submission integrity, review-driven content topics and the corrected Package 06 opportunity/content integration. External reply and post submission remain disabled and unverified without an authorized destination (`PACKAGE-07-REVIEW-INTELLIGENCE.md`) |
| 05 | Content and Photography Intelligence | Pending | Not started |
| 06 | Business Growth and Executive Intelligence | Pending | Not started |
| 07 | Actual AI Manager Execution | Pending | Separately authorized parallel workstream when ready |
| 08 | Recurring Management Intelligence | Pending | Not started |
| 09 | Premium Growth Audit Customer Experience | Pending | Not started |
| 10 | AI Search Visibility Intelligence | Pending | Must not delay the Google-first product |

Prior accepted phases, features and evidence recorded in `REVIEW-INDEX.md`
remain accepted. This tracker does not reopen or re-rank them; vNext packages
reuse accepted infrastructure unless a package explicitly changes it.

## Accepted baseline: six customer-facing deliveries

This section is the previous roadmap, retained as the accepted baseline.
Market priority is US-first (American English, USD, miles, US local searches)
with active US and Romanian testing retained for regression coverage.

## 1. Complete Free Growth Audit

One integrated public growth audit, no login required, delivered through the
normal application. Reuses the existing report engine, business understanding,
Keyword Intelligence, deterministic audit rules, profile optimization and
prepared-work services.

Includes: relevant commercial keywords and local demand; semantically distinct
tracking keywords; exact business identity verification; real 7x7 geographic
heatmaps for three useful keywords; complete local competitor comparisons;
comprehensive Google profile findings (services, categories, attributes,
accessibility); reviews with recent activity and observed owner replies;
Google post activity and photo opportunities; honest AI search visibility;
professional personalized prepared improvements; a prioritized 30-day growth
plan; the revenue calculator; and the final AI Manager offer.

## 2. My AI Manager and Profile Optimization

Connected (authorized) profile optimization with the shared
ProfileAnalysisEngine: evidence-backed drafts, exact signed approvals, and
read-only verification. Continues the Business AI Manager plan/action
lifecycle and adaptive owner review.

## 3. Google Content Manager

Google posts and photography prepared for human approval, tied to the
prepared-work services and the customer's business voice.

## 4. Review Growth and Reputation Manager

Review reply drafts for human approval, neutral review-request workflows, and
reputation monitoring using official Google rating/review counts and the
shared review data.

## 5. Continuous Growth and Monthly Reporting

Ongoing monitoring, Profile Guard, and a monthly customer report showing what
changed in calls, directions, website clicks, reviews and sampled visibility.

## 6. Commercial Activation

The $99/month per-location subscription with Stripe test checkout, audit-to-
subscription location provisioning, and the full SaaSykit plan/checkout flow.

## Cross-cutting obligations

- Deterministic first: every measurable fact uses PHP logic; AI is reserved
  for semantic understanding, interpretation and drafting.
- DeepSeek Flash is the default text model, with prompt caching and cost
  optimization preserved; providers remain independently configurable.
- No fake reviews, incentives, gating, or auto-published replies; AI replies
  are drafts only.
- Every delivery ships actual HTML/PDF reports, screenshots, test results,
  GitHub commits, and a complete evidence ZIP with a verified signed HTTPS
  download URL on dev.greplio.com.
- External gates (provider data-use rights, live Google OAuth, Stripe test
  keys) are confirmed as they become needed without stopping independent
  implementation work.
