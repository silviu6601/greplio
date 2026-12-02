# Comprehensive Profile Audit — independent acceptance and implementation requirements

2026-12-02. Reviewed baseline 22bb645b9385b03da92fe4b63545f7e209893d9c.
Research/design acceptance only, subject to the corrections in this document.
No application behavior, provider writes, paid scans, prompt activation or
production settings are changed by this review. The previous evidence archive
is historical; this addendum and corrected canonical inventory supersede it
where capabilities disagree.

## 1. Independent source corrections

- Google's Q&A API was discontinued 2025-11-03, including NEW_QUESTION,
  NEW_ANSWER, UPDATED_QUESTION and UPDATED_ANSWER notifications. Old reference
  pages returning HTTP 200 do not establish availability. Do not build that
  management adapter. DataForSEO still documents public Q&A collection; qualify
  actual regional availability, permissions and costs separately. Public
  observation never permits posting.
  https://developers.google.com/my-business/content/qanda/change-log
  https://developers.google.com/my-business/content/sunset-dates
  https://developers.google.com/my-business/content/notifications/change-log
  https://docs.dataforseo.com/v3/business_data/google/questions_and_answers/live/
- Original GBP chat and call history ended 2024-07-31; eligible claimed and
  verified profiles can now expose WhatsApp or SMS contact options. Discover
  eligibility and exact writable attribute/link contract, not arbitrary fields.
  https://support.google.com/business/answer/14919056
  https://support.google.com/business/answer/15013580
- BUSINESS_CONVERSATIONS deprecated 2024-07-31; BUSINESS_FOOD_ORDERS deprecated
  2025-10-22; MESSAGING_CLICKS counts button clicks, not conversations or leads.
  Verify each metric's current contract, historical date range and entitlement.
  https://developers.google.com/my-business/content/performance/change-log
  https://developers.google.com/my-business/reference/performance/rest/v1/DailyMetric
- Legacy InsuranceNetworks and HealthProviderAttributes methods deprecated
  2024-06-17. Do not implement them merely from old v4 references.
  https://developers.google.com/my-business/content/sunset-dates
- Logo remains a user-facing feature despite legacy LOGO API category
  deprecation; qualify PROFILE mapping separately. A preferred cover photo
  does not guarantee Google displays it as the first image.
  https://support.google.com/business/answer/6103862
- Stable v1 locations.getGoogleUpdated and locations.attributes.getGoogleUpdated
  exist. Qualify bundle.social exposure first; do not make alpha edit-status
  API a prerequisite or bypass the existing provider.
  https://developers.google.com/my-business/reference/businessinformation/rest/v1/locations/getGoogleUpdated
  https://developers.google.com/my-business/reference/businessinformation/rest/v1/locations.attributes/getGoogleUpdated
- Google attributes can be added/removed without API versions changing.
  bundle.social available attributes supports pageSize/pageToken and returns
  nextPageToken. Retrieve all pages; catalogue availability is not a selected
  business value or unconditional write authority.
  https://developers.google.com/my-business/reference/businessinformation/rest/v1/Attributes
  https://developers.google.com/my-business/content/attributes
  https://info.bundle.social/api-reference/platforms/google-business-attributes
- DataForSEO My Business Info documents public available/unavailable attribute
  observations, place_topics, rating_distribution, total_photos, logo,
  main_image, business URLs including book_online_url, public hours/work_time,
  and other public fields. Its available_attributes is not the authorized
  editable attribute catalogue. Qualify actual payloads, null versus omitted,
  timestamps, field coverage, terms and exact place ID/CID. Public reviews
  require separate documented tasks where needed.
  https://docs.dataforseo.com/v3/business_data/google/my_business_info/live/
  https://docs.dataforseo.com/v3/business_data/google/reviews/task_post/
- Google services guidance supports descriptions and prices, and relevant
  services may be highlighted for a query. Google local ranking guidance
  supports relevance, distance and prominence, accurate/complete information,
  reviews and photos; no guaranteed uplift from any individual edit.
  https://support.google.com/business/answer/9455399
  https://support.google.com/business/answer/7091
  https://support.google.com/business/answer/3038177
  https://support.google.com/business/answer/9049526
  https://support.google.com/business/answer/13580646
  https://support.google.com/business/answer/6123536
- Whitespark 2026 is an expert survey, not algorithm weights; use category,
  service and review findings as hypotheses and conversion/photo-quality
  guidance, never numerical SEO scores or guaranteed uplift.
  https://whitespark.ca/local-search-ranking-factors/

