# Greplio Step24B — Complete Product Surface + Navigation Audit

RESEARCH / DISCOVERY ONLY. No navigation, product-feature or schema code was
changed for this step. This document is the evidence base for the next KISS
information-architecture epic.

- HEAD_BEFORE: `567e7896302a056b152906f629532b77b06279bb`
- Reference tenant: `49d2c5a6-157a-406a-a547-84cc376fd2c8` (multi-location, 5
  locations, LIVE), plus the demo tenant `bb63457c-3e69-49b5-bc77-38ab1abe82cd`
  and the DEV-only single-location fixture `a1111111-2222-4333-8444-555555555555`.
- Evidence: `php artisan route:list`, Filament source reflection, real Chromium
  walk of all 78 `/dashboard/{tenant}` routes, live sidebar DOM dump, live
  table counts. No writes, no provider calls, no AI calls.

---

## 1. Executive summary

Greplio's customer dashboard exposes **40 primary-navigation destinations in 9
named groups + 2 ungrouped items**, backed by **24 further routable customer
surfaces hidden from the sidebar** (hub pages, per-domain history resources,
approval/config resources, location sub-pages). A second Filament panel
(`/agency`) adds **5 specialist agency pages**. SaaSykit contributes the
commercial/account surfaces (billing, orders, subscriptions, payments, users,
invitations) that the Greplio sidebar now presents as first-class product
groups.

The product is functionally rich but presents **many parallel surfaces for the
same customer job**. The strongest, evidence-backed examples:

| Customer job | Surfaces today | Canonical surface |
| --- | --- | --- |
| "How are we doing?" | Dashboard, Overview, HQ Intelligence, Your summary | Dashboard |
| "What did Greplio prepare / prove?" | Your summary, Monthly review, HQ Reports, Trust & Activity | Your summary + Monthly review |
| "What is wrong with my Google profile?" | Google Profile Health, Suggestions, Growth & Issues, Business Facts (hidden) | Google Profile Health |
| "What reviews need a decision?" | Reviews, Reportable Reviews, Risk Alerts, Alerts, Greplio Notifications, Staff Tasks | Reviews |
| "What content is coming?" | Google Posts, Ideas & Sources, Suggestions, Local Event Post Ideas, Location SEO Event Posts, Event Source Research | Google Posts |
| "Get more reviews" | QR Review Assets, Review Requests, Review Sources, Customer Data Sources | Review Requests (+ QR assets) |
| "Set us up" | Setup & Go-Live, Setup Greplio, onboarding widget | Setup & Go-Live |

Three concrete defects were found during the audit (reported, not fixed):

1. `review-reply-drafts` returns **HTTP 500** (`Class
   "Filament\Resources\Components\Tab" not found`,
   `ListReviewReplyDrafts.php:39`). Pre-existing, same root class as the known
   `GreplioNavigationSmokeTest` failure. Hidden from navigation.
2. `overview` renders a **10-table, 175-row legacy analytics wall** while its
   page title is literally "Dashboard" — it competes with the real Dashboard
   for the same word.
3. `location-seo-event-opportunities` and `local-event-post-ideas-page` render
   visually identical event-idea card walls (both hidden, both ~5,000 chars of
   the same buttons: Details / Copy / Dismiss).

---

## 2. Baseline

```
git branch --show-current  -> greplio/original-product-evolution
git rev-parse HEAD         -> 567e7896302a056b152906f629532b77b06279bb
```

Working tree at start: only `storage/logs/*` churn (DEV noise) plus two
pre-existing untracked files (`docs/greplio-original-product-documentation.md`,
`pre-redesign-history.txt`). No product code was dirty.

---

## 3. Current navigation tree (live DOM, tenant 49d2c5a6…)

```
(ungrouped)
  Dashboard                                   /dashboard/{tenant}
  Locations                                   /locations
Reputation
  Reviews                                     /reviews
  Google Profile Health                       /google-profile-health
Growth
  Google Posts                                /google-posts
  Local Visibility                            /local-visibility
Reports
  Monthly review                              /monthly-value-reviews
  Your summary                                /customer-summary
  HQ Reports                                  /weekly-reports
Portfolio
  HQ Intelligence                             /hq-intelligence
  Location Groups                             /location-groups
More
  Overview                                    /overview
  Customer Data Sources                       /customer-data-connections
  Review Sources                              /reputation-source-locations
  Staff Tasks                                 /reputation-tasks
  QR Review Assets                            /review-request-assets
  Review Requests                             /review-request-campaigns
  Trust & Activity                            /trust-activity
  Ideas & Sources                             /location-content-ideas
  Growth & Issues                             /growth-and-issues
  Suggestions                                 /location-seo-suggestions
  Staff Schedules                             /staff-working-schedules
  Alerts                                      /greplio-alerts
  Reportable Reviews                          /review-reportability-analyses
  Greplio Notifications                       /alert-notification-deliveries
  Risk Alerts                                 /review-risk-alerts
Team Management  (collapsed)
  Users                                       /users
  Invitations                                 /invitations
Settings         (collapsed)
  Setup & Go-Live                             /setup-go-live
  Brand Voice                                 /brand-voice-settings
  Autonomy                                    /autonomy-settings
  Notification Preferences                    /alert-notification-preferences
  Advanced Monitoring                         /advanced-monitoring
Billing          (collapsed)
  Plan And Usage                              /plan-and-usage
  Orders                                      /orders
  Subscriptions                               /subscriptions
  Payments                                    /transactions
Documentation    (collapsed)
  Setup Greplio                               /setup-greplio
  How Greplio Works                           /greplio-documentation
  Explore the demo                            /sales-demo
```

Counts: 2 ungrouped + 8 named groups + Documentation = **40 destinations**,
**9 named groups**. `Team Management`, `Settings`, `Billing`, `Documentation`
render collapsed; everything else is open by default (the "wall" a first-time
owner sees).

Workspace switcher (not a page): "Greplio" and "Sample Business (Demo)".
User menu (not sidebar): My Profile, Workspace Settings, 2-Factor
Authentication, Admin Panel (admin only).

**No numeric badges are currently rendered in the sidebar.** Step24A.1 removed
them. Large counts (Alerts 472, Staff Tasks 326, Greplio Notifications 2,619,
Risk Alerts 81, Reviews "106 suggested replies") appear only inside page
tables.

---

## 4. Hidden-but-routable customer surfaces

Reachable by URL inside the customer panel but **not** in the sidebar
(`$shouldRegisterNavigation = false`, or a permission/condition gate).

