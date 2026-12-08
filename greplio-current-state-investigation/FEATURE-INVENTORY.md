# Greplio — Feature Inventory

Statuses: IMPLEMENTED AND VERIFIED / IMPLEMENTED BUT UNVERIFIED / PARTIALLY
IMPLEMENTED / NOT IMPLEMENTED / BLOCKED / OBSOLETE OR DUPLICATED. "Verified"
means exercised in the running DEV app or a passing feature test with evidence.

## Acquisition (public, no login)

| Feature | Purpose | Status | Evidence |
| --- | --- | --- | --- |
| Google Places autocomplete | Pick the exact business listing | IMPLEMENTED AND VERIFIED | `PublicProspectAnalysis::search`, `public-journey.mjs`, `free-audit-journey-*` screenshots |
| Business discovery (DataForSEO) | Resolve listing identity from place ID/CID | IMPLEMENTED AND VERIFIED | `PublicProspectDiscoveryService`, `prospect_searches` (231 rows) |
| Keyword discovery | Adaptive commercial keywords | PARTIALLY IMPLEMENTED | `SearchIntelligenceService::discoverQueries`; recorded 5/5 fallback (`empty_response`) |
| Geographic scan | Sampled Maps positions | IMPLEMENTED AND VERIFIED | `GeographicRankingScanService`, heatmap in report, `prospect_budget_reservations` (internal_geo_scan) |
| Local Visibility % | Deterministic top-3 percentage | IMPLEMENTED AND VERIFIED | `LocalVisibilityService`; rendered gauge |
| Prepared work | Description/services/posts/photos/review plan | IMPLEMENTED AND VERIFIED (deterministic review) | `PreparedWorkService`; 3 reports `adaptive` + `deterministic_structural_review` |
| HTML report | Premium two-column report | IMPLEMENTED AND VERIFIED | `prospects/report`, `report-content`, 4 viewports, 0 overflow |
| PDF download | Matching A4 PDF | IMPLEMENTED AND VERIFIED | `ProspectReportController::pdf`; valid `%PDF-` in journeys |
| Share link | Opaque, expiring, noindex | IMPLEMENTED AND VERIFIED | `ProspectReportAccessService`; `prospect_reports.public_token_hash/encrypted` |
| Contact capture | Optional email + consent | IMPLEMENTED BUT UNVERIFIED (live) | `saveContact`; `prospect_contacts` (1 row) |
| Feedback | useful / not useful | IMPLEMENTED BUT UNVERIFIED (live) | `saveFeedback`; `prospect_events` report_feedback |
| Admin prospect desk | Admin-initiated analysis + outreach draft | PARTIALLY IMPLEMENTED | `ProspectDesk` Filament page, `ProspectOutreachService`; `prospect_outreach_drafts` (0 rows) |
| Public rights gate | Data-use rights confirmation | IMPLEMENTED BUT UNVERIFIED (admin) | `ProspectSettingsService::recordRightsReview`; `prospect_rights_reviews` (0 rows) |

## Connected Growth Audit (Google-authorized, no account)

| Feature | Purpose | Status | Evidence |
| --- | --- | --- | --- |
| bundle.social OAuth | Connect Google Business Profile | IMPLEMENTED AND VERIFIED (as far as human gate allows) | `FreeAuditConnectionController`, `FreeAuditConnectionService`; 19 connections |
| Channel selection | Pick the exact GBP location | IMPLEMENTED AND VERIFIED | `free_audit_channels` session, `channels()` |
| Connected report build | Authorized profile + shared research | IMPLEMENTED AND VERIFIED | `ConnectedFreeAuditService`, `BuildConnectedFreeAuditJob`; 21 connected reports |
| Identity matching | Match public listing to authorized channel | IMPLEMENTED AND VERIFIED (tests) | `ConnectedIdentityMatcherTest` |
| Session binding | Bind Livewire actions to server session | IMPLEMENTED AND VERIFIED | `ee95d24b` commit, `ConnectedFreeAudit` |
| Activation CTA | Continue to plan.start | IMPLEMENTED BUT UNVERIFIED (dead-ends) | `ConnectedFreeAuditReportController::activate` -> `plan.start` |

## Conversion and onboarding

