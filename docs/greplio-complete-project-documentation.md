# Greplio Complete Project Documentation

This is the master Greplio documentation. It is generated from the current repository and should be updated when behavior changes.

Related documents:

- [Greplio Feature Map](./greplio-feature-map.md)
- [Greplio Dashboard Metric Dictionary](./greplio-dashboard-metric-dictionary.md)
- [Greplio Technical Architecture](./greplio-technical-architecture.md)
- [Greplio Plain-English User Guide](./greplio-plain-english-user-guide.md)

## 1. Product overview

### What Greplio is

Greplio is a multi-location Google review and reputation SaaS. It helps a business owner or operations team manage public Google reviews and local growth across many business locations in one workspace.

Greplio does not create reviews. It does not automate Google replies or Google posts. It turns public Google profile and review data into clear operational work: what needs attention, which reviews need a reply, which reviews may violate policy, which staff member should act, and what local content could help a location grow.

### Target users

- Multi-location business owners and operators.
- Workspace admins who manage access, billing, teams, and locations.
- Regional managers and location managers who work across several locations.
- Location-level staff who need a focused view of their assigned locations.
- Read-only executives who need portfolio-level visibility.
- Compliance reviewers who focus on review responses and policy risk.

### Core promise

One tenant workspace contains all monitored locations. The dashboard and review tools show the latest Google profile data and recent synced reviews, while Greplio prepares human-reviewed replies, risk alerts, reportability notes, staff tasks, notifications, QR review assets, review requests, and local SEO suggestions.

### What Greplio does not do

- It does not create fake reviews.
- It does not offer incentives for reviews.
- It does not gate review requests so only happy customers receive them.
- It does not auto-post AI replies to Google.
- It does not automatically report reviews to Google.
- It does not automatically publish Google posts or update Google Business Profile data.
- It does not replace human review and judgment for sensitive customer communication.

### No Google write/publish policy

Greplio's Google-facing behavior is read and preparation only unless a feature explicitly records a manual human action. The code and tests consistently enforce:

- AI replies are drafts only.
- A human must review and publish.
- Google write, publish, update, insert, patch, or My Business write APIs are not used by normal Greplio workflows.
- Provider data such as DataForSEO is used for read/sync work and must not appear as debug wording in normal customer UI.

### No auto-posting policy

Google replies, Google posts, local event posts, SEO suggestions, and profile changes are not auto-posted. The user copies or manually publishes content and then marks the Greplio record as completed or manually published when appropriate.

## 2. User roles and access model

### Plain English explanation

A workspace belongs to a tenant. A user belongs to the workspace through a tenant membership. That membership has a workspace role, which controls what the user can do across the workspace. A user can also have one or more location assignments, which controls which locations the user can see and which notification flags apply to that assignment.

The invitation form deliberately separates the two concepts:

- `Workspace role` controls general workspace permissions.
- `Location access level` controls the assignment role for selected locations only.

### Tenant workspace roles

Defined in `App\Constants\TenancyPermissionConstants`:

- `admin` - tenant creator and full-access owner role.
- `user` - minimal member role with no default Greplio permissions.
- `regional manager` - views locations and reviews, manages reviews, and manages/sends review requests.
- `location manager` - regional manager permissions plus update locations.
- `staff user` - views locations/reviews and can view/send review requests.
- `read-only executive` - portfolio visibility, including all locations, subscriptions, orders, and transactions.
- `compliance reviewer` - manages reviews but cannot send review requests.

### Location access model

`App\Services\Greplio\Access\LocationAccessService` decides which locations a user can see:

1. Verify the user belongs to the tenant.
2. If the user has the `admin` role or `view all locations` permission, return all tenant locations.
3. Otherwise, return direct `LocationUserAssignment` location IDs.
4. When teams are enabled, merge location IDs inherited through `LocationTeamAssignment`.

Location assignment roles are separate from workspace roles and include `regional_manager`, `location_manager`, `staff`, `compliance_reviewer`, and `read_only`.

### Staff schedules

