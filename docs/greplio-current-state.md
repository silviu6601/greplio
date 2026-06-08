# Greplio Current State

Last inspected: 2026-06-08.

Repository: `/root/project/greplio`

Current branch: `greplio/project-status-docs`

Important state note: this repository has many uncommitted and untracked application changes. Treat this document as a snapshot of the working tree, not only the last committed code.

## 1. Product Summary

Greplio is a multi-location AI reputation operations and Google growth platform built on top of SaaSykit Tenancy.

The current product direction is Google-first:

- Monitor reviews for many business locations under a tenant.
- Sync public Google review and Business Profile data initially through DataForSEO.
- Normalize external provider data into tenant-scoped Greplio tables.
- Generate operational workflows for risky reviews, review replies, reportability, staff tasks, QR review assets, HQ reports, scorecards, alerts, and location-level SEO growth suggestions.
- Keep provider integrations provider-neutral where practical so the future official Google Business Profile integration can be added without rewriting core reputation workflows.
- Avoid unsafe automation: Google reply publishing, Google post publishing, and media uploads are not automated. Greplio prepares drafts, checklists, and safe manual workflows.

Important product areas already represented in code:

- Locations and external location identities.
- Google Places onboarding helper flow.
- Review sync runs and normalized reviews.
- DataForSEO review and Business Profile sync.
- Provider raw payload storage with sanitization and retention.
- Review intelligence and risk classification.
- AI and rule-based review reply drafts.
- Brand voice and tenant/location AI reply settings.
- Manual review reply publishing preparation workflow.
- Review reportability analysis and manual reporting workflow.
- Staff/reputation tasks.
- QR review request assets.
- Business Profile snapshots and sync runs.
- Alert preferences and in-app alert delivery records.
- Daily monitoring command and schedule.
- Weekly/HQ reports and exports.
- Location scorecards.
- Industry onboarding settings.
- Dashboard overview page and review operations widget.
- Location SEO Growth Suggestions with AI/rule-based post packages, seasonal opportunities, local event discovery, growth plans, and diagnostics.

## 2. SaaSykit Foundation Reused

Greplio reuses the SaaSykit Tenancy foundation rather than replacing it.

Core reused systems:

- `Tenant` is the ownership boundary for Greplio data.
- Tenant membership is handled through SaaSykit tenant user membership and tenant-scoped Filament panels.
- Spatie permissions are reused through `TenancyPermissionConstants`, `RolesAndPermissionsSeeder`, and `TenantPermissionService`.
- Filament Dashboard is the primary tenant user UI for Greplio resources.
- Filament Admin remains primarily SaaSykit core administration for billing, products, plans, users, roles, payment/email providers, blog, roadmap, referrals, orders, subscriptions, and transactions.
- SaaSykit billing and subscription systems remain in place.
- Auth, invitations, teams, roles, and tenant settings remain SaaSykit patterns.
- Queue conventions are reused for DataForSEO sync jobs.
- Config conventions use `config/services.php` and environment keys.
- Tests follow Laravel/PHPUnit feature test conventions with factories.

Greplio-specific permissions were added to the existing tenant permission model instead of introducing a separate authorization system.

## 3. Implemented Greplio Features

### Locations

Status: complete foundation, with ongoing UI enhancements.

Models:

- `App\Models\Location`
- `App\Models\ExternalLocationIdentity`

Tables:

- `locations`
- `external_location_identities`

Key location fields:

- `tenant_id`, `uuid`, `name`, `slug`
- phone, website URL, formatted address, street/city/state/postal/country/region/timezone
- latitude/longitude
- Google fields such as `google_place_id`, `google_cid`, `google_maps_url`, `address_components`
- `status`

Key identity fields:

- `tenant_id`, `location_id`
- provider slug and provider-specific location IDs
- `metadata`

Relationships:

- `Tenant hasMany Location`
- `Location belongsTo Tenant`
- `Location hasMany ExternalLocationIdentity`
- `Location hasMany Review`, sync runs, risk alerts, reply drafts, reportability analyses, SEO data, tasks, assets, and profile snapshots.

Policies and permissions:

- `LocationPolicy`
- `ExternalLocationIdentityPolicy`
- Uses `PERMISSION_VIEW_LOCATIONS`, `PERMISSION_CREATE_LOCATIONS`, `PERMISSION_UPDATE_LOCATIONS`, `PERMISSION_DELETE_LOCATIONS`, and `PERMISSION_MANAGE_LOCATION_IDENTITIES`.

Filament:

- `app/Filament/Dashboard/Resources/Locations`
- Relation manager for Google Profile IDs/external identities.
- `AddLocationFromGoogle` page exists for Google Places-style onboarding.

Behavior:

- Tenant isolation is enforced by `tenant_id` and Filament tenant query scoping.
- Location route key is `uuid`.
- Location table includes reputation and SEO summary signals such as rating, review counts, latest post date, SEO suggestion counts, and profile completeness where available.

### Review Sync Runs

Status: complete foundation with DataForSEO async task support.

Models:

- `ReviewSyncRun`

Table:

- `review_sync_runs`

Key fields:

- `tenant_id`, `location_id`, `external_location_identity_id`
- `provider_slug`
- `status`
- `started_at`, `finished_at`
- counts for created/updated/skipped/failed items
- `raw_task_id`
- `metadata`
- `error_message`

Services and jobs:

- `ReviewSyncService`
- `DataForSeoReviewSyncJob`
- `GreplioCheckDataForSeoReviewTasksCommand`

Behavior:

- Sync can create a local run, call a provider, upsert reviews, store sanitized raw payloads, and update counts.
- DataForSEO `not_ready` state can leave runs in `running` and later retry through queued jobs/check commands.
- Missing DataForSEO tasks can eventually be marked failed with a safe message.

### Reviews

Status: complete normalized review model with intelligence and manual workflow support.

Model:

- `Review`

Table:

- `reviews`

Key fields:

- `tenant_id`, `location_id`, `external_location_identity_id`
- `provider_slug`, `external_review_id`
- reviewer name and provider metadata fields
- rating, rating max, review text, original text/language
- review URL
- owner reply fields
- DataForSEO-specific normalized fields such as reviewer counts, images count, source payload hash, source synced timestamp, owner answer flag
- sentiment, `is_risky`, `risk_score`
- `raw_payload` for legacy/normalized storage

Relationships:

- Belongs to tenant, location, and external identity.
- Has many risk alerts, reply drafts, analysis sources/results, and reportability analyses.

Constraints:

- Unique review per tenant/location/provider/external review ID.

Policies and permissions:

- `ReviewPolicy`
- View uses `PERMISSION_VIEW_REVIEWS`.
- Create/update/delete use `PERMISSION_MANAGE_REVIEWS`.

Filament:

- `Reviews` dashboard resource.
- Includes review operations actions and links to reply/reportability workflows.

Tenant isolation:

- Explicit `tenant_id`.
- Model saving hooks derive tenant/location from related review in dependent models.

### Review Provider Interface

Status: implemented.

Core interface:

- `App\Services\Greplio\ReviewProviders\Contracts\ReviewProviderInterface`

Known provider methods:

- `providerSlug()`
- `supportsReplyPublishing()`
- `fetchReviews(Location $location, ?ExternalLocationIdentity $identity = null, array $options = [])`

Behavior:

- Provider output is normalized before storage by `ReviewSyncService`.
- Reply publishing is explicitly not available for current providers.

### Fake Review Provider

Status: implemented for local/test use.

Class:

- `App\Services\Greplio\ReviewProviders\FakeReviewProvider`

Behavior:

- Returns deterministic fake reviews.
- `supportsReplyPublishing()` returns false.
- Used to validate provider-neutral sync behavior.

### DataForSEO Review Provider

