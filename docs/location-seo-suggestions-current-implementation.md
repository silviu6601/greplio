# Location SEO Suggestions — Current Implementation

## 1. Product Purpose

Location SEO Suggestions generates draft Google Business Profile content ideas for each tracked location. Suggestions are advisory only — Greplio never posts to Google automatically. A human must review and publish manually.

The feature combines public Business Profile signals (posts, photos, profile completeness), review themes, planned growth content, local event intelligence (DataForSEO SERP), and a seasonal calendar to produce ready-to-copy post text, short versions, article/blog drafts, and photo briefs.

## 2. Current User Flow

1. Daily scheduler syncs profile snapshot data (`greplio:sync-location-seo-data`), discovers local/seasonal event opportunities (`greplio:discover-location-seo-events`), then generates suggestions (`greplio:generate-location-seo-suggestions`) — all on the `seo` queue.
2. Suggestions appear in the Dashboard under **Growth Assets > Location SEO Suggestions**.
3. User reviews the list, filters by location/type/priority/status/provider, opens **View Details** on a suggestion.
4. Detail modal shows: recommendation summary, ready-to-copy post (full, short, article), photo brief, SEO elements (keywords/hashtags/CTA/score/notes/compliance warnings), evidence/source table, manual steps, and a compliance banner.
5. User copies content via Copy buttons, publishes manually in Google Business Profile, then marks the suggestion as Planned or Completed. Suggestions can also be Dismissed, regenerated, or deleted/archived.

## 3. Data Model

### Core tables

| Table | Purpose |
|---|---|
| `location_seo_suggestions` | Generated content suggestions (the main entity) |
| `location_seo_suggestion_events` | Status-change audit log |
| `location_seo_snapshots` | Snapshot of profile state used as generation input |
| `location_business_posts` | Synced Google Business Profile posts (public, read-only) |
| `location_seo_event_opportunities` | Discovered local/seasonal events |
| `location_growth_plans` | Per-location growth plan (planned services/products/offers/events) |
| `location_seo_provider_tasks` | Pending DataForSEO async task tracking |

### location_seo_suggestions — key columns

| Column | Type | Notes |
|---|---|---|
| `tenant_id`, `location_id` | FK | Tenant/location scoped |
| `suggestion_type` | string | One of 10 types (see section 4) |
| `priority` | string | `low`, `medium`, `high`, `critical` |
| `status` | string | `suggested`, `accepted`, `dismissed`, `planned`, `completed` |
| `title`, `summary` | text | Core content |
| `suggested_post_title` | string | Google Post title |
| `suggested_post_text` | text | Full ready-to-copy post |
| `suggested_post_short_text` | text | Short version |
| `suggested_article_text` | longText | Article/blog version |
| `suggested_photo_brief` | text | Photo/image creative brief |
| `suggested_alt_text` | text | Image alt text |
| `suggested_article_outline` | json | Outline array for article type |
| `suggested_keywords` | json | Keyword array |
| `suggested_hashtags` | json | Hashtag array |
| `suggested_local_keywords` | json | Local keyword array |
| `suggested_cta` | string | Call to action |
| `suggested_timing` | string | When to post |
| `suggested_posting_date` | date | Recommended posting date |
| `suggested_posting_time` | string | Recommended posting time (e.g. "09:00") |
| `seo_score` | unsignedTinyInt | 0-100 SEO quality score |
| `seo_notes` | json | SEO guidance array |
| `compliance_warnings` | json | Compliance warnings array |
| `reason` | text | Why this suggestion was generated |
| `evidence` | json | Array of `{source, detail}` evidence rows |
| `source_event_title`, `source_event_date`, `source_domain` | mixed | Event/link attribution |
| `ai_provider` | string | `openai_location_seo_v1`, `rule_based`, or `rule_based_fallback` |
| `ai_model` | string | OpenAI model used |
| `prompt_version` | string | Prompt version tag |
| `input_hash` | string | SHA-256 of type+title+event for dedup |
| `generated_at` | timestamp | When suggestion was generated |
| `completed_at`, `completed_by` | timestamp/FK | Completion metadata |
| `metadata` | json | Full generation metadata (provider, AI diagnostics, disclaimer, fallback reasons) |

### Model: LocationSeoSuggestion

- **Fillable**: all columns above
- **Casts**: `suggested_article_outline` (array), `suggested_keywords` (array), `suggested_hashtags` (array), `suggested_local_keywords` (array), `suggested_posting_date` (date), `seo_score` (int), `seo_notes` (array), `compliance_warnings` (array), `evidence` (array), `source_event_date` (date), `generated_at` (datetime), `completed_at` (datetime), `metadata` (array)
- **Default status**: `suggested`
- **Auto-scoping**: `saving` boot hook sets `tenant_id` from `location_id`
- **Relationships**: `tenant()`, `location()`, `seoSnapshot()`, `eventOpportunity()`, `completedBy()`, `events()` (hasMany LocationSeoSuggestionEvent)

### Model: LocationSeoSuggestionEvent

- Audit log for status changes
- Columns: `tenant_id`, `location_id`, `location_seo_suggestion_id`, `user_id`, `event_type`, `from_status`, `to_status`, `message`, `metadata`
- Created by `LocationSeoSuggestionService::updateStatus()`

### Model: LocationSeoSnapshot

- Snapshot of profile state captured from `BusinessProfileSnapshot` and `LocationBusinessPost`
- Tracks: posts count, days since latest post, photo presence, rating, review count, categories, profile completeness score (0-100), missing profile fields
- Built by `LocationSeoSnapshotService::buildSnapshot()`

### Model: LocationSeoEventOpportunity

