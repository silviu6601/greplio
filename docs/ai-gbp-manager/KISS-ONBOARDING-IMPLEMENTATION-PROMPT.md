# GREPLIO — KISS onboarding & initial business data import

Implementation assignment (29 December 2026). Scope: connection, first import, last 100 reviews and collapsed Advanced diagnostics. This is NOT a redesign of the audit, keyword research, billing or the entire dashboard. The research baseline was main 9cb4eb04b3d29a1b2b2f2db59de0561d3d7bad22; inspect the actual current branch and unmerged work before editing.

## Objective

A business owner clicks **Connect Google Business Profile** (or **Add business**), authorizes Google through the existing bundle.social integration, selects a location only when selection is necessary, then lands directly in the business dashboard. All necessary data collection happens in the background. No duplicate welcome pages, manual business search, address/category form, explicit keyword selection, competitor questionnaire or mandatory assessment screen.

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
    "keyword": "place_id:<verified_google_place_id>",
    "location_code": 2840,
    "language_code": "en",
    "depth": 100,
    "sort_by": "newest"
  }
]
```
Use proper local geography/language (2840/en is an example); use documented direct place_id if appropriate. Poll GET https://api.dataforseo.com/v3/business_data/google/reviews/task_get/{id} using persisted task id and existing queue/ledger. Baseline client clamped depth to 50; allow explicit 100 for enrollment without changing unrelated caller defaults or frozen reports. Check actual provider task status and identity; successful HTTP is insufficient. Persist up to 100 distinct newest reviews, including star-only reviews, based on creation/publication timestamp (not update time), stable provider review identity, nullable text, stars, timestamps, reply if provided and safe provenance. Never synthesize rows or scrape a different business. Report fetched distinct count, source total if supplied, date and completeness; if listing has fewer than 100, collect all accessible reviews. Mark fewer-than-requested partial unless evidence confirms all available. Public review sample is read-only and is not the canonical owner reply queue.

### 2.4 Connected reviews — bundle.social

Use existing team-scoped POST /misc/google-business/reviews/import, documented review-import status reads and GET /reviews?teamId=...&limit=...&offset=...; see provider review documentation. The import count is a count of **new** reviews to import, not an assurance of a total or current 100. Provider monthly allowance and rate limits may apply; do not create a new application cap. Reuse active import on conflict, store verified import id, handle PENDING/FETCHING/COMPLETED/FAILED/RATE_LIMITED as documented (including rateLimitResetAt), schedule reconciliation even if optional periodic synchronization is off. Read documented status fields (id, reviewsImported, error) with compatibility for previously supported shapes only where necessary. Test actual current provider contract. Paginate list correctly; response limit may be allowance, not page length. Verify sort/order; obtain sufficient pages to yield newest 100 by creation when available; stop on proven exhaustion. Reconcile imports already present without charging/reimporting unnecessarily. Map ONE/TWO/THREE/FOUR/FIVE to 1–5, handle real numeric legacy values and unknowns honestly; fix existing enum-to-zero hazard. Preserve local IDs and existing draft/reply references during upsert; enforce verified account/team and location scope. Distinguish successfully saved connected reviews from import counters. The connected Review Center owns reply workflow; public sample is separate evidence/fallback read-only, not another set of 100 to double count. No reply publishing.

## 3. Advanced — collapsed sidebar group, not onboarding

Create location-scoped **Advanced** group collapsed by default, containing **Data & sync** (names may follow Filament conventions). No provider/debug technical detail on main onboarding card. Reuse snapshot/task models. Show last sync/attempt, connection vs source availability, proven identity, request state and actual field/review counts.
- Authorized Google profile; Public listing (DataForSEO); Latest reviews (separate source views); Normalized facts. Expandable formatted JSON, copy sanitized JSON when allowed. Show source, retrieved time and stale/partial/unsupported/paused status. Display actual incoming fields the role is allowed to see, not example objects masquerading as live results.
- Role checks and tenant/location scope server-side, including copy/export endpoints, direct URL and changed Livewire properties. Do not serialize restricted fields into client hydration. Remove credentials, tokens, auth state, API headers, private account identifiers and unnecessary reviewer personal information; never expose raw provider payloads publicly. Use existing retention and purge; Google Business Profile API terms impose limits on storage and use of API content, including 30-day temporary retention conditions; do not extend existing policy, aggregate restricted content or send it to external models unless permitted. Apply distinct source policy for DataForSEO, its terms and privacy. Document field-level redaction and data access.
- On dashboard elsewhere present owner-facing facts and next actions, without JSON or duplicated review list. Do not alter entire navigation or add an unrelated configuration panel.

## 4. Acceptance and execution

Before coding, use existing coverage matrix/notes to map stable IDs to relevant existing feature IDs (including applicable G2 and G4). Verify actual existing paths, data model, migrations/rollback and tests. Implement in the same assignment; preserve tenant isolation and responsive UX. Use deterministic provider fixtures for every edge and actual readback on authorized isolated DEV where available. Prioritize:
- ONB-01: no-location signup and existing owner Add business both reach same direct OAuth start with no redundant form. Cancellation, leave/reload/resume, back and retry work; no duplicate pending record.
- ONB-02: sole eligible channel auto-selected, explicit valid selected channel respected; multi-location lists once and chooses required business; same-name branches, already-connected locations, search filtering, zero channels, invalid/expired/replayed callback and cross-tenant tests; set-channel readback matches; reconnect preserves existing identity, no duplicate team/business.
- ONB-03: after selection, actual dashboard visible while async initial import runs; refresh/double callbacks do not create duplicate jobs/provider acquisitions. Existing assessment is coordinated; stale reconnect/disconnect jobs cannot write.
- DATA-01: authorized comprehensive read, capability gated calls, missing vs zero, no false verified or overwritten facts, no write APIs used. Predefined suggestions not claimed as actual services.
- DATA-02: exact Place ID/cid verified request and response, wrong known ID rejected, missing Place ID and service-area ambiguity handled, correct geography/lang, public response preserved and normalized; source timeout/pause/retry does not block onboarding. Existing report reuse works where appropriate.
- REV-01: explicit depth 100 and newest sort; queued task lifecycle, valid task result with 100 distinct, boundary cases 0/1/99/100/101 and fewer available, star-only included, duplicate/pending/mismatch/failure/429/cancel; repeated poll does not re-submit task; actual count reconciles with DB.
- REV-02: authorized import count semantics, 409 reuse, 429/rate-limit resume, status field compatibility, pagination, sorting by creation timestamp, enum stars, duplicates, preserved local IDs and existing replies, import count vs stored rows, test tenant/team isolation. Show partial honestly under actual provider allowance.
- ADV-01: collapsed group default at desktop and mobile, expanded read-only JSON views, actual source/timestamp/counts, copy sanitized, no tokens or cross-tenant response even by direct route; retention policy.
- REG-01: existing locations, location switcher, login, dashboards, review reply drafts, reporting and existing audit controls unaffected; no unintended charge/post/reply/profile mutation.
- DEV-01: proof screenshots before/after/reload at 1440 and 390 px, plus 320/768 responsive checks; use verified DEV revision and isolated authorized test customer, public sanitized evidence links and checksum ZIP per AGENTS. Capture owner connect, 1-location dashboard, multi-location selector, progress and completed/partial views, expanded Advanced; show proof of exact matching identity and actual distinct counts without exposing private data. Genuine Google sign-in and provider reads cannot be replaced by fixtures. If provider keys, paid collection, owner OAuth or capacity block live proof, mark exact cases DEV BLOCKED and explain what is needed; do not declare PASS or enable live paid requests solely to get screenshots. No production deployment or automatic merge.

Deliver: changed files/methods, tests with actual expected/observed results by ID, schema changes if needed, explicit verified vs partial/blocked, full DEV/evidence URLs, commit, no self-acceptance. Keep user-facing UX simple; technical complexity belongs behind onboarding.

## 5. Authoritative reference index — re-check contracts before coding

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

Google:
- https://developers.google.com/my-business/reference/businessinformation/rest/v1/locations
- https://developers.google.com/my-business/content/policies
- https://developers.google.com/my-business/content/posts-data
- No unsupported Products/Q&A automation, no fabricated hidden competitor services, no ranking guarantee. Google disclosure/storage/use rules take precedence; source-specific data and retention are required.

Research findings are based on reading source and public references, not on successful live OAuth or paid data collection. Exact response optionality, ordering and allowance must be verified by fixtures and authorized provider readback, not assumed.
