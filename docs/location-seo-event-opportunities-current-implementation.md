# Location SEO Event Opportunities — Current Implementation

## 1. Product Purpose

Discovers local events and seasonal content opportunities for Google Business Profile locations. Surfaces ideas that can be turned into Location SEO Suggestions (Google posts, photo briefs, articles).

## 2. User Flow

1. Admin/scheduler runs `greplio:discover-location-seo-events` (or it's triggered automatically)
2. Jobs per location call DataForSEO SERP for "upcoming events in {city}" queries
3. Seasonal calendar generates preset seasonal prompts
4. Results appear in Filament list: Dashboard → Growth Assets → Location SEO Opportunities
5. User clicks "Generate suggestion from event" to create a Location SEO Suggestion

## 3. Data Model

**Table**: `location_seo_event_opportunities`

| Column | Type | Notes |
|---|---|---|
| id | bigint | PK |
| tenant_id | bigint | FK to tenants |
| location_id | bigint | FK to locations |
| source_type | string | `local_event_search` or `seasonal_calendar` |
| title | string | Event/page title |
| summary | text | Description |
| event_date | date | Nullable — NULL for most local_event_search rows |
| start_date | date | Nullable |
| end_date | date | Nullable |
| city | string | From location |
| state | string | From location |
| country | string | From location |
| category_match | json | e.g. ["seasonal"], ["monthly", "restaurant"] |
| source_url | string | URL of source page |
| source_domain | string | Extracted domain (e.g. eventbrite.com) |
| relevance_score | int | 0–100 |
| confidence_score | int | 0–100 |
| status | string | discovered, suggested, dismissed, used |
| discovered_at | datetime | When first discovered |
| metadata | json | provider-specific metadata |
| created_at | datetime | |
| updated_at | datetime | |

**Relationships**:
- BelongsTo Tenant
- BelongsTo Location
- HasMany LocationSeoSuggestion (via `location_seo_suggestions.location_seo_event_opportunity_id` FK)

## 4. Status Workflow

```
discovered → suggested → used
                  ↓
              dismissed
```

- **discovered**: Default. Newly found, not yet acted on.
- **suggested**: User clicked "Generate suggestion from event" — a LocationSeoSuggestion was created.
- **dismissed**: User dismissed the opportunity.
- **used**: Marked as used (manual).

## 5. Source Types

| Type | Source | Confidence |
|---|---|---|
| `local_event_search` | DataForSEO Google Organic SERP | 45 (no date) / 75 (date found) |
| `seasonal_calendar` | SeasonalOpportunityCalendarService presets | 85–90 |
| `growth_plan` | (reserved) | — |
| `manual` | (reserved) | — |

## 6. Discovery / Generation Flow

1. `GreplioDiscoverLocationSeoEventsCommand` dispatches `DiscoverLocationSeoEventsJob` per location
2. Job calls `LocationSeoEventOpportunityService::discoverForLocation()`
3. If `location_seo_event_intelligence_enabled`:
   - `DataForSeoLocalEventDiscoveryProvider::discover()` posts a SERP task
   - Async: task polled later via `GreplioCheckDataForSeoReviewTasksCommand` or similar
   - Normalizes SERP items into opportunities
4. If `location_seo_seasonal_calendar_enabled`:
   - `SeasonalOpportunityCalendarService::opportunities()` returns preset calendar events
5. `store()` deduplicates by (tenant_id, location_id, source_type, title, event_date, source_domain) and saves rows

## 7. DataForSEO / Public Data Sources

- **Provider**: `DataForSeoLocalEventDiscoveryProvider`
- **API**: Google Organic SERP via DataForSEO (`/v3/serp/google/organic/task_post`)
- **Queries** (per location):
  - `"upcoming events in {city} {state} {month}"`
  - `"{city} family events this weekend"`
  - `"things to do in {city} {month}"`
  - `"{primary_category} events near {city}"` (if category available)
- **Safety check**: `isSafeOpportunity()` rejects items without URL, domain, confidence < 45, or non-https URLs

## 8. Relevance / Confidence Scoring

**local_event_search**:
- Relevance: base 50 + 20 (city match in title/desc) + 20 (event-related keywords) → max 100
- Confidence: 75 if ISO date found in title+description, else 45

**seasonal_calendar**:
- Relevance: 65 (preset), 55 (fallback), 50 (generic)
- Confidence: 90 (preset), 85 (fallback)

## 9. Date Extraction / Parsing

`DataForSeoLocalEventDiscoveryProvider::dateFromText()`: Regex for `YYYY-MM-DD` in title+description. No NLP, no structured date parsing beyond ISO format matches. This is why virtually all local_event_search rows have NULL event_date — Google SERP results rarely include ISO dates.

## 10. Deduplication Rules

`LocationSeoEventOpportunityService::store()` uses `firstOrNew()` with composite key:
- tenant_id
- location_id
- source_type
- title
- event_date
- source_domain

If a row already matches these fields, it's treated as a duplicate (updated, not created).

## 11. Generate Suggestion from Event Action

Filament action `generateSuggestionFromEvent`:
1. Updates event opportunity status to `suggested`
2. Calls `LocationSeoSuggestionService::generateForLocation($record->location)`
3. This regenerates ALL suggestions for the location, not just for this event

## 12. Tenant / Location Scoping

- Model `booted()` auto-sets tenant_id from location
- Filament resource uses `LocationScopedDashboardResource::scope()` for query scoping
- Access controlled via `PERMISSION_VIEW_LOCATIONS`

## 13. UI / Resource Structure

- **Resource**: `LocationSeoEventOpportunityResource`
- **Page**: `ListLocationSeoEventOpportunities` (index only, no create/edit)
- **Navigation**: Growth Assets group, sort 21
- **Columns**: Location, Source Type, Title, Date, Source Domain, Relevance, Confidence, Status
- **Filters**: Location, Source Type, Status, Date Range, High Relevance/Confidence
- **Row actions**: Generate suggestion, Dismiss, Mark used, Open source URL, Delete/archive

## 14. Scheduler / Queue Commands

- `greplio:discover-location-seo-events --tenant-id=X` — dispatches jobs per location
- Queue: `seo` (via `DiscoverLocationSeoEventsJob`)
- Config flags:
  - `services.greplio.location_seo_event_intelligence_enabled` (default true)
  - `services.greplio.location_seo_seasonal_calendar_enabled` (default true)
  - `services.greplio.location_seo_event_lookahead_days` (default 45)

## 15. Tests

Relevant test files:
- `tests/Feature/LocationSeoSuggestionServiceTest.php` — tests generate command outputs
- `tests/Feature/LocationSeoSnapshotServiceTest.php` — tests DataForSEO task flow
- No dedicated `LocationSeoEventOpportunity` test class exists

## 16. Google Write Safety

No automated Google write/publish/update API calls. All event data comes from read-only DataForSEO SERP searches and internal seasonal calendar presets. The "Generate suggestion" action creates internal draft suggestions only — no Google posting.

## 17. Current Tenant 2 Data Snapshot

- **Total rows**: 252
- **By location**: location 9 (75), 10 (71), 11 (49), 12 (57)
- **By source_type**: seasonal_calendar (109), local_event_search (143)
- **By status**: discovered (250), suggested (2)
- **Missing event_date**: 143 (all local_event_search)
- **Confidence**: 45 (143), 85 (105), 90 (4)
- **Relevance**: 50 (43), 55 (70), 65 (4), 70 (55), 90 (80)
- **With generated suggestions**: 86
- **Top domains**: eventbrite.com (10), onevent.ro (7), iasi.inoras.ro (5), palatulculturii.ro (5), biletin.ro (5)
- **Date range**: 2026-06-21 to 2026-08-04

## 18. Known Weaknesses and Risks

- **Generic directory/calendar pages**: Many local_event_search results are "Events calendar" or "Things to do" pages, not specific events. The broad directory detection flags ~50+ rows.
- **Confidence static at 45**: All local_event_search rows without ISO dates get confidence 45. No differentiation.
- **Dates missing**: 143/143 local_event_search rows have NULL event_date. The ISO date regex rarely matches SERP results.
- **Relevance inflated**: "Events calendar in NYC" scores 70 relevance (city match + event keyword) despite being a directory page.
- **No "needs verification" status**: No way to flag questionable rows for human review without dismissing them.
- **Generate suggestion regenerates all**: Clicking "Generate suggestion" triggers `generateForLocation()` which regenerates every suggestion for that location, not just the one from this event.
- **No distinction between discovered/suggested**: Statuses are poorly differentiated in the UI.
- **Outdated 2025 rows possible**: If dates were extracted for past years, they remain.
