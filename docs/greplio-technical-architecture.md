# Greplio Technical Architecture

Companion links:

- [Greplio Complete Project Documentation](./greplio-complete-project-documentation.md)
- [Greplio Feature Map](./greplio-feature-map.md)
- [Greplio Dashboard Metric Dictionary](./greplio-dashboard-metric-dictionary.md)
- [Greplio Plain-English User Guide](./greplio-plain-english-user-guide.md)

## 1. Runtime and packages

Current repository facts:

- Laravel Framework: `^13.0`, currently installed `13.12.0`.
- PHP requirement: `^8.4`, current environment PHP `8.5.4`.
- Filament: `^5.0`, currently installed `5.6.6`.
- Livewire: `^4.0`.
- Horizon: `^5.21`.
- Spatie Laravel Permission: `^6.0`.
- Sanctum: `^4.0`.
- Socialite: `^5.6`.

The application uses:

- MySQL.
- Redis for Horizon queues.
- File cache/session by default in configuration.
- Tailwind, Alpine.js, and Livewire for the UI.

## 2. Layers

### HTTP and routing

- `routes/web.php` contains public web routes, auth routes, dashboard redirects, QR scan route, review-request opt-out, Twilio webhook, and invitation route.
- `routes/api.php` contains provider webhooks and DataForSEO pingback routes.
- `routes/console.php` defines scheduled commands.
- `routes/channels.php` defines broadcast channel authorization.

### Controllers

Greplio-specific public controllers live under:

- `app/Http/Controllers/Greplio`

Important controllers:

- `ReviewRequestAssetScanController` records QR scans and redirects.
- `ReviewRequestCampaignLeadImportController` imports review request leads.
- `ReviewRequestOptOutController` handles opt-out.
- `ReviewRequestTwilioStopWebhookController` verifies and handles Twilio STOP.
- `AdvancedMonitoringJsonController` serves advanced monitoring JSON.
- DataForSEO pingback controllers handle provider callbacks.

### Filament panels

#### Admin panel

- Path: `/admin`.
- Provider: `app/Providers/Filament/AdminPanelProvider.php`.
- Access is restricted by `User::canAccessPanel` to admin users.
- Owns SaaSykit admin resources such as products, plans, subscriptions, orders, transactions, users, tenants, payment providers, email providers, blog, roadmap, and announcements.

#### Dashboard panel

- Path: `/dashboard`.
- Provider: `app/Providers/Filament/DashboardPanelProvider.php`.
- Tenant-aware through `Tenant` with UUID route key.
- Owns Greplio customer-facing resources for locations, reviews, reply drafts, risk alerts, reportability, review requests, QR assets, tasks, local SEO, reports, settings, invitations, teams, subscriptions, orders, and transactions.

### Services

Greplio-specific services live under `app/Services/Greplio`. General SaaSykit services live under `app/Services`.

### Models

Eloquent models live under `app/Models`. Greplio domain models use tenant and location foreign keys and tenant-scoped queries.

### Jobs and commands

- Jobs: `app/Jobs/Greplio`.
- Commands: `app/Console/Commands`.

### Events and listeners

- SaaSykit events under `app/Events`.
- Listeners under `app/Listeners`.
- Most Greplio operational side effects are explicit service calls rather than broad event-driven side effects.

## 3. Tenancy

Greplio uses SaaSykit-style tenancy:

- `Tenant` is the ownership boundary.
- `User` implements Filament `HasTenants`.
- `TenantUser` is the tenant membership pivot.
- Roles and permissions are assigned on the tenant pivot.
- The dashboard panel is tenant-aware.
- `TenantPermissionService` merges tenant roles, global roles, and optional team permissions.

Every Greplio query must include tenant scoping. Filament tenant context plus explicit `tenant_id` filters provide defense in depth.

## 4. Dashboard panel resources and pages

Major customer resources:

- Locations
- Reviews
- Review Reply Drafts
- Review Risk Alerts
- Review Reportability Analyses
- Review Request Assets
- Review Request Campaigns, Recipients, Templates, Sending Settings
- Reputation Tasks
- Staff Working Schedules
- Invitations
- Greplio Alerts
- Alert Notification Deliveries and Preferences
- Location SEO Suggestions, Event Opportunities, Event Posts, Event Post Ideas
- Location Growth Plans
- Weekly Reports
- Brand Voice Settings
- AI Reply Settings
- Industry Onboarding Settings
- Location Monitoring Settings
- Business Profile Snapshots and Sync Runs
- Google Live Checks
- Review Sync Runs

Major pages:

- Dashboard
- Overview
- Setup Greplio
- Advanced Monitoring
- Greplio Documentation
- Tenant Settings
- Users
- Local Event Post Ideas
- Two-Factor Auth pages

Widgets:

- `LocationPerformanceTableWidget`
- `GreplioGettingStartedWidget`
- `GreplioAttentionWidget`
- `ReviewOperationsOverviewWidget`
- `TodaysPrioritiesWidget`
- Referral widgets

