# Implementation Roadmap

Date: 2026-11-30. Proposed; gated on Phase 0 acceptance.

> Canonical update (2026-12-09): the live six-delivery roadmap is
> `docs/ai-gbp-manager/FEATURE-ROADMAP.md`. This file is retained as the
> historical phase-by-phase plan; where they differ, the feature roadmap wins.

## Permanent market decision (2026-12-08)

The United States is Greplio's primary target market. Use US businesses,
American English, USD, miles and relevant US local commercial searches.
Existing international capabilities remain supported where they already work,
but no additional market development is funded without owner approval. See
`AGENTS.md` and `US-MARKET-STRATEGY.md`.

## Phase 0 (this phase)

Backup, restore verification, security investigation, codebase/database/env/
integration/AI/UI inventory, baseline tests, KEEP/REMOVE/REFACTOR/DEFER
classification, clean-restart plan, docs, sanitized archive.

## Phase 1 — Clean foundation + first value

1. Clean SaaSykit foundation (auth, registration, tenancy, permissions, billing).
2. Location + assignment + invitation foundation.
3. Shared notification/action skeleton (email-first, secure action links).
4. Minimal responsive customer shell and admin shell.
5. Onboarding: Welcome -> Onboarding -> Add location -> identify/confirm GBP ->
   connect GBP -> initial AI business discovery -> initial business assessment.
6. Preserved test user re-onboarded in isolated dev environment.

## Phase 2 — Admin AI Brain foundation

Feature registry, shared research/knowledge/prompt/evaluation services, scheduling,
versioning, rollback, cost/performance monitoring. No new AI features before this
foundation exists.

## Phase 3+ — Feature slices (each with its intelligence module)

- Review replies (Review Reply Intelligence).
- GBP profile optimization / SEO (GBP SEO Intelligence + Local Search Intelligence).
- Content / posts (Content and Seasonal Intelligence).
- Review collection (Review Growth Intelligence).
- Reports (Reporting Intelligence).
- Profile Guard (Google Policy Intelligence).
- Competitor monitoring (Competitor Intelligence).
- Visuals / photo requests (Visual Intelligence).

## Final — deferred messaging/integrations

Customer review-request SMS/email, CRM, POS, booking — only after core is proven.

## Per-feature definition of done

Registered intelligence module; official sources and cadence; versioned
admin-visible prompts; evaluations and safety gates; tenant isolation; deterministic
write checks; admin visibility; commit + sanitized archive.

## Public prospect analysis and acquisition — owner requirement 2026-12-02

Greplio must also provide a no-login, read-only public Google Business Profile
analysis for prospective customers who have not connected a Google account.
This is a distinct acquisition feature, not a second optimization engine.
Proposed delivery: a bounded public-analysis MVP immediately after Phase 5
(Phase 5B); enrich local visibility comparisons using Phase 7 intelligence.

- Public website: search for a business by name/location or paste a supported
  Google Maps link, select the exact listing, run a free analysis without
  registration, payment or OAuth. Admin can initiate the same analysis for
  a prospect using a public listing identifier.
- Reuse the Phase 5 profile audit rules, source provenance and approved AI
  Brain knowledge. Register Prospect Intelligence for public assessment,
  prioritization, report presentation and evidence-based sales messaging.
  Keep prospect data separate from authorized tenant/location records.
- Qualify DataForSEO business listings search, My Business Info and Google
  Maps SERP read endpoints. Verify business identity (place ID/CID, address,
  category and coordinates as available), provider permissions, data rights,
  costs and limitations. No management API access or external writes without
  the owner's authorization.
- Compare public profile information, rating, review count, observable profile
  features and sampled search positions with genuinely comparable nearby
  businesses. Record query, origin/location, language, date and sample
  limitations. Separate not observed, unavailable and genuinely missing.
  No invented rankings, traffic, revenue loss, competitor facts or hidden
  profile settings; no claim that an unconnected listing was managed.
- Deliver a short, mobile-first personalized web report with evidence,
  competitor comparison, two or three meaningful opportunities, concrete
  next steps and an optional Greplio subscription/connect call to action.
  Downloadable PDF uses the same report snapshot. Short personalized video
  is a later optional rendering of the same evidence, after web/PDF and
  acquisition economics are validated; no separate analysis pipeline.
- Admin prospect mode supports generating a report and a truthful,
  personalized outreach draft for human review, with deduplication and
  consent/suppression safeguards. Sending outreach or bulk prospect scans
  requires separately authorized workflows and applicable compliance.