- Discovered local or seasonal events
- Source types: `local_event_search` (DataForSEO SERP) or `seasonal_calendar` (internal calendar)
- Has relevance_score (0-100), confidence_score (0-100), status (`discovered`/`suggested`)
- Safety gate: local events require source_url + source_domain + confidence >= 45

## 4. Suggestion Types

| Type | Description | Generates Post? |
|---|---|---|
| `google_post` | General Google Business Profile update | Yes |
| `photo` | Add/update business photos | Yes |
| `article` | Blog/article content | Article outline |
| `offer` | Planned offer (from Growth Plan) | Yes, conditional |
| `event` | Planned event (from Growth Plan) | Yes, conditional |
| `product_service` | Planned product/service (Growth Plan) | Yes, conditional |
| `profile_optimization` | Complete missing profile fields | No |
| `review_driven_content` | Content inspired by recurring review themes | Yes |
| `seasonal_content` | Seasonal opportunity (calendar-based) | Yes |
| `local_event_content` | Local event from DataForSEO SERP search | Yes |

## 5. Priorities and Statuses

### Priorities

- `low` — Gray badge
- `medium` — Info badge
- `high` — Warning badge
- `critical` — Danger badge

Rule-based priority rules:
- `critical`: missing core profile fields (website, phone, address, hours)
- `high`: no recent post >= 30 days, or low photo count, or local event, or growth plan items
- `medium`: seasonal content, or post gap 14-29 days

### Statuses

| Status | Filament color | How reached |
|---|---|---|
| `suggested` | Warning | Default on generation |
| `accepted` | (defined but not used in UI) | — |
| `dismissed` | Gray | User action: Dismiss |
| `planned` | Info | User action: Mark Planned |
| `completed` | Success | User action: Mark Completed (sets `completed_at`, `completed_by`) |

### Status change audit

Every status change via `LocationSeoSuggestionService::updateStatus()` creates a `LocationSeoSuggestionEvent` record with `from_status`, `to_status`, `user_id`, and timestamp.

## 6. Generation Flow

### Pipeline

```
GreplioGenerateLocationSeoSuggestionsCommand
  └─> GenerateLocationSeoSuggestionsJob (per location, unique per tenant:location for 1hr)
        └─> LocationSeoSuggestionService::generateForLocation($location, $options)
              ├── ensureSeasonalOpportunities() — bootstrap if none exist
              ├── safeInput() — build normalized input from all sources
              ├── openAiGenerator->generate() or ruleBasedGenerator->generate()
              ├── sanitizeSuggestion() — validate, clean, ensure post package
              └── upsert per suggestion (dedup by input_hash)
```

### Input sources (via safeInput())

| Source | What's included |
|---|---|
| `LocationSeoSnapshot` | Categories, profile completeness, missing fields, photo signals, rating, review count |
| Post cadence | Posts count, latest post date, days since latest post |
| `LocationBusinessPost` | Last 5 posts (text preview, date, type, image count) |
| `ReviewAnalysisResult` | Top 5 positive topics + top 5 low-rating issues |
| `LocationGrowthPlan` | Planned services, products, offers, events, notes |
| `LocationSeoEventOpportunity` | Upcoming local events and seasonal opportunities (max 10) |
| Safety flags | `disclaimer`, `no_google_auto_posting: true` |

### Deduplication

Suggestions are deduplicated by `input_hash` (SHA-256 of `location_id + type + title + event`). If a matching hash exists, the record is updated (not duplicated). `force` mode with OpenAI upgrades existing rule-based records of the same type.

### Regeneration

User-triggered regeneration from the UI always re-runs generation for the location using the same provider. It can upgrade a rule-based suggestion to OpenAI if the user explicitly regenerates with AI.

## 7. OpenAI and Rule-Based Fallback

### Two generators implement LocationSeoAiGeneratorInterface

1. **OpenAiLocationSeoGenerator** — Calls OpenAI Responses API with structured output JSON schema
2. **RuleBasedLocationSeoGenerator** — Pure PHP logic, no external API calls

### OpenAI flow

- Model: configurable via `location_seo_model`
- Uses strict JSON schema response format (`json_schema` with `location_seo_suggestions` schema)
- Extracts text from multiple response shapes: `output_text`, `output[].content[].text`, `choices[].message.content`
- Input is compacted: max 3 latest posts, max 5 local events, max 5 seasonal events, max 8 review topics
- System prompt: "Return only JSON matching the schema. Generate 3-5 suggestions... Use only grounded facts. Do not invent offers, discounts, products, services, events, awards, partnerships, or claims."
- Capped: timeout 25s, connect 5s, retries 1, reasoning effort `low`
- Diagnostic collection: HTTP status, response status, content types, finish reasons, refusal detection, token usage

### Fallback logic

If OpenAI is requested but fails for any reason, `rule_based_fallback` is used:
- API key not configured
- AI disabled
- No model configured
- Timeout → `openai_timeout`
- Network error → `openai_network_error`
- 4xx/5xx → mapped to safe reason codes
- Empty response / invalid JSON / refusal → mapped to safe reason codes
- All suggestions rejected by sanitizer → `openai_unsafe_or_empty_suggestions`

Fallback reason stored in `metadata.ai_failure_reason`. The `ai_provider` column records `rule_based_fallback` with the OpenAI model still in `ai_model`.

### Post-package safety

`sanitizeSuggestion()`:
- Rejects unknown types, blank title/summary
- Strips dangerous phrases: "AI says" → "Suggested", "api key" → "[redacted]", "guaranteed cure" → "educational information"
- Capped text lengths: 2000 chars (6000 for article text)
- Validates source URLs are http/https
- If offer/event/product_service and no Growth Plan support: prepends conditional warning
- `ensurePostPackage()` fills in missing post text/short text/article text/photo brief/keywords/hashtags/CTA with safe defaults