## 2. Full section-by-section audit obligations

The existing inventory is a starting schema, not a closed checklist.
For each location enumerate every applicable definition and nested field from
the current verified provider/catalogue. Include each in an internal coverage
ledger, even when no recommendation is justified. The ledger records field ID,
catalogue version, eligibility, read/write/verification capability, source,
observed value state, evidence freshness, evaluated state, decision rationale
and owner-action state. Distinguish known false, explicitly empty, omitted,
unavailable, stale, not applicable, restricted, deprecated, unknown and error.
Count coverage as assessed eligible definitions / known eligible definitions
with numerator/denominator and unknown catalogue pages visible. Never report
coverage complete if discovery/pagination failed. Do not turn coverage into
an arbitrary SEO score.

Area | Candidate quality improvements | Evidence and action constraints
--- | --- | ---
Business name | Accurate real-world name, duplicate/misleading name check | Website/signage/owner; no keyword stuffing; high-risk exact approval
Categories | Best real primary category; useful genuine secondary categories | Real category IDs, current catalogue, business evidence, verification risk
Description | Clear distinctive services, audience, useful facts, natural language; <=750 characters | Site/profile/confirmed facts; no invented promises, keyword stuffing or prohibited links/promotions
Opening date | Correct established/opening date | Owner or reliable dated records; never infer longevity
Address and coordinates | Correct location, unit, map pin, customer access | Authorized profile and genuine address; no fake locations or private SAB address exposure
Service areas | Accurate actual areas and business type | Owner-confirmed operating area; no ranking guarantee from adding cities
Phone and website | Correct primary/additional contacts, local landing link, usable contact path | Check matching branch, URL safety, broken/redirect links; high-risk changes
Social profiles | Relevant correct social URLs | Dynamic eligible attributes/region and verified business ownership of link
Booking/order/reservation/contact | Correct action type, valid direct destination, eligible WhatsApp/SMS | Place actions/attribute catalogue + authorized site; confirm actual channel; no legacy chat
Regular hours | Valid, consistent local-time schedule and split/overnight periods | Authorized structured values + website/owner; never infer from competitors
Special hours | Upcoming holidays, actual closures/openings and events | Locale-specific calendar is a reminder, not proof; ask only near relevant dates
More hours | Delivery, pickup, access, breakfast, lunch, other eligible hours | Category moreHoursTypes; confirm applicability and schedule
Open/verification/status | Temporary/permanent closure, pending edits, duplicates, Voice of Merchant | Verified provider status; escalate ambiguity; no auto-reversal or fabricated suspension
Services | Genuine missing offerings, useful names/descriptions, structured/free-form IDs, optional accurate prices | Website/confirmed offerings and service catalogue; write entitlement, preserve existing unrelated items
Products | Eligible retail inventory/product names/descriptions/photos/price | Confirm real current products; separate product UI/feed contract; no pretend service-list CRUD
Menus | Menus, sections, item labels, options, descriptions, prices, dietary/allergen/nutrition where supported | Current approved menu source; food-menu eligibility; no guessed allergens/prices
Accessibility | Entrance, seating, parking, toilets, assistive facilities | Every eligible definition; positive/negative facts not inferred from other businesses or photos
Parking and transportation | Eligible free/paid/on-street/on-site/accessible options | Confirm actual customer access and applicable conditions
Payments | Accepted cards/types, cash, debit, mobile/contactless | Exact catalogue enum/boolean; explicit factual evidence
Amenities and facilities | Wi-Fi, toilets, seating, outdoor space, comfort and other relevant amenities | Actual definition and applicable business evidence
Service options | On-site, online, in-store, delivery, takeaway, curbside, appointment and other options | Real business operation; never assume availability
Languages and planning | Supported languages, appointments, reservations, age/family/pet features when relevant | Dynamic catalogue + explicit confirmation as needed
Other attributes | Every newly discovered category/region group, ownership/self-identification, sustainability/recycling, industry-specific features | Sensitive/self-identification claims must be voluntarily confirmed, never inferred
Photos/video | Presence, recency, diversity, category coverage, clarity, authenticity, duplicates, useful customer decision visuals, cover/logo | Complete paginated inventory where permitted; distinguish owner/customer media; vision only if useful; real owner-supplied photos; do not fabricate real premises/team
Reviews | Actual rating/count, recent trends, response coverage, unanswered reviews, useful themes, reply quality and genuine review-growth opportunities | Separate imported subset from true public count; review policy, privacy and sample limits; no incentivized reviews or review gating
Public Q&A | Observe relevant customer questions only where currently exposed and permitted; use to inform approved content | Retired Google Q&A management API; no write adapter
Posts/offers/events | Actual history, topical relevance, accurate offer dates/CTA, gaps, freshness where observable | Delegate to content feature, no unsupported ranking claims, no publishing from audit
Performance | Supported Search/Maps impressions, clicks, calls, directions, bookings, menu clicks, search terms | Current entitled metrics only, retired metrics excluded; clicks not leads/sales
Local visibility | Relevant queries, comparable sampled Maps positions, geo-grid coverage | Phase 7 shared engine; no universal rankings, failure != non-appearance
Competitor comparison | Relevant category/service and market gaps; useful context for customer choices | Exact comparable listings; not evidence that the audited business offers a service
Lodging/health/other specializations | Discover eligibility and relevant specialist features | Separate verified contract, no discontinued health methods or inferred regulated facts
Internal/admin metadata | Store code, labels, language, parent/child links, resource IDs | Operational correctness, not public optimization opportunities; no leaking IDs/secrets

