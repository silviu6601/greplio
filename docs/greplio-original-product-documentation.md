# Greplio Original Product — Complete Page, UX, and Technical Documentation

This is the single documentation file for the original Greplio product restored
from the pre-redesign baseline `51135bfc`.

Workspace example: Tom Toe workspace #1
Base tenant URL: https://dev.greplio.com/dashboard/tom-toe-workspace

This document intentionally documents the ORIGINAL product structure: full
feature breadth, original navigation, original workflows, and the technical
implementation behind each page.

---

# 1. Overview Group

## Dashboard

PAGE: Dashboard
ROUTE: filament.dashboard.pages.dashboard
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace

CUSTOMER PURPOSE:
Landing page for the workspace. It gives the operator a quick metric/widget view
and entry points into setup, attention, locations, reviews, referrals, and
social coverage.

UX SUMMARY:
- Page heading: Dashboard
- Widgets: getting started, attention, review operations, location performance,
  today's priorities, referrals, social coverage.
- Each widget is a card with links into the underlying resource.

CUSTOMER ACTIONS:
- Open Setup Greplio / locations when incomplete.
- Open attention items.
- Navigate to Locations, Reviews, Overview, Alerts, Referrals.

AUTOMATION:
- Metrics and widget data render automatically from live domain records.

HUMAN ACTION:
- Complete setup decisions and navigate to workflows.

TECHNICAL IMPLEMENTATION:
- Page: app/Filament/Dashboard/Pages/Dashboard.php
- Views: app/Filament/Dashboard/Pages/../views (Filament Dashboard widgets)
- Widgets: GreplioAttentionWidget, GreplioGettingStartedWidget,
  LocationPerformanceTableWidget, ReviewOperationsOverviewWidget,
  ReferralLinkWidget, ReferralStatsWidget, SocialCoverageWidget,
  TodaysPrioritiesWidget
- Models: Review, Location, BusinessProfileSnapshot, GreplioAlert

FLOW:
Dashboard → widget/attention → open related page → act.

---

## Locations

PAGE: Locations
ROUTE: filament.dashboard.resources.locations.index
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/locations

CUSTOMER PURPOSE:
Manage every monitored business location and its Google/DataForSEO/Bundle
operations.

UX SUMMARY:
- Location table with name/city/status, Google connection state, setup sync,
  scorecard, rating, unanswered reviews, open alerts, QR/request metrics,
  SEO metrics.
- Primary actions: Add Location, View, Connect Google.
- Secondary actions: Edit, SEO Suggestions, Growth Plan, Review Import History,
  Profile Data Updates, Sync Reviews Now, Refresh Google profile data,
  Refresh monitoring now.

CUSTOMER ACTIONS:
- Add location from Google or manually.
- View/edit location.
- Connect Google Business Profile.
- Sync reviews/profile manually.
- Open SEO/Growth workflows.

AUTOMATION:
- DataForSEO review/profile sync after bootstrap.
- Monitoring/watchdog behavior.

HUMAN ACTION:
- Add/connect/edit locations; approve refresh actions.

TECHNICAL IMPLEMENTATION:
- Resource: app/Filament/Dashboard/Resources/Locations/LocationResource.php
- Table: app/Filament/Dashboard/Resources/Locations/Tables/LocationsTable.php
- Services: LocationOnboardingService, LocationConnectionHealthService,
  DataForSeoLocationSyncDispatchService, BundleGoogleBusinessConnectionService
- Models: Location, ExternalLocationIdentity, SocialWorkspace,
  BusinessProfileSnapshot, ReviewSyncRun, LocationMonitoringSetting
- Jobs: DataForSeoReviewSyncJob, DataForSeoBusinessProfileSyncJob,
  BootstrapLocationMonitoringJob

FLOW:
Locations → add/connect → monitoring sync → review/profile data → alerts/growth.

---

## Reputation Overview (Overview)

PAGE: Reputation Overview
ROUTE: filament.dashboard.pages.overview
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/overview

CUSTOMER PURPOSE:
Full reputation overview across locations: ratings, review totals, risks,
tasks, profile data, and location comparison.