## 8. List Page UI

**File**: `app/Filament/Dashboard/Resources/LocationSeoSuggestions/LocationSeoSuggestionResource.php`

**Navigation**: Growth Assets > Location SEO Suggestions (Heroicon::OutlinedSparkles, sort 20)

**Heading**: Location SEO Suggestions

**Subheading**: "Review suggested Google profile improvements. Confirm accuracy before publishing."

### Columns

| Column | Notes |
|---|---|
| Location | `location.name`, searchable, sortable |
| Type | `suggestion_type`, badged, human-readable |
| Priority | Badged (color-coded: critical=red, high=yellow, medium=blue) |
| Post Title | `suggested_post_title` or `title`, searchable |
| Summary Preview | 90-char limit |
| Suggested Timing | Toggleable |
| Source/Event | `source_event_title`, 40-char limit, toggleable |
| Status | Badged (suggested=yellow, completed=green, planned=blue, dismissed=gray) |
| Generated At | datetime, sorted descending by default |
| Provider/Source | "OpenAI" (green), "Rule-based" (gray), or "Rule-based fallback" (yellow), toggleable |
| Fallback reason | `metadata.ai_failure_reason`, hidden by default |

### Default Sort

`generated_at` descending.

### Filters

- Location (SelectFilter)
- Suggestion Type (SelectFilter, all 10 types)
- Priority (SelectFilter: low/medium/high/critical)
- Status (SelectFilter: suggested/accepted/dismissed/planned/completed)
- Generated date range (DatePicker from/to)
- Has Post Text (TernaryFilter)
- Has Photo Brief (TernaryFilter)
- Event-based Only
- Seasonal Only
- Source Event Exists (TernaryFilter)
- Generated By (AI generated / Rule based / AI fallback)

### Row Actions

- View Details (modal, 7xl)
- Copy Post Text
- Copy Short Version
- Copy Article / Blog Version
- Copy Photo Brief
- Copy Article Outline
- Overflow menu: Mark Planned, Mark Completed, Dismiss, Regenerate, Open Location, Delete/archive

### Bulk Actions

- Mark Planned / Mark Completed / Dismiss (bulk)
- Regenerate selected
- Export CSV
- Delete/archive selected

### Empty State

Heading: "No Location SEO Suggestions yet"
Description: Explains suggestions require profile data and Greplio checks. Advisory only.

## 9. Detail Page UI

**File**: `resources/views/filament/dashboard/location-seo-suggestions/details.blade.php`

Rendered inside a modal (7xl width) via the View Details action. Sections:

| Section | Content |
|---|---|
| Compliance banner | Blue info box with advisory disclaimer |
| Recommendation Summary | Table: Location, Type, Priority, Post Title, Summary, Generated by, AI fallback reason (if any) |
| Ready-to-Copy Post | Full suggested_post_text in copy-block, labeled "Google Business Profile Post" |
| Short Version | suggested_post_short_text in copy-block |
| Article / Blog Version | suggested_article_text in copy-block, or article outline if no full article |
| Photo Brief | suggested_photo_brief in copy-block |
| SEO Elements | Table: local keywords, hashtags, CTA, posting date/time, SEO score, alt text, SEO notes, compliance warnings |
| Why This Works | reason text + evidence table (source type, source title, date, domain, reasoning) |
| Manual Steps | Numbered list (6 steps: review, confirm details, add photo, copy text, publish manually, mark status) |

## 10. Copy Actions

All four copy actions (Copy Post Text, Copy Short Version, Copy Article / Blog Version, Copy Photo Brief) use the same pattern:

- **Conditional visibility**: only shown when the corresponding field is filled
- **Icon**: `heroicon-o-clipboard-document`
- **Tooltip**: "Suggestions only. Confirm accuracy before publishing. Greplio does not post to Google automatically."
- **Content**: Rendered via `filament.dashboard.review-reportability.copy-block` Blade partial (shared with review reportability)
- **No status change**: copying does not update the suggestion
- **No logging**: copying does not create an event
- **No external calls**: all content is already stored in the database

The Copy Article Outline action works the same way but formats the `suggested_article_outline` JSON array as a bulleted list.

## 11. Safety and Compliance

### No Google publishing

Searched all Location SEO-related PHP files for any Google write/publish/update API calls. **Result: zero Google write calls exist.** The feature is strictly read-only from Google (via DataForSEO) and advisory-only for content generation.

### Protections in place

- Global disclaimer stored in `LocationSeoSuggestionService::DISCLAIMER` and embedded in every suggestion's metadata
- Compliance banner shown on every detail view
- Tooltip on every copy action reminding users Greplio does not post automatically
- All prompt text instructs AI to never invent offers, discounts, or claims
- Profile completeness only uses public signals, never secrets or credentials
- `safeInput()` explicitly includes `no_google_auto_posting: true`
- `sanitizeText()` redacts sensitive patterns (api key, secret token, guaranteed cure, etc.)
- Source URLs validated as http/https
- Local events require confidence >= 45 and real URL/domain
- Seasonal opportunities include metadata: "Seasonal opportunity only. Do not imply a real event, discount, or partnership unless approved."
- Offer/event/product_service suggestions without Growth Plan support get a conditional prefix warning
- Doctor command (`greplio:doctor-location-seo`) prints boolean yes/no for keys, never raw secrets
- All error messages from OpenAI are mapped to safe reason codes (no raw API responses leaked)

## 12. Tests

### Test files