- Bound free-scan costs with rate limits, bot protection, deduplication,
  caching/retention consistent with provider terms, quotas and a hard
  budget. Shareable reports use opaque revocable links, expiration,
  noindex and no private information. No lead is created as a paying
  tenant or marked owner-verified merely because someone selects a listing.
- Measure cost per scan, qualified lead, report view and conversion; use
  actual evidence, not assumed conversion rates. A prospect can later
  connect the same exact listing, at which point verified authorized
  discovery supersedes public observations.
- Implementation requires real public-data acceptance evidence, correct
  identity matching, cost/abuse controls, public report and PDF verification,
  admin workflow and the canonical docs/DELIVERY.md GitHub + compact ZIP
  delivery requirements. This roadmap entry does not authorize paid scans,
  outreach, production changes or immediate implementation.

### Research-backed Phase 5B delivery specification

See [PROSPECT-INTELLIGENCE.md](PROSPECT-INTELLIGENCE.md) for the updated
2026-12-02 API/cost and competitor research, provider-rights launch gate,
no-login and admin workflows, web/PDF/video sequencing, quality and
acquisition measurements, and concrete acceptance criteria. Phase 5B must
include its own registered **Prospect Intelligence** module in the Central
Admin AI Brain, with continuous research, evaluations, outcome feedback,
versioned improvement proposals, approval, bounded testing and rollback.
The current Phase 5 connected implementation remains the priority; do not
begin Phase 5B until Phase 5 acceptance. Phase 7 enriches shared visibility
and competition analysis. Video remains a later optional rendering format.

Phase 5 provides the shared `ProfileAnalysisEngine` boundary with connected and
prospect context modes, deterministic evidence comparison and structured
opportunity validation. Phase 5B must adapt that engine to public-only scans and
persist prospect reports separately. It must not create another SEO analysis
engine.

## Comprehensive profile audit investigation — 2026-12-02

See [PROFILE-AUDIT-ENGINE-INVESTIGATION.md](PROFILE-AUDIT-ENGINE-INVESTIGATION.md)
for the requested complete GBP field/feature inventory, API capability matrix,
live test-capability observations, data-source mapping, industry strategy,
shared audit-engine architecture, prioritization model, continuous feature
discovery, owner-approval workflow, existing-code reuse inventory and phased
acceptance tests.

This is research and architecture only. It does not authorize implementation,
paid provider calls, prompt activation or public profile changes. The proposed
implementation extends the existing `ProfileAnalysisEngine` and Business AI
Manager; it does not create a second SEO engine or provider client.

### Independent audit acceptance and priority

Read [PROFILE-AUDIT-INDEPENDENT-REVIEW.md](PROFILE-AUDIT-INDEPENDENT-REVIEW.md)
for current deprecation corrections, exhaustive per-location coverage, semantic
AI discovery beyond fixed rules, field-by-field quality obligations, dynamic
catalogue drift and continuous optimization. Comprehensive audit expansion
is a core product and acquisition dependency: implement the shared capability
registry/coverage and semantic discovery as the next coherent chunk, coordinated
with Phase 7; no duplicate SEO engine, no retired Q&A adapter. Extend other
feature actions in their existing phases. Use the already-authorized up-to-$100
DEV research budget for permitted validation, not unrestricted production spend.
This documentation update is not a deployment or public-write authorization.

### Phase 7A — adaptive owner review and service discovery

[OPTIMIZATION-REVIEW-WORKFLOW.md](OPTIMIZATION-REVIEW-WORKFLOW.md) is mandatory alongside the independent audit review. Discover real service and feature opportunities from verified website, profile, comparable competition and measured search demand, then use an optional adaptive review with typed facts, exact selective approvals, partial resume and ongoing small requests. Extend the existing shared request/action/AI architecture; no blocking onboarding questionnaire. No external writes or paid calls authorized by this documentation change.

### Phase 7A implementation — 2026-12-03

The shared capability registry, exhaustive coverage/evidence ledger, controlled
website collector, semantic opportunity discovery, connected/public adapters,
capability-drift lifecycle and administrator audit view are implemented. See
[PHASE-7A-COMPREHENSIVE-AUDIT.md](PHASE-7A-COMPREHENSIVE-AUDIT.md).

The implementation remains read-only for external Google changes. Public
prospect output was exercised only through the internal-validation path while
public redistribution rights remain unconfirmed.