UX SUMMARY:
- Heading: Dashboard / Overview
- Location ranking and scorecards.
- Rating/review totals from official profile data.
- Risk/task/alert summaries.
- Setup state messaging when monitoring is incomplete.

CUSTOMER ACTIONS:
- Inspect per-location performance.
- Open locations/reviews/alerts/tasks.
- Change metric periods/scope where provided.

AUTOMATION:
- Metrics computed from Review, Location, BusinessProfileSnapshot,
  ReviewRiskAlert, ReputationTask.

HUMAN ACTION:
- Interpretation and navigation.

TECHNICAL IMPLEMENTATION:
- Page: app/Filament/Dashboard/Pages/Overview.php
- Services: Overview metrics/location ranking helpers
- Models: Location, BusinessProfileSnapshot, Review

FLOW:
Overview → location/review/risk/task → act.

---

## HQ Reports

PAGE: HQ Reports
ROUTE: filament.dashboard.resources.weekly-reports.index
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/weekly-reports

CUSTOMER PURPOSE:
Generate and view owner/HQ reports summarizing reputation activity.

UX SUMMARY:
- Weekly report list with status/delivery state.
- Generate HQ report action.
- View individual report details.

CUSTOMER ACTIONS:
- Generate HQ report.
- View report.

AUTOMATION:
- Scheduled report generation and delivery.

HUMAN ACTION:
- Manual generation/viewing when desired.

TECHNICAL IMPLEMENTATION:
- Resource: app/Filament/Dashboard/Resources/WeeklyReports/WeeklyReportResource.php
- Services: WeeklyReportService, ReputationReportService,
  WeeklyReportDeliveryService
- Models: WeeklyReport, WeeklyReportDelivery
- Command: SendWeeklyReportsCommand

FLOW:
Reports → generate → delivery → view.

---

## Alerts

PAGE: Alerts
ROUTE: filament.dashboard.resources.greplio-alerts.index
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/greplio-alerts

CUSTOMER PURPOSE:
See the Greplio alert feed for review/profile/risk/sync/task issues.

UX SUMMARY:
- Alert list with type/status/location.
- View alert details.
- Dismiss/acknowledge actions.

CUSTOMER ACTIONS:
- View alert.
- Dismiss/acknowledge.

AUTOMATION:
- Alerts created by GreplioAlertService from domain events.

HUMAN ACTION:
- Inspect and resolve the underlying issue.

TECHNICAL IMPLEMENTATION:
- Resource: app/Filament/Dashboard/Resources/GreplioAlerts/GreplioAlertResource.php
- Services: GreplioAlertService, AlertNotificationDispatcherService
- Models: GreplioAlert, AlertNotificationDelivery

FLOW:
Alert → view → open related review/location/task → resolve.

---

# 2. Review Management

## Reviews & A.I. Replies

PAGE: Reviews & A.I. Replies
ROUTE: filament.dashboard.resources.reviews.index
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/reviews

CUSTOMER PURPOSE:
Inspect imported Google reviews and work with AI-generated reply drafts.

UX SUMMARY:
- Reviews table: location, rating, review text, suggested reply, status, dates.
- Read-and-reply workflow.
- Bulk analyze/generate actions.

CUSTOMER ACTIONS:
- Open review detail.
- Edit/copy suggested reply.
- Open original Google review.
- Bulk analyze selected reviews.
- Bulk generate suggested replies.

AUTOMATION:
- DataForSEO review import/sync.
- Risk/analysis and reply draft generation.

HUMAN ACTION:
- Review/edit/approve/publish replies.

TECHNICAL IMPLEMENTATION:
- Resource: app/Filament/Dashboard/Resources/Reviews/ReviewResource.php
- Services: ReviewReplyDraftService, ReviewIntelligenceService
- Models: Review, ReviewReplyDraft, ReviewAnalysisResult

FLOW:
Reviews → read review → edit/copy reply → approve/publish → track owner response.

---

## Reportable Reviews

PAGE: Reportable Reviews
ROUTE: filament.dashboard.resources.review-reportability-analyses.index
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/review-reportability-analyses

CUSTOMER PURPOSE:
Review Google policy reportability guidance for problematic reviews.

UX SUMMARY:
- Analysis table with recommendation, category, confidence, report status.
- Report now / Inspect actions.
- Suggested report note and suggested public response.
- Export CSV.