| File | Coverage |
|---|---|
| `tests/Feature/LocationSeoSuggestionServiceTest.php` | Rule-based generation covers all types; no fake offers without growth plan; command outputs post-package counts; job timeout/unique; force OpenAI upgrade; bootstrap seasonal; status updates create events |
| `tests/Feature/LocationSeoSuggestionResourceTest.php` | Resource exposes all filters/actions/details; copy blocks are safe (no raw payloads/secrets in Blade); opportunities/growth plan/location integrations registered |
| `tests/Feature/LocationSeoSuggestionsTest.php` | Command dispatches job with correct tenant/location/provider |
| `tests/Feature/LocationSeoExpertSuggestionServiceTest.php` | OpenAI integration: safe normalized input, runtime config caps, input compaction, AI failure->rule-based fallback (500, timeout, invalid JSON, empty response, refusal, insufficient quota), multiple response shape extraction |
| `tests/Feature/LocationSeoDailyScheduleTest.php` | Commands require scope; scheduler registration order; doctor prints no secrets; verbose output redacts secrets |
| `tests/Feature/LocationSeoEventDiscoveryServiceTest.php` | Event normalization, deduplication, seasonal creation, DataForSEO pending->fallback, dry-run writes nothing |
| `tests/Feature/LocationSeoSnapshotServiceTest.php` | DataForSEO business updates task post/get, snapshot uses profile values, dry-run |
| `tests/Feature/GreplioSeoDataJobsAuditTest.php` | Job preserves tenant/location context, skips stale location, pending task prevents duplicate submission |

### Running tests

```bash
php artisan test --compact --filter=LocationSeo
php artisan test --compact --filter=GreplioSeoDataJobs
```

## 13. Known Weaknesses / Improvement Opportunities

### Status workflow gaps

- `accepted` status is defined in filter options but has no UI action to reach it
- Cannot move from `dismissed` back to `suggested` or `planned`
- No bulk transition from `planned` to `completed`
- No "undo" on status changes

### Copy action limitations

- Copy actions open a modal instead of copying directly to clipboard (extra click)
- No visual confirmation that text was actually copied
- Copying does not log or create an event (no usage analytics)

### Detail page density

- All sections shown unconditionally (even if short version is null, section still shows)
- Evidence table uses suggestion-level `source_event_date`/`source_domain` for all rows, which may be misleading when evidence comes from multiple sources
- No inline "edit suggestion title" or "edit content" capability

### Prioritization usefulness

- Priority is set by the generator; user cannot override it
- No filtering option for "high priority + no growth plan" or other compound filters
- Priority doesn't decay or escalate over time

### Table value clarity

- "Post Title" column is long and may not differentiate well between suggestions
- "Summary Preview" (90 chars) often looks similar to title for similar suggestion types
- "Source/Event" column has limited value when most suggestions are not event-based

### Filter/action UX

- "Event-based Only" and "Seasonal Only" filters are separate instead of a unified type filter
- No "Needs Growth Plan" filter for conditional offer/event/product_service suggestions
- No filter for "not yet planned/completed/dismissed"

### Content generation gaps

- Rule-based generator creates fairly generic post text (business name + city + angle template)
- No review-theme depth beyond topic names (sentiment, text excerpts not used)
- Seasonal calendar is hardcoded (8 base events + industry-specific additions), not dynamic
- No feedback loop: user dismissals/completions don't inform future generation
- Article drafts for non-post types are generic

### Compliance verification

- No visual indicator showing a suggestion has been manually verified by a human
- Compliance warnings are stored as text but not actioned/tracked
- No list of what the user must verify before publishing (beyond the general disclaimer)

## 14. Files Inspected

### Models
- `app/Models/LocationSeoSuggestion.php`
- `app/Models/LocationSeoSuggestionEvent.php`
- `app/Models/LocationSeoEventOpportunity.php`
- `app/Models/LocationSeoSnapshot.php`
- `app/Models/LocationSeoProviderTask.php`
- `app/Models/LocationBusinessPost.php`

### Migrations
- `database/migrations/2026_06_08_030000_create_location_seo_growth_suggestions_tables.php`
- `database/migrations/2026_06_08_040000_add_post_package_fields_to_location_seo_suggestions_table.php`
- `database/migrations/2026_06_08_094014_create_location_seo_provider_tasks_table.php`

### Filament Resources / Pages
- `app/Filament/Dashboard/Resources/LocationSeoSuggestions/LocationSeoSuggestionResource.php`
- `app/Filament/Dashboard/Resources/LocationSeoSuggestions/Pages/ListLocationSeoSuggestions.php`
- `app/Filament/Dashboard/Resources/LocationSeoEventOpportunities/LocationSeoEventOpportunityResource.php`
- `app/Filament/Dashboard/Resources/LocationSeoEventOpportunities/Pages/ListLocationSeoEventOpportunities.php`

### Services
- `app/Services/Greplio/LocationSeoSuggestionService.php` — main generation orchestrator
- `app/Services/Greplio/LocationSeoSnapshotService.php` — profile snapshot builder
- `app/Services/Greplio/LocationSeoEventOpportunityService.php` — event discovery orchestrator
- `app/Services/Greplio/LocationSeoSuggestions/OpenAiLocationSeoGenerator.php` — OpenAI generator
- `app/Services/Greplio/LocationSeoSuggestions/RuleBasedLocationSeoGenerator.php` — rule-based fallback generator
- `app/Services/Greplio/LocationSeoSuggestions/LocationSeoAiGeneratorInterface.php` — generator contract
- `app/Services/Greplio/LocationSeoSuggestions/OpenAiLocationSeoException.php` — safe exception wrapper
- `app/Services/Greplio/LocationSeoEvents/SeasonalOpportunityCalendarService.php` — hardcoded seasonal calendar
- `app/Services/Greplio/LocationSeoEvents/DataForSeoLocalEventDiscoveryProvider.php` — DataForSEO SERP event search
- `app/Services/Greplio/LocationSeoEvents/LocalEventDiscoveryProviderInterface.php` — event discovery contract