## 5. Key models and tables

The data model map in [Greplio Complete Project Documentation](./greplio-complete-project-documentation.md) lists feature-to-table mapping.

Important Greplio tables include:

- `locations`
- `external_location_identities`
- `reviews`
- `review_sync_runs`
- `review_analysis_results`
- `review_risk_alerts`
- `review_reply_drafts`
- `review_reply_draft_events`
- `review_reportability_analyses`
- `review_reportability_events`
- `reputation_tasks`
- `greplio_alerts`
- `alert_notification_deliveries`
- `alert_notification_preferences`
- `invitations`
- `pending_invitation_location_assignments`
- `location_user_assignments`
- `location_team_assignments`
- `staff_working_schedules`
- `review_request_assets`
- `review_request_asset_scan_events`
- review request campaign, recipient, template, and sending-setting tables
- `location_seo_suggestions`
- `location_seo_event_opportunities`
- `location_seo_event_post_ideas`
- `location_seo_snapshots`
- `location_business_posts`
- `location_growth_plans`
- `business_profile_snapshots`
- `business_profile_sync_runs`
- `weekly_reports`
- `weekly_report_deliveries`

## 6. Core services

### Review and reputation

- `ReviewSyncService`
- `ReviewIntelligenceService`
- `ReviewReplyDraftService`
- `ReviewReplyQualityEvaluator`
- `ReviewReplyPublishPreparationService`
- `ReviewReplyManualPublishService`
- `ReviewRiskClassifier`
- `ReviewRiskAlertService`
- `ReviewRiskTriageService`
- `ReviewReportabilityService`

### Review requests and QR

- `ReviewRequestAssetService`
- `ReviewRequestReviewLinkResolver`
- `ReviewRequestCampaignService`
- `ReviewRequestComplianceValidator`
- `ReviewRequestSendingReadinessService`
- `ReviewRequestEmailSender`
- `ReviewRequestSmsSender`
- `ReviewRequestOptOutService`

### Locations and monitoring

- `LocationOnboardingService`
- `LocationBootstrapService`
- `LocationSetupReadinessService`
- `LocationInitialSetupSyncService`
- `LocationDeletionCleanupService`
- `BusinessProfileSyncService`
- `GreplioDailyMonitoringService`

### Alerts and notifications

- `GreplioAlertService`
- `AlertNotificationDispatcherService`
- `GreplioNotificationRoutingService`
- `GreplioNotificationDeliveryService`
- `AlertNotificationPreferenceService`

### Local SEO and growth

- `LocationSeoSuggestionService`
- `LocationSeoSnapshotService`
- `LocationSeoEventOpportunityService`
- `LocationSeoEventOpportunityQualityService`
- `LocationSeoEventOpportunityBusinessFitService`
- `LocationSeoEventOpportunityDraftService`
- `LocationSeoEventPostDraftService`
- `LocationSeoEventPostIdeaService`

### Reporting

- `LocationPerformanceTableService`
- `GreplioDashboardMetricsService`
- `LocationScorecardService`
- `ReputationReportService`
- `WeeklyReportService`
- `WeeklyReportDeliveryService`
- `HqReportLocationScopeService`
- `QrScanMetricsService`
- `ReviewRequestMetricsService`

## 7. Commands and jobs

### Background sync

- `greplio:monitor-daily`
- `greplio:check-dataforseo-review-tasks`
- `greplio:check-dataforseo-business-profile-tasks`
- `greplio:sync-location-seo-data`
- `greplio:discover-location-seo-events`
- `greplio:generate-location-seo-suggestions`
- `greplio:send-scheduled-review-request-campaigns`
- `greplio:send-overdue-task-reminders`
- `greplio:send-weekly-reports`

### Review workflow commands

- `greplio:draft-review-replies`
- `greplio:analyze-review-reportability`
- `greplio:process-review-risk-alerts`
- `greplio:prepare-review-reply-publish`
- `greplio:mark-review-reply-manually-published`
- `greplio:regenerate-review-replies`

### Health, audit, and export commands

- `greplio:monitoring-health`
- `greplio:advanced-monitoring-health`
- `greplio:advanced-monitoring-watchdog`
- `greplio:location-readiness`
- `greplio:location-monitoring-audit`
- `greplio:tenant-access-audit`
- `greplio:audit-review-reply-coverage`
- `greplio:audit-review-reply-quality`
- `greplio:export-review-replies`
- `greplio:export-reportable-reviews`
- `greplio:export-risk-alert-triage`
- `greplio:export-location-seo-suggestions-audit`
- `greplio:export-location-seo-event-opportunities-audit`

### Jobs

- `BootstrapLocationMonitoringJob`
- `DataForSeoReviewSyncJob`
- `DataForSeoBusinessProfileSyncJob`
- `DiscoverLocationSeoEventsJob`
- `GenerateLocationSeoSuggestionsJob`
- `SyncLocationSeoDataJob`
- `SendReviewRequestCampaignJob`