| Label / purpose | Route | Class | Why hidden |
| --- | --- | --- | --- |
| Google Content hub (Sources/Suggestions/Posts) | `/google-content` | `Pages/GoogleContent` | nav flag false; superseded by Google Posts |
| Google Profile Data | `/business-profile-snapshots` | resource | nav false (owner snapshot history) |
| Google Profile Data Updates | `/business-profile-sync-runs` | resource | nav false (sync audit log) |
| Google Live Checks | `/google-live-checks` | resource | nav false (operator diagnostics) |
| AI Draft Rules | `/ai-reply-settings` | resource | nav false (advanced reply config) |
| Business Facts | `/location-growth-plans` | resource | nav false (per-location fact plans) |
| Business Type Defaults | `/industry-onboarding-settings` | resource | nav false (industry onboarding config) |
| Review Reply Approvals | `/review-reply-approvals` | resource | nav false (approval inbox) |
| Review Reply Drafts | `/review-reply-drafts` | resource | nav false; **HTTP 500** |
| Review Request Recipients | `/review-request-recipients` | resource | nav false |
| Review Request Sending Settings | `/review-request-sending-settings` | resource | nav false |
| Review Request Templates | `/review-request-templates` | resource | nav false |
| Review Import History | `/review-sync-runs` | resource | nav false |
| Event Source Research | `/location-seo-event-opportunities` | resource | nav false |
| Local Event Post Ideas (drafts) | `/location-seo-event-post-ideas` | resource | nav false |
| Local Event Post Ideas (cards page) | `/local-event-post-ideas-page` | page | nav false; duplicates the row above |
| Location SEO Event Posts | `/location-seo-event-posts` | resource | nav false |
| Social Accounts | `/social-destinations` | resource | nav false (location tab) |
| Add Location | `/locations/add-from-google` | page | sub-page of Locations |
| Connect Google | `/locations/{record}/connect-google` | page | per-location action |
| Workspace Settings | `/tenant-settings` | page | user menu |
| My Profile / 2FA / Recovery codes | `/my-profile`, `/two-factor-auth`, … | SaaSykit | user menu |
| Create Workspace | `/create-workspace` | page | tenant menu; **403** for this user |
| Roles, Teams | `/roles`, `/teams` | resources | **403** (permission-gated) |
| Referrals, Referral Rewards | `/referrals`, `/referral-rewards` | resources | **403** (feature-gated) |

Total customer-panel surfaces: **40 primary + 24 hidden ≈ 64**.

---

## 5. Master surface table

SOURCE: G = Greplio, S = SaaSykit-derived. FREQ: D/W/M/R/SU =
daily/weekly/monthly/rarely/setup-only. VALUE: H/M/L. CLASS: PRIMARY,
SECONDARY, SETTINGS, ACCOUNT, HELP, SPECIALIST, LEGACY_CANDIDATE,
MERGE_CANDIDATE, HIDE_CANDIDATE.

