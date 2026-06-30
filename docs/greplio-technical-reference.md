# Greplio Technical Reference

Last updated: 2026-06-25.

Repository: `/root/project/greplio`

Branch at update: `greplio/fix-review-request-non-livewire-csv-upload`

Commit at update: `021d971`

## Documentation Maintenance Rule

This is the living technical reference for Greplio. Update this document in the same change set whenever implementation work changes:

- Domain models, migrations, relationships, casts, factories, or tenant scoping.
- Filament dashboard navigation, resources, tables, forms, infolists, actions, filters, empty states, or customer-facing wording.
- Services, jobs, commands, scheduler entries, provider integrations, diagnostics, or operational runbooks.
- Permissions, role behavior, location assignment behavior, policy behavior, or access assumptions.
- Safety guarantees around Google publishing, AI drafts, reportability guidance, raw payloads, provider secrets, or external URLs.
- Tests that define expected Greplio behavior.

Use this document as the high-level map, not as a replacement for tests or code comments.

## Product Boundary

Greplio is a tenant-scoped, Google-first reputation operations layer built on top of SaaSykit Tenancy.

Greplio helps tenants:

- Add and monitor multiple public business locations.
- Import Google review and Google profile data through provider integrations.
- Normalize external provider data into tenant-owned models.
- Triage risky reviews, unanswered reviews, reportable reviews, and staff tasks.
- Generate AI-assisted reply drafts while keeping publishing manual.
- Prepare manual Google policy report workflows for likely reportable reviews.
- Produce QR review assets, review request workflows, notifications, scorecards, reports, and location growth suggestions.
- Keep provider details and raw payloads away from normal customer UI.

Greplio does not currently auto-publish Google replies, Google posts, offers, events, services, or media. Drafts and suggestions are advisory until a human takes action outside Greplio or a future explicit publishing integration is added.

## Foundation And Ownership

Greplio reuses SaaSykit instead of replacing it:

- `Tenant` remains the ownership boundary.
- Filament Dashboard is the tenant-facing UI.
- Filament Admin remains the SaaSykit/admin operator UI.
- SaaSykit tenant membership and Spatie permission infrastructure remain the authorization foundation.
- Billing/subscription systems remain SaaSykit systems, with Greplio limits layered through product metadata such as monitored-location limits.
- Queues, scheduler, mail, notifications, tests, factories, and config follow Laravel conventions.

Every Greplio model, query, job, command, and Filament resource must preserve tenant isolation. Location-scoped data must also respect explicit location assignment rules where the resource is user-facing.

## Primary Domain Map

### Locations

Core files:

- `app/Models/Location.php`
- `app/Models/ExternalLocationIdentity.php`
- `app/Filament/Dashboard/Resources/Locations/LocationResource.php`
- `app/Filament/Dashboard/Resources/Locations/Tables/LocationsTable.php`
- `app/Filament/Dashboard/Resources/Locations/Pages/AddLocationFromGoogle.php`

Purpose:

- Store tenant-owned business locations.
- Store normalized address, phone, website, status, coordinates, Google identifiers, and Google Maps/profile metadata.
- Attach provider identities through `ExternalLocationIdentity`.
- Drive monitoring, reviews, profile snapshots, scorecards, SEO suggestions, tasks, QR assets, reports, and assignments.

Current UX behavior:

- The empty state makes `Add Location` the primary action and manual add a secondary action under `More actions`.
- Table columns focus on operational signals: status, location score, risk level, latest Google profile rating, unanswered reviews, open alerts, optional SEO/growth metrics, and updated time.
- Latest rating is sourced from the latest Google profile snapshot, not calculated from locally synced review rows.
- Missing profile data is displayed as waiting for Google data instead of showing a misleading zero.
- Row actions are grouped under an icon button.
- Manual refresh actions queue safe monitoring work only; nothing is posted publicly.
- Manual refreshes are permission-aware and rate-limited per tenant, location, action, and day.

### Reviews

Core files:

- `app/Models/Review.php`
- `app/Filament/Dashboard/Resources/Reviews/ReviewResource.php`
- `app/Filament/Dashboard/Resources/Reviews/Schemas/ReviewInfolist.php`
- `app/Services/Greplio/ReviewSyncService.php`
- `app/Services/Greplio/ReviewIntelligenceService.php`

Purpose:

- Store normalized external reviews by tenant, location, provider, and external review ID.
- Preserve review rating, text, reviewer metadata, owner answer state, source timestamps, analysis status, sentiment, risk flags, and safe source references.
- Feed risk alerts, reply drafts, reportability analyses, reports, scorecards, and dashboard attention lists.

Current UX behavior:

