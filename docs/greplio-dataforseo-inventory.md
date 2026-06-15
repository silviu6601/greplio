# Greplio DataForSEO Inventory

## Scheduler And Horizon

Greplio keeps cron/systemd lightweight: cron or a systemd timer runs `php artisan schedule:run`; the scheduler selects due work; Horizon processes queued jobs on `default`, `dataforseo`, and `seo`.

| Trigger | Command | Queue | Overlap/idempotency |
| --- | --- | --- | --- |
| Location bootstrap | `LocationBootstrapService`, `BootstrapLocationMonitoringJob` | dispatches `dataforseo` and `seo` jobs | Runs after location connect/create; skips stale/inactive/manual locations and recent/running provider work. |
| Daily monitoring | `greplio:monitor-daily` | dispatches `dataforseo` and `seo` jobs | Tenant/location selectors only; jobs re-check records and pending SEO provider tasks. |
| Review task polling | `greplio:check-dataforseo-review-tasks` | dispatches `App\Jobs\Greplio\DataForSeoReviewSyncJob` on `dataforseo` | `withoutOverlapping`; resumes existing `review_sync_runs.raw_task_id`. |
| Business profile task polling | `greplio:check-dataforseo-business-profile-tasks` | dispatches `App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob` on `dataforseo` | `withoutOverlapping`; resumes existing `business_profile_sync_runs.raw_task_id`. |
| Location SEO snapshot | `greplio:sync-location-seo-data --all-tenants` | dispatches `App\Jobs\Greplio\SyncLocationSeoDataJob` on `seo` | `withoutOverlapping`; pending `location_seo_provider_tasks.task_id` is reused. |
| Location SEO events | `greplio:discover-location-seo-events --all-tenants` | dispatches `App\Jobs\Greplio\DiscoverLocationSeoEventsJob` on `seo` | `withoutOverlapping`; pending SERP task ids are reused. |
| Location SEO suggestions | `greplio:generate-location-seo-suggestions --all-tenants` | dispatches `App\Jobs\Greplio\GenerateLocationSeoSuggestionsJob` on `seo` | `withoutOverlapping`; suggestion `input_hash` prevents unsafe duplicates. |

## Integrations

| Integration | Command/job/service | Provider operation | Tenant/location context | Tables written | Status/error fields | Retry safety |
| --- | --- | --- | --- | --- | --- | --- |
| Google review sync | `DataForSeoReviewSyncJob`, `ReviewSyncService`, `DataForSeoReviewProvider` | `/v3/business_data/google/reviews/task_post`, `task_get/{id}`, `tasks_ready` | `tenant_id`, `location_id`, `external_location_identity_id`, optional `review_sync_run_id` | `review_sync_runs`, `reviews`, `provider_raw_payloads`, review intelligence/reportability tables | `review_sync_runs.status`, `raw_task_id`, `error_message`, `metadata` | Existing run/task id is reused; review upsert keys include tenant/location/provider/external review id. |
| Business profile sync | `DataForSeoBusinessProfileSyncJob`, `BusinessProfileSyncService`, `DataForSeoBusinessProfileProvider` | `/v3/business_data/google/my_business_info/task_post`, `task_get/{id}`, `tasks_ready` | `tenant_id`, `location_id`, `external_location_identity_id`, optional `business_profile_sync_run_id` | `business_profile_sync_runs`, `business_profile_snapshots`, `provider_raw_payloads` | `business_profile_sync_runs.status`, `raw_task_id`, `error_message`, `metadata` | Existing run/task id is reused; stale/deleted locations are skipped by the job. |
| Business profile updates for SEO snapshots | `SyncLocationSeoDataJob`, `LocationSeoSnapshotService`, `DataForSeoBusinessUpdatesProvider` | `/v3/business_data/google/my_business_updates/task_post`, `task_get/{id}` | `tenant_id`, `location_id`, best external identity by CID/place id | `location_seo_provider_tasks`, `location_business_posts`, `location_seo_snapshots` | `location_seo_provider_tasks.status`, `last_checked_at`, `metadata`; warnings are sanitized | Pending task id is reused and marked completed when posts are fetched. |
| Local event discovery | `DiscoverLocationSeoEventsJob`, `LocationSeoEventOpportunityService`, `DataForSeoLocalEventDiscoveryProvider` | `/v3/serp/google/organic/task_post`, `task_get/regular/{id}` | `tenant_id`, `location_id` | `location_seo_provider_tasks`, `location_seo_event_opportunities` | `location_seo_provider_tasks.status`, `metadata`; unsafe events skipped | Pending SERP task id is reused; event uniqueness uses source type/title/date/domain. |
| SEO suggestions | `GenerateLocationSeoSuggestionsJob`, `LocationSeoSuggestionService`, OpenAI/rule-based generator | DataForSEO-derived snapshots/events plus optional OpenAI Responses API | `tenant_id`, `location_id`, latest snapshot and event opportunity | `location_seo_suggestions`, `location_seo_suggestion_events` | `status`, `metadata`, `ai_provider`, `ai_model` | `input_hash` and `force` rules prevent duplicate unsafe rows. |
| Growth plans | `GreplioSeedLocationGrowthPlansCommand`, `LocationGrowthPlan` | Stores local plan state; no direct DataForSEO call found | `tenant_id`, `location_id` | `location_growth_plans` | plan/status fields | Depends on existing location records; not a live provider integration. |