CUSTOMER ACTIONS:
- Report now.
- Inspect before reporting.
- Mark not reportable / resolved.
- Copy report note.
- Export reportable reviews.

AUTOMATION:
- Reportability analysis by ReviewReportabilityService + Google policy gate.

HUMAN ACTION:
- Decide report/resolve.

TECHNICAL IMPLEMENTATION:
- Resource: ReviewReportabilityAnalysisResource.php
- Services: ReviewReportabilityService, Deterministic/OpenAI analyzers,
  GoogleReviewCategoryGate
- Models: ReviewReportabilityAnalysis, ReviewReportabilityEvent

FLOW:
Reportable Reviews → inspect guidance → report/resolve → record outcome.

---

## Risk Alerts

PAGE: Risk Alerts
ROUTE: filament.dashboard.resources.review-risk-alerts.index
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/review-risk-alerts

CUSTOMER PURPOSE:
Review risky/sensitive reviews and take triage action.

UX SUMMARY:
- Risk alert table: review, category, severity, status, recommended action.
- View triage details.
- Mark resolved / dismiss.
- Open original review and copy suggested reply.

CUSTOMER ACTIONS:
- View triage details.
- Mark resolved / dismiss.
- Open review.
- Copy suggested reply.

AUTOMATION:
- Deterministic + AI risk classification.
- Triage playbook generation.

HUMAN ACTION:
- Review/resolve/dismiss.

TECHNICAL IMPLEMENTATION:
- Resource: ReviewRiskAlertResource.php
- Services: ReviewRiskClassifier, ReviewRiskAlertService,
  ReviewRiskTriageService
- Models: ReviewRiskAlert, ReviewAnalysisResult

FLOW:
Risk Alerts → triage → resolve/dismiss → review follow-up.

---

# 3. Growth Assets

## QR Review Assets

PAGE: QR Review Assets
ROUTE: filament.dashboard.resources.review-request-assets.index
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/review-request-assets

CUSTOMER PURPOSE:
Create, print, and track QR review signs.

UX SUMMARY:
- Asset list with location, review link, status, scan count, last scan.
- Create/edit forms with design/text options.
- Printable/PDF output.

CUSTOMER ACTIONS:
- Create QR asset.
- Select location and auto-resolve Google review link.
- Print/PDF.
- Edit/archive.

AUTOMATION:
- Tracked QR scan recording and redirect.

HUMAN ACTION:
- Create/print/place signs.

TECHNICAL IMPLEMENTATION:
- Resource: ReviewRequestAssetResource.php
- Service: ReviewRequestReviewLinkResolver
- Models: ReviewRequestAsset, ReviewRequestAssetScanEvent
- Controller: ReviewRequestAssetScanController (/r/{publicKey})

FLOW:
QR Assets → create → print → customer scans → Greplio records → redirect to Google.

---

## Review Requests

PAGE: Review Requests
ROUTE: filament.dashboard.resources.review-request-campaigns.index
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/review-request-campaigns

CUSTOMER PURPOSE:
Ask customers for honest reviews via campaigns, Email, SMS, and CSV imports.

UX SUMMARY:
- Campaign list with channel, status, sent counts.
- Campaign builder: Campaign, Message, Leads, Review and Send.
- Readiness checklist.
- Import customers (CSV) route.

CUSTOMER ACTIONS:
- Create/edit campaign.
- Choose Email or SMS.
- Add/import recipients.
- Schedule/send.
- Track delivery.

AUTOMATION:
- Scheduled sends, delivery status, consent/opt-out handling.

HUMAN ACTION:
- Create campaign, import customers, choose message, schedule/send.

TECHNICAL IMPLEMENTATION:
- Resource: ReviewRequestCampaignResource.php
- Service: ReviewRequestCampaignService,
  ReviewRequestRecipientImportService, ReviewRequestSendingReadinessService,
  ReviewRequestEmailSender, ReviewRequestSmsSender
- Models: ReviewRequestCampaign, ReviewRequestCampaignRecipient,
  ReviewRequestRecipient, ReviewRequestTemplate,
  ReviewRequestSendingSetting
- Job: SendReviewRequestCampaignJob

