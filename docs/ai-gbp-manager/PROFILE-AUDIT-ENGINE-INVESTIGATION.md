# Intelligent Google Business Profile Audit Engine

Status: research and architecture investigation only. No audit-engine
implementation, paid provider call, external Google modification, outreach or
prompt activation is included in this deliverable.

Date: 2026-12-02.

**Independent review:** [PROFILE-AUDIT-INDEPENDENT-REVIEW.md](PROFILE-AUDIT-INDEPENDENT-REVIEW.md)
adds mandatory coverage, semantic AI discovery, and API deprecation corrections.
It supersedes earlier capability assumptions where they conflict.

Scope: connected Google Business Profile locations, the shared read-only
analysis boundary used by public prospect reports, the Central Admin AI Brain,
and the deterministic action/approval infrastructure already implemented in
Phases 3-6.

## Executive conclusion

Greplio already has most of the reusable foundation. The next stage should not
build another GBP client, SEO engine, AI framework or workflow engine. It should
add a shared **Profile Capability Registry** and richer deterministic collectors
around the existing `ProfileAnalysisEngine`.

The central rule is:

> Google/provider capability, observed profile state and verified business fact
> are different things.

An empty field is not automatically missing. An unreturned field is not
automatically unsupported. A public observation is not authorized management
data. A successful API write is not proof that Google accepted or published the
new value. Every opportunity must be resolved through those distinctions before
AI reasoning or owner communication.

## 1. Research method and evidence states

Research used official Google Business Profile documentation first, official
bundle.social and DataForSEO documentation second, and clearly labelled local
SEO industry research only for hypotheses and presentation guidance.

A read-only capability discovery was run against the existing authorized
Harbor & Bean test connection through the current bundle.social adapter. It
made no profile writes and initiated no paid DataForSEO or AI operation. Raw
provider payloads remain outside Git. The sanitized structured result is in
`evidence/profile-capability-inventory.json`.

Every capability in this investigation uses one of these states:

| State | Meaning |
| --- | --- |
| `live_verified` | Read succeeded for the exact authorized test connection. |
| `live_empty` | Endpoint succeeded but returned no configured content. |
| `not_set` | A supported field was readable but currently has no value. |
| `documented` | Official documentation describes the contract; it is not live-tested here. |
| `documented_unverified` | Documentation and the deployed endpoint disagree or the account returned an unexplained client error. |
| `restricted` | Authentication or entitlement failed for this account/field. |
| `unsupported` | The provider explicitly reports that the location/category cannot use it. |
| `unconfirmed_capability` | Eligibility metadata is absent; no write may be proposed. |
| `deprecated` | Provider metadata marks a field/attribute as deprecated. |
| `alpha` | Google labels the API pre-release; it operates on live data and is not production-safe. |
| `not_implemented` | A documented provider capability has no current Greplio adapter. |

No capability is promoted from `documented` to `live_verified` because a page
returns HTTP 200 or because a similarly named business has the feature.

## 2. Complete current GBP feature inventory

### 2.1 Business Information location resource

The stable Business Information API location resource exposes these top-level
fields. The bundle.social location endpoint forwards this resource:

| Field | Important content | Current evidence |
| --- | --- | --- |
| `name` | Resource identifier | `live_verified` |
| `languageCode` | Profile language | `live_verified` |
| `storeCode` | Merchant store identifier | `live_verified` |
| `title` | Public business name | `live_verified` |
| `phoneNumbers` | `primaryPhone`, `additionalPhones[]` | `live_verified`, empty for test location |
| `categories` | `primaryCategory`, `additionalCategories[]`, category metadata | `live_verified` for primary category |
| `storefrontAddress` | Region, postal code, administrative area, locality, address lines | `live_verified` |
| `websiteUri` | Public website | supported and documented; not returned by the test snapshot |
| `regularHours` | Weekly opening periods | `live_verified` |
| `specialHours` | Holiday/special exceptions | supported; not configured in test snapshot |
| `serviceArea` | Service-area business type, places, region | supported; not configured in test snapshot |
| `labels` | Internal or partner labels | documented |
| `adWordsLocationExtensions` | Ads extension phone number | documented |
| `latlng` | Latitude and longitude | documented |
| `openInfo` | Opening status, reopening ability, opening date | `live_verified` for status/reopen |
| `metadata` | Place ID, Maps links, review links, Google-update flags, pending edits, feature entitlement | partially `live_verified` |
| `profile` | Business description | supported; not returned by current read |
| `relationshipData` | Parent location, child locations, parent chain | documented |
| `moreHours` | Category-specific extra hour sets | supported; not configured in test snapshot |
| `serviceItems` | Structured or free-form services and optional price | supported; current service-list response was empty |