## Services And Clients

- `App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoClient`: authenticated DataForSEO HTTP client; throws sanitized `DataForSeoException`.
- `LocationBootstrapService`: customer-facing bootstrap after a location is connected. It queues latest 10 review sync, business profile sync, SEO snapshot, local event discovery, and SEO suggestions when provider settings are ready.
- `DataForSeoReviewProvider`: submits and fetches Google review tasks.
- `DataForSeoBusinessProfileProvider`: submits and fetches Google Business Profile info tasks.
- `DataForSeoBusinessUpdatesProvider`: submits and fetches Business Profile update/post tasks for SEO snapshots.
- `DataForSeoLocalEventDiscoveryProvider`: submits and fetches organic SERP tasks for local event discovery.
- `DataForSeoLocationSyncDispatchService`: chooses due review/profile jobs.
- `ReviewSyncService`, `BusinessProfileSyncService`, `LocationSeoSnapshotService`, `LocationSeoEventOpportunityService`, `LocationSeoSuggestionService`: normalize and persist provider results.
- `ProviderRawPayloadService` and `DataForSeoRawPayloadSanitizer`: store provider payloads without credential fields.

## Models And Tables

| Model | Table | Purpose |
| --- | --- | --- |
| `ExternalLocationIdentity` | `external_location_identities` | Provider identity, CID/place id, maps/profile URL. |
| `ReviewSyncRun` | `review_sync_runs` | Review task/run state, task id, counts, sanitized errors. |
| `Review` | `reviews` | Normalized provider reviews. |
| `BusinessProfileSyncRun` | `business_profile_sync_runs` | Business profile task/run state, task id, sanitized errors. |
| `BusinessProfileSnapshot` | `business_profile_snapshots` | Normalized public business profile fields. |
| `LocationSeoProviderTask` | `location_seo_provider_tasks` | Pending/completed/failed DataForSEO SEO task ids. |
| `LocationBusinessPost` | `location_business_posts` | Business update/post signals used by SEO snapshots. |
| `LocationSeoSnapshot` | `location_seo_snapshots` | SEO profile/post cadence snapshot. |
| `LocationSeoEventOpportunity` | `location_seo_event_opportunities` | Local/seasonal event opportunities. |
| `LocationSeoSuggestion` | `location_seo_suggestions` | Suggested SEO content packages. |
| `LocationSeoSuggestionEvent` | `location_seo_suggestion_events` | Suggestion audit/status events. |
| `ProviderRawPayload` | `provider_raw_payloads` | Sanitized provider request/result payload storage. |

## Known Limitations

- Dashboard rating source rule: `business_profile_snapshots` is canonical for Google rating and Google total review count. For multiple selected locations, use the latest snapshot per location and calculate a weighted average: `sum(rating * review_count) / sum(review_count)`. Total reviews is the sum of latest snapshot `review_count` values.
- Synced `reviews` rows may represent only the latest review sample. Use them for recent reviews, new reviews, unanswered reviews, risks, reply drafts, reportability, themes, and activity, not for official aggregate rating/count unless a fallback is clearly labeled `synced sample only`.
- Dashboard/Overview UX strategy: the main Dashboard is the Reputation Command Center for reputation score, Google rating/count, review growth, weak locations, urgent risks, QR/review request funnel availability, profile health, tasks, and recommended actions. Reputation Overview is the deeper analytics page for performance, reviews, sources/profile, and data-source legend.
- Dashboard chart strategy: KPI cards for current values, a line/area chart for synced review growth over time, a donut only for real Business Profile star distribution, a table for exact location performance, and a funnel-style bar view for available review request/QR stages. Missing profile, distribution, scan/click tracking, or trend data should render plain waiting/empty states instead of misleading charts. Do not use pie charts for trends, line charts for rankings, fake sample charts, unsupported sources, progress bars as trend charts, or forced horizontal chart scrollbars.
- Reputation Score formula: rating quality 35%, review growth 20%, response/unanswered health 15%, risk alerts 15%, staff task completion 10%, and profile health 5%. If the latest Business Profile snapshot is missing, the score waits for enough data.
- Latest 10 synced reviews are not official rating data. Business Profile snapshot aggregates are official profile-level rating/count; synced reviews drive activity, tasks, risks, drafts, and action queues.
- Greplio is Google-first for the MVP. Do not show Trustpilot, Tripadvisor, or other review sources unless they are actually implemented with tenant-scoped data.
- Missing provider credentials do not block location creation. Bootstrap records a sanitized warning and the UI says monitoring starts once provider settings are ready.
- Bootstrap and daily monitoring use existing idempotency: recent/running review/profile sync runs, pending SEO provider tasks, and SEO suggestion input hashes.
- DataForSEO review/profile task submission is asynchronous; a live check may only create a task and a running sync run until DataForSEO marks it ready or pingback resumes it.
- SEO suggestions may use OpenAI if configured; otherwise they fall back to rule-based generation.
- The live checker reports counts and stored statuses, not raw provider payload bodies.
- Credentials, API keys, passwords, cookies, and full provider payloads must never be pasted into tickets or committed.