Status: implemented with async task support and diagnostics.

Classes:

- `App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoClient`
- `App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoReviewProvider`
- `App\Services\Greplio\ReviewProviders\ReviewProviderNotReadyException`

Implemented DataForSEO endpoints:

- `POST /v3/business_data/google/reviews/task_post`
- `GET /v3/business_data/google/reviews/task_get/{taskId}`
- `GET /v3/business_data/google/reviews/tasks_ready`
- `GET /v3/appendix/user_data` for readiness diagnostics

Behavior:

- Builds review task payloads from location identity, Google place/CID data, language/location options, and provider options.
- Handles DataForSEO accepted/pending/not-ready states.
- Normalizes review items into Greplio review fields.
- Stores sanitized provider payloads via `ProviderRawPayloadService` when enabled.
- Logs safe diagnostics without secrets.

Known limitations:

- No official Google API sync yet.
- No reply publishing.
- External calls must be mocked in tests.

### Business Profile Snapshots

Status: implemented.

Models:

- `BusinessProfileSnapshot`
- `BusinessProfileSyncRun`

Tables:

- `business_profile_snapshots`
- `business_profile_sync_runs`

Key snapshot fields:

- `tenant_id`, `location_id`, `external_location_identity_id`
- `provider_slug`
- business name, rating, review count, rating distribution
- primary and additional categories
- address, phone, website URL, domain
- work hours, description
- main image URL field, total photos, claim state
- coordinates
- `raw_payload`, `synced_at`

Services and jobs:

- `BusinessProfileSyncService`
- `DataForSeoBusinessProfileProvider`
- `DataForSeoBusinessProfileSyncJob`

Implemented DataForSEO endpoints:

- `POST /v3/business_data/google/my_business_info/live`
- `POST /v3/business_data/google/my_business_info/task_post`
- `GET /v3/business_data/google/my_business_info/task_get/{taskId}`
- `GET /v3/business_data/google/my_business_info/tasks_ready`

Filament:

- `BusinessProfileSnapshots`
- `BusinessProfileSyncRuns`

Behavior:

- Normalizes public Business Profile info.
- Raw payloads are stored only through the raw payload service when enabled.
- Business image/profile URLs should not be exposed as personal data in normal UI beyond existing safe patterns.

### Review Intelligence

Status: implemented.

Models:

- `ReviewAnalysisSource`
- `ReviewAnalysisResult`

Tables:

- `review_analysis_sources`
- `review_analysis_results`

Services:

- `ReviewIntelligenceService`
- `ReviewAnalysisSourceService`

Key behavior:

- Stores source analysis input/hash and normalized results.
- Tracks sentiment, risk level, topics, complaint categories, praise categories, highlights, recommended action, reply need, and analysis version.
- Used by risk alerts, reply drafts, reportability, scorecards, and SEO suggestions.

### Risk Alerts

Status: implemented.

Models:

- `ReviewRiskAlert`
- `GreplioAlert`
- `AlertNotificationPreference`
- `AlertNotificationDelivery`

Tables:

- `review_risk_alerts`
- `greplio_alerts`
- `alert_notification_preferences`
- `alert_notification_deliveries`

Services:

- `ReviewRiskClassifier`
- `ReviewRiskAlertService`
- `GreplioAlertService`
- `AlertNotificationPreferenceService`
- `AlertNotificationDispatcherService`
- `InAppNotificationService`

Filament:

- `ReviewRiskAlerts`
- `GreplioAlerts`
- `AlertNotificationPreferences`
- `AlertNotificationDeliveries`

Behavior:

- Classifies risky reviews by rating, sentiment, complaint categories, keywords, and analysis result signals.
- Creates review risk alerts and operational reputation tasks.
- Creates Greplio alerts and in-app delivery records.
- Alert preferences are tenant scoped.

Known limitations:

- `app/Notifications` has no Greplio notification classes yet. Delivery appears implemented through Greplio alert/delivery records and services rather than Laravel notification classes.

### AI Reply Drafts

Status: implemented with rule-based and OpenAI providers, approval states, and safe fallback behavior.

Models:

- `ReviewReplyDraft`
- `ReviewReplyDraftEvent`
- `AiReplySetting`
- `BrandVoiceSetting`

Tables:

- `review_reply_drafts`
- `review_reply_draft_events`
- `ai_reply_settings`
- `brand_voice_settings`

Services:

- `ReviewReplyDraftService`
- `AiReplySettingsResolver`
- `BrandVoiceSettingsService`
- `ReviewReplies\ReviewReplyGeneratorResolver`
- `ReviewReplies\OpenAiReviewReplyGenerator`
- `ReviewReplies\OpenAiReviewReplyDiagnostics`
- `ReviewReplies\RuleBasedReviewReplyGenerator`
- `ReviewReplySeoContextService`

Commands:

- `greplio:draft-review-replies`
- `greplio:test-ai-reply-draft`
- `greplio:doctor-ai-reply`
- `greplio:doctor-ai-reply-settings`

Behavior:

- Generates grounded reply drafts from review text, review analysis, risk alerts, brand voice, and AI settings.
- Supports tenant and location-level AI reply settings.
- Applies safe fallback and diagnostics.
- Enforces grounding checks to avoid unsupported category/service claims.
- Can create or update related reputation tasks.

Known limitations:

- No automatic Google reply publishing.
- Manual publish preparation and manual mark-published workflow exist instead.

### Manual Review Reply Publishing Workflow

Status: implemented for manual workflow, not provider publishing.

Services:

- `ReviewReplyPublishPreparationService`
- `ReviewReplyManualPublishService`
- `ReviewReplyProviderCapabilityService`

Commands:

- `greplio:prepare-review-reply-publish`
- `greplio:mark-review-reply-manually-published`

Behavior:

- Prepares a draft for manual publishing.
- Tracks `publish_status`, `approved_for_publish_at/by`, `published_at/by`, external reference, and publish metadata.
- UI uses safe copy blocks and manual steps.
- Does not call Google reply publishing APIs.

### Review Reportability

Status: implemented with deterministic analyzer, OpenAI integration points, UI, and manual reporting workflow.

Models:

- `ReviewReportabilityAnalysis`
- `ReviewReportabilityEvent`

Tables:

- `review_reportability_analyses`
- `review_reportability_events`

Constants:

- `ReviewReportabilityStatus`
- `ReviewReportabilityCategory`
- `ReviewReportabilityConfidence`
- `ReviewReportabilityEventType`
- `ReviewReportStatus`

Services:

- `ReviewReportabilityService`
- `ReviewReportability\DeterministicReviewReportabilityAnalyzer`
- `ReviewReportability\OpenAiReviewReportabilityAnalyzer` is represented in service selection if configured.
- `GoogleReviewPolicySourceService`
- `ReviewOriginalUrlService`

Commands:

- `greplio:analyze-review-reportability`
- `greplio:doctor-google-review-policies`
- `greplio:refresh-google-review-policy-sources`

Filament:

- `ReviewReportabilityAnalyses`

Behavior:

- Analyzes low-rating reviews for likely Google policy/reportability categories.
- Stores evidence snippets, matched signals, missing evidence, confidence, recommended policy category, checklist, and manual report status.
- Tracks copy/manual report events.
- Includes safe UI copy-block behavior.
- Does not report reviews to Google automatically.

### Brand Voice Settings

Status: implemented.

Model:

- `BrandVoiceSetting`

Table:

- `brand_voice_settings`

Key fields:

- `tenant_id`
- tone, formality, greeting preference
- approved and forbidden phrases
- fallback language

Filament:

- `BrandVoiceSettings`

Behavior:

- Tenant-level voice settings are used in reply generation and sanitization.
- Unique per tenant.

### Staff Tasks / Reputation Tasks