### Commands
- `app/Console/Commands/GreplioGenerateLocationSeoSuggestionsCommand.php`
- `app/Console/Commands/GreplioSyncLocationSeoDataCommand.php`
- `app/Console/Commands/GreplioDiscoverLocationSeoEventsCommand.php`
- `app/Console/Commands/GreplioDoctorLocationSeoCommand.php`

### Jobs
- `app/Jobs/Greplio/GenerateLocationSeoSuggestionsJob.php`
- `app/Jobs/Greplio/SyncLocationSeoDataJob.php`
- `app/Jobs/Greplio/DiscoverLocationSeoEventsJob.php`

### Views
- `resources/views/filament/dashboard/location-seo-suggestions/details.blade.php`
- `resources/views/filament/dashboard/review-reportability/copy-block.blade.php` (shared)

### Factories
- `database/factories/LocationSeoSuggestionFactory.php`

### Scheduler
- `routes/console.php` (daily at configurable time, 3 commands staggered by 20 min)

### Tests
- `tests/Feature/LocationSeoSuggestionServiceTest.php`
- `tests/Feature/LocationSeoSuggestionResourceTest.php`
- `tests/Feature/LocationSeoSuggestionsTest.php`
- `tests/Feature/LocationSeoExpertSuggestionServiceTest.php`
- `tests/Feature/LocationSeoDailyScheduleTest.php`
- `tests/Feature/LocationSeoEventDiscoveryServiceTest.php`
- `tests/Feature/LocationSeoSnapshotServiceTest.php`
- `tests/Feature/GreplioSeoDataJobsAuditTest.php`

## 15. Questions / Unclear Areas

- The `accepted` status exists in status options but has no UI action — is it reserved for future use or was it deprecated?
- The `suggested_article_outline` is stored as JSON array but the OpenAI schema doesn't include it as a required field — it may only be generated by rule-based logic
- The seasonal calendar is hardcoded — is there a plan to make it configurable per-industry or per-tenant?
- The evidence table in the detail view uses suggestion-level `source_event_date`/`source_domain` for all evidence rows, which may be misleading when evidence comes from multiple sources

## 16. Phase 1 Action Queue Improvements

### Summary cards (new)

Four compact cards above the table:
- **Critical fixes** — count of critical priority suggestions not yet completed/dismissed (red icon, exclamation triangle)
- **Ready to publish** — count of google_post, photo, review_driven_content suggestions in suggested/planned status (green icon, pencil)
- **Needs verification** — count of local_event_content, seasonal_content, offer, event, product_service suggestions (amber icon, eye)
- **Completed** — count of completed suggestions (blue icon, check circle)

Implemented via `LocationSeoActionQueueSummary` widget and Blade partial.

### Action queue columns (replaced generic list)

| Column | Source |
|---|---|
| Location | `location.name` |
| Priority | badged, sorted first by priority then by date |
| Recommended action | Generated from `suggestion_type` with clear verb-first labels |
| Why it matters | Uses `reason` field, or sensible defaults per type |
| Next step | Type-specific action instruction, or status headline if done |
| Status | Badged |
| Generated | `generated_at`, toggleable |

Hidden/toggleable columns: Type, Source/Event, Suggested Timing, Provider/Source, Fallback reason.

### Default sort

Priority first (`critical` → `high` → `medium` → `low`), then `generated_at` desc.

### Status workflow cleanup

- `accepted` removed from status filter options (not used in any UI action)
- New **Reopen** action: transitions dismissed/planned/completed back to `suggested`, creates audit event
- Bulk Reopen action added

### Copy action improvements

- Renamed actions: Copy Google post, Copy short version, Copy article/blog version, Copy photo brief, Copy article outline
- Success notification after opening copy modal
- `recordCopyEvent()` added to service — creates `LocationSeoSuggestionEvent` with event_type (`copied_post_text`, `copied_short_version`, `copied_article_text`, `copied_photo_brief`, `copied_article_outline`)
- Copy events do NOT change status

### Detail modal restructured as Action Plan

- **Action Plan** section first: Recommended action, Why it matters, Next step, Location, Priority, Status, Suggested timing
- **What to verify first** (conditional, amber box): shown for event/seasonal/offer types or suggestions with Growth Plan conditional warnings
- **Google Business Profile post** — only if filled
- **Short version** — only if filled
- **Article / blog version** — only if filled
- **Photo brief** — only if filled
- **SEO support** — only if keywords/hashtags/CTA/score/notes/alt text has content
- **Evidence** — simplified to Source + Detail columns, shown only if evidence exists
- **Verification checklist** — standard 5-step checklist at bottom

### Filters added/changed

- **Active only** filter (toggle, default ON) — shows only suggested + planned, excludes completed/dismissed
- **Needs verification** filter (toggle) — shows local_event_content, seasonal_content, offer, event, product_service, plus anything with compliance warnings or conditional Growth Plan text
- Removed old event_based_only, seasonal_only, has_post_text, has_photo_brief, source_event_exists individual filters (consolidated into active_only and needs_verification)
- Kept: Location, Priority, Status, Type, Generated date range, Generated By

### Empty state

- Heading: "Nothing urgent right now"
- Description: "Greplio will surface profile fixes, Google post ideas, review-driven content, photo opportunities, and local/seasonal suggestions when enough data is available. Greplio does not post automatically. You choose what to publish."

### Safety confirmations preserved

- Zero Google write/publish calls retained
- All existing safety protections remain intact
- No changes to generation pipeline, OpenAI safety, DataForSEO read-only behavior
- Tenant/location scoping unchanged