FLOW:
Review Requests → campaign → recipients/CSV → Email/SMS → schedule/send →
delivery/opt-out tracking.

---

## Location SEO Event Posts

PAGE: Location SEO Event Posts
ROUTE: filament.dashboard.resources.location-seo-event-posts.index
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/location-seo-event-posts

CUSTOMER PURPOSE:
Manage prepared Google Business event posts.

UX SUMMARY:
- Event post list/drafts with prepared copy and status.
- Review/copy/complete actions.
- Event post summary widget.

CUSTOMER ACTIONS:
- Review post.
- Copy prepared content.
- Mark complete.

AUTOMATION:
- Event discovery and post draft preparation.

HUMAN ACTION:
- Review/copy/manual publish.

TECHNICAL IMPLEMENTATION:
- Resource: LocationSeoEventPostResource.php
- Service: LocationSeoEventPostDraftService,
  LocationSeoEventPostIdeaService
- Models: LocationSeoEventPost, LocationSeoEventPostIdea

FLOW:
Events → draft post → review/copy → manual publish.

---

## Location SEO Suggestions

PAGE: Location SEO Suggestions
ROUTE: filament.dashboard.resources.location-seo-suggestions.index
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/location-seo-suggestions

CUSTOMER PURPOSE:
Improve Google presence with prepared SEO/profile/post suggestions.

UX SUMMARY:
- Suggestion queue with posts, profile optimization, photos.
- Status and action queue.
- Review/copy/dismiss/complete actions.

CUSTOMER ACTIONS:
- Review post/suggestion.
- Copy prepared content.
- Mark complete/dismiss.

AUTOMATION:
- Suggestion generation (AI/rule-based) and queue curation.

HUMAN ACTION:
- Review/use/copy.

TECHNICAL IMPLEMENTATION:
- Resource: LocationSeoSuggestionResource.php
- Services: LocationSeoSuggestionService, LocationSeoSuggestionQueueService,
  LocationSeoSuggestionActionQueueService
- Models: LocationSeoSuggestion, LocationSeoSnapshot

FLOW:
Suggestions → queue → review → copy/complete.

---

## Location Growth Plans

PAGE: Location Growth Plans
ROUTE: filament.dashboard.resources.location-growth-plans.index
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/location-growth-plans

CUSTOMER PURPOSE:
Track per-location growth plans.

UX SUMMARY:
- Growth plan list with status/actions.
- Create/edit forms.

CUSTOMER ACTIONS:
- Create growth plan.
- Edit growth plan.

AUTOMATION:
- Plan records only.

HUMAN ACTION:
- Plan creation/updates.

TECHNICAL IMPLEMENTATION:
- Resource: LocationGrowthPlanResource.php
- Model: LocationGrowthPlan

FLOW:
Growth Plans → create/edit plan → track.

---

# 4. Operations

## Staff Tasks

PAGE: Staff Tasks
ROUTE: filament.dashboard.resources.reputation-tasks.index
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/reputation-tasks

CUSTOMER PURPOSE:
Assign and complete reputation follow-up work.

UX SUMMARY:
- Task table with assignee, due, status, notes.
- Create/edit/reopen actions.
- Assign to me, Mark Complete, Send reminder.

CUSTOMER ACTIONS:
- Assign task.
- Mark complete.
- Reopen.
- Send reminder.

AUTOMATION:
- Task creation from risk/review/profile analysis.
- Escalation/reminder handling.

HUMAN ACTION:
- Assign/complete.

TECHNICAL IMPLEMENTATION:
- Resource: ReputationTaskResource.php
- Services: ReputationTaskService, ReputationTaskEscalationService
- Model: ReputationTask

FLOW:
Task → assign → complete → escalation/notification.

---

## Staff Schedules

PAGE: Staff Schedules
ROUTE: filament.dashboard.resources.staff-working-schedules.index
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/staff-working-schedules

CUSTOMER PURPOSE:
Define when staff receive notifications.

UX SUMMARY:
- Staff schedule list.
- Create/edit schedule.

CUSTOMER ACTIONS:
- Add/edit schedule.

AUTOMATION:
- Notification routing respects schedules.

HUMAN ACTION:
- Configure schedule.