Every attribute from the actual catalogue must have an explicit assessment,
but the customer should see only meaningful prioritized opportunities and
a small number of useful questions. Do not ask 102 questions because 102
definitions exist. Example live test coffee shop: 102 definitions across 17
groups, 3 deprecated, 0 current attributes, 12 additional hour types. This
is a single observed category, not universal eligibility. The existing
sanitized artifact lists examples, not all 102 IDs; complete catalogue
enumeration and pagination is a required implementation acceptance proof.

## 3. AI must discover, not only rank predefined suggestions

Reuse existing Profile Optimization / GBP SEO Intelligence as the audit
owner. Expand it with explicit capability-discovery and semantic opportunity
research responsibilities. Coordinate shared knowledge with Prospect, Policy
Guard, Local Search, Competitor, Media, Content and Review intelligence.
No redundant module for the same SEO decision; each feature still has
registered intelligence, research, prompts and evaluation.

Two complementary stages:
1. Deterministic complete coverage, typed values, identity, conflicts,
   eligibility, policies, exact evidence paths, known/unknown state,
   provider-cost and retention rules. This yields validated observations
   and obvious deterministic opportunities; not just a list of missing keys.
2. AI semantic discovery: compare actual website, authorized profile,
   public observations, current dynamic catalogue, reviews, competitor
   evidence and prior confirmed decisions. Discover plausible service,
   description, attribute, photo, action-link or customer-experience
   opportunities that deterministic rules did not anticipate. Return a
   compact structured candidate with exact evidence IDs, target field or
   proposed capability ID, business-specific rationale, evidence strength,
   fact requiring confirmation, impact type and suggested next step.

Validate candidate references and semantics before acceptance. Evidence
presence alone does not establish support. AI may suggest an unregistered
capability for admin research, but cannot create an executable action.
Unknown facts become targeted questions or investigation, never asserted
values. Existing supported actions use deterministic registry/validation;
unsupported actions are honest manual suggestions or deferred. An optimized
field can remain unchanged. Let AI decide which of many valid opportunities
matter, without demanding an arbitrary count per section. Do not bury
business-specific discovery behind a fixed fallback template.

Recommendation impact tags: safety/accuracy, search relevance, customer
decision/conversion, trust/reputation, measurement. Evidence strength:
official guidance, observed data, credible empirical study, practitioner
hypothesis, owner-confirmed fact. Do not claim a direct ranking factor for
every attribute, a particular photo count, posting frequency, keywords in
description or review replies. Show expected qualitative benefit and
uncertainty; measure actual outcomes over comparable time windows.

## 4. Continuous capability discovery and continuous business audit

Shared Admin AI Brain research discovers changes to official references,
discovery/OpenAPI schemas, changelogs, deprecated endpoints, attribute
catalogues, types/enums, categories, policy, entitlement and pricing.
Use dated retrieval, source hashes and semantic diffs, not HTTP 200 checks
alone. A new/changed definition generates a candidate with old/new contract,
scope, evidence, possible customer impact, affected tests and migration
requirements. Prioritize high-risk policy/deprecation alerts. Reuse shared
research, evaluation, approval and rollback. New definition may be observed
read-only when verified; writes require approved adapter/action, permission,
schema, specific owner consent and verification. Retired capability blocks
new execution immediately; review pending proposals, do not delete lawful
historical audit records. Never auto-install code or grant permissions.
Scheduled checks must include actual no-change runs and simulated addition,
type/enum change, removal, regional difference and sunset tests.