| # | CURRENT_LABEL | GROUP | ROUTE | SRC | PRIMARY_JOB | ONE-SENTENCE PURPOSE | DATA / SERVICE OWNER | USER_ACTION | BACKGROUND_AUTOMATION | EXT_WRITE | FREQ | VAL | OVERLAPS_WITH | CONFUSION | CLASS | DISPOSITION |
| - | --- | --- | --- | - | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 1 | Dashboard | — | `/` | G | MONITOR / REPORT | "Are we OK, what needs me, what changed, what did Greplio do?" | `GreplioExecutiveDashboardService`, `LocationPerformanceTableService`, `GreplioDashboardMetricsService` | read, click through, reply/post CTAs | widgets composed on render | no | D | H | Overview, HQ Intelligence, Your summary | Overview shares the title "Dashboard" | PRIMARY | KEEP_AS_PRIMARY |
| 2 | Locations | — | `/locations` | G | ONBOARD/CONNECT + MULTI-LOCATION | "Which locations do we monitor and are they connected?" | `LocationResource`, `LocationAccessService`, provider reconciliation | add location, connect Google, sync reviews | review/profile sync jobs | connect OAuth; sync | W | H | Location Groups, HQ Intelligence, Overview scorecards | mild | PRIMARY | KEEP_AS_PRIMARY |
| 3 | Reviews | Reputation | `/reviews` | G | RESPOND TO REVIEWS | "What are customers saying and which reviews need a response?" | `ReviewResource`, reply-draft services, `ReviewReplyApprovalResource` | analyze, generate draft, approve, publish | reply drafts prepared by manager loop | reply publish (human-approved) | D | H | Reportable Reviews, Risk Alerts, Reply Drafts/Approvals, Alerts | **high** (4 review inboxes) | PRIMARY | KEEP_AS_PRIMARY |
| 4 | Google Profile Health | Reputation | `/google-profile-health` | G | IMPROVE PROFILE | "What is missing, stale or incomplete on my Google profile?" | `GoogleProfileHealthService` | read findings, follow suggestions | profile checks scheduled | no | W | H | Suggestions, Growth & Issues, Google Profile Data | medium | PRIMARY | KEEP_AS_PRIMARY |
| 5 | Google Posts | Growth | `/google-posts` | G | CREATE/PUBLISH POSTS | "What is Greplio preparing/publishing for Google?" | `GooglePostResource`, content manager service | create/schedule/approve/publish | content opportunity detection | Google post publish | W | H | Ideas & Sources, Suggestions, local-event surfaces, Google Content hub | **high** | PRIMARY | KEEP_AS_PRIMARY |
| 6 | Local Visibility | Growth | `/local-visibility` | G | LOCAL VISIBILITY / SEO | "Where do we appear in sampled local searches?" | `LocalVisibilitySummaryService` | read sampled visibility | sampled checks scheduled | no | M | M | Suggestions, HQ Intelligence | medium | PRIMARY | KEEP_AS_SECONDARY |
| 7 | Monthly review | Reports | `/monthly-value-reviews` | G | REPORTING / PROOF | "What value did Greplio deliver this month?" | `GreplioMonthlyValueReviewService` | read report | monthly generation | no | M | H | Your summary, HQ Reports, Dashboard | **high** (3 report pages) | PRIMARY | KEEP_AS_PRIMARY |
| 8 | Your summary | Reports | `/customer-summary` | G | REPORTING / PROOF | "What changed, what was prepared, what needs me, what happened after?" | `GreplioCustomerSummaryService`, `GreplioCustomerSuccessLoopService` | read brief | weekly brief generation | no | W | H | Monthly review, HQ Reports, Dashboard, Trust & Activity | **high** | PRIMARY | KEEP_AS_PRIMARY |
| 9 | HQ Reports | Reports | `/weekly-reports` | G | MULTI-LOCATION / REPORT | "Portfolio-level recurring report" | `WeeklyReportResource` | generate HQ report | weekly generation | no | W | M | Your summary, HQ Intelligence, Overview | **high** | PRIMARY | MERGE_INTO:Reports |
| 10 | HQ Intelligence | Portfolio | `/hq-intelligence` | G | MULTI-LOCATION | "Portfolio status, priorities, benchmarks" | `GreplioHqIntelligenceService` | read, drill to location | portfolio rollups | no | W | H (multi) | Overview, Dashboard, HQ Reports | **high** | PRIMARY (multi only) | KEEP_AS_PRIMARY |
| 11 | Location Groups | Portfolio | `/location-groups` | G | MULTI-LOCATION / TEAM | "Group locations and scope regional managers" | `LocationGroupService`, `LocationAccessService` | create groups, assign access | none | no | SU | M (multi) | Locations, HQ Intelligence | low | SECONDARY | KEEP_AS_SECONDARY |
| 12 | Overview | More | `/overview` | G | REPORT (legacy) | Legacy multi-table analytics matrix | `GreplioDashboardMetricsService`, `LocationScorecardService`, `GreplioOnboardingChecklistService` | read 10 tables / 175 rows | none | no | R | L | Dashboard, HQ Intelligence, Locations | **very high** (titled "Dashboard") | LEGACY_CANDIDATE | HIDE_FROM_NORMAL_NAV |
| 13 | Customer Data Sources | More | `/customer-data-connections` | G | SETTINGS / CONNECT | "What outside data feeds do we trust?" | `CustomerDataConnectionResource` | add/revoke source | none | no | SU | L | Review Sources, Social Accounts | medium | SETTINGS | MOVE_UNDER:Settings |
| 14 | Review Sources | More | `/reputation-source-locations` | G | SETTINGS / CONNECT | "Which review platforms map to which location?" | `ReputationSourceLocationResource` | map sources | multi-source reputation | no | SU | L | Customer Data Sources, Social Accounts | medium | SETTINGS | MOVE_UNDER:Settings |
| 15 | Staff Tasks | More | `/reputation-tasks` | G | TEAM / OPERATIONS | "Who is doing which reputation task?" | `ReputationTaskResource` | create/assign/complete task | task creation from findings | no | W | M | Growth & Issues, Alerts, Dashboard Needs You | **high** | SECONDARY | MERGE_INTO:Growth & Issues |
| 16 | QR Review Assets | More | `/review-request-assets` | G | GET MORE REVIEWS | "Printable QR/signage assets for the review link" | `ReviewRequestAssetResource` | create asset, download PDF | none | no | SU | M | Review Requests | medium | SECONDARY | MOVE_UNDER:Get more reviews |
| 17 | Review Requests | More | `/review-request-campaigns` | G | GET MORE REVIEWS | "Send review invitations by email/SMS" | `ReviewRequestCampaignResource` + recipients/templates/sending settings | import leads, send, track | sending pipeline | email/SMS send (gated) | M | H | QR assets, Review Sources, Recipients/Templates/Settings | **high** (5 pages = 1 job) | SECONDARY | KEEP_AS_PRIMARY (one workflow) |
| 18 | Trust & Activity | More | `/trust-activity` | G | AUDIT / TRUST | "Factual lifecycle history of what Greplio did" | `GreplioTrustRecordService` | read history | trust records written by jobs | no | R | M | Alerts, Advanced Monitoring, Your summary | medium | SECONDARY | KEEP_AS_SECONDARY |
| 19 | Ideas & Sources | More | `/location-content-ideas` | G | CONTENT | "Business facts and idea sources feeding posts" | `LocationContentIdeaResource` | add idea/source, archive | used by content manager | no | W | M | Google Posts, Suggestions, Business Facts | **high** | SECONDARY | MOVE_UNDER:Google Posts |
| 20 | Growth & Issues | More | `/growth-and-issues` | G | OPERATIONS / OUTCOMES | "Recurring issues, prepared actions, outcomes" | `GrowthAndIssuesSummaryService`, `GreplioOutcomeIntelligenceService` | read, resolve | outcome tracking | no | W | M | Alerts, Staff Tasks, Trust & Activity, Suggestions | **high** | SECONDARY | KEEP_AS_SECONDARY |
| 21 | Suggestions | More | `/location-seo-suggestions` | G | IMPROVE PROFILE / LOCAL SEO | "SEO/profile suggestions with quality audit" | `LocationSeoSuggestionResource` | plan/complete/dismiss, export | suggestion generation | no | W | M | Google Profile Health, Growth & Issues, Ideas & Sources | **high** | SECONDARY | MERGE_INTO:Google Profile Health |
| 22 | Staff Schedules | More | `/staff-working-schedules` | G | TEAM | "Staff working hours" | `StaffWorkingScheduleResource` | add/edit schedule | none | no | R | L | Staff Tasks | medium | SPECIALIST | MOVE_UNDER:Team |
| 23 | Alerts | More | `/greplio-alerts` | G | NEEDS ATTENTION | "Platform alert inbox" | `GreplioAlertResource` | acknowledge/resolve/dismiss | alert generation | no | D | M | Risk Alerts, Greplio Notifications, Dashboard Needs You | **very high** | SECONDARY | MERGE_INTO:one attention inbox |
| 24 | Reportable Reviews | More | `/review-reportability-analyses` | G | RESPOND TO REVIEWS | "Which reviews may violate Google policy and can be reported" | `ReviewReportabilityAnalysisResource` | analyze, report manually | policy cache refresh | manual report only | W | M | Reviews, Risk Alerts | **high** | SECONDARY | CONTEXTUAL_ONLY |
| 25 | Greplio Notifications | More | `/alert-notification-deliveries` | G | NOTIFICATIONS | "Delivery log of notifications we sent you" | `AlertNotificationDeliveryResource` | mark read/dismiss | delivery events | email/push | R | L | Alerts, Notification Preferences | **high** | SECONDARY | MOVE_UNDER:Settings |
| 26 | Risk Alerts | More | `/review-risk-alerts` | G | RESPOND TO REVIEWS | "Risky-review findings opened by the manager" | `ReviewRiskAlertResource` | resolve/reopen/dismiss | risk detection | no | D | M | Reviews, Alerts, Reportable Reviews | **high** | SECONDARY | CONTEXTUAL_ONLY |
| 27 | Users | Team Management | `/users` | S/G | TEAM | "Who can access this workspace" | `Pages/Users`, `TenantPermissionService` | invite/manage access | SaaSykit tenancy | no | SU | M | Invitations, Teams | low | ACCOUNT | KEEP_AS_SECONDARY |
| 28 | Invitations | Team Management | `/invitations` | S/G | TEAM | "Pending invitations" | `InvitationResource` | invite/resend | invitation emails | email | SU | M | Users | low | ACCOUNT | KEEP_AS_SECONDARY |
| 29 | Setup & Go-Live | Settings | `/setup-go-live` | G | ONBOARD/CONNECT | "Portfolio readiness + activation in one place" | `GreplioGoLiveReadinessService`, `GreplioActivationService`, bulk import | configure, activate, import | readiness evaluation | activation | SU | H | Setup Greplio, Dashboard onboarding widget | **high** | SETTINGS | KEEP_AS_PRIMARY (setup) |
| 30 | Brand Voice | Settings | `/brand-voice-settings` | G | CONTENT CONFIG | "How Greplio writes for us" | `BrandVoiceSettingResource` | edit voice | used by all AI drafting | no | SU | M | Autonomy, AI Draft Rules | low | SETTINGS | KEEP_AS_SECONDARY |
| 31 | Autonomy | Settings | `/autonomy-settings` | G | APPROVAL CONFIG | "What may run automatically vs need approval" | `Pages/AutonomySettings` | set per-capability autonomy | gates publishing | gates writes | SU | M | Notification Preferences, reply approvals | medium | SETTINGS | KEEP_AS_SECONDARY |
| 32 | Notification Preferences | Settings | `/alert-notification-preferences` | G | NOTIFICATION CONFIG | "Which notifications reach me and how" | `AlertNotificationPreferenceResource` | enable browser/mobile, test | push/browser delivery | push | SU | M | Greplio Notifications, Alerts | medium | SETTINGS | KEEP_AS_SECONDARY |
| 33 | Advanced Monitoring | Settings | `/advanced-monitoring` | G | OPERATIONS/HEALTH | "Is monitoring working and what changed?" | `Pages/AdvancedMonitoring`, sync-run resources, live checks | read diagnostics | sync jobs | no | W | M | Trust & Activity, Profile Data Updates, Review Import History | medium | SPECIALIST | MOVE_UNDER:Settings |
| 34 | Plan And Usage | Billing | `/plan-and-usage` | S/G | BILLING | "Plan, capabilities, usage limits" | `GreplioEntitlementService`, `GreplioCommercialReadinessService` | upgrade | entitlements | billing portal | M | H | Subscriptions, Orders | medium | ACCOUNT | KEEP_AS_SECONDARY (account) |
| 35 | Orders | Billing | `/orders` | S | BILLING | "One-time purchases" | `OrderResource` (SaaSykit) | view | SaaSykit orders | payment | R | L | Payments, Subscriptions | low | ACCOUNT | MOVE_UNDER:account area |
| 36 | Subscriptions | Billing | `/subscriptions` | S | BILLING | "Current subscription and plan changes" | `SubscriptionResource` (SaaSykit) | change/cancel plan | SaaSykit lifecycle | billing | R | M | Plan And Usage, Payments | low | ACCOUNT | MOVE_UNDER:account area |
| 37 | Payments | Billing | `/transactions` | S | BILLING | "Payment/invoice history" | `TransactionResource` (SaaSykit), `InvoiceService` | view/download invoice | SaaSykit transactions | invoice | R | L | Orders, Subscriptions | low | ACCOUNT | MOVE_UNDER:account area |
| 38 | Setup Greplio | Documentation | `/setup-greplio` | G | HELP/ONBOARD | "Step-by-step setup guide" | `Pages/SetupGreplio` | read | none | no | SU | M | Setup & Go-Live, How Greplio Works | **high** | HELP | MERGE_INTO:Setup & Go-Live |
| 39 | How Greplio Works | Documentation | `/greplio-documentation` | G | HELP | "Plain-language product guide" | `Pages/GreplioDocumentation` | read | none | no | R | M | Setup Greplio, inline help | medium | HELP | KEEP_AS_SECONDARY (Help) |
| 40 | Explore the demo | Documentation | `/sales-demo` | G | SALES/DEMO | "See Greplio on a sample business" | `Pages/SalesDemo` | open sample business | sample tenant | none | SU | M | How Greplio Works | low | HELP/SPECIALIST | KEEP (prospect only) |