Status: implemented foundation.

Model:

- `ReputationTask`

Table:

- `reputation_tasks`

Constants:

- `ReputationTaskType`
- `ReputationTaskStatus`

Filament:

- `ReputationTasks`

Behavior:

- Tenant and location scoped.
- Can be assigned to a user.
- Supports task type, status, due/completed timestamps, proof text, recurrence key, source, source key, and metadata.
- Used by reply draft and risk alert services.

### Google Profile Tasks / Readiness

Status: partial.

Implemented:

- Business Profile snapshots/sync runs.
- Business Profile readiness diagnostics.
- DataForSEO public Business Profile info and posts/update provider.
- Location table includes Google place/CID/maps fields.
- External location identities store provider IDs.

Classes:

- `GoogleBusinessProfileReadinessService`
- `GoogleMapsCidService`
- `GoogleReviewPolicySourceService`

Commands:

- `greplio:doctor-google-business-profile`
- `greplio:backfill-google-cids`

Not implemented:

- Official Google OAuth account linking.
- Official Google Business Profile API sync.
- Google media upload.
- Google post publishing.
- Google reply publishing.

### QR Review Signs / Review Request Assets

Status: implemented foundation.

Model:

- `ReviewRequestAsset`

Table:

- `review_request_assets`

Constants:

- `ReviewRequestAssetType`
- `ReviewRequestAssetStatus`

Service:

- `ReviewRequestAssetService`

Filament:

- `ReviewRequestAssets`

Behavior:

- Tenant/location-scoped review request assets.
- Supports asset type, status, default flag, title, headline, body, call to action, review URL, QR payload, and metadata.

Known limitations:

- Full PDF/print generation and outbound campaign sending should be verified before treating this as production complete.

### Email/SMS Review Request Templates

Status: partial/skeleton.

Evidence:

- Twilio config exists in `config/services.php`.
- `resources/views/emails/greplio/` and `app/Mail/Greplio/` are untracked in the working tree.
- Review request assets exist.

Known limitations:

- No complete campaign scheduler/dispatch workflow was confirmed during inspection.
- Do not assume SMS/email review request sending is production-ready.

### Weekly HQ Reports

Status: implemented foundation with expanded scope fields.

Model:

- `WeeklyReport`

Table:

- `weekly_reports`

Service:

- `WeeklyReportService`
- `ReputationReportService`

Filament:

- `WeeklyReports`
- View/export resources and views under `resources/views/greplio/hq-reports/`

Behavior:

- Generates tenant period reports with metrics and recommended actions.
- Supports period type, location scope, selected location IDs, and scope key.

### Location Scorecards

Status: implemented service-level feature.

Service:

- `LocationScorecardService`

Behavior:

- Calculates location scorecard metrics, score, risk level, and recommended actions from reviews and profile snapshot signals.
- Used by locations table and tests.

### Industry Onboarding Packs

Status: implemented foundation.

Model:

- `IndustryOnboardingSetting`

Table:

- `industry_onboarding_settings`

Constants:

- `IndustryBusinessType`

Service:

- `IndustryOnboardingPackService`

Filament:

- `IndustryOnboardingSettings`

Behavior:

- Tenant-level industry defaults for risk keywords, brand voice, and recommended task templates.

### Dashboard Overview

Status: implemented in working tree.

Files:

- `app/Filament/Dashboard/Pages/Overview.php`
- `resources/views/filament/dashboard/pages/overview.blade.php`
- `ReviewOperationsOverviewWidget`

Behavior:

- Dashboard metrics and trends for reviews, ratings, operations, and Location SEO cards.
- Includes quick links and location ranking/series logic.
- Access requires `PERMISSION_VIEW_REVIEWS`.

### Location SEO Growth Suggestions

Status: implemented in working tree, recently iterated and still operationally sensitive.

Models:

- `LocationSeoSnapshot`
- `LocationBusinessPost`
- `LocationSeoEventOpportunity`
- `LocationGrowthPlan`
- `LocationSeoSuggestion`
- `LocationSeoSuggestionEvent`
- `LocationSeoProviderTask`

Tables:

- `location_seo_snapshots`
- `location_business_posts`
- `location_seo_event_opportunities`
- `location_growth_plans`
- `location_seo_suggestions`
- `location_seo_suggestion_events`
- `location_seo_provider_tasks`

Services:

- `LocationSeoSnapshotService`
- `LocationSeoEventOpportunityService`
- `LocationSeoSuggestionService`
- `LocationSeoEvents\LocalEventDiscoveryProviderInterface`
- `LocationSeoEvents\DataForSeoLocalEventDiscoveryProvider`
- `LocationSeoEvents\SeasonalOpportunityCalendarService`
- `LocationSeoSuggestions\LocationSeoAiGeneratorInterface`
- `LocationSeoSuggestions\OpenAiLocationSeoGenerator`
- `LocationSeoSuggestions\RuleBasedLocationSeoGenerator`

Commands:

- `greplio:sync-location-seo-data`
- `greplio:discover-location-seo-events`
- `greplio:generate-location-seo-suggestions`
- `greplio:doctor-location-seo`
- `greplio:seed-location-growth-plans`

DataForSEO endpoints:

- `POST /v3/business_data/google/my_business_updates/task_post`
- `GET /v3/business_data/google/my_business_updates/task_get/{taskId}`
- `POST /v3/serp/google/organic/task_post`
- `GET /v3/serp/google/organic/task_get/regular/{taskId}`

OpenAI behavior:

- Uses OpenAI Responses API through `POST {GREPLIO_OPENAI_BASE_URL}/responses`.
- Uses `text.format` JSON schema structured output with strict schema.
- Requests 3 to 5 Location SEO suggestions.
- Caps input size before sending.
- Supports extraction from `output_text`, `output[].content[].text`, `output[].content[].text.value`, message content shapes, and chat completions-style fallbacks.
- Maps failures to safe reasons such as `openai_timeout`, `openai_invalid_json`, `openai_empty_response`, `openai_refusal`, and incomplete response reasons.
- Stores safe diagnostics only, not prompts or raw OpenAI bodies.
- Falls back to rule-based generation.

Suggestion package fields:

- campaign/post title
- ready-to-copy Google Business Profile post text
- short version
- optional article/blog text
- photo brief and alt text
- CTA
- local keywords
- hashtags
- posting date/time
- SEO score
- SEO notes
- compliance warnings
- reason and evidence

Filament:

- `Location SEO Suggestions`
- `Location SEO Opportunities`
- `Location Growth Plans`

Behavior:

- Suggestions are read-only records with status actions: planned, completed, dismissed.
- Regenerate, copy post text, copy short version, copy article/blog text, copy photo brief, copy article outline, export CSV, and delete/archive actions exist.
- Provider/source badge distinguishes OpenAI, rule-based fallback, and rule-based.
- Fallback reason can be shown.
- Opportunities page can generate suggestions from an event, dismiss, mark used, open source URL, and delete/archive.
- Growth plans can be created/edited and can seed blank plans for active locations.

Safety:

- Does not auto-post to Google.
- Does not upload photos.
- Does not call Google publishing/media APIs.
- UI disclaimer says Greplio provides draft marketing content only and does not post automatically.
- Growth plans warn users to add only real approved offers/events.

## 4. Provider Architecture

### Provider Interfaces

Review provider:

- `ReviewProviderInterface`
- Implementations: `FakeReviewProvider`, `DataForSeoReviewProvider`

Business Profile provider:

- `BusinessProfileProviderInterface`
- Implementation: `DataForSeoBusinessProfileProvider`

Business Profile updates/posts provider:

- `DataForSeoBusinessUpdatesProvider`

Location SEO local event provider:

- `LocalEventDiscoveryProviderInterface`
- Implementation: `DataForSeoLocalEventDiscoveryProvider`

