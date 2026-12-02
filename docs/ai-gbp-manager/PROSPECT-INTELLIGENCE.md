# Prospect Intelligence — public analysis and acquisition plan

Status: Phase 5B corrections and controlled-DEV administration implemented
behind provider-rights and budget gates. Updated 2026-12-03.
Owner requirement: no-login Google Business Profile analysis, personalized
web/PDF/video offer for prospective businesses, continuous AI improvement.
Proposed delivery: Phase 5B immediately after connected optimization (Phase 5);
reuse and extend the same local-search/competitor components in Phase 7.

## 1. Product and market rationale

BrightLocal's Agency Lead Generator offers a free audit but requires contact
details before the report; Localo provides tailored profile recommendations;
Local Falcon provides geographic visibility and AI insights. These establish
market precedents, not a proven Greplio conversion rate. Greplio differentiates
by showing useful evidence without an account and offering to perform approved
improvements, not by claiming its audit or AI is unique.

Two entry points, one shared analysis service:
- Inbound visitor searches business name + city or pastes a supported Maps
  URL, confirms exact listing, sees a free result without registration, email,
  credit card or Google OAuth. Offer optional report delivery and connection
  after value is shown; separate consent for marketing.
- Authorized platform admin selects a prospect, runs the same analysis and
  prepares a personalized report and outreach draft. No automated sending or
  bulk scan authorization implied. Later controlled acquisition workflow can
  integrate approved prospect discovery and delivery providers.

No separate SEO engine, tenant registration or management credentials for
public prospects. Reuse Phase 5 read-only rules, provenance, AI Brain,
Laravel queue, budgeting and rendering. Public records are not authoritative
tenant facts. On conversion, confirm exact identity and retrieve authorized
data afresh before any management action.

### Implemented Phase 5 shared boundary

Phase 5 now provides `ProfileAnalysisEngine`, a tenant-free,
location-free structured analysis component. Its `ProfileAnalysisContext`
supports:

- `connected`: authorized plus optional matched public evidence;
- `prospect`: public-only evidence with no ownership claim.

The engine owns deterministic comparison, evidence-key validation, action
identity matching, connected current-value hashing, prompt composition and
paid-run reservation. Connected Phase 5 persists its output as a location audit
and plan. Phase 5B should add a public-report adapter around this engine, not a
second SEO analysis engine.

The future Phase 5B implementation still needs separate:

- prospect search and exact-listing selection;
- Maps-link parsing and SSRF defenses;
- sampled Maps visibility evidence;
- prospect report persistence and share tokens;
- web/PDF rendering;
- Prospect Intelligence research, prompts, outcomes and improvement lifecycle;
- consent, abuse, retention and public-data-rights controls.

None of those Phase 5B features are implemented by this shared boundary.

## 2. Research and provider qualification

Published documentation, checked 2026-12-02:
- Search/discovery: POST /v3/business_data/business_listings/search/live
  https://docs.dataforseo.com/v3/business_data/business_listings/search/live/
  Pricing https://dataforseo.com/pricing/business-data/business-listings-api
  Base $0.012/task + $0.00036/item. Use for bounded batch discovery, not
  expensive autocomplete on every keystroke. Qualify filters, limits and
  data update timestamps; distinguish database observations from live results.
- Detail: POST /v3/business_data/google/my_business_info/live
  https://docs.dataforseo.com/v3/business_data/google/my_business_info/live/
  Supports querying identifiers such as place_id or CID. Published base
  pricing: Standard $0.0015, Priority $0.003, Live $0.0054/profile.
  https://dataforseo.com/pricing/business-data/business-data-api
- Visibility: POST /v3/serp/google/maps/live/advanced
  https://docs.dataforseo.com/v3/serp/google/maps/live/advanced/
  Supports keyword and specified search location, including coordinates;
  base price for up to 100 results Standard $0.0006, Priority $0.0012,
  Live $0.002. Depth and optional parameters can increase cost.
  https://dataforseo.com/pricing/google-serp/google-maps-serp-api
  https://docs.dataforseo.com/v3/serp/google/maps/overview/
- Google ranking guidance: relevance, distance and prominence/popularity;
  no way to guarantee a better rank. Reviews are one factor, not a causal
  forecast. https://support.google.com/business/answer/7091/