---

## 6. Hidden surface table

| Label | Route | Job | Data owner | Class | Disposition |
| --- | --- | --- | --- | --- | --- |
| Google Content hub | `/google-content` | CONTENT | content manager | MERGE_CANDIDATE | MERGE_INTO:Google Posts |
| Google Profile Data | `/business-profile-snapshots` | PROFILE PROOF | owner snapshots | SECONDARY | CONTEXTUAL_ONLY (Profile Health) |
| Google Profile Data Updates | `/business-profile-sync-runs` | OPERATIONS | sync runs | SPECIALIST | MOVE_UNDER:Advanced Monitoring |
| Google Live Checks | `/google-live-checks` | OPERATIONS | live checks | SPECIALIST | MOVE_UNDER:Advanced Monitoring |
| Review Import History | `/review-sync-runs` | OPERATIONS | sync runs | SPECIALIST | MOVE_UNDER:Advanced Monitoring |
| AI Draft Rules | `/ai-reply-settings` | RESPOND CONFIG | reply settings | SETTINGS | MOVE_UNDER:Settings |
| Business Facts | `/location-growth-plans` | PROFILE/CONTENT | growth plans | SECONDARY | CONTEXTUAL_ONLY (Profile/Posts) |
| Business Type Defaults | `/industry-onboarding-settings` | SETUP CONFIG | onboarding settings | SETTINGS | MOVE_UNDER:Settings |
| Review Reply Approvals | `/review-reply-approvals` | RESPOND | approvals | SECONDARY | CONTEXTUAL_ONLY (Reviews) |
| Review Reply Drafts | `/review-reply-drafts` | RESPOND | drafts | SECONDARY | CONTEXTUAL_ONLY; **500 defect** |
| Review Request Recipients | `/review-request-recipients` | GET REVIEWS | recipients | SECONDARY | CONTEXTUAL_ONLY (Review Requests) |
| Review Request Templates | `/review-request-templates` | GET REVIEWS | templates | SETTINGS | MOVE_UNDER:Review Requests |
| Review Request Sending Settings | `/review-request-sending-settings` | GET REVIEWS | sending settings | SETTINGS | MOVE_UNDER:Review Requests |
| Event Source Research | `/location-seo-event-opportunities` | CONTENT | event opportunities | MERGE_CANDIDATE | MERGE_INTO:Google Posts |
| Local Event Post Ideas ×2 | `/location-seo-event-post-ideas`, `/local-event-post-ideas-page` | CONTENT | event ideas | NEAR_DUPLICATE | MERGE_INTO:Google Posts |
| Location SEO Event Posts | `/location-seo-event-posts` | CONTENT | event posts | MERGE_CANDIDATE | MERGE_INTO:Google Posts |
| Social Accounts | `/social-destinations` | CONNECT | social destinations | SECONDARY | CONTEXTUAL_ONLY (Location) |
| Add Location / Connect Google | `/locations/add-from-google` | CONNECT | location resource | SECONDARY | CONTEXTUAL_ONLY (Locations) |
| Workspace Settings | `/tenant-settings` | ACCOUNT | SaaSykit tenancy | ACCOUNT | account area |
| My Profile / 2FA | user menu | ACCOUNT | SaaSykit Breezy | ACCOUNT | account area |
| Create Workspace | `/create-workspace` | ACCOUNT | SaaSykit tenancy | ACCOUNT | account area (403 here) |
| Roles / Teams | `/roles`, `/teams` | ACCOUNT | SaaSykit | ACCOUNT | 403 for this tenant |
| Referrals / Referral Rewards | `/referrals`, `/referral-rewards` | GROWTH PROOF | referrals | SPECIALIST | 403 / feature-gated |

---

## 7. Duplication matrix (material pairs only)

| A | B | OVERLAP | Shared job | Shared data | Shared actions | Key difference | Customer confused? |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Dashboard | Overview | HIGH | state + reporting | reviews/rating/location metrics | read | Overview = legacy 1d/7d/… matrices, 10 tables; Dashboard = 4 KPIs + 2 charts | **YES** (both say "Dashboard") |
| Dashboard | HQ Intelligence | MEDIUM | portfolio state | location metrics, priorities | read, drill | HQ adds peer benchmarks + org issues | YES (multi-location) |
| Overview | HQ Intelligence | HIGH | portfolio analytics | location scorecards | read | HQ = narrative priorities; Overview = metric wall | YES |
| Your summary | Monthly review | MEDIUM | proof of value | weekly/monthly briefs, outcomes | read | time horizon weekly vs monthly | YES (mild) |
| Your summary | HQ Reports | MEDIUM | recurring report | portfolio brief | read | Reports resource vs summary page | YES |
| Monthly review | HQ Reports | MEDIUM | recurring report | value metrics | generate/read | monthly vs weekly cadence | YES |
| Reviews | Reportable Reviews | HIGH | handle reviews | review rows + policy analysis | analyze, report | reportability subset | YES |
| Reviews | Risk Alerts | HIGH | handle reviews | review rows, risk flag | resolve/dismiss | risk subset | YES |
| Reviews | Reply Drafts/Approvals | HIGH | reply workflow | drafts/approvals | approve/publish | hidden workflow pages | NO (hidden) |
| Alerts | Risk Alerts | HIGH | attention inbox | alert records | acknowledge/resolve | platform vs review-risk source | **YES** |
| Alerts | Greplio Notifications | MEDIUM | attention/notification | deliveries vs alerts | mark read | in-app finding vs delivery log | YES |
| Alerts | Dashboard "Needs you" | HIGH | what needs me | priority findings | open | inbox vs summary | YES |
| Google Profile Health | Suggestions | HIGH | improve profile | profile findings, SEO suggestions | plan/complete | health = completeness; suggestions = SEO/quality | YES |
| Google Profile Health | Growth & Issues | MEDIUM | profile/ops findings | findings, issues | resolve | profile vs operational loop | YES |
| Suggestions | Growth & Issues | MEDIUM | findings→actions | suggestions/issues | resolve | wording only | YES |
| Google Posts | Ideas & Sources | HIGH | content pipeline | ideas/sources | add idea, prepare post | source vs output | YES |
| Google Posts | Local Event ideas (×3) | HIGH | content pipeline | event ideas/posts | generate draft | local/seasonal variant | YES |
| Google Posts | Google Content hub | NEAR_DUPLICATE | content pipeline | same 3 areas | links only | hub page superseded | NO (hidden) |
| Customer Data Sources | Review Sources | MEDIUM | connect sources | connection/source records | add/revoke/map | generic vs review-specific | YES |
| Setup & Go-Live | Setup Greplio | HIGH | onboarding | checklist/steps | read/configure | activation console vs doc page | **YES** |
| Setup & Go-Live | Dashboard onboarding widget | MEDIUM | onboarding | checklist | start | inline vs full page | YES |
| Staff Tasks | Growth & Issues | MEDIUM | operations | tasks, issues | assign/complete | generic task list vs issue loop | YES |
| Staff Tasks | Dashboard Needs You | MEDIUM | needs me | priority items | open | inbox vs list | YES |
| Locations | Location Groups | MEDIUM | multi-location | location records | group, assign | flat list vs grouping+RBAC | NO |
| Locations | Overview scorecards | MEDIUM | per-location state | location metrics | read | table vs matrix | YES |
| Trust & Activity | Advanced Monitoring | MEDIUM | operations/audit | lifecycle + sync records | read | business-facing vs diagnostics | YES (mild) |