Important `metadata` and category subfields:

- `metadata.placeId`, `mapsUri`, `newReviewUri`;
- `metadata.hasGoogleUpdated`, `hasPendingEdits`, `hasVoiceOfMerchant`;
- `metadata.canDelete`, `canModifyServiceList`, `canHaveFoodMenus`;
- `metadata.canOperateLodgingData`, `canOperateHealthData`;
- duplicate-location information;
- `categories.primaryCategory.moreHoursTypes[]`;
- category `serviceTypes[]`;
- location `relationshipData` for chains and parent locations.

`PATCH` requires an explicit update mask at the Google layer and supports
`validateOnly`. bundle.social derives the update mask from the provided
top-level fields and exposes `validateOnly`.

### 2.2 Business identity and contact

The audit may inspect name, primary category, secondary categories, description,
opening date, physical address, service areas, primary/additional phone numbers,
website, appointment/order/reservation links and social profile links.

Identity-sensitive fields include title, address, service area, coordinates,
phone, website and category. They are higher risk because incorrect changes can
affect trust, verification or search matching. They must not be auto-edited
from an inference.

Google's official description guidance currently specifies a 750-character
maximum. The bundle.social location documentation says 1500. That conflict is
resolved by the stricter Google guidance for validation; provider acceptance is
not evidence that a value satisfies Google's current content policy.

### 2.3 Categories

Categories are real provider identifiers, discovered by region and language.
They are not free text. A category audit must:

- verify that the current resource name still exists;
- compare it with the genuine core business activity;
- inspect category-specific service types and extra hour types;
- show category alternatives from the provider's available-category endpoint;
- treat category changes as high risk and owner-approved.

The test location returned `categories/gcid:coffee_shop` with 12 supported extra
hour types: access, breakfast, brunch, delivery, dinner, drive-through, happy
hour, kitchen, lunch, online service, takeout and senior hours.

### 2.4 Services, products and menus

Service-list and food-menu availability is location/category/region dependent.
Greplio must read entitlement metadata before proposing any edit.

Supported service-item shapes include:

- structured service item with a real category/service identifier;
- free-form service item with a localized description;
- optional price.

Food menus support menus, sections, items, item options, language-tagged labels,
descriptions, prices, allergens, dietary restrictions, nutrition,
preparation/portion metadata, cuisines and associated media keys.

Products are not interchangeable with services. Google's official local
guidance distinguishes eligible retail in-store products. No product CRUD
contract was established in the current Business Information/v4 adapter scope;
retail product support requires separate capability qualification rather than
inventing a service-list mapping.

The test service-list endpoint returned only its resource name. Food menus also
returned only the resource name while `metadata.canHaveFoodMenus=true`.
`metadata.canModifyServiceList` was absent, so service-list writability remains
unconfirmed for this connection.

### 2.5 Hours

The inventory includes:

- regular weekly hours;
- special/holiday hours;
- category-specific additional hours (`moreHours`);
- seasonal or temporary changes where represented by those fields;
- opening date and open/reopen status;
- cross-source consistency with the website/public observations.

The provider's `moreHoursTypes` list is authoritative for which additional hour
types can be shown on the location. The audit must never guess hours. The test
location returned 00:00-24:00 every day; that unusual shape must become a
confirmation question, not an automatic correction.

