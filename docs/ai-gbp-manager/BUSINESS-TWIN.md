# Business Twin (GREPLIO-BUSINESS-TWIN-01, 29 December 2026)

One versioned representation per location. Future features read it from
`App\Services\BusinessTwin\BusinessTwinService::json()` and do not fetch the profile themselves.

## Flow
Google connected → `PrepareConnectedLocation` → `SyncBusinessTwin` → `BusinessTwinSync`:
connected profile (bundle.social), public profile (exact Place ID, else CID, else corroborated name and
address), newest 100 reviews (queued task), connected review import. `business-twin:reconcile` (every minute)
reads queued tasks. It reads queued tasks and unfinished
connected review imports, and starts a collection again when it was stopped only by the spending pause.
Manual refresh: Advanced → Business Twin → Refresh now.
Daily and weekly paid schedules are **not** active; they will call the same `sync()` with trigger `schedule`.

## Storage
- `business_twin_versions`: identity, normalized public profile, review summary, changes.
- `business_twin_runs`: every acquisition attempt and its provider task.
- `business_public_reviews`: public review evidence, no reviewer names. Replies stay in `business_reviews`.
- Raw DataForSEO responses stay in `provider_purchases` and are not shown in the UI.
Rollback: `php artisan migrate:rollback --path=database/migrations/2026_12_29_180000_create_business_twin_tables.php`
drops only these three tables.

## Retention
Disconnecting removes connected-profile snapshots (existing rule). Public observations and history are kept
so a reconnect keeps them; removing the location deletes them. **Open:** DataForSEO's terms have not been
reviewed for a retention period. Owner decision needed before customer launch.

## Known limits
- Runs stopped by the spending pause resume by themselves once it is lifted; other failures need Refresh now.
- A business with no country in its Google profile is reported as `geography_unknown`; nothing is bought.
- DataForSEO Tasks Ready is not used; known task IDs are read directly.
- Edits or replies on reviews older than the newest 100 are not detected.
- A crash between submission and recording the task ID leaves `submit_unknown`.

## Sources
https://docs.dataforseo.com/v3/
https://docs.dataforseo.com/v3/business_data/google/my_business_info/live/
https://docs.dataforseo.com/v3/business_data/google/reviews/task_post/
https://docs.dataforseo.com/v3/business_data/google/reviews/task_get/
https://docs.dataforseo.com/v3/business_data-google-reviews-tasks_ready/
https://docs.dataforseo.com/v3/appendix/errors/
https://dataforseo.com/terms-of-service
https://dataforseo.com/help-center/quick-answers-to-frequently-asked-legal-questions
https://info.bundle.social/api-reference/introduction
https://info.bundle.social/knowledge/social-accounts/google-business
https://info.bundle.social/api-reference/connect-social-accounts/channel-management
https://developers.google.com/my-business/content/policies
https://developers.google.com/my-business/reference/businessinformation/rest/v1/locations

The endpoint shapes used here were checked against payloads already stored from real DEV calls, not
re-read from the pages above.

## Requirements and evidence
Tests are in `tests/Feature/BusinessTwinTest.php` unless named. "Fixture" means faked provider responses.
**No live Google authorization or live DataForSEO acquisition has been verified.**

| ID | Status | Proof |
|---|---|---|
| CON-01 | Existing flow kept | Existing onboarding tests; not re-run live |
| CON-02 | Fixture | `GoogleBusinessOnboardingTest::test_the_only_eligible_business_is_connected_without_asking` |
| CON-03, 04, 05 | Existing, fixture | `GoogleBusinessOnboardingTest`, `GoogleLocationLifecycleTest` |
| CON-06 | Fixture | Collection runs in a queued job |
| DATA-01 | Fixture | another business is never accepted |
| DATA-02 | Fixture | onboarding collects the listing |
| DATA-03 | Existing reader reused | Not verified live |
| DATA-04 | Fixture | field provenance: observed / empty / not_returned |
| REV-01, 02 | Fixture | depth 100, newest, distinct count |
| REV-03, 06 | Fixture | changes make new versions |
| REV-04 | Fixture | repeating a sync adds nothing |
| REV-05 | Fixture | counts 0, 1, 99, 100, over 100, partial |
| TWIN-01, 02, 03, 05 | Fixture + DEV empty state | JSON shown on DEV |
| TWIN-04, 06 | Fixture | failed pull keeps data; late task cancelled |
| TASK-01, 02, 03 | Fixture | pending task resumed; unanswered submission not resent |
| TASK-04 | Fixture | paused and partial statuses |
| ADV-01 | DEV Playwright | collapsed by default at 1440, 768, 390, 320 |
| ADV-02 | DEV Playwright + fixture | managers only; no supplier names for customers |
| ADV-03, 04 | DEV empty state + fixture | no real runs exist on DEV yet |
| SEC-01 | DEV Playwright + fixture | other workspace's business returns 404 |
| SEC-02 | Fixture | no credentials or task IDs shown to customers |
| SEC-03 | Partial | see Retention |
| REG-01 | Affected test files | full suite not run |

