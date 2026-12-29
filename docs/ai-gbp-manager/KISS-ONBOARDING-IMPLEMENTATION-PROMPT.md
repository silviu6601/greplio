# GREPLIO — KISS onboarding & Business Twin 01

Implementation assignment (29 December 2026). Scope: connection, mandatory initial DataForSEO profile and latest 100 review acquisition, versioned Greplio Business Twin and collapsed Advanced diagnostics. Prepare reusable refresh/reconcile services and a documented future schedule; recurring paid daily/weekly collection is a separate package. This is NOT a redesign of the audit, keyword research, billing or the entire dashboard. The research baseline was main 9cb4eb04b3d29a1b2b2f2db59de0561d3d7bad22; inspect the actual current branch and unmerged work before editing.

## Objective

A business owner clicks **Connect Google Business Profile** (or **Add business**), authorizes Google through the existing bundle.social integration, selects a location only when selection is necessary, then lands directly in the business dashboard. All necessary data collection happens in the background. Every connected location has a canonical, versioned internal Greplio Business Twin JSON representation, grounded in observed DataForSEO facts, with separate authorized management data and provenance. The twin is the shared business-intelligence foundation for future Greplio features. No duplicate welcome pages, manual business search, address/category form, explicit keyword selection, competitor questionnaire or mandatory assessment screen.

Read AGENTS.md, FEATURE-DELIVERY-CONTROL.md, the active roadmap, relevant package notes and existing tests first. Keep Laravel/Filament/Livewire and the existing Greplio visual system; mobile-first, KISS. Do not copy another application's proprietary visual design. Reuse existing routes, jobs, stores, services and provider adapters. Do not replace stable account management. Preserve frozen audit/report behavior, billing, existing provider pause and spending controls, and R5 write restrictions. Do not introduce any new budget limit or cost toggle. No Google profile mutation, publishing or review reply on enrollment; selecting the connected channel through bundle.social is part of authorized connection, not a Google profile edit. Do not deploy production. Obtain explicit authorization for live paid tests if required under existing project rules. No false proof.

## 1. Connection flow — one entry action, not one more wizard