**NAV_ALIAS_OR_DUPLICATE:** Overview→Dashboard naming; `google-content` hub →
Google Posts; Local Event Post Ideas page → Location SEO Event Post Ideas
resource; Reply Approvals/Drafts → Reviews; Reportable Reviews/Risk Alerts →
Reviews; Business Facts → Google Profile Health/Suggestions; Review Request
Recipients/Templates/Sending Settings → Review Requests; Google Profile
Data/Data Updates/Live Checks → Google Profile Health/Advanced Monitoring.

---

## 8. Domain audits

### 8.1 Reviews domain

| Surface | Trigger record | User does | Subset of Reviews? | Needs own page? | Could live inside Reviews |
| --- | --- | --- | --- | --- | --- |
| Reviews | synced `reviews` rows | analyze, draft reply, approve, publish | — (canonical) | yes | — |
| Review Reply Drafts (hidden) | `review_reply_drafts` | review AI draft | yes (per review) | no | yes (review slide-over) |
| Review Reply Approvals (hidden) | `review_reply_approvals` | approve/reject magic link | yes | no | yes |
| Reportable Reviews | `review_reportability_analyses` | assess policy, report manually | yes | no | yes (tab/filter) |
| Risk Alerts | `review_risk_alerts` | resolve/reopen/dismiss | yes | no | yes (filter) |
| Alerts | `greplio_alerts` | acknowledge/resolve/dismiss | partly | maybe | per-domain filters |
| Staff Tasks | `reputation_tasks` | assign/complete | partly | no | yes (task drawer) |
| Growth & Issues | outcome/summary service | read/resolve | partly | yes (ops) | partly |

Reviews is the canonical review surface; four sibling pages are views of the
same review records. Alerts / Risk Alerts / Greplio Notifications are three
different "inbox" concepts over overlapping findings.

### 8.2 Google profile domain

- **Canonical:** `Google Profile Health` (what is wrong/missing/stale).
- **Findings/actions:** `Suggestions` (SEO + quality suggestions with
  plan/complete/dismiss), `Growth & Issues` (operational loop), `Business Facts`
  (hidden per-location fact plans), `AI Draft Rules` (hidden reply config).
- **Sources/configuration:** `Customer Data Sources`, `Social Accounts`,
  `Google Profile Data` + `Google Profile Data Updates` + `Google Live Checks`
  (hidden history/diagnostics).
- Overlap: Profile Health vs Suggestions is the highest-value merge (same
  finding → same fix); Growth & Issues is the outcome loop.

### 8.3 Google Posts domain

- **Daily workflow:** `Google Posts` (create/schedule/approve/publish).
- **Inputs/sources:** `Ideas & Sources`, `Business Facts`, `Brand Voice`,
  local/seasonal pipeline (`Event Source Research`, `Local Event Post Ideas`
  ×2, `Location SEO Event Posts`), `Suggestions`.
- **Configuration:** `Brand Voice`, `Autonomy`, `Customer Data Sources`.
- **Hidden hub:** `Google Content` renders Sources / Suggestions / Posts and is
  the superseded older entry point.
- Six surfaces exist for "what content is coming"; only Google Posts is the
  customer workflow.

### 8.4 Review growth domain

- `QR Review Assets` (print/signage), `Review Requests` (campaigns), plus
  hidden `Recipients`, `Templates`, `Sending Settings`, `Review Sources` /
  `Customer Data Sources` config, and public opt-out/tracked-link routes.
- Normal customer needs **one** "Get more reviews" job: assets + campaign +
  send + result. Today it is 1 primary + 3 hidden pages + 2 config pages.
- Compliance guardrails (consent/suppression/opt-out) already exist and must be
  preserved in any consolidation.

### 8.5 Team domain

- SaaSykit: tenancy, users, invitations, teams, roles, permissions.
- Greplio adds: `Staff Tasks`, `Staff Schedules`, location access levels
  (`Manage Location Access`), notification recipients, `Location Groups`
  (regional manager scoping).
- `Staff Schedules` has one row on the reference tenant and is not connected to
  any customer job in the sidebar story.

### 8.6 Reporting domain

| Surface | Horizon | Audience | Unique content |
| --- | --- | --- | --- |
| Dashboard | live + 7/30/90 | owner | at-a-glance status, KPIs, 2 charts, value, attention |
| Your summary | weekly | owner | what changed / prepared / needs you / after |
| Monthly review | monthly | owner/renewal | value delivered, renewal proof |
| HQ Reports | weekly | HQ | portfolio recurring report |
| HQ Intelligence | live/weekly | HQ | portfolio priorities + peer benchmarks |
| Overview | rolling periods | power user | 1d/7d/3m/6m/12m metric matrices |
| Trust & Activity | event history | owner/audit | factual lifecycle log |

Seven reporting surfaces for three real audiences (owner, HQ, auditor).

### 8.7 Multi-location domain

- **Single-location needs:** Dashboard, Reviews, Profile Health, Posts, Review
  Requests, Monthly review, Settings. HQ/Portfolio concepts must stay hidden
  (already gated: `HQ Intelligence` and `Location Groups` require >1 accessible
  location).
- **Multi-location adds:** an all-locations view, per-location comparison,
  grouping/RBAC, portfolio report.
- Today these sit across Locations, Location Groups, HQ Intelligence, HQ
  Reports, Overview, and the Dashboard's own all-locations table.

### 8.8 Alert / notification domain — current code-based definitions

| Term | Backing model/table | Meaning in code | Current / pending | Actionable |
| --- | --- | --- | --- | --- |
| Greplio Alert ("Alerts") | `greplio_alerts` | platform finding needing acknowledge/resolve/dismiss | mixed | yes |
| Risk Alert | `review_risk_alerts` | risky-review finding opened by the manager | pending | yes |
| Reportable Review | `review_reportability_analyses` | policy-based reportability assessment | analysis | yes (manual report) |
| Staff Task | `reputation_tasks` | assigned work item | pending | yes |
| Notification | `alert_notification_deliveries` | delivery log of a notification (informational) | historical | no |
| Needs You | Dashboard priority composition (NBA/attention) | top findings needing the owner now | current | yes |
| Issue | `Growth & Issues` summary over alerts/tasks/outcomes | aggregated operational loop | mixed | yes |
| Outcome | `GreplioOutcomeIntelligenceService` | verified result after an action | historical | no |