Not covered by a dedicated test: duplicate callbacks, expired sessions (existing onboarding tests),
simultaneous processing (guarded by locks and the unique job).

## GREPLIO-ONBOARDING-02 & BUSINESS-TWIN-02 (29 December 2026)

Tested: affected PHPUnit files and the full suite (faked providers); DEV Playwright for what is marked DEV.
"Render" means a local render of the real view with invented, labelled businesses.

| ID | Status | Proof |
|---|---|---|
| ONB-01, 02 | DEV | One button; one click reached Google's consent screen |
| ONB-03 | DEV + tests | Add business link carries `start=1` and goes to Google; the redirect itself is test-proven |
| ONB-04 | Tests | Callback and resumed setup connect the only eligible business and open Home |
| ONB-05, 06 | Render + tests | One Connect per business; connected ones have none, across workspaces |
| ONB-07, 08 | Tests | Every successful path opens that location's Home |
| ONB-09 | Existing tests | Not exercised live |
| ONB-10 | Partial | DEV: returned without authorizing, then cancelled the setup. Reconnect test-proven only |
| DATA-01, 02, 04, 06 | Tests | Not verified live. Unknown country is never searched as the United States |
| DATA-03, 05 | **Not verified** | DEV spending is paused and no real business is connected |
| REV-01, 02 | Tests | `place_id`, depth 100, newest, run identifier in the tag |
| REV-03 to 07 | Tests | Not verified live. A running connected import now waits instead of reading partial |
| TWIN-01 to 05 | Tests | No real populated JSON exists yet |
| TASK-01 to 04 | Tests | Pause resumes by itself |
| ADV-01 | DEV (previous package) | Unchanged |
| ADV-02 to 06 | DEV empty states only | Every tab opened; no live data |
| SEC-01 to 03 | Tests | |
| SEC-04 | **Open** | DataForSEO retention terms not reviewed |
| UI-01, 02 | DEV (welcome, Home card) + render (selection, none found) | 320, 390, 768, 1440 |
| Home status card | DEV with a temporary simulated connection on a QA practice clinic, restored afterwards | Not a real connection |


## Continuous collection (BUSINESS-TWIN-03, 30 December 2026)

| Operation | When | Depth / size |
| --- | --- | --- |
| Public listing (`my_business_info/live`) | after connection, then once per local day | full response |
| Public reviews (`reviews/task_post`) | after connection | 100 |
| Public reviews, daily | once per local day | 10; 20 after a coverage gap, 5 or more new reviews, or 48 hours without success |
| Connected profile and connected reviews (bundle.social) | with each collection | first import 50 new reviews, then 5 |
| Pending task reconciliation (`business-twin:reconcile`) | every minute | reads only, never buys |
| Daily dispatch (`business-twin:dispatch-daily`) | every 15 minutes | queues businesses that are due |
| AI analysis and reply drafts (`PrepareTwinIntelligence`, `ai` queue) | when a collection settles | skipped when the evidence is unchanged |

- Due time: between 03:00 and 07:00 in the business's time zone (from the listing's country and longitude),
  spread by business. A missed scheduler run catches up the same day. One daily observation per business
  and local day is bought; the purchase ledger period `daily:YYYY-MM-DD` makes retries free.
- Not collected: disconnected, paused (Business AI Manager) or isolated simulated businesses.
  Subscription eligibility is **not** checked yet.
- A field the provider leaves out keeps its last value, marked `retained`. A missing review is not a deletion.
- Reply drafts are prepared for untouched unanswered connected reviews only, and are never published.
- Provider originals: the full response is kept on `provider_purchases` for Business Data calls, without
  the internal spend tag, shown under Advanced, Business Twin JSON to people who can manage the business,
  and reduced to results after 30 days (`BUSINESS_TWIN_RAW_RETENTION_DAYS`). The bundle.social raw response
  is not stored; the screen shows the normalized copy and says so.

### Provider facts checked 30 December 2026

- https://docs.dataforseo.com/v3/business_data/google/reviews/task_post : default depth 10, billed per
  block of 10 ($0.00075 standard queue), maximum 4490.
- https://info.bundle.social/api-reference/platforms/google-business-reviews : asynchronous import, one
  active import per account, monthly allowance per account (200 on Pro and Business), `count` means new reviews.