- Zero locations: show one focused welcome card, short customer-facing text and primary action **Connect Google Business Profile**. Top-right **Add business** and any empty state use the same canonical start/resume action. Eliminate redundant pre-OAuth page and repeated prompts. Existing customers retain location switcher and Add business.
- Use current custom or hosted bundle.social OAuth mechanism already integrated; do not rebuild Google OAuth. Preserve callback server-side state, signed/expiring nonce, tenant/user authorization and CSRF protections. Authentication completion is not location verification.
- Resolve provider channels after OAuth: retrieve the connected GOOGLE_BUSINESS account and eligible channels. If provider explicitly selected a valid channel, verify that it is the one authorized/selected. If exactly one eligible unambiguous new location remains (after checking connected identities, without silently narrowing a user's search), select and verify automatically. If multiple eligible locations, show one accessible selection screen with business name, location/address or service-area indicator and website when available, optional search for long lists. Existing connected locations must be recognizable and cannot be duplicated. No automatic choice because a filter reduced multiple candidates to one. No eligible location: clear error and refresh channels, switch Google account, cancel/back. One selection at a time; user can add another after landing.
- Each connected location has its own bundle.social team and one selected Google channel. Keep temporary onboarding resources isolated, reuse an active session when safe, clean up abandoned unassigned temporary teams under existing rules; never unset/delete a live team's channel to connect an additional location. Use set-channel and read back the selected channel/externalId; verify returned Google location resource in subsequent authenticated read. Persist exact identity, not display name. Prevent cross-tenant claims, stale callbacks, double clicks and duplicate locations. Reconnect must retain original location, team and historical data, match original identity, never silently replace it with a different location.
- After verified connection, commit business/location and connection once; navigate directly to its dashboard. Distinguish Connected from Importing data. The owner may navigate while data loads. Show human-readable progress (profile, public listing, reviews), selected location, actual counts, and retry only for failed stages. A partial or paused provider does not disconnect an otherwise verified business.
- No LLM is necessary to connect, resolve IDs, validate API responses, count reviews or render diagnostics. The existing assessment/keyword pipeline consumes verified snapshots later; it must never be the enrollment gate or trigger duplicate paid retrieval. If matching existing report/analysis is reusable, reuse it; keep the rest of the feature out of scope.

## 2. Initial import — immediately after the persisted connection

Inspect actual versions of Dashboard, AddLocation, ConnectGoogleBusiness, GoogleBusinessCallbackController, LocationOnboardingService, GoogleBusinessConnectionService, GoogleProfileReadService, BusinessContextService, BusinessAssessmentService, ProfileOptimizationService, PublicBusinessObservationService, DataForSeoClient, ReviewIngestionService, SyncPendingReviewImports, ProfileRetentionService, their models, config, routes and tests. The baseline had two similar connect paths; assignChannel dispatched an initial assessment after commit, not a defined import sequence. Coordinate that hook and reuse existing snapshots/job ledger; do not launch parallel duplicate import or assessment paths.

Implement an idempotent after-commit import orchestrator, using existing queue infrastructure and persisted per-source stage/task state, scoped to tenant/location/provider identity and connection generation. Derive job/lock identity from location and connection generation; verify still connected/current on every write. Separate asynchronous stages and timestamps for authorized profile, public observation, connected reviews and public review sample. Resume only failed/incomplete work, reuse provider task IDs before submitting a fresh task, correctly handle retries/backoff and terminal errors, avoid duplicate paid POST due to refresh/callback retries. Preserve last known good snapshots with stale label; missing/unsupported/null is not zero. Do not wait synchronously for reviews or public API to complete in OAuth callback. Trigger appropriate downstream assessment once prerequisites are available; no duplicate report or ungrounded AI findings. Disconnect/reconnect must invalidate stale writes and preserve/purge data per policy.

### 2.1 Authorized owner profile — bundle.social (source of truth for editable fields)

Use existing /misc/google-business/location GET with teamId and documented read mask support. Retrieve documented core profile and metadata (Google resource identity, title, description, categories primary/additional, contact/website, address or service area, coordinates if provided, hours/open state, identifiers, capabilities/verification metadata actually returned). Use documented endpoints for service-list, attributes and available attributes, hours, media, place-action-links, search-keywords, food-menus where applicable. Fetch supported endpoints independently, paginate where necessary, respect capability flags and unsupported status. Do not pretend performance, reviews or missing fields have been fetched because a normalized empty array exists. Keep authorized and public data separately attributable.

Record Google metadata.placeId when supplied (same public listing identity), Google location resource name, bundle teamId and socialAccount/channel identifiers in their proper namespaces. Available category serviceTypes are suggestions, not actual offered services; normalize actual serviceItems separately. Validate returned resource identity where the API exposes it; do not mark a mismatched location verified. Never expose OAuth credentials in browser or log.

### 2.2 Full publicly observable GBP listing — DataForSEO

Use official Business Data API Google My Business Info Live Advanced:
POST https://api.dataforseo.com/v3/business_data/google/my_business_info/live
Request array with one task, e.g.
```json
[
  {
    "keyword": "place_id:<verified_google_place_id>",
    "location_code": 2840,
    "language_code": "en"
  }
]
```
The location code above is a US example only, not a default. Resolve correct location and language from the connected business and provider supported values; use location_name or location_coordinate instead when appropriate. Exact known cid can be a fallback using the documented cid keyword syntax if Place ID unavailable; never assume Google resource ID, bundle externalId, CID and Place ID are interchangeable. Prefer the already existing businessInfoByIdentityLive adapter. Use name/location discovery only if no trusted identity, verify using independent title/address/website/phone/geography evidence; ambiguous or contradictory matches remain unresolved, especially service-area businesses without a public street address. Do not downgrade to a similarly named competitor if a known ID does not match. If public identity cannot be established, leave connected owner data intact and offer targeted retry/resolve via existing mechanisms.

Validate actual task and result status, item shape, and exact matching public identity. Save normalized public fields and allowable source payload including all returned listing fields from the documented response: ids (place_id, cid, feature_id where supplied), title, category/category_ids/additional_categories, public address/address_info or service area information only if supplied, coordinates, contact/site, description/snippet if present, rating/review count/distribution, work_time, attributes, services/items/prices, images/photo count, links, price level, place_topics, related listings, popular times, claimed/open/operating status and any other supported fields. Preserve optional source fields without inventing values. Record field availability, queried geography/language, source, timestamp, match method and provider task identifier. Never overwrite authorized facts with public observations. 'Full' means all fields returned by this endpoint plus supported authorized reads, not privileged hidden competitor data or an undocumented endpoint. No required map grid scan, competitor extraction, Products/Q&A editing or keyword expansion in this assignment.

### 2.3 Latest 100 public reviews — DataForSEO

Use Google Reviews Standard queued API, not an imaginary synchronous endpoint:
POST https://api.dataforseo.com/v3/business_data/google/reviews/task_post
```json
[
  {
    "place_id": "<verified_google_place_id>",
    "location_code": 2840,
    "language_code": "en",
    "depth": 100,
    "sort_by": "newest"
  }
]
```
Use proper local geography/language (2840/en is an example); use the documented direct place_id field (or verified cid fallback), not the profile endpoint's keyword-prefix convention. Poll GET https://api.dataforseo.com/v3/business_data/google/reviews/task_get/{id} using persisted task id and existing queue/ledger. Baseline client clamped depth to 50; allow explicit 100 for enrollment without changing unrelated caller defaults or frozen reports. Check actual provider task status and identity; successful HTTP is insufficient. Persist up to 100 distinct newest reviews, including star-only reviews, based on creation/publication timestamp (not update time), stable review_id, nullable review_text and original_review_text, original_language, rating.value and rating_max, timestamp, owner_answer/original_owner_answer, owner_timestamp, optional review_highlights and permitted image metadata; preserve known original versus translated text, explicit null versus absent value, and safe provenance. Never synthesize rows or scrape a different business. Report fetched distinct count, source total if supplied, date and completeness; if listing has fewer than 100, collect all accessible reviews. Mark fewer-than-requested partial unless evidence confirms all available. Public review sample is read-only and is not the canonical owner reply queue. Result-level reviews_count and rating.votes_count are different from items_count; review-level reviews_count describes the reviewer, not the business. Validate result place_id/cid and task identity before accepting.

### 2.4 Connected reviews — bundle.social

Use existing team-scoped POST /misc/google-business/reviews/import, documented review-import status reads and GET /reviews?teamId=...&limit=...&offset=...; see provider review documentation. The import count is a count of **new** reviews to import, not an assurance of a total or current 100. Provider monthly allowance and rate limits may apply; do not create a new application cap. Reuse active import on conflict, store verified import id, handle PENDING/FETCHING/COMPLETED/FAILED/RATE_LIMITED as documented (including rateLimitResetAt), schedule reconciliation even if optional periodic synchronization is off. Read documented status fields (id, reviewsImported, error) with compatibility for previously supported shapes only where necessary. Test actual current provider contract. Paginate list correctly; response limit may be allowance, not page length. Verify sort/order; obtain sufficient pages to yield newest 100 by creation when available; stop on proven exhaustion. Reconcile imports already present without charging/reimporting unnecessarily. Map ONE/TWO/THREE/FOUR/FIVE to 1–5, handle real numeric legacy values and unknowns honestly; fix existing enum-to-zero hazard. Preserve local IDs and existing draft/reply references during upsert; enforce verified account/team and location scope. Distinguish successfully saved connected reviews from import counters. The connected Review Center owns reply workflow; public sample is separate evidence/fallback read-only, not another set of 100 to double count. No reply publishing.

## 3. Greplio Business Twin — canonical internal JSON and versioned evidence

**One twin per connected location, not per workspace or brand.** It is a read-model of the business, not a second editable Google profile. DataForSEO provides the public visibility baseline and customer-language sample. Bundle.social provides authorized management/connection context; owner-confirmed facts are a third source if previously available. Keep these sources in distinct namespaces, never pretend public observations equal authorized configured data. Future opportunity, keyword, competitor, content and review features read this same typed context rather than re-fetching an identical profile or relying on prompt memory. No LLM required to build the twin.

### 3.1 Persistence and contract

Inspect existing snapshots, provider task tracking, public observations, review tables and BusinessContextService before implementing. Reuse/extend them; do not create a second conflicting business profile, separate review inbox or fragmented truth. Use a single logical `BusinessTwin` service/read model per tenant/location with a schema version and stable IDs. Persist canonical normalized JSON snapshot (or project one deterministic versioned JSON from existing normalized snapshot/review rows with immutable references), maintain one current revision pointer and source-specific last-good revision/coverage. Keep review rows indexed by (tenant, location, source, review_id), with exact IDs opaque strings to avoid lost 64-bit precision, and materialize the latest verified 100 into the internal JSON/read model when requested; do not duplicate large arrays into many tables or every consumer. If policy disallows storing raw fields, store allowed normalized fields and record omissions with reason. Raw provider evidence is a restricted internal source attachment, not the customer twin or a standalone raw feed.

Suggested logical schema (illustrative, not fabricated live data; adapt names to actual code/schema):
```json
{
  "schema_version": 1,
  "twin_id": "internal-location-scoped-id",
  "location_id": "internal-location-id",
  "revision": 1,
  "state": "importing",
  "generated_at": null,
  "identity": {
    "place_id": null, "cid": null, "feature_id": null,
    "match_status": "pending", "match_method": null
  },
  "owner_confirmed": {},
  "public_profile": {
    "snapshot_id": null, "observed_at": null,
    "name": null, "description": null, "original_title": null,
    "category": null, "category_ids": null, "additional_categories": null,
    "address": null, "address_info": null, "coordinates": null,
    "phone": null, "website": null, "contact_url": null, "booking_url": null,
    "rating": null, "review_total": null, "rating_distribution": null,
    "work_time": null, "is_claimed": null, "attributes": null,
    "photo_count": null, "logo": null, "main_image": null,
    "place_topics": null, "popular_times": null, "people_also_search": null,
    "snippet": null, "extra_allowed_fields": {}
  },
  "public_reviews": {
    "snapshot_id": null, "observed_at": null, "target_count": 100,
    "provider_total": null, "returned_count": null, "distinct_count": null,
    "coverage": "pending", "oldest_timestamp": null, "newest_timestamp": null,
    "items": null
  },
  "authorized_management": {
    "connection_status": "connected", "profile_ref": null, "review_store_ref": null,
    "observed_at": null, "expires_at": null
  },
  "sources": {},
  "field_provenance": {},
  "sync": {"latest_attempts": {}, "latest_successes": {}, "pending_tasks": []},
  "intelligence": {"state": "not_started", "artifact_refs": []}
}
```
Authorized Google content is not a permanent aggregated snapshot: keep authorized references separate and subject to existing source-specific rights, expiry and access. Internal review JSON items include review id, publication timestamp, rating, original/display text as allowed, original language, owner response and timestamp when present, optional highlights, observation/source and field availability. No tokens, account credentials, reviewer identifiers/profile links beyond necessary lawful keys, or sensitive personal data in twin projection. Claim status in DataForSEO is not OAuth verification. `people_also_search` is not a proven competitor ranking. A missing public service list is unknown, not zero actual offered services. Do not populate empty `intelligence` with invented keywords or factual summaries.

Each snapshot or source field has provider, endpoint/type, requested identity, verified result identity, observation timestamp/provider datetime, acquisition run reference, coverage and permitted retention/expires_at. Store raw envelope plus matching item only for allowed internal debugging when authorized, encrypted/secured, separately from canonical projection; exclude unauthorized data and redact secrets. Keep new optional keys for forward compatibility as permitted. Do not embed links that create public raw feeds. Consumer API/service takes tenant and location, returns current allowed twin plus provenance; supports historical version as permitted. Version schema explicitly and test old-record migration/read without network or fabricated values. Each fresh validated acquisition records a pull/run (even no change); only commit meaningful canonical revision on data change or document version semantics consistently. No UI render, failed collection or partial invalid data can overwrite the last good source. Atomic updates and compare-and-swap/generation protection prevent late jobs reverting newer facts.

### 3.2 Reconciliation engine — implement reusable now, schedule later

Implement one shared initial and refresh acquisition path: `initial`, `refresh_public_profile`, `refresh_public_reviews`, `reconcile_pending` logical operations using current architecture names. Each run records local run UUID, trigger (onboarding, manual retry, future schedule), location/generation, source/stage, provider endpoint and tag, provider task id if returned, normalized status, raw provider status code/message, requested depth/sort/locale, timestamps (queued/submitted/polls/completed/last successful), attempts, next retry, counts, match result, error sanitized, previous/current snapshot references, cost only from actual provider result/ledger (do not estimate as observed). Pending task list from persisted ledger, not memory. Track latest attempted pull and latest successful pull separately. Provider task ID and stage remain durable after worker restart. Use explicit known status mappings; DataForSEO internal 20100 means created, 20000 means successful operation subject to result validation, 40106 may contain partial results. Reconcile tasks by id via documented Task GET; optionally use Tasks Ready to recover uncollected known tasks. No dependence on webhook. DataForSEO tag is correlation, not an idempotency key. For an ambiguous submit timeout (may have accepted), mark submit_unknown and reconcile via available provider evidence before another paid POST; do not falsely promise provider exactly-once behavior. Respect existing provider limits without new app spend caps.

On profile refresh, compare last validated source with new validated payload; preserve optional unknown/missing versus explicit value/null, do not infer deletion or closure from an incomplete result. Persist meaningful allowed field change observations with old/new values, source and time (e.g. category, hours, website, rating, review count, description). No auto-revert, publish or GBP write. On reviews refresh upsert by exact review_id; distinguish new review, edited observed text/rating, newly observed/changed owner response and no change. Compare review publication and owner timestamps correctly. A review disappearing from the newest-100 window is not proof of deletion. Keep a last-known-good 100-window with source timestamps and coverage; do not claim perfect current coverage after gaps. Maintain overlap and if future new items fill the entire window without a known anchor mark a possible gap and perform supported deeper catch-up when authorized. Never cross-match fuzzy public vs connected review IDs as certain, or overwrite owner drafts. Do not claim daily polling will detect replies to reviews outside fetched scope.

**Future scheduled package only:** default daily newest review read including existing owner replies (initial and refresh default newest 100; use supported deeper catch-up/targeted connected reconciliation to handle high-volume gaps); weekly full public profile Live pull + diff; frequent existing task reconciliation for pending submitted jobs. Later scheduler must call these same services, use each location's timezone and spread work, skip disconnected locations, honor existing provider enablement/pause/authorization, lease/lock per location-stage, reschedule after failures and expose next scheduled time. No recurring paid daily/weekly cron wiring or enabling in this package; retain existing scheduler behavior and ensure immediate initial acquisition and pending task completion actually run now. Suggested cadence is observational/read-only, never sends automatic replies.

## 4. Advanced — collapsed sidebar group, not onboarding

Create location-scoped **Advanced** group collapsed by default, containing **Data & sync** (names may follow Filament conventions). No provider/debug technical detail on main onboarding card. Reuse snapshot/task models. Show last sync/attempt, connection vs source availability, proven identity, request state and actual field/review counts.
- Show Business Twin (normalized JSON and current revision), Public profile, Latest 100 reviews with owner reply observations, Pull history, Tasks, and Authorized profile within one simple Data & sync page (tabs as appropriate). Display each source's latest attempt, latest success, actual timestamps, coverage, requested/returned/distinct counts and retry/error; pending task IDs safely scoped, lifecycle, sanitized provider status, next retry. Compare latest current data to previous allowed revision; show no-change runs without inventing differences. Show formatted normalized JSON/copy allowed fields; full untransformed DataForSEO source payload restricted to authorized internal diagnostics when licensing permits, never onward raw customer dataset/feed or raw downloads without separate written rights. Expose status and transformed owner-facing views, not fake results. Date/time display in location/user timezone, store UTC.
- Role checks and tenant/location scope server-side, including copy/export endpoints, direct URL and changed Livewire properties. Do not serialize restricted fields into client hydration. Remove credentials, tokens, auth state, API headers, private account identifiers and unnecessary reviewer personal information; never expose raw provider payloads publicly. Use existing retention and purge; Google Business Profile API terms impose limits on storage and use of API content, including 30-day temporary retention conditions; do not extend existing policy, aggregate restricted content or send it to external models unless permitted. Apply distinct source policy for DataForSEO, its terms and privacy. Its legal FAQ prohibits onward distribution of untransformed standalone feeds/dumps/raw API access without a written agreement; originating search-engine terms and GDPR still apply. Verify applicable license and permitted retention/use before exposing provider-derived review data or sending it to AI. Restrict raw view to internal support/admin with audit, or omit if rights unclear. Document field-level redaction and data access.
- On dashboard elsewhere present owner-facing facts and next actions, without JSON or duplicated review list. Do not alter entire navigation or add an unrelated configuration panel.

## 5. Acceptance and execution

Before coding, use existing coverage matrix/notes to map stable IDs to relevant existing feature IDs (including applicable G2 and G4). Verify actual existing paths, data model, migrations/rollback and tests. Implement in the same assignment; preserve tenant isolation and responsive UX. Use deterministic provider fixtures for every edge and actual readback on authorized isolated DEV where available. Prioritize:
- ONB-01: no-location signup and existing owner Add business both reach same direct OAuth start with no redundant form. Cancellation, leave/reload/resume, back and retry work; no duplicate pending record.
- ONB-02: sole eligible channel auto-selected, explicit valid selected channel respected; multi-location lists once and chooses required business; same-name branches, already-connected locations, search filtering, zero channels, invalid/expired/replayed callback and cross-tenant tests; set-channel readback matches; reconnect preserves existing identity, no duplicate team/business.
- ONB-03: after selection, actual dashboard visible while async initial import runs; refresh/double callbacks do not create duplicate jobs/provider acquisitions. Existing assessment is coordinated; stale reconnect/disconnect jobs cannot write.
- DATA-01: authorized comprehensive read, capability gated calls, missing vs zero, no false verified or overwritten facts, no write APIs used. Predefined suggestions not claimed as actual services.
- DATA-02: exact Place ID/cid verified request and response, wrong known ID rejected, missing Place ID and service-area ambiguity handled, correct geography/lang, public response preserved and normalized; source timeout/pause/retry does not block onboarding. Existing report reuse works where appropriate.
- REV-01: explicit depth 100 and newest sort; queued task lifecycle, valid task result with 100 distinct, boundary cases 0/1/99/100/101 and fewer available, star-only included, duplicate/pending/mismatch/failure/429/cancel; repeated poll does not re-submit task; actual count reconciles with DB.
- REV-02: authorized import count semantics, 409 reuse, 429/rate-limit resume, status field compatibility, pagination, sorting by creation timestamp, enum stars, duplicates, preserved local IDs and existing replies, import count vs stored rows, test tenant/team isolation. Show partial honestly under actual provider allowance.
- TWIN-01: create one stable current business twin per connected location after initial collection; JSON version/provenance and known-vs-unknown; 100 latest distinct review rows visible under allowed internal representation; repeat refresh remains same identity, no duplicate business or reviews. Source change creates traceable revision; unchanged pull updates last-success time without false changes; partial, malformed, old/disconnected jobs cannot replace verified source. Authorized data expiration leaves appropriate unavailable reference; no prohibited permanent aggregation. Consumer integration uses shared twin, no independent re-fetch by render.
- TWIN-02: new/edited review, newly observed/changed owner reply, review falls outside window, gap without known anchor, provider count vs row count, missing timestamp/no review_id, source mismatch, out-of-order concurrent results. No deletion or reply action inferred. Existing retry path resumes task with known id, unknown acceptance not blindly retransmitted.
- ADV-01: collapsed group default at desktop and mobile, expanded read-only JSON views, actual source/timestamp/counts, latest attempt versus latest successful data, latest pulls and tasks, history/diff, copy sanitized, no tokens or cross-tenant response even by direct route; retention policy.
- REG-01: existing locations, location switcher, login, dashboards, review reply drafts, reporting and existing audit controls unaffected; no unintended charge/post/reply/profile mutation.
- DEV-01: proof screenshots before/after/reload at 1440 and 390 px, plus 320/768 responsive checks; use verified DEV revision and isolated authorized test customer, public sanitized evidence links and checksum ZIP per AGENTS. Capture owner connect, 1-location dashboard, multi-location selector, progress and completed/partial views, expanded Advanced; show proof of exact matching identity and actual distinct counts without exposing private data. Genuine Google sign-in and provider reads cannot be replaced by fixtures. If provider keys, paid collection, owner OAuth or capacity block live proof, mark exact cases DEV BLOCKED and explain what is needed; do not declare PASS or enable live paid requests solely to get screenshots. No production deployment or automatic merge.

Deliver: changed files/methods, tests with actual expected/observed results by ID, schema changes if needed, explicit verified vs partial/blocked, full DEV/evidence URLs, commit, no self-acceptance. Keep user-facing UX simple; technical complexity belongs behind onboarding.

## 6. Authoritative reference index — re-check contracts before coding

Bundle.social:
- https://info.bundle.social/welcome
- https://info.bundle.social/api-reference/introduction
- https://info.bundle.social/knowledge
- https://info.bundle.social/knowledge/social-accounts/google-business (channel/team behavior)
- https://github.com/bundleglobal (official organization; SDK/OpenAPI corroboration)
- https://bundle.social/google-business-profile-location-api (location-level capabilities)
- Use provider API-reference navigation for Custom social account connection, Get social account by type, Connect, Set channel, Refresh channels, Google Business Location, service-list, attributes, media, action links, search keywords, posts, review import and list/status endpoints. Verify current request/response definitions and enum/rate-limit behavior rather than relying on marketing pages.
- https://info.bundle.social/api-reference/introduction is the starting point for the current API reference and base URL https://api.bundle.social/api/v1.

DataForSEO:
- https://docs.dataforseo.com/v3/
- https://docs.dataforseo.com/v3/business_data/google/my_business_info/live/
- https://docs.dataforseo.com/v3/business_data/google/reviews/task_post/
- https://docs.dataforseo.com/v3/business_data/google/reviews/task_get/
- Inspect supported locations/languages, task status and sample response schemas from official reference. Public listing retrieval and public review collection are distinct from authorized owner data.

DataForSEO retention/licensing and recovery:
- https://docs.dataforseo.com/v3/business_data-google-reviews-tasks_ready/
- https://docs.dataforseo.com/v3/appendix/errors/
- https://dataforseo.com/terms-of-service
- https://dataforseo.com/privacy-policy
- https://dataforseo.com/help-center/quick-answers-to-frequently-asked-legal-questions

Google:
- https://developers.google.com/my-business/reference/businessinformation/rest/v1/locations
- https://developers.google.com/my-business/content/policies
- https://developers.google.com/my-business/content/posts-data
- No unsupported Products/Q&A automation, no fabricated hidden competitor services, no ranking guarantee. Google disclosure/storage/use rules take precedence; source-specific data and retention are required.

Research findings are based on reading source and public references, not on successful live OAuth or paid data collection. Exact response optionality, ordering and allowance must be verified by fixtures and authorized provider readback, not assumed.