### 2.6 Attributes and features

Attributes are dynamic facts selected by category, region and location context.
Supported value types include BOOL, ENUM, REPEATED_ENUM and URL. Metadata marks
repeatability and deprecation.

Live test category groups were:

- From the business;
- Service options;
- Highlights;
- Popular for;
- Accessibility;
- Offerings;
- Dining options;
- Amenities;
- Crowd;
- Planning;
- Recycling;
- Payments;
- Children;
- Parking;
- Pets;
- Place page URLs;
- Place page attributes.

The live catalog contained 102 available attributes and no currently set
attributes. Examples include wheelchair-accessible entrance/parking/restroom/
seating, hearing loop/assisted listening, parking types, payments, Wi-Fi,
appointments/reservations, pets/children, meal options and social/menu/order/
reservation links.

Three live catalog entries were deprecated:

- `attributes/local_specialty`;
- `attributes/suitable_for_working_on_laptop`;
- `attributes/has_order_and_pay_ahead`.

Deprecated entries must never be recommended as new actions.

### 2.7 Media

The Media API supports photo/video inventory and these location categories:

`COVER`, `PROFILE`, `EXTERIOR`, `INTERIOR`, `PRODUCT`, `AT_WORK`,
`FOOD_AND_DRINK`, `MENU`, `COMMON_AREA`, `ROOMS`, `TEAMS`, `ADDITIONAL`.

`LOGO` remains documented in some bundle.social material but is deprecated in
Google's current Media API. The audit must treat it as legacy.

Media supports customer-uploaded items as well as owner items. Audit scoring
cannot use unverified image semantics as business facts. Relevance and quality
comparisons require evidence, owner confirmation or a separately evaluated
vision capability. No paid image generation is part of this investigation.

The test location returned one `EXTERIOR` photo with no description.

### 2.8 Reviews and reputation

The Reviews API exposes reviews, ratings, text, timestamps, replies, reply
moderation state, policy violations, review media, reviewer privacy and a
direct review-reply URL. Reply states include approved, pending and rejected.

bundle.social has an asynchronous review-import flow and a documented per-account
quota. Current defaults in that documentation are 5 reviews/month on Free and
200/month on Pro/Business. Greplio's current profile adapter does not use review
import.

The test account returned zero imported reviews and 200 remaining import
capacity. That is import state, not proof that the public listing has zero
reviews.

Review analysis can identify recency, response coverage, sentiment themes and
approved reply opportunities. It must not fabricate review counts, customer
intent, revenue effects or a causal ranking benefit.

### 2.9 Questions and answers