## 17. Phase 1.1 Action Queue Polish

### Summary card readability

- Removed `truncate` class from card labels — labels now display fully
- Renamed labels: "Ready to publish" → "Drafts ready", "Needs verification" → "Verify first"
- Cards remain compact with 4-column desktop grid, 2-column tablet, stacked mobile

### Best next actions filter (new)

New `best_next_actions` toggle filter, ON by default. Uses a subquery to deduplicate suggestions per location per action group:
- Group 1: profile_optimization (1 per location)
- Group 2: google_post, review_driven_content (1 per location)
- Group 3: seasonal_content, local_event_content, offer, event, product_service (1 per location)
- Group 4: photo (1 per location)

This prevents the list from showing dozens of duplicate profile-optimization suggestions for the same location. When toggled off, the full active-only list is shown.

### Humanized recommended action labels

Replaced the generic "Complete missing profile: ..." pattern with clear action titles:

| Before | After |
|---|---|
| Complete missing profile: complete missing profile field: website | Add website to Google Business Profile |
| Complete missing profile: complete missing profile field: phone | Add phone number to Google Business Profile |
| Complete missing profile: complete missing profile field: hours | Add business hours to Google Business Profile |
| Complete missing profile: complete missing profile field: address | Add address to Google Business Profile |
| Publish a fresh Google post | Publish a new Google Business Profile post |
| Add recent venue photos | Add recent photos to Google Business Profile |
| Draft article content | Draft an article for your blog |
| Review planned offer content | Review planned offer before posting |
| Review planned event content | Review planned event before posting |
| Review product/service content | Review product/service before posting |

Uses `profileOptimizationActionLabel()` helper that maps known field names to human labels.

### Table readability

- Visible columns: Location, Priority, Recommended action, Next step, Status, Generated
- "Why it matters" moved to toggleable (hidden by default)
- Type, Source/Event, Suggested Timing, Provider/Source remain toggleable/hidden

### Type-aware row actions

Profile optimization suggestions no longer show Copy Google post and Copy short version as primary row actions. Instead they show:
- View action plan (primary)
- Copy photo brief (primary, if applicable)
- Overflow: Mark Planned, Mark Completed, Dismiss, Reopen, Regenerate, etc.

Content suggestions (google_post, review_driven_content, seasonal_content, etc.) show:
- View action plan
- Copy Google post (primary)
- Copy short version (primary)
- Copy photo brief (primary)
- Overflow: Mark Planned, Mark Completed, Dismiss, Reopen, article/blog copy, article outline, Regenerate, etc.

### Detail modal card layout

Restructured from a data table into cards:

1. **Action header** — recommended action as title, location/priority/status badges, timing
2. **What to do** — next step, timing
3. **Why it matters** — reason + evidence bullets
4. **Verify before publishing** (conditional, amber) — verification checklist for events/seasonal/conditional
5. **Copy content** — cards per content type (post, short, article, photo brief). For profile optimization: "Manual update required" card first, then "Optional follow-up post" in dashed box
6. **SEO support** — grid layout for keywords, hashtags, CTA, score, notes
7. **Publishing checklist** — standard 4-step verification

No more table-based layout in the modal. Empty sections are hidden.

### Safety confirmations

- Zero Google write/publish calls — verified after all changes
- All existing safety protections preserved
- No changes to generation pipeline, OpenAI safety, DataForSEO behavior

## 18. Phase 1.2 Quality Audit Export and Sorting Polish

### Default sort changed

Removed priority-based default sort. Now sorts by `generated_at` descending. The "Best next actions" filter still deduplicates per location per action group using a subquery.

### profileOptimizationActionLabel improvements

The helper now strips common prefixes (`Complete missing profile field:`, `complete missing profile field:`, `add `) before matching field names. Added mappings for `business description` and `business categories` to produce clean labels. Fallback path for unknown field names remains.

### Export Quality Audit ZIP

New Artisan command: `greplio:export-location-seo-suggestions-audit`

Flags:
- `--tenant=ID` (required)
- `--location-id=ID` (optional)
- `--active-only` (optional)
- `--output=DIR` (default: storage/app/greplio/exports)

New header action on the list page: "Export Quality Audit ZIP"

ZIP contents:
- `suggestions.csv` — 37 columns with full data
- `suggestions.json` — structured JSON with display helpers and safe metadata
- `provider-summary.csv` — counts by ai_provider, model, type, priority, status, location, failure reason
- `quality-flags.csv` — per-suggestion quality flags (generic label, truncation, bad caps, missing content, etc.)
- `quality-summary.md` — human-readable summary with recommendations
- `sample-details/` — 30 markdown files (10 newest OpenAI, 10 newest fallback, 10 best priority)
- `README.md` — export metadata, confirms no secrets included

Security:
- No API keys, tokens, or secrets in export
- OpenAI response diagnostics excluded from JSON
- Text fields truncated at 2000 chars in CSV/JSON

### Provider/fallback quality audit (tenant 2)

- Total active: 673
- OpenAI: 536 (79.6%)
- Rule-based fallback: 137 (20.4%)
- Top fallback reasons: timeout (62), max_output_tokens (54), insufficient_quota (11), rate_limit (10)
- 21 ugly/generic action labels remain (mostly Romanian-language profile optimization titles)
- 0 bad capitalization instances
- Duplicate actions per location are expected (same suggestion type per location)

### Google write safety

Zero Google write/publish calls across all changed files.

## 19. Phase 1.3 Default Queue Quality Fixes

### Latest run only filter (new)

New `latest_run_only` toggle filter, ON by default. Shows only suggestions generated on the same calendar day as the most recent `generated_at` for active suggestions. This prevents old June suggestions from cluttering the default view. Full backlog accessible by toggling off.