- Google Maps Places data restrictions and attribution:
  https://developers.google.com/maps/documentation/places/web-service/policies
  https://developers.google.com/maps/documentation/places/web-service/place-id
  https://developers.google.com/my-business/content/policies
- DataForSEO terms and interpretation:
  https://dataforseo.com/terms-of-service
  https://dataforseo.com/help-center/quick-answers-to-frequently-asked-legal-questions
  Their FAQ distinguishes derived analytics/reports from raw redistribution.
  It specifically discusses paying users. The owner may manually review the
  applicable account terms, upstream restrictions and intended use, recording
  the decision and scope for no-login reports, PDF/video exports, acquisition,
  caching/retention and attribution. A written provider response is one way
  to resolve uncertainty, not a mandatory prerequisite where applicable rights
  have otherwise been established. If rights remain unclear, keep affected
  uses disabled and seek clarification.
  Provider access does not itself settle upstream Google rights.
  No raw dataset redistribution or public API proxy. No restricted content
  in Git evidence or durable AI learning fixtures. Apply applicable terms,
  expiration, deletion and display rules to data, derived artifacts and caches.
- Market references:
  https://help.brightlocal.com/hc/en-us/articles/360000561648-How-does-the-Agency-Lead-Generator-Widget-work
  https://docs.localo.com/en/articles/12115771-what-is-audit-in-localo
  https://www.localfalcon.com/

No paid provider calls were made during this research. Actual account
availability, fields, latency, terms, costs and output quality require a
bounded acceptance run. Document capability matrix and effective contract
before enabling public functionality.

## 3. Scan pipeline and trustworthy comparisons

1. Search and disambiguate by business name + locality or validated listing
   identifier. Show candidate name/address/category and explicit selection.
   Maps links: allowlisted host/path, bounded redirects, SSRF protections,
   reject ambiguous or unsupported links. Never fetch arbitrary user URLs.
2. Fetch public business snapshot by exact place ID/CID. Retain source/date,
   identity evidence and field availability. GBP resource IDs are not Maps
   IDs. Do not mark the visitor verified owner.
3. Derive a few relevant, non-branded customer-intent search terms from
   observed business category/services and region. No invented services,
   unsupported search volume, or fabricated local intent. Allow one optional
   service/locality refinement.
4. Sample 3 relevant searches from a documented search origin, language,
   date, depth and search surface. Use returned Maps results to shortlist
   genuinely comparable competitors. Select up to 3 by overlap in intent,
   category/service, market and geography; record rationale and distances
   where available. Do not simply pick the biggest review count or a chain
   serving a different market. Handle sparse markets and service-area
   businesses without forcing comparisons. Obtain extra profile details only
   when a valuable supported metric is otherwise unavailable.
5. Calculate comparisons deterministically: current rating/review count,
   observed category/contact/hours/description or other available signals,
   rank within the sampled result set. Do not equate public absence with
   a missing management setting. Missing in results = not observed within
   checked depth, not globally unranked. No invented scores, leads lost,
   revenue loss, traffic, ranking causes, impression counts or promises.
   Only compare metrics whose source and definition are comparable.
6. AI prioritizes 2–3 meaningful evidence-backed opportunities, explains
   what a business owner could do, what Greplio could manage if connected
   and what requires confirmation. Permit no significant issue found.
   Evidence IDs mandatory for factual claims; deterministic validation
   rejects unsupported facts, impossible ranks or invented competitors.
7. Render one versioned report snapshot to web and PDF (and later video).
   Show observation date, sources, scope and limitations; no live update
   claim without refresh. Do not imply management access or customer status.
   Never hide strengths or exaggerate problems to sell subscriptions.

## 4. Report and conversion experience

Mobile-first, existing SaaSykit design, clear and accessible, no giant
technical dashboard. Target short 1-page web summary with:
- Exact selected business, date and clear public-data scope.
- What is already working.
- Evidence-backed competitor comparison: readable review-count/rating
  comparisons and sampled search positions.
- Top 2–3 actionable opportunities and why they matter.
- What Greplio can manage; optional connect/subscribe CTA at $99/location/mo
  (pricing target, subject to commercial configuration).
- Optional contact/report delivery consent, feedback and correction request.
- Share, print/download PDF. No login for viewing an authorized public report.