Five words — finding, alert, risk, notification, issue — describe overlapping
records. This is a primary source of customer confusion.

### 8.9 Settings domain

- Initial setup: `Setup & Go-Live`, `Setup Greplio`, Business Type Defaults
  (hidden), Customer Data Sources, Review Sources, Social Accounts.
- Rare configuration: Brand Voice, Autonomy, Notification Preferences, AI Draft
  Rules (hidden).
- Ongoing operating control: nothing separate (autonomy + preferences cover it).
- Advanced/specialist: Advanced Monitoring, Trust & Activity.

### 8.10 Billing / account domain (SaaSykit)

- `Plan And Usage` (Greplio wrapper over entitlements: plan, capabilities,
  usage), `Subscriptions`, `Orders`, `Payments` — four prominent sidebar
  destinations in a collapsed group.
- SaaSykit remains canonical for subscription lifecycle, checkout, invoices and
  payment-provider flows (`/checkout/*`, `/subscription/*`, `/invoice/*`).
- None of these four is a daily product job; they are account detail pages.

### 8.11 Documentation / demo domain

- `Setup Greplio` = onboarding guide (overlaps `Setup & Go-Live`).
- `How Greplio Works` = product help (overlaps inline "How it works?").
- `Explore the demo` = sales/prospect surface (sample tenant `bb63457c…`).

These belong in a help/account area, not as a product group competing with
Reputation/Growth.

---

## 9. SaaSykit boundary

**SAASYKIT_OWNED_SURFACES:** authentication, login/registration, password and
email verification, `/checkout/*`, `/subscription/*`, `/invoice/*`,
`/plan/start`, `Orders`, `Subscriptions`, `Payments` (Transactions), `Users`,
`Invitations`, `Teams`, `Roles`, Workspace Settings (tenant settings), My
Profile, 2FA/recovery codes, create-workspace, tenant switching.

**GREPLIO_OWNED_SURFACES:** Dashboard, Overview, Locations, Google Profile
Health, Google Posts, Local Visibility, Reviews and all review sub-resources,
Review Requests (assets/campaigns/recipients/templates/sending settings),
Review Sources, Customer Data Sources, Social Accounts, Staff Tasks/Schedules,
Location Groups, HQ Intelligence, HQ Reports, Your summary, Monthly review,
Growth & Issues, Suggestions, Ideas & Sources, SEO event pipeline, Trust &
Activity, Advanced Monitoring, Alerts, Greplio Notifications, Risk Alerts,
Autonomy, Brand Voice, Notification Preferences, Setup & Go-Live, Setup
Greplio, How Greplio Works, demo, Agency panel.

**MIXED/CUSTOMIZED:** `Plan And Usage` (Greplio page over SaaSykit billing +
Greplio entitlements), `Users`/`Invitations` (SaaSykit resources with Greplio
location-access customization), `TenantSettings` (SaaSykit tenancy + Greplio
location/provider settings), dashboard `Billing` group (SaaSykit resources
surfaced as a Greplio product group).

---

## 10. Customer-journey traces (click depth from Dashboard)

| Job | Path today | Clicks | Friction |
| --- | --- | --- | --- |
| Reply to a review | Dashboard → Reviews → open review → reply slide-over → generate draft → approve → publish | 3–5 | reply approvals/drafts also exist as separate pages |
| Approve a Google Post | Dashboard → Google Posts → row action → schedule/publish | 3 | content hub + 3 event surfaces nearby |
| Understand a profile issue | Dashboard → Google Profile Health → read | 1–2 | same finding also in Suggestions / Growth & Issues |
| Create a QR code | Dashboard → More → QR Review Assets → New → Download PDF | 3–4 | review-link field lives in Settings |
| Send a review request | Dashboard → More → Review Requests → Create campaign → import leads → send | 4–5 | recipients/templates/settings are separate pages |
| Invite a teammate | Dashboard → Team Management (collapsed) → Invitations → New | 3 | Users vs Invitations split |
| View monthly report | Dashboard → Reports → Monthly review → open record | 3 | four reporting destinations |
| Find weakest location | Dashboard attention block (0) / Locations → view (2) / HQ Intelligence (1) / Overview matrix | 0–2 | four places answer the same question |

**Dead ends / confusing steps:** `Explore the demo` switches tenant without a
visible way back inside the same group; `HQ Reports` vs `Your summary` needs
reading to understand; `Overview` is titled "Dashboard"; `Google Content` and
the local-event pages are unreachable from navigation but still indexed by URL.

---

## 11. Terminology audit

| Term | Current meaning | Confusion | Overlaps with |
| --- | --- | --- | --- |
| Overview | legacy analytics matrix | titled "Dashboard" | Dashboard, HQ Intelligence |
| Summary | weekly brief (`Your summary`) | vs Monthly review / HQ Reports | Report, Review |
| Report | Monthly review, HQ Reports, Weekly reports | three report products | Summary |
| HQ | portfolio intelligence + reports + groups | HQ appears in 3 groups | Portfolio, Location Groups |
| Growth | nav group + "Growth & Issues" + review growth | one word, three meanings | Local Visibility, Posts |
| Suggestion | SEO suggestion records | vs Profile Health findings | Issue, Recommendation, Idea |
| Issue | Growth & Issues aggregate | vs Alert / Risk / Task | Alert, Risk, Task |
| Risk | risky-review findings | vs Reportable Review | Alert, Reportable |
| Alert | platform alert inbox | vs Risk Alerts, Notifications | Risk, Notification, Needs You |
| Task | staff task records | vs Needs You | Issue, Alert |
| Notification | delivery log | vs Alert | Alert, Preferences |
| Source | data connections, review sources, content sources, event sources | one word, four features | Customer Data Sources, Review Sources, Ideas & Sources |
| Monitoring | Advanced Monitoring + monitoring status + monitoring settings | operator vs customer meaning | Trust & Activity |
| Trust | Trust & Activity log | reads like compliance | Activity, Audit |
| Autonomy | what may run automatically | technical term for owners | Approval, Settings |

---

## 12. Counter / badge audit (live, tenant 2)

No sidebar badges are rendered (Step24A.1 removed them). Counts below are the
in-page table totals a customer sees after opening each page:

| Surface | Count shown | Represents | Current vs historical | Actionable |
| --- | --- | --- | --- | --- |
| Alerts | 472 | filtered `greplio_alerts` | mixed (548 raw) | yes |
| Reviews | 106 suggested replies ready | actionable reply drafts | current | yes |
| Reportable Reviews | 168 analyses (7 rows visible) | policy analyses | mixed | partly |
| Risk Alerts | 81 | unresolved risky-review findings (197 raw) | pending | yes |
| Staff Tasks | 326 | all task records | mixed | partly |
| Greplio Notifications | 2,619 | delivery log | historical | no |
| Review Import History | 394 | sync runs | historical | no |
| Google Profile Data Updates | 405 | profile sync runs | historical | no |
| Google Live Checks | 39 pages | sampled checks | historical | no |

The bloat is **historical/volume counts presented inside pages**, not nav
badges. Any future badge must represent *current attention*, not table size.

---

## 13. Automation vs page

| Capability | Value mostly delivered by | Primary page warranted? |
| --- | --- | --- |
| Review sync + risk detection | background jobs + Dashboard Needs You | no (Reviews filters) |
| Profile health checks | background + Profile Health | yes (findings) |
| Content/posts generation | background + Google Posts approval | yes (approval) |
| Reply drafting | background + Reviews | no (inside review) |
| Review request sending | background pipeline + campaign page | yes (campaign control) |
| Outcome/trust recording | background only | no (report/history) |
| Notification delivery | background | no (preferences only) |
| Monitoring/sync history | background | no (advanced/settings) |