AI generators:

- Review replies: `ReviewReplyGeneratorInterface`, OpenAI, and rule-based implementations.
- Location SEO: `LocationSeoAiGeneratorInterface`, OpenAI, and rule-based implementations.
- Review reportability: `ReviewReportabilityAnalyzerInterface`, deterministic analyzer, and OpenAI selection path.

### Credentials and Config

DataForSEO credentials are configured in `config/services.php`:

- `DATAFORSEO_LOGIN`
- `DATAFORSEO_PASSWORD`
- `DATAFORSEO_BASE_URL`
- `DATAFORSEO_PINGBACK_BASE_URL`
- `GREPLIO_DATAFORSEO_DEBUG`
- `GREPLIO_DATAFORSEO_LOG_CHANNEL`

OpenAI/AI credentials and models are configured in `config/services.php`:

- `GREPLIO_OPENAI_API_KEY`
- `OPENAI_API_KEY` fallback for some paths
- `GREPLIO_OPENAI_BASE_URL`
- `GREPLIO_OPENAI_REPLY_MODEL`
- `GREPLIO_AI_REPLY_*`
- `GREPLIO_LOCATION_SEO_*`
- `GREPLIO_REVIEW_REPORTABILITY_*`

No API keys should be stored on tenant/location records.

### Queued vs Synchronous Calls

Queued:

- DataForSEO review sync job.
- DataForSEO business profile sync job.
- Async task check commands run every five minutes.

Synchronous service/command paths:

- Manual command-triggered sync/generation can call services directly.
- Location SEO DataForSEO posts/event discovery can create provider pending tasks when DataForSEO is not ready.
- OpenAI generation is synchronous from commands/services and must be mocked in tests.

### Normalization and Raw Payloads

Provider data is normalized into Greplio models.

Raw provider payload handling:

- `ProviderRawPayloadService` sanitizes via `DataForSeoRawPayloadSanitizer`.
- Stores into `provider_raw_payloads` only if `GREPLIO_STORE_PROVIDER_RAW_PAYLOADS` is enabled.
- Uses payload hash, source type/id, external task/object IDs, received timestamp, and expiry timestamp.
- `GREPLIO_SHOW_RAW_PROVIDER_PAYLOADS` exists but normal UI should not expose raw payloads.

Known limitations:

- Official Google Business Profile integration is not implemented.
- No provider supports automatic reply publishing.
- No Google post/media publishing is implemented.
- DataForSEO async tasks need operational monitoring and retry tuning in production.

## 5. Database Model Map

| Table | Model | Tenant scoped? | Key relationships | Purpose | Status |
| --- | --- | --- | --- | --- | --- |
| `locations` | `Location` | yes | tenant, identities, reviews, profile snapshots, SEO data | Business locations | Complete foundation |
| `external_location_identities` | `ExternalLocationIdentity` | yes | tenant, location | Provider IDs such as Google/DataForSEO identity data | Complete foundation |
| `review_sync_runs` | `ReviewSyncRun` | yes | tenant, location, identity | Provider review sync tracking | Complete |
| `reviews` | `Review` | yes | tenant, location, identity, analyses, alerts, drafts | Normalized reviews | Complete |
| `review_risk_alerts` | `ReviewRiskAlert` | yes | tenant, location, review, analysis | Risk alerts from review intelligence | Complete |
| `review_reply_drafts` | `ReviewReplyDraft` | yes | tenant, location, review, users, events | AI/rule-based manual reply drafts | Complete manual workflow |
| `review_reply_draft_events` | `ReviewReplyDraftEvent` | yes | tenant, location, draft, review, user | Reply draft audit events | Complete |
| `ai_reply_settings` | `AiReplySetting` | yes | tenant, optional location | Tenant/location AI reply settings | Complete |
| `brand_voice_settings` | `BrandVoiceSetting` | yes | tenant | Brand voice defaults | Complete |
| `review_request_assets` | `ReviewRequestAsset` | yes | tenant, location | QR/review request assets | Foundation complete |
| `reputation_tasks` | `ReputationTask` | yes | tenant, location, assigned user | Staff/reputation operations tasks | Complete foundation |
| `industry_onboarding_settings` | `IndustryOnboardingSetting` | yes | tenant | Industry defaults | Complete foundation |
| `weekly_reports` | `WeeklyReport` | yes | tenant | HQ reports by period/scope | Complete foundation |
| `business_profile_snapshots` | `BusinessProfileSnapshot` | yes | tenant, location, identity | Public Business Profile snapshots | Complete |
| `business_profile_sync_runs` | `BusinessProfileSyncRun` | yes | tenant, location, identity, snapshot | Business profile sync tracking | Complete |
| `location_monitoring_settings` | `LocationMonitoringSetting` | yes | tenant, location | Daily monitoring frequency/settings | Complete foundation |
| `greplio_alerts` | `GreplioAlert` | yes | tenant, location, review/risk source via metadata | Product-level alerts | Complete foundation |
| `alert_notification_preferences` | `AlertNotificationPreference` | yes | tenant | Alert channel preferences | Complete foundation |
| `alert_notification_deliveries` | `AlertNotificationDelivery` | yes | tenant, alert | In-app/delivery tracking | Complete foundation |
| `provider_raw_payloads` | `ProviderRawPayload` | yes | tenant, optional location, source model | Sanitized provider raw payload retention | Complete |
| `review_analysis_sources` | `ReviewAnalysisSource` | yes | tenant, location, review | Analysis input/source hashes | Complete |
| `review_analysis_results` | `ReviewAnalysisResult` | yes | tenant, location, review, source | Normalized review intelligence | Complete |
| `review_reportability_analyses` | `ReviewReportabilityAnalysis` | yes | tenant, location, review, analysis, user | Google policy/reportability analysis | Complete foundation |
| `review_reportability_events` | `ReviewReportabilityEvent` | yes | tenant, location, review, user | Reportability audit events | Complete foundation |
| `location_seo_snapshots` | `LocationSeoSnapshot` | yes | tenant, location, profile snapshot | SEO profile/post cadence snapshot | Complete foundation |
| `location_business_posts` | `LocationBusinessPost` | yes | tenant, location | DataForSEO Business Profile posts/updates | Complete foundation |
| `location_seo_event_opportunities` | `LocationSeoEventOpportunity` | yes | tenant, location, suggestions | Seasonal/local event SEO opportunities | Complete foundation |
| `location_growth_plans` | `LocationGrowthPlan` | yes | tenant, location | User-entered planned services/products/offers/events | Complete foundation |
| `location_seo_suggestions` | `LocationSeoSuggestion` | yes | tenant, location, snapshot, opportunity, user | SEO post package suggestions | Complete foundation |
| `location_seo_suggestion_events` | `LocationSeoSuggestionEvent` | yes | tenant, location, suggestion, user | SEO suggestion audit/status events | Complete foundation |
| `location_seo_provider_tasks` | `LocationSeoProviderTask` | yes | tenant, location | Pending DataForSEO task IDs for SEO providers | Complete foundation |

Important database notes:

- Most Greplio tables include `tenant_id` and indexes on tenant/location/status or tenant/provider.
- Reviews are unique by tenant/location/provider/external review ID.
- External identities are unique by tenant/location/provider/provider location ID.
- Reply drafts are unique per tenant/review.
- Review analysis results are unique by review/version.
- Reportability analyses are unique by review/version.
- Location growth plans are unique by tenant/location.
- Location business posts are unique by tenant/location/provider post hash.
- Location SEO provider tasks are unique by provider/task ID.
- JSON columns are used for metadata, normalized provider summaries, topics, evidence, report checklists, growth plan arrays, SEO evidence, keywords, warnings, and raw payloads.
- Raw payloads are stored separately in `provider_raw_payloads` and should not be exposed in standard UI.