Use one data snapshot, not multiple AI analyses. PDF should be a concise
branded 3–5-page printable report generated from the same structured
content; verify accessibility, page breaks, visual legibility and fidelity.
Prefer existing server-side rendering infrastructure. Later optional
60–90 second video: evidence-backed script, deterministic charts/slides,
captions and licensed narration; no fake customer endorsement or fabricated
Google screenshots. Generate on demand for qualified prospects only after
the web/PDF format is useful and unit economics are measured. No video
generation required in Phase 5B; no new rendering service without need.

Shareable report links: opaque high-entropy token, noindex, configurable
expiry, revocation/deletion, no private/customer contact data, no enumerable
IDs, no provider secret leakage. Disable cache where terms require it.
Access and export obey the same expiry/data rights. User corrections are
unverified feedback, not automatically trusted business facts.

Admin Prospect Desk: exact listing identity, report status, spend,
opportunities, report links, draft, optional consented contact details,
suppression and conversion state. Draft only by default; no fabricated
personal research claims, generic fear-based messaging, scraping personal
contacts or automated outreach. Applicable recipient jurisdiction and channel
rules, suppression/opt-outs, deduplication and separate authorization
required before external sending. No prospect data sent to shared research.

## 5. Cost model and safeguards

Illustrative Live base cost for target + 3 competitor profiles and 3
Maps searches = 4 x $0.0054 + 3 x $0.002 = $0.0276/report.
10,000 such reports = $276 base DataForSEO; an assumed $0.02 AI/report
adds $200, combined $476. Not actual measured total; excludes discovery,
retries, optional fields, reporting, storage, outreach, hosting, video,
tax and billing variations. Example batch discovery of 1,000 listings =
$0.012 + 1000 x $0.00036 = $0.372 at published base price.
Standard/priority queue for admin batches where latency permits; Live for
interactive reports. Reuse SERP results rather than fetch competitor
details that add no evidence. Qualify actual account pricing and usage
and compute effective cost before launch.

Public endpoint protections: server-side API keys; rate limits per session,
IP (privacy-minimized) and place ID, bounded query/depth/count, debounced
search, bot protection, shared global daily and per-run budgets, atomic
reservations for every paid call, durable idempotency, checkpoint paid
outcomes, no automatic unknown-outcome retries, safe partial results.
Re-use only permitted fresh results; never cache restricted content just
to save cost. Cost caps configurable; pause or degrade gracefully on cap.
Measure spend per report and per qualified lead, not just cost per API call.
No mass scans or paid runs authorized by this plan.

## 6. Dedicated Admin AI Brain module — Prospect Intelligence

Mandatory registry module, shared HOW intelligence for public profile
assessment, comparable competitor selection, opportunity prioritization,
report narrative, clear CTA, and evidence-based outreach draft. Use existing
Profile Optimization, Local Search, Competitor and Reporting Intelligence
as approved dependencies; do not duplicate their knowledge or build a
second self-learning system. Deterministic identity, calculations, permissions,
costs, consent and external delivery remain code-owned.

Continuous improvement is required in Phase 5B, not a future optional item:
- Daily configurable high-risk API/policy/pricing checks; weekly substantive
  research of official sources, credible local SEO studies, competitor
  product UX, report clarity and ethical acquisition approaches; monthly
  consolidate approved findings; trigger research after quality failures,
  provider drift, sustained cost or conversion regressions. Use existing
  scheduler, budget, source provenance and no-change runs.
- Capture privacy-minimized events: scan start/completion/failure, latency,
  evidence/identity quality, report viewed (distinguish automated link
  previews/bots where possible), PDF download, voluntary useful/not useful
  and correction feedback, CTA, verified connection, paid conversion,
  opt-out and complaint. No hidden fingerprinting, sensitive profiling,
  personal prospect/customer text or contact details in shared training
  fixtures. Attribute only observed events; account for unknown journeys.
- Separate quality measures from commercial measures. Quality: correct
  listing identity, comparable competitors, evidence coverage, numeric
  accuracy, factual/clinical/category correctness as applicable, appropriate
  unknowns, actionable non-generic advice, accessible language, no
  unsupported claims. Operations: completion/latency/cost, false identity
  matches, duplicates. Commercial: qualified report-to-connect-to-paid
  funnel, opt-outs/complaints and cost per acquired customer. Denominators,
  time windows, cohort/industry/language and sample sizes explicit. Conversion
  is not proof of factual accuracy or causality. Never optimize deceptive
  claims, fear, pressure or excessive contact.