---

## 14. Role-based need

| Surface | Owner | Location mgr | HQ mgr | Marketing | Agency | Admin |
| --- | --- | --- | --- | --- | --- | --- |
| Dashboard | H | H | M | M | M | L |
| Locations | H | M | H | L | H | M |
| Reviews | H | H | M | M | M | L |
| Google Profile Health | H | M | M | H | M | L |
| Google Posts | H | M | M | H | H | L |
| Local Visibility | M | L | H | M | H | L |
| Review Requests / QR | M | H | M | M | M | L |
| Reports (Summary/Monthly/HQ) | H | L | H | L | M | L |
| Overview / HQ Intelligence | L | L | H | L | M | L |
| Team (Users/Invitations/Tasks) | M | M | H | L | M | L |
| Settings | M | L | M | L | M | M |
| Billing | H | L | H | L | H | M |
| Help/Demo | SU | L | SU | L | SU | SU |

---

## 15. KISS tests

**Single-location owner (e.g. one dentist), normal month:** Dashboard, Reviews,
Google Profile Health, Google Posts, Review Requests, Monthly review, Settings.
Currently visible but rarely needed: Overview, HQ Intelligence, Location
Groups, HQ Reports, Local Visibility, Staff Schedules, Customer Data Sources,
Review Sources, Trust & Activity, Advanced Monitoring, Reportable Reviews, Risk
Alerts, Greplio Notifications, Alerts, Ideas & Sources.

**20-location company additionally needs:** an all-locations comparison,
per-location drill-down, grouping/RBAC, portfolio report. It does **not** need
every specialist surface promoted; Suggestions, the SEO event pipeline, Staff
Schedules and sync history are detail/config, not HQ navigation.