- https://info.bundle.social/api-reference/client/misc/list-imported-google-reviews : `offset` and `limit` paging.
- https://developers.google.com/my-business/content/policies : content obtained through the Business Profile
  APIs may be stored temporarily for no more than 30 calendar days.

### Open: retention of connected data (owner decision)

Google's 30 day limit applies to the connected (bundle.social) data. `business_reviews`, `business_facts`
and assessments built from it are not purged on that schedule today. DataForSEO's own terms on keeping
public review content have not been reviewed. Neither is settled by this package.

## BUSINESS-TWIN-03.1: accuracy, recovery and one business context (30 December 2026)

No migration. All AI features that state business facts read `BusinessIntelligenceContext` (also in the Twin
JSON as `business_context` and `owner_confirmed`). Business assessment and review reply drafts use it.

Rules: only profile `service_items` are configured services; category `serviceTypes` are suggestions. A null or
missing review total is unknown, never zero. The newest unexpired owner answer survives a later provider read.
AI statements that contradict stored evidence are removed (`AssessmentFactCheck`, a conservative text check, not
proof of every sentence). Recommendations are `growth_opportunities` rows of type `profile_analysis`, one per
subject per business; code decides which subjects apply and the owner's "Later" or "Not for me" is kept.

Daily collection: each of the four operations is owed separately; a failure waits 60 minutes and stops after 3
tries a day; an unknown submission is never resent. Failed analysis or drafts are retried the same way.
`BUSINESS_TWIN_REQUIRE_SUBSCRIPTION` is **off**: turning it on stops collection for unsubscribed businesses.

Authorized review import size: 50 first; then expected new public reviews + 2, doubled after a full import of new
reviews, 1 when the public listing shows nothing new, capped by 50 and the provider's remaining allowance.

### Field coverage

Source: P = public listing (DataForSEO), C = connected profile (bundle.social), R = reviews, O = owner.
"Write" means Greplio has an approval-gated profile change for it; none was executed live.

| Field | Source: path | In context | Evidence state | Owner confirmation | AI reads | Write |
|---|---|---|---|---|---|---|
| Name | C `business_name`, P `title` | `identity.name` | configured, observed | only on discrepancy | yes | no |
| Description | C `description`, P `description` | `business_information.description` | configured | to write one | yes | yes |
| Primary category | C `primary_category`, P `category` | `categories.primary` | configured | on discrepancy | yes | yes |
| Additional categories | C `secondary_categories` | `categories.additional` | configured | yes | yes | yes |
| Configured services | C `service_items` | `services.configured` | configured (`null` = not read) | no | yes | yes |
| Suggested services | C `primary_category.serviceTypes` | `services.category_suggestions` | suggestion | yes | as unconfirmed | no |
| Public services | P `services` | `services.publicly_observed` | observed | yes | yes | no |
| Owner-offered services | O answers, decisions | `services.owner_confirmed` | confirmed | - | yes | via services |
| Website-supported services | - | **not collected into the context** | - | - | no | no |
| Review-mentioned services | R text matched to candidates | `services.review_mentioned_candidates` | candidate | yes | as unconfirmed | no |
| AI-inferred services | - | none is produced | - | - | - | - |
| Products | O `owner_list:products` | `operations.products_owner_supplied` | confirmed | yes | yes | no |
| Food menus | C `food_menus` | `operations.food_menus` | configured | no | yes | no |
| Phones | C `primary_phone`, `additional_phones`, P `phone` | `contact.*` | configured, observed | on discrepancy | yes | yes |
| Website, links | C `website`, `place_actions`, P `url`, `book_online_url`, `contact_url` | `contact.*` | configured, observed | on discrepancy | yes | yes |
| Email, social profiles | not supplied as fields; social links may appear as attributes | `attributes.set_on_google` | unsupported | - | as attributes | no |
| Address, coordinates, service area | C `address`, `service_area`, P `address`, `latitude` | `business_information.*` | configured, observed | on discrepancy | yes | address only |
| Hours, special hours | C `regular_hours`, `special_hours`, P `work_time` | `operations.*` | configured, observed | weekend or discrepancy | yes | yes |
| Attributes, accessibility, payments, parking | C `current_attributes`, `available_attributes`, P `attributes` | `attributes.*` | configured, observed; available is not true | yes, may be "Doesn't apply" | yes | yes |
| Media | C `media_count`, P `total_photos` | `media.*` | counted | photo from owner | yes | photo |
| Reviews | R both sources | `reputation.*` | observed, coverage may be unknown | no | yes | replies only |
| Search terms | C `search_keywords` | `search_intelligence` | observed by Google, no volume | no | yes | no |
| Connection, verification | location status | Twin `authorized_management` | observed | no | no | no |