- Review Management includes Reviews as the main synced-review table.
- Table labels avoid provider/debug terminology in normal customer surfaces.
- `Open Original Review` appears only when `ReviewOriginalUrlService` can produce a safe URL.
- Reply draft navigation appears when drafts exist.
- Low-rating reviews without reportability analysis can be filtered.
- Bulk actions support analysis and reply draft generation while respecting tenant ownership.

### Review Sync And Google Profile Data Updates

Core files:

- `app/Models/ReviewSyncRun.php`
- `app/Models/BusinessProfileSyncRun.php`
- `app/Models/BusinessProfileSnapshot.php`
- `app/Filament/Dashboard/Resources/ReviewSyncRuns/ReviewSyncRunResource.php`
- `app/Filament/Dashboard/Resources/BusinessProfileSyncRuns/BusinessProfileSyncRunResource.php`
- `app/Filament/Dashboard/Pages/AdvancedMonitoring.php`
- `resources/views/filament/dashboard/pages/advanced-monitoring.blade.php`

Purpose:

- Track provider import/update runs and diagnostics.
- Store review import history and Google profile data update history.
- Preserve async task IDs, statuses, counts, timestamps, and safe error messages.

Current UX behavior:

- Sync-history resources are not normal top-level customer navigation.
- Authorized users access them through `Settings` > `Advanced Monitoring`.
- Advanced Monitoring links to Review Import History and Google Profile Data Updates.
- Access requires tenant context, authenticated user, and `PERMISSION_MANAGE_REVIEW_SYNCS`.

### DataForSEO Providers

Core areas:

- `app/Services/Greplio/ReviewProviders/DataForSeo/`
- `app/Services/Greplio/BusinessProfileProviders/`
- DataForSEO sync jobs and task polling commands.

Purpose:

- Provide the initial Google public data source.
- Fetch reviews and Google profile data through provider tasks.
- Normalize responses into Greplio review/profile models.
- Keep the rest of the application provider-neutral enough to add an official Google Business Profile provider later.

Safety expectations:

- Provider secrets must never be exposed in customer UI, diagnostics output, docs, screenshots, or logs.
- Raw provider payloads must stay sanitized and admin/debug-only where exposed.
- Pingbacks and polling must tolerate overlap by locking per task/run, skipping completed work, and avoiding duplicate automatic reply drafts.

### Review Reply Drafts

Core files:

- `app/Models/ReviewReplyDraft.php`
- `app/Filament/Dashboard/Resources/ReviewReplyDrafts/ReviewReplyDraftResource.php`
- `app/Filament/Dashboard/Resources/ReviewReplyDrafts/Schemas/ReviewReplyDraftInfolist.php`
- `app/Services/Greplio/ReviewReplyDraftService.php`
- `app/Services/Greplio/ReviewReplyPublishPreparationService.php`
- `app/Services/Greplio/ReviewReplyManualPublishService.php`

Purpose:

- Generate and manage human-reviewed public reply drafts.
- Track draft status, approval requirements, publish readiness, manual publish state, and supporting copy workflows.
- Support bulk review operations while preserving the no-auto-publish safety rule.

Current UX behavior:

- Draft list shows location, rating, review text, draft text, source, draft status, publish status, and timestamps.
- Actions are grouped and customer-safe.
- Bulk actions can mark drafts ready to publish, mark manually published, request changes, and delete where authorized.
- Marking manually published only changes local state after a human confirms the reply was pasted manually in Google.
- Drafts are never posted to Google automatically.

### Review Risk Alerts

Core files:

- `app/Models/ReviewRiskAlert.php`
- `app/Filament/Dashboard/Resources/ReviewRiskAlerts/ReviewRiskAlertResource.php`
- `app/Filament/Dashboard/Resources/ReviewRiskAlerts/Schemas/ReviewRiskAlertInfolist.php`

Purpose:

- Surface reviews or review-derived issues that may need urgent action.
- Categorize low ratings, risky keywords, unanswered negative reviews, compliance concerns, and brand risk.

Current UX behavior:

- Risk alerts live under Review Management.
- Table shows location, review/context, category, severity, matched keyword, status, and creation date.
- Actions support view, resolve, reopen, open original review, view reply drafts, and delete where authorized.
- Bulk actions support resolve, reopen, and delete.

### Reportable Reviews

Core files:

- `app/Models/ReviewReportabilityAnalysis.php`
- `app/Models/ReviewReportabilityEvent.php`
- `app/Constants/ReviewReportabilityCategory.php`
- `app/Constants/ReviewReportabilityConfidence.php`
- `app/Constants/ReviewReportabilityStatus.php`
- `app/Constants/ReviewReportabilityEventType.php`
- `app/Constants/ReviewReportStatus.php`
- `app/Filament/Dashboard/Resources/ReviewReportabilityAnalyses/ReviewReportabilityAnalysisResource.php`
- `resources/views/filament/dashboard/review-reportability/details.blade.php`
- `app/Services/Greplio/ReviewReportabilityService.php`
- `app/Services/Greplio/ReviewReportability/DeterministicReviewReportabilityAnalyzer.php`