**$999/month sales-promise test** ("we monitor Google, protect reputation,
prepare replies, improve profiles, keep Google active, generate more reviews,
coordinate approvals, show results"): Dashboard, Reviews, Google Profile
Health, Google Posts, Review Requests, Locations, Reports and Team/Settings map
1:1. Surfaces that **cannot** be explained by that promise and therefore must
not be primary: Overview, Ideas & Sources, Suggestions, Growth & Issues, Staff
Tasks, Staff Schedules, Trust & Activity, Advanced Monitoring, Customer Data
Sources, Review Sources, Greplio Notifications, Reportable Reviews, Risk
Alerts, Alerts, local-event pipeline.

---

## 16. Customer mental model (recommendation only)

```
HOME / DASHBOARD            live status, KPIs, trends, needs-you, value
LOCATIONS                   connect, monitor, per-location detail
REPUTATION                  Reviews (+ profile health inside)
GOOGLE PRESENCE / GROWTH    Profile + Posts (+ local visibility)
GET MORE REVIEWS            QR assets + review requests
REPORTS                     weekly summary + monthly value (+ HQ for multi)
TEAM                        people, access, tasks
SETTINGS                    setup, autonomy, brand voice, notifications,
                            monitoring, sources, help
[account area]              plan, billing, orders, payments, profile
```

Eight product destinations + one account area, derived from existing
capabilities only.

---

## 17. Current flow vs future flow

CURRENT (with the real pages under each phase):

```
CONNECT      Locations, Connect Google, Add from Google, Social Accounts,
             Customer Data Sources, Review Sources, Setup & Go-Live,
             Setup Greplio, Business Type Defaults
MONITOR      Dashboard, Overview, HQ Intelligence, Advanced Monitoring,
             Google Live Checks, Google Profile Data (Updates), Review Import
             History, Trust & Activity, Local Visibility
FIND         Alerts, Risk Alerts, Reportable Reviews, Suggestions,
             Growth & Issues, Profile Health, Needs You, Greplio Notifications
PREPARE      Reviews (drafts), Review Reply Drafts, Google Posts,
             Ideas & Sources, event posts/ideas, Business Facts, Brand Voice
APPROVE      Review Reply Approvals, Autonomy, Google Posts scheduling
ACT          Review Requests, QR assets, publish reply/post, Staff Tasks
VERIFY       Growth & Issues, Outcomes, Trust & Activity, trust records
REPORT       Dashboard, Your summary, Monthly review, HQ Reports, HQ
             Intelligence, Overview, Weekly reports
```

FUTURE HYPOTHESIS (existing capabilities only):

```
SET UP       Locations
MONITOR      Dashboard  (needs-you + health + trends)
ACT          Reviews · Google Presence (Profile + Posts + local visibility)
GROW         Get more reviews (QR + requests)
REPORT       Reports (weekly summary + monthly value; HQ variant)
COORDINATE   Team + Settings (access, autonomy, notifications, sources, help)
```

---

## 18. If only 8 destinations survived (thought experiment)

1. **Dashboard** — absorbs Overview's matrices as drill-down, absorbs HQ
   Intelligence for multi-location, absorbs Needs You/Alerts.
2. **Locations** — absorbs Location Groups, Add/Connect, per-location detail,
   Social Accounts.
3. **Reviews** — absorbs Reply Drafts/Approvals, Reportable Reviews, Risk
   Alerts, review-related Alerts, contextual Staff Tasks.
4. **Google Profile** — absorbs Google Profile Health, Suggestions, Business
   Facts, Google Profile Data history.
5. **Google Posts** — absorbs Ideas & Sources, the local/seasonal event
   pipeline, contextual Brand Voice, the Google Content hub.
6. **Get More Reviews** — absorbs QR Review Assets, Review Requests,
   Recipients, Templates, Sending Settings, Review Sources.
7. **Reports** — absorbs Your summary, Monthly review, HQ Reports, HQ
   Intelligence reporting, Weekly reports; Overview becomes an advanced view.
8. **Settings** — absorbs Setup & Go-Live, Setup Greplio, Autonomy, Brand
   Voice, Notification Preferences, Advanced Monitoring, Alerts/Notifications
   center, Trust & Activity, sources, How Greplio Works.

Not counted: account/billing (Plan, Orders, Subscriptions, Payments, Users,
Invitations) — an account area, not product navigation — and the prospect-only
demo/help surfaces.

---

## 19. Browser audit (real Chromium, DEV, tenant 49d2c5a6…)

All 78 dashboard routes were loaded: statuses 200 / 403 (gated) / 405
(form-only routes probed with GET) / one 500. Console errors were the expected
403/405 gated responses plus Debugbar header warnings on the Add Location page;
the single page error came from the Paddle payment-details page.

| Route | Status | Title (h1) | Purpose | State |
| --- | --- | --- | --- | --- |
| `/` | 200 | Dashboard | executive cockpit | active |
| `/overview` | 200 | Dashboard | legacy matrices (10 tables, 175 rows) | **duplicate title** |
| `/locations` | 200 | Locations | location list + sync | active |
| `/reviews` | 200 | Reviews & A.I. Suggested Replies | review workflow | active |
| `/google-profile-health` | 200 | Google Profile Health | profile findings | active |
| `/google-posts` | 200 | Google Posts | post workflow | active |
| `/local-visibility` | 200 | Local Visibility | sampled search visibility | active |
| `/monthly-value-reviews` | 200 | Monthly Greplio reviews | monthly proof | 1 record |
| `/customer-summary` | 200 | Your Greplio summary | weekly brief | active |
| `/weekly-reports` | 200 | HQ Reports | portfolio report | 10 rows |
| `/hq-intelligence` | 200 | HQ Intelligence | portfolio priorities | active |
| `/location-groups` | 200 | Location Groups | grouping + RBAC | empty |
| `/customer-data-connections` | 200 | Customer Data Connections | source config | 1 row |
| `/reputation-source-locations` | 200 | Reputation Source Locations | review source map | empty |
| `/reputation-tasks` | 200 | Staff Tasks | task list | 326 |
| `/review-request-assets` | 200 | QR Review Assets | QR/signage | 3 |
| `/review-request-campaigns` | 200 | Review Requests | campaigns | 6 |
| `/trust-activity` | 200 | Greplio activity | lifecycle history | active |
| `/location-content-ideas` | 200 | Ideas & Sources | content sources | 1 |
| `/growth-and-issues` | 200 | Growth & Issues | ops/outcomes | active |
| `/location-seo-suggestions` | 200 | Suggestions | SEO actions | active |
| `/staff-working-schedules` | 200 | Staff Working Schedules | hours | 1 |
| `/greplio-alerts` | 200 | Alerts | alert inbox | 472 |
| `/review-reportability-analyses` | 200 | Reportable Reviews | policy analysis | 168 |
| `/alert-notification-deliveries` | 200 | Greplio Notifications | delivery log | 2,619 |
| `/review-risk-alerts` | 200 | Risk Alerts | risk findings | 81 |
| `/users`, `/invitations` | 200 | Users / Invitations | team access | active |
| `/setup-go-live` | 200 | Setup & Go-Live | activation console | active |
| `/setup-greplio` | 200 | Setup Greplio | setup guide | help |
| `/greplio-documentation` | 200 | How Greplio Works | product help | help |
| `/sales-demo` | 200 | Explore the Greplio demo | prospect demo | help |
| `/brand-voice-settings` | 200 | Brand Voice | voice config | 1 row |
| `/autonomy-settings` | 200 | Autonomy | auto-vs-approval | config |
| `/alert-notification-preferences` | 200 | Notification Preferences | delivery prefs | 34 |
| `/advanced-monitoring` | 200 | Advanced Monitoring | diagnostics | active |
| `/plan-and-usage` | 200 | Plan & Usage | entitlements | account |
| `/orders` | 200 | Orders | one-time purchases | empty |
| `/subscriptions` | 200 | Subscriptions | subscription | 1 |
| `/transactions` | 200 | Payments | payment history | 3 |
| `/review-reply-drafts` | **500** | Routing | error page | **defect** |
| `/roles`, `/teams`, `/referrals`, `/referral-rewards`, `/create-workspace`, `/location-monitoring-settings` | 403 | — | permission-gated | gated |

No horizontal overflow, no other 5xx, no provider calls and no AI calls were
observed during the walk.

---

## 20. Frequency / value summary

**Would a normal paying owner open this regularly?**

- EVERY_DAY: Dashboard, Reviews, Google Posts.
- WEEKLY: Your summary, Google Profile Health, Review Requests, Staff Tasks.
- MONTHLY: Monthly review, Local Visibility, QR assets.
- SETUP_ONLY: Locations, Setup & Go-Live, sources, Social Accounts, Business
  Type Defaults, Users/Invitations.
- RARELY: HQ Intelligence/Reports (multi-location only), Location Groups,
  Overview, Trust & Activity, Advanced Monitoring, Suggestions, Growth &
  Issues, Ideas & Sources, Staff Schedules, local-event pipeline, Alerts, Risk
  Alerts, Reportable Reviews, Greplio Notifications, Brand Voice, Autonomy,
  Notification Preferences, help/demo, Orders, Subscriptions, Payments.

**Strong-justification pass (distinct job + reasonably frequent + not better
inside another workflow):** Dashboard, Locations, Reviews, Google Profile
Health, Google Posts, Review Requests, one Reports entry, and Settings.
Everything else fails at least one of the three tests.

---

## 21. What the user's proposed 10-step flow missed

| Missing capability | Evidence | Classification |
| --- | --- | --- |
| Local visibility / SEO | Local Visibility page + Suggestions + SEO event pipeline + `LocalVisibilitySummaryService` | CORE (secondary nav) |
| Operational / connection health | Advanced Monitoring, connect/reconnect, sync runs, live checks, monitoring KPI | SETTINGS (advanced) |
| Outcome / verification of actions | Growth & Issues, `GreplioOutcomeIntelligenceService`, Trust & Activity | CORE (inside reports/ops) |
| Multi-location HQ + RBAC | HQ Intelligence, HQ Reports, Location Groups, location access | CORE (multi-location only) |
| Review reportability / policy | Reportable Reviews + policy cache + manual reporting | SECONDARY (inside Reviews) |
| Compliance for review requests | Sending settings, recipient suppression, opt-out route, consent guide | CORE (inside Review Requests) |
| Billing / account / entitlements | Plan & Usage, Orders, Subscriptions, Payments (SaaSykit) | ACCOUNT (not product nav) |
| Sources & data connections | Customer Data Sources, Review Sources, Social Accounts | SETTINGS |
| Help / documentation / demo | Setup Greplio, How Greplio Works, Explore the demo, inline "How it works?" | HELP |
| Audit / trust history | Trust & Activity, trust records | SECONDARY (Settings/Reports) |
| Content source ideas / brand voice | Ideas & Sources, Business Facts, Brand Voice | SETTINGS + inside Posts |
| Staff scheduling | Staff Schedules | SPECIALIST / value unproven |

No new capabilities were invented; every item above already exists in code.

---

## 22. Recommended next decision questions

1. Is **Overview** kept as an advanced analytics view, or folded into Dashboard
   drill-down? (Largest single duplication.)
2. Should **HQ Intelligence + HQ Reports** become one multi-location
   destination, or an HQ mode of Dashboard/Reports?
3. Do **Your summary + Monthly review + HQ Reports** become one "Reports"
   destination with weekly/monthly/portfolio tabs?
4. Do **Alerts + Risk Alerts + Greplio Notifications + Needs You** become one
   attention inbox with sources/filters?
5. Do **Reportable Reviews + Risk Alerts + Reply Drafts/Approvals** become
   filters/drawers inside Reviews?
6. Do **Suggestions + Business Facts** merge into Google Profile Health?
7. Does the **local/seasonal event pipeline** (3 hidden surfaces) merge into
   Google Posts?
8. Do **QR assets + Review Requests + Recipients/Templates/Sending Settings**
   become one "Get more reviews" workflow?
9. Should **Billing's four destinations** collapse to one account entry?
10. Should **Setup Greplio** merge into **Setup & Go-Live** and help content?
11. Fix or retire the **`review-reply-drafts` 500** before making Reviews the
    canonical reply surface?
12. What is the target **primary destination count** (evidence supports 7–8
    product destinations + account area)?

---

## 23. Footer

- NO_PRODUCT_IMPLEMENTATION: YES
- NAVIGATION_CODE_CHANGED: NO · PRODUCT_FEATURE_CODE_CHANGED: NO ·
  DATABASE_SCHEMA_CHANGED: NO
- PAGE_RENDER_AI_CALLS: 0 · PAGE_RENDER_PROVIDER_CALLS: 0 ·
  EXTERNAL_WRITES: 0
- Findings classification: `review-reply-drafts` 500 = DEFER (pre-existing,
  hidden surface); Overview duplicate title = DEFER; duplicate event-idea
  surfaces = DEFER. No BLOCKER found that blocks the next design step.