### Retention (still partly open)

Connected review rows not re-read for 30 days are now deleted by `profile-optimization:purge-expired`.
Facts, assessments, plans and snapshots already expired. **Not settled:** DataForSEO's terms for keeping public
review content, the bundle.social agreement, and what the AI processor keeps. These are launch blockers for the
owner; expiring a provider response envelope does not delete the reviews and profile derived from it.

### Rules behind the coverage table

- **Normalisation:** deterministic, in `BusinessIntelligenceContext`; names trimmed and de-duplicated, hours to day and clock strings, phone and website compared by digits and host.
- **Conflicts:** an unexpired owner answer wins, then the connected profile, then the public listing. Name, phone, website, primary category and hours that differ are listed in `source_discrepancies`.
- **Freshness:** `freshness` carries the observation time of each source; there is no per-field age.
- **Provenance:** by source document (`evidence`, `freshness`) and `BusinessFact` rows, not per context field.

**Not mapped or only partly mapped:** email, social profile links as their own fields, ordering links, language,
time zone, review topics, owner reply text, public images, business closure status (only `open_status`) and
website-supported services. Applicability by business type is not modelled. This part of the field matrix is open.

## BUSINESS-TWIN-03.2: business intelligence foundation (30 December 2026)

Evidence: `evidence/business-twin-03-2/README.md` (requirement status, real runs, what is open).
Field mapping: `BUSINESS-TWIN-FIELD-MAP.md`, generated from `ProviderFieldMap`. No database migration.

### Rules

- `BusinessIntelligenceContext` (version 3) is the one business context. A connected snapshot counts only while the
  location is connected. An explicitly empty connected value stays empty and is never filled from the public
  listing; a part that could not be read is `unknown`; an expired snapshot is `stale`.
- `provenance` states source, reference, observed/expiry time and state for each fact.
- An owner's "no" removes a service from offered services, drafts and posts, even while Google still lists it;
  the listing is then reported as `declined_but_listed`.
- `fingerprint` changes with facts, owner answers and fact states, never with timestamps or Greplio's own drafts.
  Analysis is repeated when it, the reviews, the prompt, the model, the guardrails or the knowledge change.
- Website evidence (`WebsiteEvidenceService`) is a candidate source only, refreshed weekly or when the website
  changes. It never confirms a service.

### Interface for Package 04 (keyword research, not started)

Read `BusinessIntelligenceContext::build($location)` only: `services.offered` as seeds; `category_suggestions`,
`website_supported` and `review_mentioned_candidates` as candidates to confirm; never `declined`; `objectives`
and `operational_constraints`; `provenance` to skip unknown or stale facts; `fingerprint` to decide whether
research must be repeated.

### Retention and privacy: launch blockers (engineering notes, not a legal opinion)

1. Google Business Profile API policies limit content storage; connected profile and review copies need an owner
   and legal decision. Only stale connected reviews are removed automatically after 30 days.
2. DataForSEO permits keeping retrieved data; the client is responsible for data protection and for the source's
   terms. Public review author names are personal data with no agreed retention period.
3. bundle.social keeps imported data for a limited time; processor terms are not recorded.
4. DeepSeek terms have not been reviewed. Since AI-ROUTING-01 operations that read review text or private business
   facts are blocked; no other provider receives them. Public-information operations still run on DeepSeek.
5. Closed in BUSINESS-TWIN-03.3: the collector rejects unresolved and non-public addresses and connects only to
   the address it checked.

## BUSINESS-TWIN-03.3: reliability closure (30 December 2026)

Evidence and open items: `evidence/business-twin-03-3/README.md`. No database migration.

- Weekly advice, search discovery, review themes, review topics and content drafts read
  `BusinessIntelligenceContext::ownerProjection()`; a declined service is removed from their results.
- Home, the header, Growth Opportunities and Businesses & Locations count the same open opportunities
  (`BusinessRecommendations::open()` or `ContinuousIntelligenceService::open()`).
- `AiTaskGuardrails` version 3: untrusted listing, website and review text; advice never names declined work.

## Declined services and retention (BUSINESS-TWIN-03.3 closure)

- A "no" to a service dispatches `ExpandDeclinedService` (Horizon), which stores synonyms and translations as a
  `service_alias` fact. `declinedServices()` and `services.declined_terms` include them; `owner_declined` stays
  the owner's own words. Aliases are matching data and are left out of the business assessment facts.
- Disconnect removes connected reviews at once. Public observations, owner answers and the listing's identity
  stay. `php artisan data-retention:inventory` is a dry run; `--apply` cannot be undone.
- Twin versions hold only public DataForSEO data, not connected Google content.