Staff schedules are per tenant and user. A schedule can be disabled or configured with weekly day/time windows. Schedule enforcement is applied to location-scoped notifications for non-admin users. See [Staff tasks and operations](#8-staff-tasks-and-operations) and [Notifications](#9-notifications).

### Invitation flow

An admin or permitted workspace member creates an invitation. The invitation can include:

- one or more emails;
- a workspace role;
- an optional team;
- optional location access;
- alert, task, report, and primary-contact flags.

The invitee receives an email link with an invitation UUID. New users are sent to registration; existing users are sent to login. After acceptance, the user is attached to the tenant, receives the invited role/team, and pending location assignments are converted into real location assignments.

### What each role can see and do

| Role or access type | Typical visibility | Typical actions |
|---|---|---|
| Tenant admin/owner | All locations | Full workspace management, invitations, billing, roles, monitoring settings |
| Regional manager | All locations allowed by role | Review and review-request workflows |
| Location manager | All locations allowed by role | Location updates plus review workflows |
| Staff user | Assigned locations only unless granted all-location access | View assigned locations/reviews and review requests |
| Read-only executive | All locations | Read-only portfolio, subscriptions, orders, transactions |
| Compliance reviewer | Review access | Review/reply/reportability work without sending review requests |

### Technical implementation

Models:

- `Tenant`
- `User`
- `TenantUser`
- `Team`
- `TeamTenantUser`
- `Invitation`
- `PendingInvitationLocationAssignment`
- `LocationUserAssignment`
- `LocationTeamAssignment`
- `StaffWorkingSchedule`

Services:

- `TenantPermissionService`
- `TenantService`
- `LocationAccessService`
- `PendingInvitationLocationAssignmentService`

Filament:

- `app/Filament/Dashboard/Resources/Invitations`
- `app/Filament/Dashboard/Pages/Users`
- `app/Filament/Dashboard/Resources/StaffWorkingSchedules`
- `app/Filament/Dashboard/Resources/Teams`
- `app/Filament/Dashboard/Resources/Locations`

### Tests proving behavior

- `tests/Feature/InvitationRedirectTest.php`
- `tests/Feature/InvitationLocationAssignmentTest.php`
- `tests/Feature/LocationAccessServiceTest.php`
- `tests/Feature/LocationAssignmentTest.php`
- `tests/Feature/LocationScopedDashboardTest.php`
- `tests/Feature/LocationScopedPolicyTest.php`
- `tests/Feature/UsersLocationAccessTest.php`
- `tests/Feature/StaffWorkingScheduleTest.php`

## 3. Location management

### Plain English explanation

Locations are the physical businesses Greplio monitors. Each location belongs to one tenant and can be connected to one or more external provider identities, currently Google via DataForSEO.

### Locations

Model: `App\Models\Location`

Table: `locations`

Key columns:

- `tenant_id`
- `uuid`
- `name`
- `slug`
- phone, website, address, city, state, postal code, country, timezone, region
- latitude/longitude
- Google Maps URL and Google place/profile fields
- `status`

Location route key is `uuid`.

### Google profile connection and sync status

External identities are stored in `external_location_identities`.

Models/tables related to Google sync:

- `ExternalLocationIdentity`
- `BusinessProfileSnapshot`
- `BusinessProfileSyncRun`
- `ReviewSyncRun`

Greplio treats the latest `BusinessProfileSnapshot` as the source for official current Google rating and total review count. Synced `Review` rows are recent review activity, not an official count.

### Setup readiness

`LocationSetupReadinessService` and `LocationReadinessCommand` evaluate whether a location is ready for monitoring. The location detail page can show readiness checklists and setup status.

### Initial setup sync

`LocationInitialSetupSyncService` and `LocationInitialSetupSyncRun` track initial location setup work. Setup sync can be dispatched automatically after location creation when enabled.

### Monitoring-ready state

The location detail page and dashboard use readiness, sync status, and profile snapshot state to explain whether monitoring is ready or waiting for data.

### Setup guide

The Greplio setup page and onboarding checklist guide the user through location setup. `GreplioOnboardingChecklistService` creates step-by-step setup items, including adding a location and creating QR assets.

### Location details and infolist

Filament location resources:

- `app/Filament/Dashboard/Resources/Locations/LocationResource.php`
- `app/Filament/Dashboard/Resources/Locations/Schemas/LocationForm.php`
- `app/Filament/Dashboard/Resources/Locations/Schemas/LocationInfolist.php`
- `app/Filament/Dashboard/Resources/Locations/Tables/LocationsTable.php`

Location details include review metrics, Google profile fields, setup status, sync history, and assigned staff.

### Assigned staff

`LocationResource` includes relation managers for user assignments and team assignments. Direct assignments and team assignments both feed `LocationAccessService`.

## 4. Dashboard

See also:

- [Greplio Dashboard Metric Dictionary](./greplio-dashboard-metric-dictionary.md)
- [Greplio Plain-English User Guide](./greplio-plain-english-user-guide.md)

### Current layout

The tenant dashboard renders `LocationPerformanceTableWidget`. Current visual order:

1. Monitoring status line.
2. All locations period matrix.
3. Location summary table.
4. Location details matrices.

When onboarding is incomplete, the dashboard can also show the `GreplioGettingStartedWidget`.

### Purpose of each section

1. Monitoring status tells the user how many locations have current Google profile data.
2. All locations matrix shows portfolio-wide rolling performance across every location the current user can access.
3. Location summary compares current headline signals across locations in one table.
4. Location details matrices show each accessible location's own rolling periods.

### Why all locations matrix is first

The all-locations matrix is the highest-level operating picture. It is intentionally first so an owner or manager sees portfolio trends before drilling into individual locations.

### Period windows

All periods are rolling windows ending at `now()`:

- 1 day = `now()->subDay()`.
- 7 days = `now()->subDays(7)`.
- 3 months = `now()->subMonths(3)`.
- 6 months = `now()->subMonths(6)`.
- 12 months = `now()->subYear()`.

Start timestamps are inclusive (`>= start`) and end timestamps are exclusive (`< now`).

### Rolling window behavior

There is no persisted period cache and no Livewire polling interval in `LocationPerformanceTableWidget`. Every render recomputes the windows from the current time. Moving time forward changes which rows fall inside each period.

### Daily update behavior

The dashboard calculation updates on page render. The underlying data is refreshed by scheduled jobs:

- `greplio:monitor-daily` dispatches DataForSEO review and business-profile sync work at the configured daily sync time, default `02:00`.
- Location SEO sync, event discovery, and suggestion generation run daily in a staggered chain starting at the configured local SEO time, default `03:00`.
- DataForSEO task polling runs every five minutes.

### Tenant, location, and staff scoping

The widget obtains location IDs from `LocationScopedDashboardResource::locationIds()`, which delegates to `LocationAccessService`. Every metric query is scoped by `tenant_id` and the accessible location ID list.

### Color meaning

The widget uses these tones:

- Green: positive results and growth.
- Red: risk, negative change, 1-star reviews, reportable/reported reviews.
- Orange: warning, 2-star reviews, drafts, tasks, low-star summary.
- Blue: opportunity, notifications, SEO/event work.
- Gray muted: unavailable or non-numeric data.
- Gray neutral: zero or neutral data.

### Tooltip and help behavior

Every matrix metric label has a tooltip. Every period header has a tooltip. Unavailable `-` cells inherit the row tooltip. The summary table columns also have tooltips. User-facing Filament pages use the `HasPageHelp` trait for inline "How it works?" help.

### Missing data represented by `-`

`-` means unavailable, not zero. Examples:

- Latest Google rating is missing.
- Rating baseline is missing.
- Percent baseline is missing or zero.
- Summary published-post tracking is not available.

### Zero values represented by `0`

Zero means a real count of zero. Matrix count cells render `0` when the service returns a zero count.

### Matrix rows

The metric dictionary contains the exact formula for each row. The current groups are:

- Reputation
  - Starting rating
  - Rating change
  - Rating change %
  - New reviews
  - Review growth %
- Greplio activity
  - New risk alerts
  - New reply drafts
  - New reportable reviews
  - New staff tasks
  - Notifications sent
  - New QR assets
  - Review invitations sent
  - New SEO suggestions
  - New event post ideas
  - Posts posted
  - QR scans
- Risk actions
  - Reported 1-star reviews
- Review breakdown
  - 1-star reviews
  - 2-star reviews
  - 3-star reviews
  - 4-star reviews
  - 5-star reviews

### Summary table columns

The summary table currently includes:

- Location
- Latest Google rating
- Latest Google total reviews
- 7-day reviews
- 7-day low-star
- Open risk alerts
- Unanswered reviews
- Pending reply drafts
- Pending SEO/event work
- Current total QR scans
- Current total review invitations sent
- Published post tracking
- Open location link

Summary QR and invite columns are cumulative totals, not period counts. Summary published-post tracking is currently unavailable and renders `-`.

## 5. Review monitoring

### Plain English explanation

Greplio imports recent public Google reviews for monitored locations. It normalizes them into tenant-scoped review rows, enriches them with analysis, and helps the user decide what needs attention.

### Synced reviews

Model: `App\Models\Review`

Table: `reviews`

Reviews are deduplicated by tenant, location, provider slug, and external review ID. They are recent activity, not the official total.

### Ratings and official counts

The latest `BusinessProfileSnapshot` is the official source for current Google rating and review count. The overview and dashboard explicitly keep this distinction.

### Unanswered reviews

`Review.is_answered = false` identifies reviews still awaiting a reply.

### Review reply drafts

Model: `App\Models\ReviewReplyDraft`

Table: `review_reply_drafts`

Status values include:

- `draft`
- `pending_review`
- `needs_approval`
- `approved`
- `rejected`
- `needs_changes`
- `archived`

There is a separate `publish_status` for publication readiness.

### AI-assisted replies

Greplio can generate AI-assisted reply drafts when configured. Generated output passes safety and quality checks. If AI fails or output is unsafe, Greplio can fall back to deterministic rule-based replies.

The rules are:

- AI replies are drafts.
- A human reviews and publishes.
- Replies must not ask a reviewer to change or remove a review.
- Replies must not offer compensation for changes.
- Rating-only replies must not invent visit details.
- Internal risk scores, AI wording, and provider diagnostics must not appear in customer-facing reply text.

### Reportable reviews

`ReviewReportabilityAnalysis` records whether a review may violate Google policy and whether the user should consider manually reporting it. Reporting is always manual.

### Risk alerts

`ReviewRiskAlert` records operational risk such as low ratings, unresolved negative reviews, critical keywords, and known incident patterns. See [Risk alerts](#6-risk-alerts).

### Review management pages

Filament resources:

- `Reviews`
- `ReviewReplyDrafts`
- `ReviewRiskAlerts`
- `ReviewReportabilityAnalyses`

The review list has filters for answered state, risk, sentiment, reply status, and reportability need.

### What the user does next

The user reviews the list, opens a review, reviews the AI-assisted draft, edits or approves the draft, and manually publishes it outside Greplio or marks it manually published when appropriate. For possible policy violations, the user reviews Greplio's analysis and chooses whether to report the review manually in Google.

## 6. Risk alerts

### ReviewRiskAlert

Model: `App\Models\ReviewRiskAlert`

Table: `review_risk_alerts`

Status values:

- `open`
- `acknowledged`
- `resolved`
- `dismissed`

`ReviewRiskClassifier` and `ReviewRiskAlertService` create or update alerts based on review rating, risk classification, keywords, industry rules, and known incident patterns.

Risk triage can include:

- severity and category;
- urgency and confidence;
- manager playbook;
- recommended owner action;
- incident clustering.

Rating-only reviews are treated conservatively. They can be forced to low urgency rather than inferred incident details.

### GreplioAlert

Model: `App\Models\GreplioAlert`

Table: `greplio_alerts`

`GreplioAlert` is the generic notification-source record used by the notification pipeline. It supports review, profile, task, and weekly-report alert types.

### How alerts are created, opened, and tracked

High or critical review risk can create:

1. A `ReviewRiskAlert`.
2. A related `GreplioAlert`.
3. A `ReputationTask` for review risk follow-up.

The dashboard `New risk alerts` row counts `ReviewRiskAlert` rows by `detected_at` inside the period.

### Dashboard use

The summary table shows current `open` risk alerts. The activity matrix shows new risk alerts per rolling period. Risk actions show manually reported 1-star reviews.

### Notification dispatch

Alert notifications are routed through `AlertNotificationDispatcherService` and delivered according to user/tenant preferences. See [Notifications](#9-notifications).

### Staff and location scoping

Location-scoped alerts are routed only to users who can access the related location. All-location admins and users with `view all locations` can be included in HQ-level routing.

### Limitations

- Greplio does not make the actual report to Google.
- Risk classification is an operational aid, not a guarantee that Google will take action.
- The generic `GreplioAlert` row is not a separate dashboard matrix row; the dashboard exposes specific risk, notification, task, and reportability rows.

## 7. Reportable reviews

### Plain English explanation

"Reportable" means Greplio's analysis suggests a review may fit a Google review policy reason. Greplio prepares the evidence and wording, but the user decides whether to report the review manually.

### ReviewReportabilityAnalysis

Model: `App\Models\ReviewReportabilityAnalysis`

Table: `review_reportability_analyses`

Status values include:

- `not_checked`
- `likely_reportable`
- `possibly_reportable`
- `insufficient_evidence`
- `unlikely_reportable`
- `not_reportable`
- `needs_human_review`

By default, 1-star to 3-star reviews are analyzed. 4-star and 5-star reviews can be skipped.

### Deterministic and AI analysis

Greplio has a deterministic analyzer and an optional OpenAI analyzer. On AI failure or invalid output, it falls back to deterministic analysis. A Google category gate rejects weak suggestions. Customer-experience disputes are steered toward `not_reportable` rather than suggesting a policy report.

### Manual reported status

The user can mark an analysis as manually reported and update the result status such as:

- `reported_manually`
- `rejected_by_google`
- `appealed`
- `removed`
- `no_action`

Greplio records status only. It does not call a Google reporting API.

### Reported 1-star dashboard row

The dashboard `Reported 1-star reviews` row counts `ReviewReportabilityAnalysis` rows where:

- `rating = 1`;
- `manually_reported_at` is not null;
- `manually_reported_at` is inside the rolling period.

### Limitations

- Success chance is a heuristic, not a Google decision.
- Evidence snippets are redacted and shortened.
- The final report decision belongs to Google.

## 8. Staff tasks and operations

### Plain English explanation

Staff tasks turn operational signals into assignable work. A task has a location, type, status, assignee information, and due/reminder behavior.

### ReputationTask

Model: `App\Models\ReputationTask`

Table: `reputation_tasks`

Key concepts:

- tenant and location scope;
- task type;
- status;
- assigned user or team;
- due date;
- completion audit fields.

### Open staff tasks

The dashboard and review operations areas show open or actionable tasks. The `New staff tasks` matrix row counts `ReputationTask.created_at` inside each rolling period.

### Assigned tasks

Task routing uses location assignments and team assignments. The `receives_tasks` assignment flag controls task notification routing.

### Location-scoped task visibility

Location-scoped users only see tasks for locations they can access. Cross-tenant tasks are excluded.

### Staff schedules

Model: `App\Models\StaffWorkingSchedule`

Table: `staff_working_schedules`

A schedule is unique per tenant and user. It can be disabled or configured with day/time windows and a timezone. Schedule enforcement applies to location-scoped notifications for non-admin users.

### Task notification behavior

`ReputationTaskService` and `AlertNotificationDispatcherService` route task-related notifications to assigned users. Overdue task reminders are dispatched by `SendOverdueTaskRemindersCommand`.

### Proof tests

- `tests/Feature/ReputationTaskFoundationTest.php`
- `tests/Feature/ReputationTaskDashboardUxTest.php`
- `tests/Feature/ReputationTaskNotificationRoutingTest.php`
- `tests/Feature/ReputationTaskEscalationServiceTest.php`
- `tests/Feature/OverdueTaskReminderCommandTest.php`
- `tests/Feature/StaffWorkingScheduleTest.php`
- `tests/Feature/StaffScheduleNotificationEnforcementTest.php`

## 9. Notifications

### Greplio notifications

Greplio notifications are represented by `GreplioAlert` source records and `AlertNotificationDelivery` delivery records.

### AlertNotificationDelivery

Model: `App\Models\AlertNotificationDelivery`

Table: `alert_notification_deliveries`

Delivery status values:

- `pending`
- `skipped`
- `sent`
- `failed`

### Channels

Defined channels in `AlertNotificationChannel`:

- in-app
- email
- web push
- firebase push
- telegram
- whatsapp
- SMS
- Slack
- Teams
- Discord
- custom webhook

Current tested delivery coverage includes in-app, email, SMS, Slack, and Teams. Unsupported channels can remain pending with an `external_delivery_disabled` reason.

### Schedule enforcement

For location-scoped notifications:

- Admin users bypass schedule enforcement.
- Users without a schedule or with a disabled schedule are unrestricted.
- A configured schedule with no enabled weekday/time window blocks delivery.
- A schedule checks the configured timezone, with fallback to the alert location timezone and app timezone.

### Staff working hours

`StaffWorkingSchedule::isWithinWorkingHours()` compares the current time against enabled weekly windows. The schedule is not currently a delay mechanism; it prevents or allows delivery during working hours according to the configured window.

### Location guard

The dispatcher blocks:

- blocked users;
- users who are not tenant members;
- unassigned staff for location-scoped alerts;
- location conflicts between the alert location and task location;
- no-location alert routing that should not go to scoped staff.

### No-location alert behavior

No-location alerts can be routed to HQ users, admins, or users with all-location visibility where the routing rule applies.

### Delivery safety

Destinations and error text are redacted. Secrets are stripped from logs and diagnostics. External delivery is disabled when not configured.

## 10. Invitations and team onboarding

### Plain English explanation

Invitations let a workspace owner or manager bring a team member into Greplio without creating the account manually.

### Invitation creation

`InvitationResource` supports one or more comma-separated or newline-separated emails. It validates:

- valid emails;
- no duplicate pending invitation;
- no existing tenant user with that email;
- available subscription user capacity.

### Workspace role

The `Workspace role` field selects a tenant role such as admin, user, regional manager, location manager, staff user, read-only executive, or compliance reviewer.

### Location access level

The `Location access level` field is the assignment role for the selected locations only. It is separate from the workspace role.

### Pending location assignments

If the inviter can manage location assignments, the invite form stores pending assignment choices in `pending_invitation_location_assignments`. The defaults are:

- receives alerts: true;
- receives tasks: true;
- receives reports: false;
- primary contact: false.

Assign-all-locations does not create fake per-location assignment rows; all-location visibility comes from workspace permissions.

### Resend invitation

`ResendInvitationAction` is available for pending invitations. It re-dispatches the invitation notification and does not create a new invitation row.

### Email link with invitation UUID

The invitation email includes a link to `/invitations/{uuid}`.

### New user register redirect

An unauthenticated user with a pending unexpired invitation for an email that does not yet exist is sent to registration.

### Existing user login redirect

An unauthenticated existing user is sent to login with the intended invitation URL preserved.

### Accept flow

`TenantService::acceptInvitation()`:

1. Requires pending status.
2. Checks subscription seat capacity under a cache lock.
3. Optionally increments seat-based subscription quantity.
4. Attaches the user to the tenant.
5. Sets the tenant as default.
6. Assigns the invited role and team.
7. Converts pending location assignments into real assignments.
8. Marks the invitation accepted with `accepted_at`.

### Greplio branding

Invitation emails and acceptance flows are expected to show Greplio branding. Recent fixes removed SaaSykit branding leakage and made invitation links use the invitation UUID.

### Known fixes completed

- Invitation accept links include the invitation UUID.
- New users are routed to registration, existing users to login.
- Resend targets the correct pending invitation.
- Invitation form separates workspace role and location access level.
- Pending assignments convert on acceptance and are tenant-safe.

## 11. QR review assets and review requests

### QR review assets

Model: `App\Models\ReviewRequestAsset`

Table: `review_request_assets`

QR assets are printable signs, cards, table tents, receipt inserts, or email signature buttons that redirect a customer through a Greplio tracking URL before opening the business's Google review link.

Asset types:

- front desk sign;
- table tent;
- receipt insert;
- email signature button.

The user can download a PDF, edit an asset, or delete it.

### Scan count and last scanned time

`scan_count` is the cumulative scan counter.

`last_scanned_at` is the most recent scan timestamp.

When a scan is recorded:

- `scan_count` increments;
- `last_scanned_at` updates;
- one `ReviewRequestAssetScanEvent` is created with source `live_scan`.

### QR scan event log

Model: `App\Models\ReviewRequestAssetScanEvent`

Table: `review_request_asset_scan_events`

This event log tracks exact future scan timestamps. The backfill command:

```bash
php artisan greplio:backfill-qr-scan-events
```

creates one `legacy_single_scan` event only for assets with:

- `scan_count = 1`;
- `last_scanned_at` not null;
- no matching event for that asset/source/timestamp.

### Current dashboard QR behavior

The dashboard QR period count prefers:

1. Exact `ReviewRequestAssetScanEvent.scanned_at` rows inside the period.
2. Legacy fallback for an asset with no event row, `scan_count = 1`, and `last_scanned_at` inside the period.

Multi-scan historical assets are not fabricated into a per-scan history.

### Current limitation

Forward-looking scans are now exact because of the event log. Historical `scan_count > 1` timestamps before the event log existed cannot be reconstructed. Greplio deliberately does not invent those historical events.

### Review request campaigns and recipients

Models:

- `ReviewRequestCampaign`
- `ReviewRequestCampaignRecipient`
- `ReviewRequestRecipient`
- `ReviewRequestTemplate`
- `ReviewRequestSendingSetting`

Campaign status flow includes draft, ready/scheduled, sending, completed, and failed.

### Review invitations sent

The dashboard row counts `ReviewRequestCampaignRecipient.sent_at` inside the rolling period. The summary invite column is the cumulative `sent_count` from `ReviewRequestMetricsService`.

### Compliance

Review request templates and messages reject unsafe wording:

- 5-star requests;
- incentive language;
- positive-only wording;
- inappropriate healthcare or legal claims.

### Opt-out

Recipients can opt out through a public opt-out route. Twilio STOP webhooks are verified for SMS review requests.

### Failed requests

Sending readiness checks block campaigns that do not have compliance acknowledgement, configured sender, a review link, or eligible selected leads. Failed deliveries are recorded in the review request pipeline.

## 12. Local SEO / Growth features

### Location SEO Suggestions

Model: `App\Models\LocationSeoSuggestion`

Table: `location_seo_suggestions`

Suggestion types include:

- Google post;
- photo;
- article;
- offer;
- event;
- product/service;
- profile optimization;
- review-driven content;
- seasonal content;
- local event content.

Suggestions are drafts. The user can copy the content, mark it planned or completed, dismiss it, or regenerate it. Greplio does not post to Google.

### Location SEO Event Posts

`LocationSeoEventPostResource` shows local event post drafts. Drafts are generated from event opportunities and require human review.

### Location SEO Event Ideas and Opportunities

Models:

- `LocationSeoEventOpportunity`
- `LocationSeoEventPostIdea`

Event opportunities are discovered from local event search or seasonal calendar logic. Quality checks classify whether an opportunity is ready to generate, needs verification, source-page-only, outdated, or weak. Generation is blocked for low-quality or source-page-only opportunities.

### Location Growth Plans

Model: `App\Models\LocationGrowthPlan`

Table: `location_growth_plans`

Growth plans capture planned products, services, offers, events, and notes. They feed local SEO suggestion generation, but there is currently no separate growth-plan row in the dashboard matrix.

### How these show in dashboard

The dashboard includes:

- New SEO suggestions.
- New event post ideas.
- Pending SEO/event work in the summary table.

### Review/approval flow

Local SEO content is prepared internally. The user reviews, copies, and manually publishes. Status changes are recorded.

### No auto-posting and no Google write

All local SEO and event content is advisory. There are no Google post/publish/update calls in these workflows.

### Limitations

- Event quality and business-fit rules are heuristic.
- Seasonal and local event data depend on provider/source availability.
- A dedicated Location Growth Plan dashboard row is deferred.

## 13. Reports and HQ overview

### HQ Reports

`WeeklyReportResource` and `WeeklyReportService` produce portfolio-level reports. Reports can include:

- new reviews;
- average rating;
- unanswered reviews;
- risky reviews;
- open risk alerts;
- drafts needing approval;
- completed and overdue tasks;
- QR scan metrics;
- review request metrics.

### Weekly reports

Weekly report delivery is scheduled Monday at `08:00`. Delivery channels currently implemented and tested include email, SMS, Slack, and Teams.

### Overview page

`Overview` is a separate Filament dashboard page. It shows:

- official Google rating and total reviews from profile data;
- review trend;
- location performance;
- rating distribution;
- what needs attention;
- recent activity.

### Intended role and value

Overview gives an owner or manager a high-level reputation snapshot. The dashboard period matrix gives operational trends across locations. Weekly/HQ reports give scheduled summaries for teams or stakeholders.

### Technical paths and resources

- `app/Filament/Dashboard/Pages/Overview.php`
- `app/Filament/Dashboard/Resources/WeeklyReports`
- `app/Services/Greplio/WeeklyReportService.php`
- `app/Services/Greplio/WeeklyReportDeliveryService.php`
- `app/Services/Greplio/HqReportLocationScopeService.php`

## 14. Settings

### Brand Voice

`BrandVoiceSettingResource` configures:

- tone;
- response length;
- approved phrases;
- forbidden phrases;
- compliance notes;
- apology style.

Brand voice affects review reply generation and review-related content.

### Notification Preferences

`AlertNotificationPreferenceResource` configures per-user or tenant-level channel preferences for alert types. Destinations are redacted where appropriate.

### Advanced Monitoring

`AdvancedMonitoring` is an authorized settings page. It links to review import history and Google profile data updates and can expose JSON-backed record details.

### How they affect user experience

- Brand voice changes the style and safety constraints of reply drafts.
- Notification preferences determine which channels and users receive which alerts.
- Advanced monitoring gives technical or admin users a deeper diagnostic view without exposing provider internals in normal navigation.

## 15. Billing / SaaSykit base

Greplio is built on the SaaSykit Tenancy starter. SaaSykit owns the general auth, tenant, team, billing, product, plan, subscription, order, invoice, transaction, payment-provider, email-provider, blog, roadmap, and admin-panel foundations.

### SaaSykit foundation

- Tenants and tenant membership.
- Tenant-scoped Filament dashboard panel.
- Spatie roles and permissions.
- Products, plans, plan prices, meters, subscriptions, orders, invoices, transactions.
- Stripe, Paddle, Lemon Squeezy, Creem, Polar, and offline providers.
- Social login, email verification, password reset, 2FA.
- Blog, roadmap, announcements, referrals.

### Orders, subscriptions, and payments

These are SaaS/billing features inherited from SaaSykit. They are exposed in the admin and tenant dashboard where appropriate.

### What is Greplio-specific

Greplio-specific code is concentrated in:

- `app/Services/Greplio/**`
- `app/Models/*Review*`, location, alert, task, notification, and local SEO models
- `app/Filament/Dashboard/Resources/*`
- Greplio commands and jobs
- `config/greplio.php`

Greplio location-based billing uses plan/product metadata such as `max_locations` through `LocationEntitlementService`, rather than treating locations as ordinary seats.

### What is not over-documented here

Detailed SaaSykit checkout, provider webhook internals, and upstream SaaSykit lifecycle semantics should be verified against the SaaSykit docs and upstream repository before changing behavior:

- https://saasykit.com/docs
- https://github.com/saasykit

## 16. Technical architecture

See the dedicated document:

- [Greplio Technical Architecture](./greplio-technical-architecture.md)

### Summary

- Laravel 13 / PHP 8.4+ runtime.
- Filament 5 with two panels: `/admin` and `/dashboard`.
- Livewire 4, Tailwind, Alpine.js.
- SaaSykit multi-tenancy.
- MySQL for application data.
- Redis for queues and Horizon.
- Horizon queues: `default`, `dataforseo`, `seo`.
- Scheduler for daily sync, SEO, task, notification, and weekly report work.

## 17. Data model map

| Feature | Models | Tables | Key columns | Services | Filament UI | Tests |
|---|---|---|---|---|---|---|
| Tenancy | `Tenant`, `TenantUser`, `Team`, `TeamTenantUser` | `tenants`, `tenant_user`, `teams`, `team_user` | tenant/user pivots, team IDs | `TenantService`, `TenantPermissionService`, `TeamService` | Users, Teams, Roles | `TenantServiceTest`, `TenantPermissionServiceTest` |
| Locations | `Location`, `ExternalLocationIdentity` | `locations`, `external_location_identities` | `tenant_id`, `uuid`, Google place/profile fields | `LocationOnboardingService`, `LocationAccessService`, `LocationBootstrapService` | Locations | `LocationFoundationTest`, `LocationScopedPolicyTest` |
| Google profile sync | `BusinessProfileSnapshot`, `BusinessProfileSyncRun` | `business_profile_snapshots`, `business_profile_sync_runs` | `location_id`, `synced_at`, rating/review fields | `BusinessProfileSyncService`, `GreplioDailyMonitoringService` | Business Profile Snapshots, Google Live Checks | `DataForSeoBusinessProfileSyncTest` |
| Review sync | `ReviewSyncRun`, `Review`, `ProviderRawPayload` | `review_sync_runs`, `reviews`, `provider_raw_payloads` | external review ID, `created_at`, provider fields | `ReviewSyncService`, `DataForSeoReviewProvider` | Reviews, Review Sync Runs | `ReviewSyncFoundationTest`, `DataForSeoReviewSyncTest` |
| Reply drafts | `ReviewReplyDraft`, `ReviewReplyDraftEvent` | `review_reply_drafts`, `review_reply_draft_events` | status, approval fields, publish fields | `ReviewReplyDraftService`, `ReviewReplyManualPublishService` | Review Reply Drafts | `ReviewReplyDraftServiceTest`, `ManualReviewReplyWorkflowTest` |
| Risk alerts | `ReviewRiskAlert` | `review_risk_alerts` | severity, category, status, detected_at | `ReviewRiskClassifier`, `ReviewRiskAlertService`, `ReviewRiskTriageService` | Review Risk Alerts | `ReviewRiskAlertServiceTest`, `GreplioRiskAlertTriageTest` |
| Reportability | `ReviewReportabilityAnalysis`, `ReviewReportabilityEvent` | `review_reportability_analyses`, `review_reportability_events` | status, confidence, manual report fields | `ReviewReportabilityService` | Review Reportability Analyses | `ReviewReportabilityServiceTest`, `GreplioReportableReviewsTest` |
| Staff tasks | `ReputationTask` | `reputation_tasks` | location, type, status, due, assignee | `ReputationTaskService`, `ReputationTaskEscalationService` | Reputation Tasks | `ReputationTaskFoundationTest`, `OverdueTaskReminderCommandTest` |
| Notifications | `GreplioAlert`, `AlertNotificationDelivery`, `AlertNotificationPreference` | `greplio_alerts`, `alert_notification_deliveries`, `alert_notification_preferences` | type, channel, status, sent_at | `AlertNotificationDispatcherService`, `GreplioNotificationRoutingService` | Greplio Alerts, Alert Notification Deliveries/Preferences | `AlertNotificationLocationGuardTest`, `StaffScheduleNotificationEnforcementTest` |
| Invitations | `Invitation`, `PendingInvitationLocationAssignment` | `invitations`, `pending_invitation_location_assignments` | status, role, location/team IDs | `TenantService`, `PendingInvitationLocationAssignmentService` | Invitations | `InvitationRedirectTest`, `InvitationLocationAssignmentTest` |
| QR assets | `ReviewRequestAsset`, `ReviewRequestAssetScanEvent` | `review_request_assets`, `review_request_asset_scan_events` | public_key, scan_count, last_scanned_at, scanned_at | `ReviewRequestAssetService`, `ReviewRequestReviewLinkResolver` | Review Request Assets | `ReviewRequestAssetFoundationTest`, `ReviewRequestAssetScanEventTest` |
| Review requests | `ReviewRequestCampaign`, `ReviewRequestCampaignRecipient`, `ReviewRequestRecipient`, `ReviewRequestTemplate`, `ReviewRequestSendingSetting` | corresponding tables | status, consent, sent_at, channel | `ReviewRequestCampaignService`, `ReviewRequestEmailSender`, `ReviewRequestSmsSender` | Review Request resources | `ReviewRequestCampaignTest`, `ReviewRequestSendingTest`, `ReviewRequestGdprOptOutTest` |
| Local SEO | `LocationSeoSuggestion`, `LocationSeoEventOpportunity`, `LocationSeoEventPostIdea`, `LocationGrowthPlan`, `LocationSeoSnapshot`, `LocationBusinessPost` | corresponding tables | type, status, quality, generated_at, event_date | `LocationSeoSuggestionService`, `LocationSeoEventOpportunityService`, `LocationSeoSnapshotService` | Local SEO resources | `LocationSeoSuggestionServiceTest`, `LocationSeoEventOpportunityQualityTest` |
| Reports | `WeeklyReport`, `WeeklyReportDelivery` | `weekly_reports`, `weekly_report_deliveries` | period, location scope, delivery channel | `WeeklyReportService`, `WeeklyReportDeliveryService`, `HqReportLocationScopeService` | Weekly Reports | `WeeklyReportServiceTest`, `HqReportLocationScopeTest` |
| Billing/SaaSykit | `Product`, `Plan`, `Subscription`, `Order`, `Transaction`, `Invoice` | SaaSykit tables | product/plan/subscription provider data | SaaSykit services and payment providers | Admin resources, Dashboard Subscriptions/Orders/Transactions | SaaSykit service and payment tests |

## 18. Permission/scoping model

### Tenant isolation

Every Greplio domain model is tenant-scoped. Queries include `tenant_id`, and Filament tenant scoping prevents access to other tenants.

### Location access

`LocationAccessService` is the central location visibility rule:

- Admin or `view all locations` sees all tenant locations.
- Other users see direct and team-assigned locations.
- Empty access means no locations are returned.

### Staff assigned locations

`LocationUserAssignment` links a user to a location with receive flags:

- receives alerts;
- receives tasks;
- receives reports;
- primary contact.

### All-location and admin behavior

Admins and users with `view all locations` do not depend on per-location assignment rows. Assign-all-locations intentionally does not create fake assignment rows.

### Test coverage

- `LocationAccessServiceTest`
- `LocationScopedDashboardTest`
- `LocationScopedPolicyTest`
- `LocationScopedResourceAccessTest`
- `GreplioPermissionVisibilityTest`
- `UsersLocationAccessTest`
- `AlertNotificationLocationGuardTest`

## 19. Safety and external API policy

### No Google write/publish/update APIs

Greplio workflows do not call Google write, publish, update, insert, patch, or My Business write APIs. The safety scan checks for those patterns.

### No auto-posting

Replies, posts, local event posts, SEO suggestions, and profile changes are prepared for human action. They are not auto-posted.

### No real emails in tests

Greplio feature tests use fakes or do not send real mail.

### No external APIs in tests

External providers are faked in tests. Review reply tests explicitly verify no OpenAI calls. DataForSEO, payment provider, SMS, Slack, Teams, and Google-related tests use fakes or local fixtures.

### DataForSEO / Google import as read/sync

DataForSEO and Google profile/review imports are read/sync operations. They are not write/publish operations.

### Staging and dev policy

- Never expose secrets, API keys, credentials, or raw `.env` values.
- Do not expose DataForSEO/provider debug wording in normal customer UI.
- Do not commit logs, storage files, screenshots, auth state, temp files, or build artifacts.
- Applied migrations are immutable.

## 20. Known limitations / deferred items

- Historical `scan_count > 1` QR scan timing before the event log cannot be reconstructed. Backfill deliberately does not fabricate events.
- The public QR scan route does not currently deduplicate crawler or repeated browser hits. This preserves pre-existing scan semantics.
- The dashboard summary `Posts` column is unavailable and renders `-`.
- A dedicated Location Growth Plans dashboard row is not implemented.
- A generic `GreplioAlert` dashboard row is not implemented; dashboard rows use specific alert-derived metrics.
- Reportability success chance is heuristic. Google makes the final review policy decision.
- Synced review rows are recent activity, not official totals.
- Some weekly report channels are defined as constants but only email, SMS, Slack, and Teams are currently implemented and tested.
- `MetricServiceTest` ARPU has a known unrelated baseline failure documented in AGENTS.md.
- Broader dashboard-related tests can include pre-existing unrelated failures, such as EventOpportunityQueueSummary redirects, demo seeder DataForSEO credentials, and an onboarding widget assertion.

## 21. Testing guide

Use focused tests for focused work:

```bash
php artisan test --compact --filter=DashboardLocationPerformanceTableTest
php artisan test --compact --filter=Invitation
php artisan test --compact --filter=StaffWorkingSchedule
php artisan test --compact --filter=AlertNotification
php artisan test --compact --filter=LocationAccess
php artisan test --compact --filter=ReputationTask
php artisan test --compact --filter=PageHelp
```

Feature area examples:

```bash
php artisan test --compact --filter=ReviewRequestAsset
php artisan test --compact --filter=ReviewRequestCampaign
php artisan test --compact --filter=ReviewReplyDraft
php artisan test --compact --filter=ReviewReportability
php artisan test --compact --filter=LocationSeoSuggestion
php artisan test --compact --filter=LocationSeoEventOpportunity
php artisan test --compact --filter=WeeklyReport
```

The `FeatureTest` base class refuses to run against a non-test database.

## 22. Developer workflow

### Inspect before changing

Read AGENTS.md, the latest review, relevant existing docs, implementation code, tests, routes, and migrations before modifying behavior.

### Smallest patch

Make the smallest change that satisfies the task. Do not refactor unrelated working code.

### Do not edit applied migrations

Add a new forward migration for schema changes. Never modify a migration already applied to a persistent environment.

### Build, cache, and restart commands

For frontend changes:

```bash
npm run build
```

For Laravel caches:

```bash
php artisan optimize:clear
php artisan config:clear
php artisan view:clear
php artisan route:clear
php artisan cache:clear
```

For queues and app restart:

```bash
php artisan horizon:terminate
sudo systemctl restart greplio-horizon
sudo systemctl restart greplio-app
```

Only run these when needed.

### Codex finish workflow

Use a unique temp report path and publish with:

```bash
scripts/greplio-codex-finish.sh \
  --label=<feature-label> \
  --report="$REPORT_PATH"
```

### Latest review URL

https://dev.greplio.com/review/latest.txt