## 6. Filament / Dashboard Map

| Resource or page | Panel | Purpose | Tenant scoped? | Read/write behavior | Permission | Status |
| --- | --- | --- | --- | --- | --- | --- |
| `Overview` | dashboard | Reputation and SEO overview metrics | yes | read-only dashboard filters | `view reviews` | Implemented |
| `Locations` | dashboard | Manage locations | yes | create/edit/delete per policy | location permissions | Implemented |
| `AddLocationFromGoogle` | dashboard | Create location from Google-style lookup fields | yes | create | `create locations` | Implemented |
| External identities relation | dashboard | Manage provider IDs | yes | CRUD | `manage location identities` | Implemented |
| `Reviews` | dashboard | Browse normalized reviews | yes | mostly read, review operations actions | `view/manage reviews` | Implemented |
| `ReviewSyncRuns` | dashboard | Review sync tracking/actions | yes | sync actions | `manage review syncs` | Implemented |
| `BusinessProfileSnapshots` | dashboard | Public profile snapshots | yes | read/sync actions | `manage review syncs` | Implemented |
| `BusinessProfileSyncRuns` | dashboard | Profile sync run tracking | yes | sync actions | `manage review syncs` | Implemented |
| `ReviewRiskAlerts` | dashboard | Risk review alerts | yes | status/operations actions | `view reviews` | Implemented |
| `GreplioAlerts` | dashboard | Product alert center | yes | read/status actions | `view reviews` | Implemented |
| `AlertNotificationPreferences` | dashboard | Alert channel preferences | yes | edit | `manage review syncs` | Implemented foundation |
| `AlertNotificationDeliveries` | dashboard | Alert deliveries/inbox | yes | read/status actions | `view reviews` | Implemented foundation |
| `ReviewReplyDrafts` | dashboard | Draft, approve, copy, publish-prep review replies | yes | status/edit actions | `view/manage reviews` | Implemented |
| `AiReplySettings` | dashboard | Tenant/location AI reply settings | yes | create/edit | `manage reviews` | Implemented |
| `BrandVoiceSettings` | dashboard | Tenant brand voice | yes | create/edit | `manage reviews` | Implemented |
| `ReviewReportabilityAnalyses` | dashboard | Reportability analysis and manual reporting | yes | actions/copy/manual status | `view reviews` | Implemented |
| `ReviewRequestAssets` | dashboard | QR/review request assets | yes | CRUD | `view/manage reviews` | Foundation |
| `ReputationTasks` | dashboard | Staff tasks | yes | CRUD/status | `view/manage reviews` | Foundation |
| `IndustryOnboardingSettings` | dashboard | Industry defaults | yes | create/edit | `manage reviews` | Foundation |
| `WeeklyReports` | dashboard | HQ reports | yes | generate/view/export | `view/manage reviews` | Foundation |
| `LocationSeoSuggestions` | dashboard | SEO post package suggestions | yes | read, copy, status, regenerate, export/delete | `view locations` | Implemented foundation |
| `LocationSeoEventOpportunities` | dashboard | Seasonal/local event opportunities | yes | status, generate suggestion, open source | `view locations` | Implemented foundation |
| `LocationGrowthPlans` | dashboard | Planned services/products/offers/events | yes | create/edit | `view locations` | Implemented foundation |
| SaaSykit billing/order/subscription/team resources | dashboard/admin | SaaSykit core | yes/varies | existing SaaSykit behavior | existing permissions | Reused |

## 7. Permission and Role Map

Greplio permissions added to `TenancyPermissionConstants`:

- `tenancy: view locations`
- `tenancy: create locations`
- `tenancy: update locations`
- `tenancy: delete locations`
- `tenancy: manage location identities`
- `tenancy: view reviews`
- `tenancy: manage reviews`
- `tenancy: manage review syncs`

Seeder:

- `RolesAndPermissionsSeeder` creates the permissions.
- Tenant admin receives all permissions.
- Tenant user role currently has no Greplio permissions assigned by default.

Policy/resource usage:

- `LocationPolicy`: location view/create/update/delete permissions.
- `ExternalLocationIdentityPolicy`: manage location identities.
- `ReviewPolicy`: view reviews and manage reviews.
- `ReviewSyncRunPolicy`: manage review syncs.
- `ReviewRequestAssetPolicy`: view/manage reviews.
- `ReputationTaskPolicy`: view/manage reviews.
- Filament resources also perform direct `TenantPermissionService` checks for many resources.

Read-only or mostly read-only resources:

- Reviews
- Business Profile snapshots
- Business Profile sync runs
- Review sync runs
- Location SEO suggestions
- Location SEO opportunities, except status/actions
- Alert deliveries
- Overview

Editable resources:

- Locations
- External identities
- Brand voice settings
- AI reply settings
- Review reply drafts
- Reputation tasks
- Review request assets
- Industry onboarding settings
- Alert preferences
- Location growth plans

Missing or coarse-grained permissions:

- Location SEO currently uses `view locations`; consider dedicated `view/manage location seo` permissions.
- Growth plans currently use `view locations`; consider dedicated manage permission.
- Alerts and notification preferences use review/review sync permissions; consider dedicated alert permissions.
- Reportability uses review permissions; consider dedicated reportability permission if needed for support/user role separation.

## 8. Tests

Greplio-related feature tests found:

- `LocationFoundationTest`: location and identity foundation.
- `ReviewSyncFoundationTest`: review sync model/service foundation.
- `DataForSeoReviewProviderTest`: DataForSEO review provider behavior.
- `DataForSeoReviewSyncJobTest`: queued retry/task behavior.
- `DataForSeoReviewPingbackTest`: pingback behavior.
- `DataForSeoBusinessProfileSyncTest`: profile sync.
- `DataForSeoDiagnosticsTest`: diagnostics.
- `DataForSeoLiveSyncReadinessTest`: readiness checks.
- `GoogleBusinessProfileReadinessTest`: GBP readiness.
- `GoogleReviewPolicySourceTest`: policy source commands/services.
- `ReviewIntelligenceServiceTest`: review analysis.
- `ReviewRiskClassifierTest`: deterministic risk classification.
- `ReviewRiskAlertServiceTest`: risk alert creation.
- `GreplioAlertServiceTest`: alert service.
- `GreplioAlertResourceTest`: alert UI.
- `AlertNotificationPreferenceServiceTest`: alert preferences.
- `GreplioDailyMonitoringServiceTest`: daily monitoring.
- `DailySyncScheduleTest`: sync scheduler behavior.
- `ReviewReplyDraftServiceTest`: reply draft generation/service.
- `ReviewReplyDraftApprovalWorkflowTest`: approval states.
- `ReviewReplyPublishPreparationTest`: publish preparation.
- `ManualReviewReplyWorkflowTest`: manual reply copy/publish workflow.
- `AiReplySettingsTest`: tenant/location AI reply settings.
- `AiReplyDraftDiagnosticsTest`: AI diagnostics.
- `AiReplyDraftSmokeCommandTest`: AI reply command smoke.
- `AiReplyGeneratorBoundaryTest`: AI generation boundaries/grounding.
- `AiReviewReplyDraftsTest`: AI reply drafts.
- `BrandVoiceSettingsTest`: brand voice.
- `ReviewReportabilityServiceTest`: reportability service.
- `ReviewReportabilityResourceTest`: reportability UI.
- `ReviewRequestAssetFoundationTest`: review request assets.
- `ReputationTaskFoundationTest`: tasks.
- `IndustryOnboardingPacksTest`: onboarding packs.
- `WeeklyReportServiceTest`: weekly reports.
- `HqReportExportTest`: HQ report export.
- `LocationScorecardServiceTest`: scorecards.
- `OverviewPageTest`: overview cards/page.
- `ReviewOperationsDashboardWidgetTest`: review operations widget.
- `FilamentReviewUiFoundationTest`: Filament UI foundation.
- `TableBulkActionsTest`: table/bulk action coverage.
- `LocationSeoSnapshotServiceTest`: SEO snapshot service.
- `LocationSeoEventDiscoveryServiceTest`: event/seasonal discovery.
- `LocationSeoSuggestionServiceTest`: SEO suggestions.
- `LocationSeoExpertSuggestionServiceTest`: OpenAI/rule-based SEO generation.
- `LocationSeoSuggestionResourceTest`: SEO suggestion UI.
- `LocationSeoDailyScheduleTest`: SEO scheduler registration/order.
- `GreplioDemoSeederTest`: demo data.
- `GreplioHttpsDevSetupTest`: dev HTTPS helper.