Purpose:

- Analyze low-rating reviews for possible Google policy reportability.
- Provide manual reporting support without implying guaranteed removal.
- Track suggested category, confidence, evidence, suggested report note, suggested public response, manual report status, and events.

Current UX behavior:

- Navigation label is `Reportable Reviews` under Review Management.
- Table is limited to reviews rated 1-3 stars.
- Table shows location, rating, review preview, workflow status, policy reason, confidence, Google reason, manual status, analyzed date, and original-link availability.
- Navigation badge counts reportability items that still need action.
- Details open in a modal with summary, recommendation, evidence, manual steps, and footer actions.
- Actions support re-analysis, safe original review link, copy suggested report note, copy suggested public response, mark reported, mark resolved, update manual status, delete, CSV export, and bulk analysis/status workflows.
- Negative feedback alone is not treated as reportable.
- Customer wording should make clear this is Google policy review guidance, not a removal guarantee.

### Reputation Tasks

Core files:

- `app/Models/ReputationTask.php`
- `app/Filament/Dashboard/Resources/ReputationTasks/`
- task-generation services tied to bootstrap, alerts, reports, and operational workflows.

Purpose:

- Convert review, alert, report, SEO, or onboarding findings into assignable operational work.
- Support location-scoped assignment, completion, reopen/escalation flows, and tenant-visible action items.

### Review Requests And QR Assets

Core areas:

- Review request templates, campaigns, recipients, deliveries, and related resources.
- QR review assets and public storage behavior.

Purpose:

- Help tenants ask customers for reviews using safe assets and optional campaigns.
- Keep compliance, opt-out, and provider-send safety separate from review monitoring.

Status notes:

- QR assets and request workflow foundations exist.
- Campaign sends must remain sandbox/fake-recipient only during QA unless explicitly configured with safe provider credentials.
- Review-request support resources are intentionally hidden from primary navigation and reached through campaign/settings flows.

### Location SEO And Growth Suggestions

Core areas:

- `LocationSeoSnapshot`
- `LocationSeoSuggestion`
- `LocationBusinessPost`
- `LocationGrowthPlan`
- `LocationSeoEventOpportunity`
- Location SEO provider task models/services/resources.

Purpose:

- Use imported profile data, local events, and generated suggestions to provide advisory growth recommendations.
- Prepare post packages and growth plans without publishing them to Google.

Safety notes:

- SEO suggestions are advisory.
- Generated events, offers, services, product claims, and compliance-sensitive content must not be invented.
- Greplio does not publish Google posts automatically.

### Reports, Scorecards, Notifications, And Dashboard

Core areas:

- Overview page and dashboard widgets.
- `LocationScorecardService`
- Weekly/HQ report models, resources, mail views, and exports.
- Notification preferences and delivery audit records.

Purpose:

- Give tenant owners and assigned users a concise operating view of reputation health.
- Show what needs attention, recent activity, Google rating/profile data, review metrics, open alerts, draft approvals, tasks, and monitoring status.
- Deliver reports and notifications through configured/safe channels.

Important behavior:

- Google rating and total review counts use latest Google profile data.
- Missing profile data must show waiting/empty-state wording, not zero values.
- Scorecards should be location-access aware.
- Notification and delivery surfaces must show sanitized status, not secrets.

## Dashboard Navigation Map

Current tenant dashboard concepts:

- `Start Here` > `Setup Greplio`.
- Main Dashboard with getting-started card, attention list, recent activity, and KPIs.
- `Review Management`: Reviews, Reply Drafts, Risk Alerts, Reportable Reviews.
- `Locations`: Locations, profile data, SEO/growth surfaces, scorecards, assignments, and related location operations.
- `Documentation`: How Greplio Works.
- `Settings`: Advanced Monitoring and other tenant settings where authorized.
- `Billing`: Orders, Subscriptions, Payments under Settings/Billing area per existing SaaSykit structure.

Navigation rules:

- Normal customer UI should avoid `DataForSEO`, `provider task`, `sync run`, raw `Place ID`, raw payload, and debug wording.
- Internal monitoring/history may use more technical labels when hidden behind authorized advanced settings.
- Primary customer actions should be obvious and singular where possible.
- Destructive actions require confirmation and danger styling.

## Authorization Model

Greplio uses tenant permissions defined through `TenancyPermissionConstants`, policies, and `TenantPermissionService`.

Important permissions include:

- View/create/update/delete locations.
- Manage location identities.
- View/manage reviews.
- Manage review syncs.
- Manage review drafts, tasks, reports, alerts, request campaigns, and settings where applicable.