- Build representative anonymized/synthetic fixtures: exact/ambiguous names,
  multiple branches, closed/moved businesses, service-area business, sparse
  competitors, strong profile/no action, missing fields, wrong place IDs,
  inconsistent reviews, non-appearance in sampled results, multilingual,
  malicious external text, outdated data, provider failure, zero results,
  report expiry, and unsafe sales claims. Add regression fixtures from
  sanitized failures. Hard gates: zero wrong-identity joins, zero fabricated
  metrics/facts, no restricted exposure, no unauthorized external action,
  budgets/permissions/consent respected. Any safety failure blocks activation.
- All system/user/research/analysis/report/draft/evaluator prompts, schemas,
  models and effective sanitized previews in Admin AI Brain; record exact
  version dependencies, input facts, evidence references, costs, and results.
- Improvement loop: observe aggregate outcomes -> identify failure/opportunity
  -> research -> propose knowledge/prompt/report variant or no change ->
  evaluate against pinned baseline and holdout -> explicit admin approval ->
  bounded canary/A-B test where appropriate and consented -> measure ->
  retain/promote or rollback. Pin versions during each run; report sample
  sizes and uncertainty; avoid claiming improvement from tiny samples.
  A/B may vary report presentation or CTA, not facts, policy, permissions
  or suppression rules. A paid experiment needs explicit bounded authorization.
  Never auto-edit code, activate unapproved production prompts or send
  outreach based on AI learning. Retain last approved version on failure.
- Admin visibility: quality/eval history, sources and dated research,
  active/pending versions, sample size, conversion funnel, expenses,
  anomalies, next research, approval/rollback, explicit known limitations.
  Reuse existing shared lifecycle/eval/budget services. Do not create an
  LLM call just for deterministic analytics. No model fine-tuning required.

## 7. Phased acceptance

Phase 5: finish connected profile optimization and shared public-observation
read adapter, identity matching, evidence schema and source rules. Do not
delay the current task for a new sales product. Phase 5B: bounded MVP after
acceptance — no-login business selection, scan, 3 sampled queries, comparison,
web/PDF, Admin Prospect Desk with human-reviewed draft, dedicated AI Brain
module with research/evaluation/improvement lifecycle. First qualify terms.
Pilot on varied authorized-to-analyze public listings with explicit budget;
record real costs, failures, correct selection, meaningful strong/weak
findings, non-action cases and mobile usability. No external writes or
outreach without separate approval. Phase 7: shared advanced visibility
and competitor intelligence, optional richer geographic comparison. Later:
video and controlled acquisition scale only if measured value warrants.

Acceptance: actual public data evidence within provider rights, identity
tests, no-login/anonymous and admin authorization paths, safe Maps link
parsing, privacy/retention and abuse tests, cost/retry/idempotency tests,
report/PDF numeric fidelity, browser at 320/390/768/1440, optional CTA
handoff to existing OAuth flow, deterministic and AI eval gates, research
no-change and version approval/rollback demonstration. Full PHPUnit/Pint/
Composer/Vite; no PHPStan/Larastan. No new unrelated framework.
Follow docs/DELIVERY.md: push app and sanitized actual evidence to GitHub,
exact commits, small ZIP with ALL-IMAGES.jpg and SUMMARY.txt, plus
BEFORE-AFTER.jpg for comparisons, verified download and SHA-256. Include
actual reports/PDFs only where permitted; use redacted/synthetic examples
otherwise with explicit distinction. No secrets or restricted provider data
in Git. Stop for independent acceptance. This specification authorizes
documentation only, not implementation, provider charges, email or deployment.

## 8. Owner-directed controlled activation — 2026-12-02

The owner will manually review provider data-use terms. Continue implementation
and Phase 5B hardening without waiting for a provider support email. A written
provider response is not the sole acceptance route. Record a dated owner
attestation with reviewed sources/terms, covered report formats and uses,
retention/attribution limits, unresolved questions and any exclusions.
Do not mark rights confirmed before that review actually concludes that the
specific use is permitted; an owner decision does not override provider terms.