Focused test commands:

```bash
php artisan test --compact tests/Feature/LocationFoundationTest.php
php artisan test --compact tests/Feature/ReviewSyncFoundationTest.php
php artisan test --compact tests/Feature/DataForSeoReviewProviderTest.php tests/Feature/DataForSeoBusinessProfileSyncTest.php
php artisan test --compact tests/Feature/ReviewReplyDraftServiceTest.php tests/Feature/ManualReviewReplyWorkflowTest.php
php artisan test --compact tests/Feature/ReviewReportabilityServiceTest.php tests/Feature/ReviewReportabilityResourceTest.php
php artisan test --compact tests/Feature/LocationSeoSuggestionServiceTest.php tests/Feature/LocationSeoExpertSuggestionServiceTest.php tests/Feature/LocationSeoEventDiscoveryServiceTest.php tests/Feature/LocationSeoSuggestionResourceTest.php tests/Feature/LocationSeoDailyScheduleTest.php
php artisan test --compact tests/Feature/OverviewPageTest.php tests/Feature/WeeklyReportServiceTest.php tests/Feature/HqReportExportTest.php
```

Full test command:

```bash
php artisan test --compact
```

Current known full-suite status:

- Not run for this documentation-only inspection.
- Because the working tree has extensive uncommitted/untracked code and migrations, run focused tests before building on any module and run the full suite before merging.

## 9. Configuration and Environment Variables

Greplio/DataForSEO keys found in `config/services.php`:

- `DATAFORSEO_LOGIN`
- `DATAFORSEO_PASSWORD`
- `DATAFORSEO_BASE_URL`
- `DATAFORSEO_PINGBACK_BASE_URL`
- `GREPLIO_DATAFORSEO_DEBUG`
- `GREPLIO_DATAFORSEO_LOG_CHANNEL`

Greplio raw payload keys:

- `GREPLIO_STORE_PROVIDER_RAW_PAYLOADS`
- `GREPLIO_PROVIDER_RAW_PAYLOAD_RETENTION_DAYS`
- `GREPLIO_SHOW_RAW_PROVIDER_PAYLOADS`

Greplio sync keys:

- `GREPLIO_DAILY_REVIEW_SYNC_ENABLED`
- `GREPLIO_DAILY_BUSINESS_PROFILE_SYNC_ENABLED`
- `GREPLIO_DAILY_SYNC_TIME`

AI reply keys:

- `GREPLIO_AI_REPLY_PROVIDER`
- `GREPLIO_AI_REPLY_MODEL`
- `GREPLIO_REPLY_DRAFT_PROVIDER`
- `GREPLIO_OPENAI_API_KEY`
- `OPENAI_API_KEY`
- `GREPLIO_OPENAI_BASE_URL`
- `GREPLIO_OPENAI_REPLY_MODEL`
- `GREPLIO_OPENAI_REASONING_EFFORT`
- `GREPLIO_OPENAI_REPLY_MAX_OUTPUT_TOKENS`
- `GREPLIO_AI_REPLY_DRAFTS_ENABLED`
- `GREPLIO_AI_REPLY_PROMPT_VERSION`
- `GREPLIO_AI_REPLY_MAX_LENGTH`

Review reportability keys:

- `GREPLIO_GOOGLE_REVIEW_POLICY_REFRESH_ENABLED`
- `GREPLIO_GOOGLE_REVIEW_POLICY_REFRESH_DAYS`
- `GREPLIO_REVIEW_REPORTABILITY_AI_ENABLED`
- `GREPLIO_REVIEW_REPORTABILITY_PROVIDER`
- `GREPLIO_REVIEW_REPORTABILITY_MODEL`
- `GREPLIO_REVIEW_REPORTABILITY_PROMPT_VERSION`

Location SEO keys:

- `GREPLIO_LOCATION_SEO_ENABLED`
- `GREPLIO_LOCATION_SEO_AI_ENABLED`
- `GREPLIO_LOCATION_SEO_PROVIDER`
- `GREPLIO_LOCATION_SEO_MODEL`
- `GREPLIO_LOCATION_SEO_OPENAI_TIMEOUT`
- `GREPLIO_LOCATION_SEO_OPENAI_CONNECT_TIMEOUT`
- `GREPLIO_LOCATION_SEO_OPENAI_RETRIES`
- `GREPLIO_LOCATION_SEO_OPENAI_MAX_OUTPUT_TOKENS`
- `GREPLIO_LOCATION_SEO_OPENAI_REASONING_EFFORT`
- `GREPLIO_LOCATION_SEO_PROMPT_VERSION`
- `GREPLIO_LOCATION_SEO_EXPERT_MODE_ENABLED`
- `GREPLIO_LOCATION_SEO_EXPERT_PROMPT_VERSION`
- `GREPLIO_LOCATION_SEO_DAILY_ENABLED`
- `GREPLIO_LOCATION_SEO_DAILY_TIME`
- `GREPLIO_LOCATION_SEO_POST_DEPTH`
- `GREPLIO_LOCATION_SEO_RAW_RETENTION_DAYS`
- `GREPLIO_LOCATION_SEO_EVENT_INTELLIGENCE_ENABLED`
- `GREPLIO_LOCATION_SEO_EVENT_LOOKAHEAD_DAYS`
- `GREPLIO_LOCATION_SEO_EVENT_SEARCH_PROVIDER`
- `GREPLIO_LOCATION_SEO_EVENT_SEARCH_DAILY_ENABLED`
- `GREPLIO_LOCATION_SEO_EVENT_SEARCH_MAX_RESULTS`
- `GREPLIO_LOCATION_SEO_SEASONAL_CALENDAR_ENABLED`
- `GREPLIO_LOCATION_SEO_LOCAL_EVENT_REFRESH_DAYS`
- `GREPLIO_LOCATION_SEO_EVENT_RAW_RETENTION_DAYS`

Other provider keys:

- `TWILIO_SID`
- `TWILIO_TOKEN`
- `TWILIO_FROM`

Security rule:

- Do not document, log, print, or commit real values for these keys.

## 10. What Is Not Implemented Yet

### DataForSEO production sync

- [x] Review task post/get provider.
- [x] Business Profile info task/live provider.
- [x] Business Profile updates/posts provider.
- [x] Async task check commands for reviews/profile.
- [x] Raw payload retention and sanitizer.
- [ ] Production runbook for retries, failed tasks, rate limits, alerting, and task backlog.
- [ ] Strong UI for DataForSEO task health and stale sync warnings.

### Queued review sync scheduling

- [x] Daily monitoring command schedule.
- [x] DataForSEO task check schedule every five minutes.
- [ ] Confirm tenant-level frequency settings fully drive scheduling.
- [ ] Add production observability around missed/stale syncs.

### Risky review detection