### Best next actions ranking improved

- Subquery now prefers OpenAI over `rule_based_fallback` within each location+action_group (using `GROUP_CONCAT` with ordering)
- Excludes `local_event_content` without `source_event_date`
- Excludes generic local event titles: "Events", "Calendar", "Event Listings", "Upcoming Public Events", "What's Happening"
- All existing suggestions remain in the full table

### Default sort

1. `generated_at` desc (latest first)
2. Priority: critical → high → medium → low
3. Provider quality: OpenAI before fallback

### Local event demotion

- Suggestions without `source_event_date` show "Verify local event source before creating content" instead of "Verify local event before posting"
- Next step: "Confirm date and source before drafting or publishing."
- Excluded from Best next actions when date is missing
- Generic titles filtered from Best next actions

### Summary cards redesigned

Now 5 cards showing queue-focused counts for the latest run:
- **Best next actions** — estimated unique location×action_group pairs (indigo queue-list icon)
- **Critical fixes** — critical priority in latest run (red)
- **Drafts ready** — content/photo suggestions in latest run (green)
- **Verify first** — verification-needed in latest run (amber)
- **Completed** — completed count across all runs (blue)

Small text: "X total active across all runs"

### Romanian label mappings (new)

`profileOptimizationActionLabel()` now handles Romanian field names:
- `programul de funcționare` / `program` / `ore` / `orar` → business hours
- `telefon` / `număr de telefon` → phone
- `website` / `site` → website
- `descriere` / `descrierea afacerii` → business description
- `logo` / `identitate vizuală` → main image
- `categorie` / `categorii` → business categories
- `informații esențiale` / `date esențiale` → generic "complete missing details"
- `adresa` → address
- `imagine principală` → main image
- `fotografii` / `poze` → photos

Uses `str()->ascii()` for accent-insensitive matching. Fallback is now "Complete missing Google Business Profile details" instead of "Update profile: Completează...".

### Fallback text quality

- `RuleBasedLocationSeoGenerator::package()` now skips post text generation for `local_event_content` without a date (empty string instead of template)
- Updated provider badge: "AI fallback" with `danger` (red) color for visibility

### OpenAI improvements

- `maxOutputTokens` default raised from `null` to `3200` (minimum 1200, up from 500)
- `timeout` raised from 25s to 45s max (reduces timeout failures)

### Enhanced audit ZIP

New files in export:
- `ui-default-queue.csv` — latest run suggestions with display fields
- `ui-default-queue.json` — full safe JSON for same rows
- `latest-run-summary.csv` — dimension counts for latest run only
- `recommendation-quality-review.md` — provider mix, fallback items, label quality, suggested fixes

### Google write safety

Zero Google write/publish calls — verified after all changes.

## 20. Phase 1.4 Curated Default Queue

### Shared queue service (new)

Created `LocationSeoSuggestionQueueService` with `getDefaultQueueIds(int $tenantId, bool $latestRunOnly): array`.

Used by:
- Filament Best next actions filter (replaced SQL subquery)
- Audit export ui-default-queue.csv/json
- Summary widget Best next actions count
- Recommendation quality review

### Strict per-location buckets

Max 4 rows per location, 1 per bucket:

1. **Profile fix** — max 1, prefers critical + OpenAI + latest. Multiple missing fields consolidated into one label via `consolidatedProfileActionLabel()`.
2. **Content post** — max 1 (google_post or review_driven_content), prefers review_driven_content over google_post. Requires usable `suggested_post_text`.
3. **Photo opportunity** — max 1, prefers OpenAI + latest.
4. **Verification** — max 1 (seasonal/local_event/offer/event/product_service). Local events without date excluded. Generic titles excluded.

Ranking within each bucket:
1. Provider: OpenAI before fallback
2. Preferred type (e.g. review_driven_content before google_post)
3. Priority: critical > high > medium > low
4. Generated date: latest first

### Results (tenant 2)

| Metric | Before | After |
|---|---|---|
| Default queue rows | 61 | 16 |
| Rows per location (max) | 21 | 4 |
| Local events without date | 20 | 0 |
| Duplicate action labels | many | 0 |
| OpenAI in queue | 24 | 11 |
| Fallback in queue | 37 | 5 |

### Profile fix consolidation

Multiple missing fields for one location are now detected from evidence and title. Consolidated labels:
- "Add website and phone number to Google Business Profile"
- "Add business hours, phone number, and website to Google Business Profile"

Romanian titles like "Completează programul de funcționare și identitate" now map to clean English labels via field pattern matching.

### Summary cards

All 5 cards now use curated queue counts for the latest run:
- Best next actions: curated queue total (16)
- Critical fixes: curated queue critical count
- Drafts ready: curated queue content/photo count
- Verify first: curated queue verification count
- Completed: total completed across all runs

Small text: "673 total active across all runs"

### Audit export metrics

`recommendation-quality-review.md` now reports:
- currated queue metrics (total, per-provider, per-bucket, rows-per-location, duplicate labels)
- fallback items in default queue
- label quality in default queue

### Google write safety

Zero Google write/publish API calls. Manual-publishing text only.

## 22. Phase 1.6 Generic Profile Label Cleanup

### Problem

Some `profile_optimization` suggestions showed raw AI-generated titles in user-facing labels, for example:

- `Update profile: Completează Datele Esențiale Ale Profilului Google`
- `Update profile: Completează Programul De Funcționare În Profilul C`

This was not only a Romanian problem — any language could produce raw titles that leaked through when the field-name mapping didn't match.

### Solution

Created a shared `ProfileFieldNormalizer` class that:

1. **Extracts canonical fields** from structured data, evidence, and title (in priority order)
2. **Matches fields generically** using multilingual token patterns (20+ languages)
3. **Builds clean display labels** from canonical fields only — never raw titles