Jobs use queues and per-location locks where applicable to avoid duplicate work.

## 8. Event, listener, mail, and notification pipeline

### SaaSykit events

SaaSykit provides events for orders, subscriptions, tenants, teams, referrals, and users.

### Greplio notification pipeline

1. A business event creates or updates a `GreplioAlert`.
2. Preferences resolve the channel for a user or tenant.
3. `GreplioNotificationRoutingService` selects recipients by location assignments, team assignments, HQ rules, and receive flags.
4. `AlertNotificationDispatcherService` applies user/location/schedule guards.
5. Delivery records are created in `alert_notification_deliveries`.
6. In-app delivery is marked sent; email, SMS, Slack, and Teams use configured transports.

### Mail

Greplio mail classes:

- `GreplioNotificationMail`
- `HqReportMail`
- `ReviewRequestMail`
- `ReviewRequestTestMail`

SaaSykit mail classes handle account, order, subscription, referral, and invitation messages.

## 9. Dashboard metric pipeline

1. `LocationPerformanceTableWidget::tableData()` obtains the current tenant.
2. It gets accessible location IDs.
3. It calls `LocationPerformanceTableService::build($tenantId, $locationIds)`.
4. The service loads locations and period definitions from `now()`.
5. It builds current summary counts and period metric maps with tenant/location filters.
6. It builds a rollup card and one card per location.
7. The Blade view renders the all-locations matrix, summary table, and location detail matrices.

See the [metric dictionary](./greplio-dashboard-metric-dictionary.md) for formulas.

## 10. QR and review request pipeline

### QR scan

1. Customer scans a QR encoding `https://<app>/r/{publicKey}`.
2. `ReviewRequestAssetScanController` finds the asset by `public_key`.
3. It rejects missing, inactive, or non-scannable assets.
4. It calls `ReviewRequestAsset::recordScan()`.
5. `recordScan()` increments `scan_count`, updates `last_scanned_at`, and creates one `ReviewRequestAssetScanEvent`.
6. The controller redirects to the configured review link.

### Review request campaign

1. User creates a template, sending settings, recipient list, and campaign.
2. Compliance validation requires safe wording and a valid review link.
3. Sending readiness checks sender configuration, consent, and selected leads.
4. `SendReviewRequestCampaignJob` sends selected email/SMS recipients.
5. Recipient `sent_at` feeds the dashboard review invitations sent row.

## 11. Local SEO pipeline

1. Daily profile snapshot sync collects public Business Profile and post signals.
2. Event discovery collects local and seasonal event opportunities.
3. Quality and business-fit services classify opportunities.
4. Suggestion generation uses profile, review, growth-plan, and event inputs.
5. AI generation attempts are followed by rule-based fallback when needed.
6. Suggestions are sanitized, deduplicated, and stored as drafts.
7. Users review, copy, mark planned/completed, dismiss, or regenerate.

No step publishes to Google.

## 12. Invitation pipeline

1. User creates an invitation with role, optional team, and optional location access.
2. Pending location assignments are stored.
3. `UserInvitedToTenant` is dispatched.
4. `SendUserInvitationNotification` queues the invitation mail.
5. Invitee opens `/invitations/{uuid}`.
6. New users go to registration; existing users go to login.
7. Acceptance attaches the user, assigns role/team, converts location assignments, and marks accepted.

## 13. Testing strategy

- Feature tests cover real Filament pages, routes, service behavior, scoping, and notifications.
- Factories create tenant/location/review/task/notification data.
- External provider calls are faked.
- Real emails are not sent in tests.
- `FeatureTest` refuses non-test databases.
- Dashboard metric correctness is covered by `DashboardLocationPerformanceTableTest`.
- Focused tests are preferred over the full suite unless the change is broad.

## 14. Deployment, cache, and Horizon

### Scheduler

The scheduler runs:

- sitemap generation every odd hour;
- metrics beat daily;
- Greplio daily monitoring at configured time;
- local SEO chain daily;
- DataForSEO task polling every five minutes;
- scheduled review request campaigns every minute;
- overdue task reminders hourly;
- advanced monitoring watchdog hourly;
- weekly reports Monday at 08:00;
- SaaSykit subscription cleanup and quantity sync.

### Horizon

Horizon runs on Redis with queues:

- `default`
- `dataforseo`
- `seo`

Horizon dashboard access is restricted to admin users.

### Deployment

`deploy.php` uses Laravel Deployer. Typical build and restart steps include:

```bash
npm run build
php artisan migrate --force
php artisan optimize:clear
php artisan horizon:terminate
sudo systemctl restart greplio-horizon
sudo systemctl restart greplio-app
```

Run these only when needed.

## 15. Safety architecture

See [Greplio Complete Project Documentation](./greplio-complete-project-documentation.md#19-safety-and-external-api-policy).

The safety boundary is:

- read Google/profile/review data;
- prepare drafts, alerts, tasks, reports, and suggestions;
- never write to Google;
- never auto-post;
- require human action for replies, reports, posts, and external review requests.