TECHNICAL IMPLEMENTATION:
- Resource: StaffWorkingScheduleResource.php
- Model: StaffWorkingSchedule
- Integration: GreplioNotificationRoutingService

FLOW:
Schedule → notification routing.

---

## Greplio Notifications

PAGE: Greplio Notifications
ROUTE: filament.dashboard.resources.alert-notification-deliveries.index
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/alert-notification-deliveries

CUSTOMER PURPOSE:
Inspect notification delivery history.

UX SUMMARY:
- Delivery list with channel/status/destination.
- View delivery details.

CUSTOMER ACTIONS:
- View delivery.

AUTOMATION:
- Delivery records created by the dispatcher.

HUMAN ACTION:
- Inspection only.

TECHNICAL IMPLEMENTATION:
- Resource: AlertNotificationDeliveryResource.php
- Model: AlertNotificationDelivery
- Services: AlertNotificationDispatcherService,
  GreplioNotificationDeliveryService

FLOW:
Alert → dispatcher → delivery record → inspect.

---

# 5. Team Management

## Users

PAGE: Users
ROUTE: filament.dashboard.pages.users
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/users

CUSTOMER PURPOSE:
Manage workspace users, roles, and status.

UX SUMMARY:
- User list with roles/status.
- Invite/manage users.

CUSTOMER ACTIONS:
- Add/invite user.
- Manage role/status.

AUTOMATION:
- Permission enforcement.

HUMAN ACTION:
- Role assignment.

TECHNICAL IMPLEMENTATION:
- Page: app/Filament/Dashboard/Pages/Users.php
- Service: TenantPermissionService
- Models: User, TenantUser

FLOW:
Users → invite/assign roles → access.

---

## Invitations

PAGE: Invitations
ROUTE: filament.dashboard.resources.invitations.index
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/invitations

CUSTOMER PURPOSE:
Invite team members into the workspace.

UX SUMMARY:
- Invitation list with status.
- Create/resend/edit invitations.

CUSTOMER ACTIONS:
- Create invitation.
- Resend.
- Edit.

AUTOMATION:
- Invite email.

HUMAN ACTION:
- Create/manage invitations.

TECHNICAL IMPLEMENTATION:
- Resource: InvitationResource.php
- Model: Invitation

FLOW:
Invitations → create → invite email → accept → user.

---

# 6. Settings

## Brand Voice

PAGE: Brand Voice
ROUTE: filament.dashboard.resources.brand-voice-settings.index
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/brand-voice-settings

CUSTOMER PURPOSE:
Control reply/content tone and wording.

UX SUMMARY:
- Brand voice settings form.
- Create/edit.

CUSTOMER ACTIONS:
- Create/edit brand voice.

AUTOMATION:
- Applied during AI reply/content generation.

HUMAN ACTION:
- Configure.

TECHNICAL IMPLEMENTATION:
- Resource: BrandVoiceSettingResource.php
- Model: BrandVoiceSetting

FLOW:
Brand Voice → configure → generation.

---

## Notification Preferences

PAGE: Notification Preferences
ROUTE: filament.dashboard.resources.alert-notification-preferences.index
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/alert-notification-preferences

CUSTOMER PURPOSE:
Control what Greplio notifies about and through which channel.

UX SUMMARY:
- Preference list with user/channel/type/enabled.
- Create/edit/reset preferences.

CUSTOMER ACTIONS:
- Create/edit preference.
- Reset to defaults.

AUTOMATION:
- Routing per preferences.

HUMAN ACTION:
- Configure.

TECHNICAL IMPLEMENTATION:
- Resource: AlertNotificationPreferenceResource.php
- Service: AlertNotificationPreferenceService,
  GreplioNotificationRoutingService
- Model: AlertNotificationPreference

FLOW:
Preferences → channel/type → routing.

---

## Advanced Monitoring

PAGE: Advanced Monitoring
ROUTE: filament.dashboard.pages.advanced-monitoring
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/advanced-monitoring

CUSTOMER PURPOSE:
Support/debug monitoring state.

UX SUMMARY:
- Provider/sync health details.
- Live checks, sync runs, policy cache, JSON details.

CUSTOMER ACTIONS:
- Inspect diagnostics.
- View JSON/export details.