### Canonical fields

website, phone, business_hours, address, business_description, business_categories, logo, photos, services, products, opening_date, menu, booking_link, attributes, social_links, other_profile_details.

### Structured data priority

1. `metadata.missing_fields` (structured)
2. `metadata.profile_missing_fields` (structured)
3. Evidence rows with source/detail
4. Title (backup only)

### Label generation rules

- Never show "Update profile:" in final labels.
- Never show raw generated titles.
- Never show title-case generated fragments.
- If uncertain, use generic safe fallback: "Complete missing Google Business Profile details".
- Multi-field labels combine fields naturally (e.g., "Add website, phone number, and business hours").

### Ugly-label detection

Labels are flagged as ugly if they contain:
- "Update profile:" prefix
- "Complete missing profile field:" (non-fallback)
- Raw multilingual fragments: "completeaz", "programul de functionare", "datele esentiale", "informatiile esentiale", "profilului google"

### Files changed

- `app/Services/Greplio/LocationSeoSuggestions/ProfileFieldNormalizer.php` (new)
- `app/Services/Greplio/LocationSeoSuggestionAuditExportService.php` — uses normalizer for `recommendedActionDisplay`, `actionLooksGeneric`, `actionHasTruncation`
- `app/Filament/Dashboard/Resources/LocationSeoSuggestions/LocationSeoSuggestionResource.php` — uses normalizer for `profileOptimizationActionLabel`, `fieldLabel`
- `app/Services/Greplio/LocationSeoSuggestionQueueService.php` — uses normalizer for `detectMissingFields`, `fieldLabel`, `fieldName`
- `tests/Unit/ProfileFieldNormalizerTest.php` (new)

### No regeneration needed

Labels are computed at display/export time, not stored. No AI regeneration required.

### Google write safety

Zero Google write/publish API calls. Manual-publishing text only.

## 22. Phase 1.6 Generic Localized Profile Action Labels

### Architecture

Three layers separate concerns:
1. **Canonical field extraction** — `ProfileFieldNormalizer::extractFields()` returns canonical field keys (website, phone, business_hours, etc.)
2. **Translation keys** — `resources/lang/{locale}/location_seo.php` maps field keys to localized field names and action templates
3. **Display rendering** — `buildLabel()` combines translated field names with locale-appropriate list separators via `formatTranslatedFieldList()`

### Canonical action keys

Every suggestion has a `recommendedActionKey()`:
- `location_seo.actions.profile.complete_specific_fields` — concrete fields detected
- `location_seo.actions.profile.complete_missing_fields` — unknown/uncertain fallback
- `location_seo.actions.{suggestion_type}` — for non-profile types (google_post, photo, etc.)

### Translation structure

```php
// resources/lang/en/location_seo.php
'actions' => [
    'profile' => [
        'complete_specific_fields' => 'Add :fields to Google Business Profile',
        'complete_missing_fields' => 'Complete missing Google Business Profile details',
    ],
],
'profile_fields' => [
    'website' => 'website',
    'business_hours' => 'business hours',
    // ...
],
'list' => [
    'two' => ':first and :second',
    'many' => ':list, and :last',
],
```

Romanian (ro) localization included as proof of concept.

### Localized field-list formatting

`formatTranslatedFieldList()` handles locale-aware list join:
- EN: "website, phone number, and business hours"
- RO: "website-ul, numărul de telefon și programul de funcționare"

### Export additions

New CSV/JSON columns:
- `recommended_action_key` — canonical action key
- `canonical_profile_fields` — detected field keys
- `display_locale` — locale used for rendering

### No regeneration needed

Labels are computed at display/export time. No AI regeneration required.

### Google write safety

Zero Google write/publish API calls. Manual-publishing text only.

## 24. Profile Field Presence Guard

### Problem

Greplio was generating false "Add business hours" suggestions for locations (e.g. RoofTop at Exchange Place, Berăria Veche) that actually had business hours in their Google Business Profile. The root cause was in the DataForSEO provider: the `raw_payload` contained hours data at `work_time.work_hours.timetable` (a nested structure with full day-by-day schedule), but the `normalizeProfile` method only looked for `work_hours`, `working_hours`, or `hours` at the item top level — missing the `work_time` key entirely.

### Fix

**1. DataForSEO provider** (`DataForSeoBusinessProfileProvider::normalizeProfile`)
- Added `'work_time.work_hours'` to the work_hours key list so the nested hours structure is extracted into the `work_hours` column.

**2. Snapshot presence detection** (`LocationSeoSnapshotService`)
- `hoursArePresent()` checks four sources: direct `work_hours` column, `raw_payload.work_time.work_hours`, `raw_payload.work_hours`, and `raw_payload.popular_times`.
- `profileFieldPresent()` is a generic helper that checks the profile column, falls back to the Location model, then falls back to `raw_payload` — so any field stored in the raw payload is treated as present.

**3. Queue guard** (`LocationSeoSuggestionQueueService::pickBestForLocation`)
- Before picking a profile_optimization suggestion for the default queue, each suggestion's `canonical_profile_fields` are cross-referenced with the latest snapshot's `missing_profile_fields`.
- If any claimed field is no longer missing, the suggestion is excluded from the queue.

### Tests

- `tests/Unit/LocationProfileFieldPresenceTest.php` — 8 tests for `hoursArePresent` and `profileFieldPresent` across various payload structures.
- `tests/Feature/LocationSeoSuggestionResourceTest::test_queue_excludes_profile_suggestion_when_missing_fields_are_present_in_snapshot` — integration test verifying the queue guard.

### No Google writes

Zero Google write/publish API calls.