Business AI Manager runs comprehensive initial audit then selective
event/freshness-based rechecks. Initial proposal cadence: daily critical
connection/policy signals and upcoming special-hour needs; weekly useful
changed profile/media/review signals; monthly comprehensive review and
category/attribute refresh where permitted and cost-effective; trigger
catalogue refresh on category/region/provider change. Actual schedules adapt
to source freshness, budgets, customer needs and outcomes. Separate cache
freshness from retention expiry. Reuse shared queue and budget infrastructure.
Never treat reused snapshot as a newly fetched observation. Reuse prior
verified facts, rejected actions and customer answers until stale or changed.
Ask minimal questions, not all unknown attributes. Group related necessary
questions where useful; respect preferences/reminders and authorization.
After specific consent and safe execution, verify read-back and consumer
visibility when available, record outcomes, compare independently. Public
prospect mode uses the same audit methodology but only public evidence and
truthful unknowns; no access, approval or customer facts implied.

## 5. Existing-code gaps requiring targeted implementation

Source at reviewed baseline: GoogleProfileReadService normalizes only selected
location fields and marks some omitted fields not_set; defaults region US
and language en when absent; optional HTTP 400 is broadly classified
unsupported. Its freshSnapshot uses unexpired snapshots and must separate
observation time from allowed retention. Collectors must use field masks,
explicit availability, pagination, exact identity and source-specific error
semantics rather than assume empty/unsupported. Do not treat 400 as proof of
noneligibility. ProfileAnalysisEngine::compare currently compares only a
small field subset and three conflict fields. Expand this shared engine
through small registry-backed helpers; do not create a second independently
maintained audit engine. Preserve existing approval/locking/retention,
Business AI Manager actions, protected public reports, cost accounting,
frozen onboarding and existing customer UI.

## 6. Phased acceptance

A: capability inventory, typed evidence and field coverage, pagination,
   exact states, current vs deprecated contracts, source-level read qualification.
B: comprehensive deterministic audit + controlled website evidence extraction
   (SSRF/redirect/size/time limits, robots/terms, no arbitrary external fetch;
   page URL/section/date, source trust). Cover all currently supported
   sections, route other opportunities to correct feature backlog.
C: semantic AI discovery/prioritization, evidence validator, compact schemas,
   high-quality model comparison with same pinned evidence, deterministic
   fallback, exact prompt/version/cost evidence and holdout cases.
D: use existing owner request, specific approval and action/read-back path;
   no public writes in this acceptance.
E: operational continuous feature discovery, lifecycle evaluation, actual
   admin source/prompt/coverage views and scheduling, measured costs.
F: extend media, menu, review, booking, content, specialist capabilities in
   their appropriate delivery phases, verified adapters only. Audit can
   report deferred/unsupported opportunities now without pretending to execute.

Acceptance set: at least six diverse genuine public profiles where permitted
and existing authorized connected test location; use appropriate additional
authorized categories when available, otherwise clearly labeled protocol
fixtures. Include strong profile/no action, dentist, plumber/SAB, restaurant,
retail, hotel, multi-branch cases. Verify exact listing identity and actual
evidence. Demonstrate every eligible field assessed or explicitly unknown,
no forced recommendations; no invented services/attributes, omitted field
not missing, false boolean preserved, all catalogue pages, semantic AI
discovery beyond existing templates, no repeat questions, correct typed
proposal, exact validation, no cross-tenant leakage, stale/changed catalogue
prevents execution. Public report short prioritized summary with expandable
full supported-section breakdown, same snapshot PDF. Admin sees exhaustive
coverage and exact evidence, customer sees only action needed. Evaluate
current/fallback vs candidate models and report factual quality, actionable
specificity, latency and actual spend. Existing owner-authorized up-to-$100
research benchmark applies to permitted DEV validation; keep total ceiling,
budget ledgers and protected access, no arbitrary tiny per-model limits.
No claim of real rank uplift from this test. Do not fabricate rights review,
send outreach, public edits or deploy experimental prompts.

Deliver the actual full investigation and accepted implementation stages
under docs/DELIVERY.md, commit/push application and inspectable permitted
evidence. Compact ZIP root ALL-IMAGES.jpg (legible actual screenshots or
labeled research boards), SUMMARY.txt (all field decisions, evidence,
findings, prompts, outcomes, costs, tests, limitations and Git refs), and
BEFORE-AFTER.jpg when meaningful. Existing research archive remains a
historical baseline; use this corrected specification for implementation.