AUTOMATION:
- Diagnostics collection.

HUMAN ACTION:
- Inspection only.

TECHNICAL IMPLEMENTATION:
- Page: AdvancedMonitoring.php
- Services: DataForSeoDiagnosticsLogger, provider clients
- Models: ProviderRawPayload, sync runs

FLOW:
Advanced Monitoring → diagnostics → support.

---

# 7. Billing

## Orders

PAGE: Orders
ROUTE: filament.dashboard.resources.orders.index
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/orders

CUSTOMER PURPOSE:
View billing orders.

UX SUMMARY:
- Order list.
- View order details.

CUSTOMER ACTIONS:
- View order.

AUTOMATION:
- Order records from SaaSykit.

HUMAN ACTION:
- Inspection.

TECHNICAL IMPLEMENTATION:
- Resource: OrderResource.php
- Model: Order

FLOW:
Billing → Orders → view.

---

## Subscriptions

PAGE: Subscriptions
ROUTE: filament.dashboard.resources.subscriptions.index
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/subscriptions

CUSTOMER PURPOSE:
Manage subscription and plan.

UX SUMMARY:
- Subscription list with plan/status.
- Change plan/cancel/add discount pages.

CUSTOMER ACTIONS:
- View subscription.
- Change plan.
- Cancel.
- Add discount.

AUTOMATION:
- SaaSykit billing/subscription state.

HUMAN ACTION:
- Plan decisions.

TECHNICAL IMPLEMENTATION:
- Resource: SubscriptionResource.php
- Service: SaaSykit subscription/order services
- Models: Subscription, Order, Transaction

FLOW:
Billing → Subscriptions → plan/cancel.

---

## Payments

PAGE: Payments
ROUTE: filament.dashboard.resources.transactions.index
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/transactions

CUSTOMER PURPOSE:
View payment transactions.

UX SUMMARY:
- Transaction list.
- View transaction.

CUSTOMER ACTIONS:
- View transactions.

AUTOMATION:
- Transaction records.

HUMAN ACTION:
- Inspection.

TECHNICAL IMPLEMENTATION:
- Resource: TransactionResource.php
- Model: Transaction

FLOW:
Billing → Payments → view.

---

# 8. Documentation

## Setup Greplio

PAGE: Setup Greplio
ROUTE: filament.dashboard.pages.setup-greplio
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/setup-greplio

CUSTOMER PURPOSE:
Guided first-time setup.

UX SUMMARY:
- Checklist with required/optional steps.
- Add Location, connect Google, configure defaults.

CUSTOMER ACTIONS:
- Add location.
- Connect Google.
- Configure defaults.

AUTOMATION:
- Checklist state.

HUMAN ACTION:
- Setup.

TECHNICAL IMPLEMENTATION:
- Page: SetupGreplio.php
- Service: GreplioOnboardingChecklistService

FLOW:
Setup → checklist → add location/connect → monitor.

---

## How Greplio Works

PAGE: How Greplio Works
ROUTE: filament.dashboard.pages.greplio-documentation
DEV URL: https://dev.greplio.com/dashboard/tom-toe-workspace/greplio-documentation

CUSTOMER PURPOSE:
Explain how Greplio works to the customer.

UX SUMMARY:
- Documentation page with product concepts and workflows.

CUSTOMER ACTIONS:
- Read documentation.

AUTOMATION:
- None.

HUMAN ACTION:
- Reading/learning.

TECHNICAL IMPLEMENTATION:
- Page: GreplioDocumentation.php

FLOW:
Documentation → read → use product.

---

# Cross-Cutting Technical Notes

- Tenancy: all dashboard pages are tenant-scoped under
  /dashboard/{tenant:uuid}.
- Authorization: SaaSykit tenancy, Spatie roles/permissions,
  LocationScopedDashboardResource, and location assignments.
- Provider stack: DataForSEO read/import, Bundle.social Google write,
  OpenAI/rule-based generation.
- Safety: no automatic Google posts; safe auto-reply is gated; consent,
  opt-out, and STOP handling preserved.
- Billing: Lemon Squeezy via SaaSykit.

This file is the single technical/UX/flow reference for the restored original
Greplio product.