| Feature | Purpose | Status | Evidence |
| --- | --- | --- | --- |
| plan.start | Route to registration/tenant creation | IMPLEMENTED BUT UNVERIFIED | `routes/web.php` `plan.start`; no product configured |
| $99/month plan | Commercial pricing | NOT IMPLEMENTED | `plans`/`products`/`plan_prices` tables empty |
| Stripe checkout | Payment | BLOCKED | `STRIPE_*` keys empty in DEV `.env` |
| Registration / auth | Account creation | IMPLEMENTED AND VERIFIED | SaaSykit `Auth::routes()`, `WelcomeOnboardingTest` |
| Onboarding add location | First location | IMPLEMENTED AND VERIFIED (tests) | `Onboarding/AddLocation`, `GoogleBusinessOnboardingTest` |
| Connect Google (dashboard) | Customer OAuth | IMPLEMENTED AND VERIFIED (as far as gate allows) | `ConnectGoogleBusiness`, `GoogleBusinessConnectionService` |
| Location access levels | Multi-user per location | IMPLEMENTED AND VERIFIED | `LocationAccessService`, `LocationAccessTest`; `locations` (0 rows) |
| Multi-location isolation | Tenant/location scoping | IMPLEMENTED AND VERIFIED (tests) | `MultiLocationIsolationTest` |

## Paid AI Manager (dashboard)

| Feature | Purpose | Status | Evidence |
| --- | --- | --- | --- |
| Customer dashboard | Filament dashboard shell | IMPLEMENTED AND VERIFIED (UI) | `DashboardPanelProvider`, screenshots |
| Business understanding | Facts + provenance | IMPLEMENTED BUT UNVERIFIED (no live data) | `BusinessContextService`, `business_facts` (0 rows) |
| Business assessment | Periodic assessment | IMPLEMENTED BUT UNVERIFIED | `BusinessAssessmentService`; `business_assessments` (0 rows) |
| Growth plan / actions | Registered actions | IMPLEMENTED BUT UNVERIFIED | `BusinessActionRegistry`; `business_actions` (0 rows) |
| Owner requests | Signed approval requests | IMPLEMENTED AND VERIFIED (tests) | `BusinessRequestController` (signed), `BusinessRequestService` |
| Profile optimization | Authorized profile changes (read-only) | PARTIALLY IMPLEMENTED | `ProfileOptimizationService`, `ProfileChangeExecutionService`; execution gated, no writes |
| Profile audit | Comprehensive capability audit | IMPLEMENTED AND VERIFIED (tests) | `ComprehensiveProfileAuditService`, `ComprehensiveProfileAuditTest` |
| Profile Guard | Policy drift scan | IMPLEMENTED BUT UNVERIFIED | `ProfileGuardService`; `profile_guard_scans` (0 rows) |
| Review monitoring / replies | Review sync + draft replies | NOT IMPLEMENTED (legacy removed) | only AI Brain pilot fixtures |
| Post management | Publish posts | NOT IMPLEMENTED (legacy removed) | — |
| Review requests (SMS/email) | Request reviews | NOT IMPLEMENTED | deferred by product decision |
| Monthly reporting | Paid reporting | NOT IMPLEMENTED | — |
| Subscription management | Change/cancel plans | IMPLEMENTED (SaaSykit) BUT UNVERIFIED | `Subscriptions` resources; `subscriptions` (0 rows) |

## Admin

| Feature | Purpose | Status | Evidence |
| --- | --- | --- | --- |
| Admin AI Brain | Central intelligence registry | IMPLEMENTED AND VERIFIED | `Admin/AiBrain` + `AiBrainModule` pages, `AiBrainTest` |
| Business Managers | Admin view of managers | IMPLEMENTED AND VERIFIED | `BusinessManagers` page, phase4/5 evidence |
| Profile Audits | Admin audit view | IMPLEMENTED AND VERIFIED | `ProfileAudits` page |
| Profile Guards | Admin guard view | IMPLEMENTED AND VERIFIED | `ProfileGuards` page |
| Prospect Desk | Admin prospect analysis | PARTIALLY IMPLEMENTED | `ProspectDesk` page |
| Prospect settings | Budget/rights/access config | IMPLEMENTED AND VERIFIED | `ProspectIntelligenceSettings` page |
| SaaSykit admin | Plans/products/billing/users | IMPLEMENTED (upstream) | Filament resources |

## Known defects / gaps

- Keyword discovery AI path does not succeed in production (empty response fallback).
- Prepared work lacks a semantic AI evaluation in production.
- Readiness score absent for 200/205 completed reports.
- `Roto-Rooter` recorded as "Manufacturer" (category mis-mapping).
- `opportunities` can be `[]` for completed reports.
- No $99 plan or Stripe test keys; activation path dead-ends.
- Legacy `.env` keys (90 `GREPLIO_*`) are unused by active code.