- [x] Risk classifier.
- [x] Risk alert service.
- [x] Review intelligence integration.
- [x] Greplio alert/service foundation.
- [ ] Tune industry-specific risk keyword packs.
- [ ] Add escalation policy/channel delivery beyond in-app records if required.

### AI reply draft generation

- [x] Rule-based generator.
- [x] OpenAI generator.
- [x] Settings resolver.
- [x] Diagnostics.
- [x] Grounding/safety checks.
- [ ] Production prompt QA and model fallback policy.
- [ ] Cost/rate-limit tracking.

### Brand voice enforcement

- [x] Tenant brand voice setting.
- [x] AI reply settings include phrases and tone.
- [x] Draft sanitization.
- [ ] Brand voice preview/test UI for users.

### Approval workflow

- [x] Reply draft statuses and audit events.
- [x] Approve/reject/needs changes/archive flows.
- [x] Manual publish preparation.
- [ ] Actual external reply publishing.
- [ ] Granular roles for approver vs drafter.

### QR review sign generation

- [x] Review request asset model/resource/service foundation.
- [ ] Production-grade PDF/sign rendering verified.
- [ ] Asset download/export polish.

### Review request templates

- [x] Asset model has copy/CTA/QR fields.
- [ ] Full email/SMS campaign templates and dispatch workflow.
- [ ] Opt-out/compliance workflow for outbound requests.

### Staff reminders/tasks

- [x] Reputation tasks.
- [x] Tasks created from risk/reply workflows.
- [ ] Reminder notifications/escalations.
- [ ] Team assignment UX beyond foundation.

### Google profile/local SEO tasks

- [x] Business Profile snapshots.
- [x] Location SEO suggestions.
- [x] Event/seasonal opportunities.
- [x] Growth plans.
- [ ] Official Google Business Profile integration.
- [ ] User-authorized profile update workflow.
- [ ] Google post publishing. This should remain manual unless explicitly designed and approved.
- [ ] Google media upload. This should remain manual unless explicitly designed and approved.

### Reports

- [x] Weekly/HQ report foundation.
- [x] Export views exist in working tree.
- [ ] Scheduled report delivery.
- [ ] Recipient management and email delivery.

### Scorecards

- [x] Location scorecard service.
- [x] Location table summary integration.
- [ ] Dedicated scorecard page/drilldown if desired.

### Industry onboarding packs

- [x] Settings/service foundation.
- [ ] More industry templates and onboarding wizard integration.

### Official Google Business Profile integration

- [ ] OAuth account linking.
- [ ] Account/location mapping from official API.
- [ ] Official review sync.
- [ ] Official Business Profile read sync.
- [ ] Reply publishing.
- [ ] Post publishing.
- [ ] Media upload.

### Dashboard metrics

- [x] Overview page foundation.
- [x] Review operations widget.
- [x] SEO cards in overview.
- [ ] Confirm all cards have performant queries on production data volume.
- [ ] Add cached aggregates if necessary.

## 11. Recommended Next Build Order

1. Stabilize the working tree into reviewable commits.
   - Goal: separate already-built Greplio modules into safe commits/PRs.
   - Likely affected: no code changes required, but review all dirty/untracked files.
   - Tests: run focused tests by module before each commit.
   - Why next: the current working tree is large and contains untracked migrations/code. Future implementation is risky until the baseline is committed or intentionally split.

2. Verify migrations and tests in a disposable database.
   - Goal: prove all untracked migrations apply cleanly and models/resources load.
   - Likely affected: database migrations, factories, feature tests.
   - Tests: `php artisan test --compact` after focused failures are fixed.
   - Why next: several core modules depend on untracked migrations.

3. Harden DataForSEO operational sync.
   - Goal: make pending/not-ready task handling production-observable.
   - Likely affected: `DataForSeoClient`, sync jobs, check commands, sync run resources, provider task tracking.
   - Tests: DataForSEO provider/job/sync tests.
   - Why next: most live data depends on DataForSEO until official Google integration exists.

4. Add granular permissions for SEO, alerts, reportability, and growth plans.
   - Goal: avoid overloading `view locations`, `view reviews`, and `manage reviews`.
   - Likely affected: `TenancyPermissionConstants`, seeder, policies/resources, tests.
   - Tests: policy and Filament access tests.
   - Why next: current permissions are coarse and could block role design.

5. Production QA for Location SEO OpenAI generation.
   - Goal: validate structured Responses API extraction, fallback reasons, provider upgrade behavior, and safe post packages.
   - Likely affected: `OpenAiLocationSeoGenerator`, `LocationSeoSuggestionService`, SEO commands/resources.
   - Tests: Location SEO service/expert/resource tests.
   - Why next: this is an active live issue area and user-facing growth value.

6. Finish review request campaign workflow.
   - Goal: move from QR/assets foundation to real email/SMS request campaigns with compliance controls.
   - Likely affected: review request assets, mail classes/views, Twilio config/services, notification preferences.
   - Tests: request template, opt-out, send/dry-run tests with mocked providers.
   - Why next: it completes reputation growth loops without requiring Google write APIs.

7. Add scheduled report delivery.
   - Goal: email weekly/HQ reports to configured recipients.
   - Likely affected: weekly reports, mail views, scheduler, notification preferences.
   - Tests: report generation/export/mail tests.
   - Why next: HQ reporting is present but should become operational.

8. Build official Google integration read-only first.
   - Goal: OAuth, account/location mapping, read-only sync diagnostics.
   - Likely affected: new provider classes, OAuth/Socialite if applicable, external identities, readiness resources.
   - Tests: mocked Google OAuth/API tests.
   - Why next: read-only official sync de-risks future publishing.

9. Add optional manual-to-official reply publishing only after approval workflow is stable.
   - Goal: publish approved replies through official Google API when explicitly triggered.
   - Likely affected: reply provider capability service, manual publish workflow, Google provider, audit events.
   - Tests: no auto-publish tests, explicit publish tests with mocked Google API.
   - Why next: keep current safety guarantee while preparing future automation.

10. Add dashboard performance/caching pass.
    - Goal: prevent N+1 and heavy aggregate queries on tenant dashboards.
    - Likely affected: Overview page, widgets, location table, scorecard service.
    - Tests: query-count/performance-oriented feature tests where practical.
    - Why next: multi-location tenants will make dashboard queries the first scaling pressure.

## 12. Current Git State

Current branch:

```text
greplio/project-status-docs
```

Latest commits:

```text
34e1217 Fix OpenAI structured output for location SEO
314f8a0 Fix location SEO AI generation and event fallback
6686188 Generate full location SEO post packages
86734a0 Handle mixed Greplio alert metadata safely
cc29582 Harden review reportability events migration
0b89fc6 Polish review reportability workflow
579ada0 Fix reply draft quick actions and copy workflow
b0a66e7 Improve manual review reply workflow UX
b425fb0 Add review reply publish preparation workflow
c147a6e Add tenant AI reply settings
0add3bf Make AI reply grounding category agnostic
f82ad6b Ground AI reply drafts in review context
```

Dirty tracked files before this documentation file was added:

```text
M app/Console/Commands/GreplioDoctorAiReplyCommand.php
M app/Console/Commands/GreplioDoctorAiReplySettingsCommand.php
M app/Console/Commands/GreplioTestAiReplyDraftCommand.php
M app/Filament/Dashboard/Resources/BusinessProfileSnapshots/Pages/ListBusinessProfileSnapshots.php
M app/Filament/Dashboard/Resources/BusinessProfileSnapshots/Tables/BusinessProfileSnapshotsTable.php
M app/Filament/Dashboard/Resources/BusinessProfileSyncRuns/BusinessProfileSyncRunResource.php
M app/Filament/Dashboard/Resources/LocationSeoSuggestions/LocationSeoSuggestionResource.php
M app/Filament/Dashboard/Resources/Locations/Tables/LocationsTable.php
M app/Filament/Dashboard/Resources/ReviewReplyDrafts/Pages/ListReviewReplyDrafts.php
M app/Filament/Dashboard/Resources/ReviewReplyDrafts/ReviewReplyDraftResource.php
M app/Filament/Dashboard/Resources/ReviewRiskAlerts/ReviewRiskAlertResource.php
M app/Filament/Dashboard/Resources/ReviewSyncRuns/ReviewSyncRunResource.php
M app/Filament/Dashboard/Resources/WeeklyReports/Pages/ViewWeeklyReport.php
M app/Filament/Dashboard/Resources/WeeklyReports/Schemas/WeeklyReportInfolist.php
M app/Filament/Dashboard/Resources/WeeklyReports/Tables/WeeklyReportsTable.php
M app/Models/BusinessProfileSnapshot.php
M app/Models/Location.php
M app/Models/Review.php
M app/Models/Tenant.php
M app/Providers/AppServiceProvider.php
M app/Services/Greplio/AiReplySettingsResolver.php
M app/Services/Greplio/ReviewProviders/DataForSeo/DataForSeoClient.php
M app/Services/Greplio/ReviewReplyDraftService.php
M app/Services/Greplio/ReviewReplyProviderCapabilityService.php
M app/Services/Greplio/ReviewReplyPublishPreparationService.php
M package-lock.json
M resources/views/filament/dashboard/location-seo-suggestions/details.blade.php
M resources/views/filament/dashboard/review-reply-drafts/quick-actions.blade.php
M routes/console.php
M tests/Feature/AiReplyDraftDiagnosticsTest.php
M tests/Feature/AiReplySettingsTest.php
M tests/Feature/DataForSeoReviewProviderTest.php
M tests/Feature/ManualReviewReplyWorkflowTest.php
M tests/Feature/ReviewReplyPublishPreparationTest.php
```

Untracked files before this documentation file was added:

```text
app/Console/Commands/GreplioDoctorGoogleBusinessProfileCommand.php
app/Console/Commands/GreplioDoctorGoogleReviewPoliciesCommand.php
app/Console/Commands/GreplioMarkReviewReplyManuallyPublishedCommand.php
app/Console/Commands/GreplioRefreshGoogleReviewPolicySourcesCommand.php
app/Console/Commands/GreplioSeedLocationGrowthPlansCommand.php
app/Console/Commands/GreplioSyncLocationSeoDataCommand.php
app/Constants/ReviewReportStatus.php
app/Constants/ReviewReportabilityCategory.php
app/Constants/ReviewReportabilityConfidence.php
app/Constants/ReviewReportabilityEventType.php
app/Constants/ReviewReportabilityStatus.php
app/Filament/Dashboard/Pages/Overview.php
app/Filament/Dashboard/Resources/LocationGrowthPlans/
app/Filament/Dashboard/Resources/LocationSeoEventOpportunities/
app/Filament/Dashboard/Resources/LocationSeoSuggestions/Pages/
app/Filament/Dashboard/Resources/ReviewReportabilityAnalyses/Pages/
app/Mail/Greplio/
app/Models/LocationBusinessPost.php
app/Models/LocationGrowthPlan.php
app/Models/LocationSeoEventOpportunity.php
app/Models/LocationSeoProviderTask.php
app/Models/LocationSeoSnapshot.php
app/Models/LocationSeoSuggestionEvent.php
app/Models/ReviewReportabilityAnalysis.php
app/Models/ReviewReportabilityEvent.php
app/Services/Greplio/BusinessProfileProviders/DataForSeoBusinessUpdatesProvider.php
app/Services/Greplio/GoogleBusinessProfileReadinessService.php
app/Services/Greplio/GoogleReviewPolicySourceService.php
app/Services/Greplio/LocationSeoEvents/
app/Services/Greplio/LocationSeoSnapshotService.php
app/Services/Greplio/LocationSeoSuggestions/LocationSeoAiGeneratorInterface.php
app/Services/Greplio/ReviewOriginalUrlService.php
app/Services/Greplio/ReviewReplies/OpenAiReviewReplyDiagnostics.php
app/Services/Greplio/ReviewReplyManualPublishService.php
app/Services/Greplio/ReviewReportability/DeterministicReviewReportabilityAnalyzer.php
app/Services/Greplio/ReviewReportability/ReviewReportabilityAnalyzerInterface.php
database/factories/LocationBusinessPostFactory.php
database/factories/LocationGrowthPlanFactory.php
database/factories/LocationSeoEventOpportunityFactory.php
database/factories/LocationSeoProviderTaskFactory.php
database/factories/LocationSeoSnapshotFactory.php
database/factories/LocationSeoSuggestionEventFactory.php
database/factories/ReviewReportabilityAnalysisFactory.php
database/factories/ReviewReportabilityEventFactory.php
database/migrations/2026_06_07_200903_create_review_reportability_analyses_table.php
database/migrations/2026_06_08_030000_create_location_seo_growth_suggestions_tables.php
database/migrations/2026_06_08_094014_create_location_seo_provider_tasks_table.php
resources/views/emails/greplio/
resources/views/filament/dashboard/pages/overview.blade.php
resources/views/filament/dashboard/review-reply-drafts/manual-reply-copy-field.blade.php
resources/views/filament/dashboard/review-reportability/details.blade.php
resources/views/greplio/hq-reports/
tests/Feature/DailySyncScheduleTest.php
tests/Feature/GoogleBusinessProfileReadinessTest.php
tests/Feature/GoogleReviewPolicySourceTest.php
tests/Feature/HqReportExportTest.php
tests/Feature/LocationSeoSnapshotServiceTest.php
tests/Feature/OverviewPageTest.php
tests/Feature/TableBulkActionsTest.php
```

After this task, `docs/greplio-current-state.md` is also an untracked documentation file unless it is staged/committed later.

Warnings:

- There are extensive uncommitted application changes.
- `package-lock.json` is modified and appears unrelated to this documentation task.
- Several migrations and models are untracked. Do not run production migrations until these are reviewed, tested, and committed intentionally.

## 13. Developer Handoff Summary

Safe to build next:

- Stabilize and commit the current Greplio working tree in small module-based slices.
- Run focused tests for the module being touched.
- Continue hardening DataForSEO async sync, Location SEO OpenAI generation, reportability, manual reply workflows, and dashboard reporting.

Do not touch casually:

- SaaSykit billing/subscription/auth core.
- Existing tenant membership and Spatie permission infrastructure.
- Existing migrations unless writing additive migrations for a specific feature.
- Raw provider payload exposure settings.
- Google publishing/media behavior.

Assumptions to preserve:

- Tenant isolation is mandatory on every Greplio model, query, job, command, and Filament resource.
- Provider integrations should remain provider-neutral where possible.
- DataForSEO is the initial public Google data provider.
- Official Google Business Profile integration should be added as a new provider path, not by hard-coding over current abstractions.
- Suggestions, drafts, and reportability guidance are manual workflows unless explicitly changed.

Security reminders:

- Never expose raw provider JSON in normal UI.
- Never expose API keys, prompts, tokens, cookies, sessions, CSRF values, or Authorization headers.
- Avoid exposing reviewer profile URLs/images.
- Avoid exposing Business Profile image URLs unless a safe existing UI pattern explicitly supports them.
- Do not invent events, discounts, offers, services, products, or claims in AI-generated marketing content.
- Keep all external API calls mocked in tests.

Recommended immediate next implementation slice:

Stabilize the current working tree and run focused tests around Location SEO, review reportability, and manual reply publishing. These modules have many untracked files and recent live fixes; proving their migrations, factories, resources, commands, and tests work together should come before adding another large feature.