Google discontinued the Business Q&A API and its related notification types on
2025-11-03. Do not implement the retired management API. The old reference
pages are historical. DataForSEO still documents public Q&A collection; qualify
actual access and permitted observation separately. Public Q&A may inform
content opportunities where observable; it does not permit management writes.
See the official [Q&A change log](https://developers.google.com/my-business/content/qanda/change-log).

### 2.10 Posts, offers, events and alerts

Local Posts support standard, event, offer and alert formats, call-to-action
types, media, date ranges and recurring post metadata. The current profile
optimization adapter does not implement posts, and Phase 6 deliberately does
not expose publishing.

Posts can support customer experience and timely promotion, but Greplio must not
claim a guaranteed ranking effect. Future publishing remains a separate,
approved feature with human control and moderation/read-back.

### 2.11 Booking and contact actions

Place Action Links document appointment, online appointment, dining reservation,
food ordering/delivery/takeout, online shopping and related provider actions.
The allowed types depend on category, location, region and eligibility.

The bundle.social endpoint is documented, but the authorized test-account GET
returned HTTP 400. It is therefore `documented_unverified`, not supported by
assumption.

### 2.12 Performance and search visibility

Google's Performance API documents daily/single-date metrics including:

- impressions on Search and Maps, desktop and mobile;
- call, direction, website and messaging actions;
- bookings and menu clicks;
- messaging clicks where supported.

BUSINESS_CONVERSATIONS (2024-07-31) and BUSINESS_FOOD_ORDERS (2025-10-22)
are deprecated. Original chat/call history ended 2024-07-31; eligible profiles
may offer WhatsApp or SMS contact. Verify current metric definitions and account
entitlement, not historical enums.

Availability and metric naming must be verified per account. These are Google's
observed metrics, not causal effects of an audit recommendation. The current
bundle.social search-keyword call returned HTTP 403 for the test location and is
`restricted`.

DataForSEO Maps SERP samples can describe observed position in a bounded query,
origin, language and time window. They cannot establish a universal ranking or
future outcome.

### 2.13 Verification, edit status and other APIs

Additional documented surfaces include:

- verification methods and Voice of Merchant state;
- account management and invitations;
- notifications through Pub/Sub;
- lodging/hotel data with specialized amenities, accessibility, policies,
  sustainability and guest-unit fields;
- edit-status APIs for merchant-provided versus consumer-facing values,
  accepted/pending/rejected/updated-by-Google states, source and rejection
  reasons.

The edit-status API is `v1alpha`: it is not a sandbox, has no stability
commitment, operates on live data and should not be used as a production write
path. It may inform read-only diagnostics only after a separate risk review.

Health-related capability flags exist, but no generalized health-data audit
contract is established. Greplio must not infer medical specialties, services,
credentials or claims without authorized/confirmed evidence.

## 3. API capability matrix

Detailed machine-readable mappings are in
`evidence/profile-api-matrix.json`.

| Area | Read | Create/update | Verification | Current Greplio state |
| --- | --- | --- | --- | --- |
| Location identity/contact | bundle GET; live verified | bundle PATCH; not tested | re-read, Google edit status, public observation | reads implemented; selected writes only |
| Description | location `profile.description`; supported | location PATCH | re-read + policy validation | validation/execution boundary exists |
| Categories | current + available catalog | location PATCH | catalog validation + re-read | implemented |
| Regular/special/extra hours | location + category metadata | location PATCH or hours PATCH | re-read + structured comparison | implemented |
| Attributes | current + category/region catalog | attributes PATCH | re-read + definition/type check | implemented |
| Service list | service-list GET; live empty | service-list PATCH; eligibility unconfirmed | re-read + capability check | adapter exists; no proposal for test |
| Food menus | food-menus GET; live empty | bundle PATCH documented; not implemented | read-back | read implemented |
| Media inventory | media GET; live verified | bundle add/delete documented; not implemented | list + provider status | read implemented |
| Reviews | bundle async import/list; direct v4 | reply update/delete | moderation state/read-back | not in current profile adapter |
| Q&A | Google management API retired 2025-11-03; qualify public DataForSEO observations | no retired API mutations | public observation only where permitted | retired management API |
| Posts/offers/events | bundle/direct v4 | create/update/delete | read-back + moderation | not implemented; deferred |
| Place action links | bundle GET; live 400 | bundle POST/PATCH/DELETE documented | read-back | documented_unverified |
| Performance | Google/bundle analytics | none | metric window + source | not implemented |
| Verification | direct v1; bundle coverage unqualified | verification actions | Voice of Merchant/status | not implemented |
| Edit status | direct v1alpha | indirect through edits | live consumer-facing read | not implemented; alpha only |
| Lodging | direct v1 | location/lodging patch | read-back | not implemented; specialized |
| Public observation | DataForSEO live reads | none | place ID/CID + corroboration | shared adapter exists |
| Website evidence | controlled public fetch | none | content hash/date/source URL | no comprehensive collector |

## 4. Authorized live test observations

The isolated Harbor & Bean Coffee Co. connection was read through the existing
bundle.social account. The evidence strips credentials, tokens, raw URLs and
street-level address.

| Capability | Result |
| --- | --- |
| Location GET | Succeeded |
| Primary category | Coffee shop (`categories/gcid:coffee_shop`) |
| Phone numbers | Empty |
| Regular hours | 00:00-24:00 each day |
| Open info | Open; can reopen |
| Metadata observed | Can delete; can have food menus |
| Current attributes | 0 |
| Available attributes | 102 across 17 groups |
| Deprecated available attributes | 3 |
| Service list | Resource returned; no items |
| Food menus | Resource returned; no items |
| Media | 1 exterior photo; no description |
| Imported reviews | 0; 200 remaining import capacity |
| Search keywords | HTTP 403, restricted |
| Place actions | HTTP 400, documented but unverified |

This is a capability probe, not a complete audit verdict. Description, website,
secondary categories, special hours, additional hours, service areas,
relationship data and service items were not returned in this probe and require
field-specific reads before classification.

## 5. Data-source mapping

| Opportunity area | Authorized source | Public source | Customer source | Deterministic check |
| --- | --- | --- | --- | --- |
| Name/category | location resource + category catalog | Maps profile | owner confirmation | exact IDs, business activity fit |
| Description | `profile.description` | DataForSEO/Maps if exposed | approved final text | length, unsupported claims, links |
| Phone/website/address | location resource | public profile + website | owner confirmation | identity-sensitive stale-state check |
| Regular/special hours | location + category hour types | public hours + website | structured owner confirmation | timezone, overlaps, exceptions |
| Services | service list + `serviceItems` | profile services + website | confirmed service catalog | real IDs, duplicate/conflict detection |
| Products/menus | menu resource when eligible | public menu/site | approved product/menu data | eligibility, item structure, prices |
| Attributes | current + dynamic catalog | observable public attributes | explicit owner answer | definition, type, category/region, deprecation |
| Photos | media inventory | customer/owner public photos | customer upload | category/count/age/relevance evidence |
| Reviews | imported/authorized reviews | public rating/count/sample | correction feedback | source/date, reply state, no invented totals |
| Q&A | retired Google management API | public questions/answers where available and permitted | owner-confirmed facts for other content | provenance, freshness, safety |
| Posts/offers | authorized post history | public posts | business dates/offers | approved dates, claims, media |
| Booking/actions | place-action links | observed profile action | approved URL/action | allowed type, secure URL, eligibility |
| Search visibility | Performance API | sampled Maps SERP | none | query, origin, language, date, depth |
| Website opportunity | website fetches | public pages | owner confirmation | SSRF controls, page/date/hash |
| Competitors | DataForSEO samples | public profiles | none | category/market/intent similarity |

Website findings are hypotheses until supported by a retrievable page section and
confirmed where the claim affects a profile field. A website saying "emergency
plumbing" can justify asking the owner whether to add that exact service; it
does not by itself prove current operational availability.

## 6. Industry-specific discovery strategy

The engine must not maintain a universal checklist. It should combine:

1. the live category's service types and attribute catalog;
2. provider metadata and entitlement flags;
3. category/industry knowledge approved in the AI Brain;
4. observed profile and website evidence;
5. owner confirmations and previous decisions.

Initial evaluation cohorts should include:

| Business type | Category-specific questions/capabilities |
| --- | --- |
| Dental practice | real service types, appointment actions, accessibility, languages, emergency availability confirmation |
| Plumber/service area | service area, emergency/after-hours claims, appointment and contact actions, no storefront assumptions |
| Restaurant/cafe | menu, cuisine, dining/service options, reservations/order links, dietary and seasonal hours |
| Retailer | in-store product eligibility, shopping links, parking/accessibility, product media |
| Hotel/lodging | specialized lodging fields, amenities, room/guest units, accessibility, policies |
| Home and professional services | service-area boundaries, estimate/appointment actions, qualifications evidence |
| Healthcare/regulated business | permitted service claims, credential evidence, privacy, no inferred medical facts |

Category-specific knowledge may suggest a question or evidence source. It may
not override the live provider catalog or invent a supported field.

## 7. Proposed audit architecture

```text
Authorized location -----------\
Public DataForSEO observation ---\
Business website evidence --------\
Reviews, Q&A, media, performance --+--> deterministic collectors
Owner-confirmed facts ------------/            |
                                             v
                                 normalized evidence graph
                                  source + scope + state + freshness
                                             |
                                             v
                             Profile Capability Registry resolution
                      supported | unset | restricted | unsupported | deprecated
                                             |
                                             v
                         shared ProfileAuditEngine + existing
                         ProfileAnalysisEngine comparison layer
                                             |
                         +-------------------+-------------------+
                         |                                       |
                deterministic opportunities              AI prioritization
                 and validation gates                    and explanation only
                         |                                       |
                         +-------------------+-------------------+
                                             |
                         Business AI Manager plan/action adapter
                              connected: tenant/location scoped
                              prospect: isolated public report
                                             |
                                 owner approval when required
                                             |
                        deterministic execution + read-back verification
```

Core components:

- **ProfileCapabilityRegistry**: versioned definitions for fields, nested
  contracts, provider paths, supported states, category/region predicates,
  action eligibility, verification method and retention class.
- **Evidence collectors**: small read adapters for authorized profile,
  attributes/categories, media, reviews/Q&A, website, public observation and
  performance. Each writes evidence, not recommendations.
- **Normalized evidence graph**: fact key, value, source class, exact reference,
  location/prospect scope, observed/confirmed date, freshness, confidence,
  capability state and source terms.
- **ProfileAuditEngine**: deterministic completeness/conflict/opportunity
  analysis. It never treats an unsupported or unknown state as missing.
- **ProfileAnalysisEngine**: existing shared connected/public comparison engine;
  unchanged boundary and single SEO engine.
- **Business AI Manager adapter**: persists connected audits, versioned plans and
  registered actions under tenant/location scope.
- **Prospect adapter**: persists public-only snapshots/reports separately, with
  no authorized-profile data or ownership claim.
- **Central Admin AI Brain**: owns approved guidance, prompts, fixtures,
  evaluations, feature discovery proposals and lifecycle versions.

The deterministic layers own:

- identity and scope;
- capability resolution;
- numeric calculations and comparisons;
- evidence existence/validity;
- freshness and conflicts;
- action eligibility and risk;
- budget reservations;
- approval fingerprints;
- locking, execution, read-back and retention.

AI may select and explain the strongest valid opportunities. It cannot create
facts, metrics, capabilities, actions or approvals.

## 8. Recommendation and prioritization strategy

Every recommendation must contain:

- exact observed current state;
- proposed state or next question;
- evidence references and dates;
- capability and integration eligibility;
- whether it affects relevance, customer decision quality, trust or
  measurement confidence;
- confidence and known unknowns;
- owner involvement;
- risk and approval class;
- execution endpoint;
- verification method;
- expected result without guaranteed ranking attribution.

Recommended priority model:

1. Hard safety/accuracy: resolve identity conflicts, unsupported actions,
   stale values and policy violations first.
2. Customer-critical: wrong/ambiguous hours, contact path, service area or
   service availability.
3. Relevance: genuine primary/secondary category, real services, description,
   supported attributes.
4. Customer experience: photos, booking/contact links, menu, review response
   opportunities, Q&A.
5. Measurement/optimization: performance baselines, comparison and experiments.

Within each tier, rank using bounded factors:

- evidence confidence;
- likely relevance/customer-decision value;
- urgency/freshness;
- implementation effort;
- risk/irreversibility;
- whether confirmation is required.

Do not calculate or expose a single arbitrary "SEO score". Store factor
rationales and priority tier instead. A profile may validly produce no immediate
action.

## 9. Continuous feature discovery

Feature discovery is a governed pipeline, not autonomous production change:

1. Monitor official Google/bundle.social changelogs, API references,
   deprecation notices, policies and provider quotas.
2. Detect changed fields, enums, metadata, endpoints or limits.
3. Create a candidate capability with source URL and discovery date.
4. Validate the contract against provider documentation and exact location
   eligibility.
5. Probe read-only entitlements on an authorized test location.
6. Add deterministic fixtures and a capability registry draft.
7. Require explicit admin approval for any new write/action definition.
8. Canary with a bounded, specifically authorized test; measure and roll back.

The registry lifecycle is:

`discovered -> documented -> live_verified/restricted -> approved_for_audit ->
approved_for_controlled_execution -> deprecated`

No discovered capability can enter automated execution from AI research alone.
Deprecations immediately block new actions while preserving historical audit
records.

## 10. Owner approval and communication workflow

Owner involvement is generated only when:

- the value cannot be obtained from authorized provider data;
- a website/public observation is insufficient for a factual claim;
- a change is identity-sensitive or higher risk;
- a current value is suspicious or conflicts across sources;
- the customer must approve exact proposed text/structured values.

Questions use first person and include why help is needed, the exact question,
the expected input and what happens next. Use structured controls such as
yes/no/not sure, current/proposed hours, service selection and exact
approve/request-changes. Do not use a generic textarea for a one-tap fact.

Required safeguards:

- durable request identity and tenant/location scope;
- recipient authorization;
- deduplication and previous-answer reuse;
- expiration and cancellation;
- signed POST completion, never GET mutation;
- idempotent submission;
- immediate permission/action/current-value revalidation;
- immutable proposal fingerprint bound to scope, action, exact value, current
  value hash, proposal version, approver and timestamp;
- invalidation when any bound field changes;
- all-recipient completion/cancellation;
- no repeated question after a durable confirmed answer.

Communication must distinguish:

- `I found`: observed/verified evidence;
- `I need to confirm`: unknown or owner-only fact;
- `I recommend`: a proposal not yet applied;
- `Google accepted`: API response only;
- `Applied and verified`: read-back supports the claimed state.

## 11. Existing Greplio functionality to reuse

| Need | Reuse |
| --- | --- |
| GBP OAuth/location/channel mapping | `BundleSocialClient`, `GoogleBusinessConnectionService` |
| Authorized reads | `GoogleProfileReadService` |
| Capability snapshots | existing profile snapshot/capability records |
| Connected/public comparison | `ProfileAnalysisEngine`, `ProfileAnalysisContext` |
| Facts/provenance | Business context and fact services/models |
| Plans/actions | Business AI Manager, action validator/registry, growth plans |
| AI research/prompts/evaluation | Central Admin AI Brain services and lifecycle |
| Approval/request delivery | signed customer requests, notification and recipient services |
| Costs | AI/DataForSEO budget reservations and provider ledgers |
| Safe writes | proposal fingerprint, execution locks, stale-value and read-back flow |
| Retention | `ProfileRetentionService` and disconnect purge |
| Prospect analysis | Prospect report/identity/budget services and web/PDF snapshot |
| Admin/customer surfaces | Filament 5, Livewire 4, SaaSykit and Greplio design tokens |

No duplicate provider client, analysis engine, prompt registry, queue framework,
notification system or admin framework should be introduced.

## 12. Phased implementation plan and acceptance tests

### Phase A — Capability registry and evidence contracts

- Normalize the documented inventory above into one registry.
- Add connected/public source separation, state/freshness and retention classes.
- Extend `GoogleProfileReadService` only for fields needed by the registry.
- Build deterministic fixtures for every capability state.

Acceptance:

- unknown, unset, unsupported, restricted, deprecated and empty are distinct;
- catalog drift creates a review event, not an action;
- strong category/region filtering;
- no unregistered field/action can reach analysis.

### Phase B — Broad deterministic audit

- Add collectors for categories/attributes/services/menus/media/reviews/Q&A,
  website evidence and optional performance/public observations.
- Add field-level validation and owner-question eligibility.
- Generate evidence-backed findings with no AI dependency.

Acceptance:

- dental, plumber, restaurant, coffee shop, retail, lodging and service-area
  fixtures behave differently from live capabilities;
- no absent response becomes "missing";
- conflicting website/public/provider values remain conflicts;
- exact numeric comparisons and source dates are retained;
- a complete profile returns no forced action.

### Phase C — AI prioritization and shared plan

- Add the Profile Audit Intelligence registration/prompts/evaluations in the
  existing AI Brain module.
- Use compact structured output over prevalidated opportunities.
- Keep deterministic fallback and distinguish fallback execution.

Acceptance:

- unsupported evidence/action IDs are rejected;
- invented services, attributes, metrics or capabilities fail;
- priority tiers are explainable and bounded;
- the same engine supports connected and public contexts without leaking
  authorized facts into public reports.

### Phase D — Owner requests and controlled execution

- Implement only approved registered actions with provider capability.
- Use exact proposals and immutable fingerprints.
- Test all write paths against mocks/controlled fixtures.

Acceptance:

- concurrent approval/revocation/disconnect/pause/execution races;
- stale current values and modified proposals reject before write;
- ambiguous external outcome reconciles before retry;
- read-back distinguishes applied, pending Google review, rejected and failed;
- no public Google write without separate exact-owner authorization.

### Phase E — Continuous discovery and operations

- Connect documentation monitoring to capability candidates.
- Add admin visibility for coverage, stale capabilities, gaps, cost, failures,
  owner requests, exact prompt/knowledge versions and outcomes.
- Add bounded cost/freshness windows and safe scheduling.

Acceptance:

- daily high-risk/API checks and configurable substantive research run through
  the shared scheduler with no-change records;
- source changes require evaluation/approval/rollback;
- 1,000-location design uses the existing shared queue and tenant-scoped jobs;
- disconnected/paused/removed locations stop and purge correctly.

### Phase F — Controlled field expansion

Add only the next capabilities that pass Phase A-E gates:

1. read-only reviews/public Q&A (if available)/media/performance diagnostics; no retired Q&A management adapter;
2. food menus and supported media workflows;
3. booking/place-action links when entitlement is verified;
4. posts/offers/events only under their separate approved feature and policy
   scope;
5. lodging/retail/health specialization only after dedicated contracts.

## 13. Decisions and unresolved risks

- Description length conflict: use Google's current 750-character policy, not
  bundle.social's 1500-character example.
- Place-action links are documented by bundle.social but failed live with HTTP
  400. Do not enable until the exact cause/entitlement is understood.
- Search keywords are restricted (HTTP 403) for the connected test location.
- Service-list writability is unconfirmed because edit metadata was absent.
- Food-menu read is available but no current write adapter exists.
- Public Q&A observation, review import, performance, media upload, posts and verification require
  new adapters or controlled extension of existing compatible clients.
- Edit-status API is alpha and operates on live data; never use it as sandbox.
- Media semantic quality, review sentiment and website extraction can consume AI
  or external resources. Each needs a bounded budget and evidence status.
- Public provider rights, retention and redistribution remain governed by the
  existing Prospect Intelligence launch gate.
- No change can guarantee local ranking. Official guidance describes relevance,
  distance and prominence; outcomes require measurement.

## 14. Required independent-review artifacts

- `evidence/profile-capability-inventory.json`: field/feature inventory and
  sanitized live observations.
- `evidence/profile-api-matrix.json`: read/write/verification/current-adapter
  status by capability.
- `evidence/profile-audit-architecture.json`: components, boundaries, source
  classes and phase gates.
- `evidence/profile-audit-sources.json`: official and secondary source register.
- `evidence/profile-audit-SUMMARY.txt`: compact findings and limitations.
- `evidence/profile-audit-ALL-IMAGES.jpg`: investigation boards.
- `evidence/profile-audit-BEFORE-AFTER.jpg`: current narrow scope versus proposed
  comprehensive architecture.

Implementation must begin only after independent acceptance of this
investigation.