Controlled DEV acceptance: after the identity, access, stable-token, budget
idempotency, search-status and competitor correctness fixes, enable the public
workflow in a protected DEV environment without requiring a Greplio account.
Use a sandbox or permitted fixtures until live rights and budget are confirmed.
For real provider qualification, set PROSPECT_PUBLIC_ENABLED=true and
PROSPECT_PROVIDER_RIGHTS_CONFIRMED=true in DEV only once the owner has confirmed
the applicable rights. Set an explicitly authorized bounded total test budget
and a daily cap (suggested initial ceiling $1 USD, not authorization). Set
PROSPECT_AI_ENABLED=true only for bounded evaluation with AI costs included in
the total ceiling. Verify effective runtime config, exact identity and real
provider output; stop on cap, failures or uncertain permission. Limit public
access at the DEV perimeter or by a temporary test allowlist; do not make
the public launch reachable by arbitrary internet traffic during acceptance.
Do not commit environment credentials or enable global production defaults.

Keep production feature flags fail-closed until security, live validation,
cost controls and applicable rights pass, then activate through explicit
owner approval of environment, scope and budget. Continue Profile Guard
implementation in parallel with unresolved rights clarification, without
external Google writes, outreach, or unauthorized provider spending.
Follow docs/DELIVERY.md for actual evidence and compact review ZIP.
This documentation change does not assert that provider rights have already
been confirmed or authorize any charges or deployment.

## Owner-authorized live research benchmark — 2026-12-02

The owner directs controlled DEV activation and authorizes up to USD 100 total
for live provider research, AI model comparisons, geographic/competitor
experiments, report evaluation and necessary follow-up tests. This supersedes
the earlier proposed USD 1 testing ceiling. Do not impose arbitrary per-call,
per-business or per-model cost limits that prevent a useful comparison;
retain actual cost accounting, atomic reservations, duplicate-call prevention
and the overall authorized ceiling. This is a one-time research budget,
not a new recurring production budget. Spend according to evidence needs,
not merely to exhaust the allowance.

Enable public-analysis and AI functionality in protected DEV once the
applicable rights are established through actual owner review or documented
permitted test use. Do not invent a rights attestation or provider response.
Record reviewed sources, scope and exclusions; use restricted internal
validation where public redistribution rights remain unresolved. Preserve
production defaults, do not launch publicly or send outreach.

Benchmark actual Greplio outputs, not just provider responses or mocks.
Use at least six diverse genuine public businesses where permitted, including
a strong profile, a weak profile, a service-area business, different markets
and a multi-branch identity case. Compare evidence-backed search intents,
3x3/5x5/7x7 geographic sampling as useful, Live vs Standard execution,
comparable competitor selection, visibility metrics, concise web reports,
matching PDFs, and actual AI recommendations. Repeat a representative
subset to establish measurement stability, not claim causal ranking gains.
Qualify keyword/impression data only where authorized and distinguish
Maps observations from Search/Local Pack and private GBP performance.
Research current Local Falcon, BrightLocal, Localo, Places Scout and
Semrush Local offerings; treat vendor claims as claims, not verified
comparative superiority. Compare multiple suitable AI models against the
same pinned evidence and holdout, validate every factual/numeric claim,
record latency, cost, failure and actionability, choose based on measured
quality and maintainability. No paid call is needed for deterministic math.

Use the existing Local Search, Competitor, Prospect and Profile Guard AI
Brain modules for dated research, evaluated versioned improvements and
approval/rollback. Do not automatically promote experimental prompts.
Continue Phase 7 and outstanding Profile Guard corrections. No new
unrelated framework. No public Google writes, unauthorized customer
messages, mass outreach or Phase 8.

Deliver a compact review ZIP, preferably below 10 MB: ALL-IMAGES.jpg
with legible representative actual reports/grids and key workflow screens;
SUMMARY.txt with all tested businesses, actual findings, metrics, prompts,
model comparisons, cost ledgers, failure cases and limitations; and
BEFORE-AFTER.jpg for meaningful comparisons. Push permitted actual
individual reports, PDFs, grids, test records and source to GitHub,
rather than only a ZIP. Keep restricted data in authorized storage;
redact or use labeled fixtures in Git when required by terms. Follow
docs/DELIVERY.md, report exact commits, evidence paths, verified archive
checksum and direct download. Do not substitute preparation-only handoff
for live results if lawful access and budget are available.