Role expectations:

- Tenant `admin` maps to Greplio Owner / HQ Admin behavior.
- Regional/location managers should see assigned locations unless granted broader access.
- Staff users should see and work allowed operational records.
- Read-only/compliance users should inspect allowed records without mutation actions.
- Unassigned tenant users should not see location-scoped records unless they have view-all permissions or explicit assignments.

## Background Processing

Greplio relies on queues and scheduler entries for:

- DataForSEO review sync jobs.
- DataForSEO profile sync jobs.
- Task polling/check commands.
- Location bootstrap jobs.
- SEO snapshot/suggestion jobs.
- Review request campaign jobs.
- Overdue task reminders.
- Weekly reports.
- Mail and notifications.

Operational expectations:

- Horizon or queue workers must process the relevant queues, including default, DataForSEO, and SEO queues where configured.
- The Laravel scheduler must run every minute in deployed environments.
- `php artisan horizon:terminate` should be run after deploy where Horizon is managed by a process supervisor.
- Use existing diagnostics commands and readiness docs before enabling live provider workflows.

## Commands And Diagnostics

Common Greplio operational commands documented elsewhere include:

- `php artisan greplio:staging-smoke-test`
- `php artisan greplio:staging-smoke-test --tenant=<id-or-uuid-or-domain> --json`
- `php artisan greplio:seed-demo-data`
- `php artisan greplio:billing-readiness`
- `php artisan greplio:tenant-access-audit`
- `php artisan greplio:repair-tenant-owner-access`
- `php artisan greplio:location-monitoring-audit`
- `php artisan greplio:mail-diagnostics`

When adding a command, document:

- Command name and purpose.
- Whether it is read-only, mutating, or destructive.
- Required options.
- Whether it is tenant-scoped.
- Whether it is safe for staging, production, or diagnostics only.
- Expected output and sanitized error behavior.

## Security And Safety Rules

Preserve these rules unless product requirements explicitly change and tests are updated:

- Never expose provider secrets.
- Never expose raw provider JSON in normal customer UI.
- Never expose API keys, prompts, tokens, cookies, sessions, CSRF values, or authorization headers.
- Avoid exposing reviewer profile URLs/images unless an existing safe UI pattern supports them.
- Use `ReviewOriginalUrlService` for original review URLs.
- Do not auto-publish Google replies, posts, offers, events, media, products, or services.
- AI replies are drafts.
- SEO suggestions are advisory.
- Reportability analysis is guidance for manual review, not a guarantee of removal.
- External provider calls must be mocked/faked in tests.
- Error messages shown to customers must be sanitized.

## Current 2026-06-25 Implementation Update

Recent committed work reflected in this reference:

- `35e6604` and `22071be` moved review/profile sync history behind Advanced Monitoring and fixed navigation access.
- `4aafdbb` simplified the Locations table around operational monitoring signals and grouped safe row actions.
- `60aba07` refined Review Management UX across reviews, reply drafts, risk alerts, and reportability surfaces.
- `021d971` refined Reportable Reviews with customer-safe labels, details modal workflows, manual reporting status, copy actions, CSV export, and focused tests.

Tests touched by the latest UX work include:

- `tests/Feature/GreplioNavigationSmokeTest.php`
- `tests/Feature/GreplioTenantOwnerDashboardAccessTest.php`
- `tests/Feature/GreplioLocationResourceTest.php`
- `tests/Feature/DataForSeoLiveSyncReadinessTest.php`
- `tests/Feature/FilamentReviewUiFoundationTest.php`
- `tests/Feature/ManualReviewReplyWorkflowTest.php`
- `tests/Feature/ReviewReportabilityResourceTest.php`

## Verification Expectations

Every Greplio implementation change should have focused programmatic verification.

Recommended minimums:

- Run the affected PHPUnit feature tests.
- Run `vendor/bin/pint --dirty --format agent` after PHP edits.
- Run `git diff --check`.
- For Filament UI changes, add or update tests for access, labels, empty states, actions, filters, badges, and permission visibility where practical.
- Use browser/manual QA for table action menus, modals, responsive layout, and copy-to-clipboard behavior when tests cannot fully cover browser behavior.

## Update Checklist For Future Work

When a future change touches Greplio:

1. Update this file with the new model/service/resource/job/command/navigation behavior.
2. Update `docs/greplio-current-state.md` if product status, git-state assumptions, or build order changed.
3. Update `docs/greplio-pr-handoff.md` if QA, deploy, rollback, limitations, or branch status changed.
4. Update `docs/greplio-ui-conventions.md` when labels, actions, navigation, empty states, or customer-safe wording changed.
5. Add or update tests covering the change.
6. Record any commands run and any tests not run in the final handoff.
