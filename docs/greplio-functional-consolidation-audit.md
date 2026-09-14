# Greplio Step24D — Functional Consolidation Audit

KEEP vs MERGE vs CONTEXTUALIZE

RESEARCH ONLY. No product code, navigation, schema, feature, AI, provider or
external write was changed for this step.

- HEAD_BEFORE: `47e68346fae07691f37f2033b7ea1dacdff289a1`
- Branch: `greplio/original-product-evolution`
- Reference tenant: `49d2c5a6-157a-406a-a547-84cc376fd2c8` (multi-location,
  5 locations, LIVE) + demo tenant `bb63457c-3e69-49b5-bc77-38ab1abe82cd`.
- Evidence: page/resource classes, Blade/Livewire/Filament components, models,
  migrations, services, scheduled commands, real Chromium read-only walk of all
  current sidebar destinations, live record counts and page density.
- The sidebar grouping approved after the previous step is FROZEN and
  UNCHANGED by this document. (Those navigation edits remain uncommitted
  working-tree changes; this step adds no navigation change.)

---

## 1. Executive summary

The current 40 sidebar destinations are **not** 40 duplicates, and they are
**not** 8 giant workflows. They divide into four honest categories:

1. **Distinct customer workflows (24 keep standalone).** Dashboard, Locations,
   Reviews, Google Profile Health, Google Posts, Local Visibility, Review
   Requests, QR Review Assets, Your Summary, Monthly Review, HQ Reports, HQ
   Intelligence, Location Groups, Users, Invitations, Staff Tasks, Alerts,
   Setup & Go-Live, Plan And Usage, Brand Voice, Autonomy, Notification
   Preferences, How Greplio Works, Explore the demo (plus the three remaining
   SaaSykit account surfaces).
2. **Alternate views of one primary entity (consolidate as tabs/filters).**
   Risk Alerts and Reportable Reviews are two state machines over `Review`.
   Suggestions is the same `LocationSeoSuggestion` table as Google Posts
   (post types) plus profile-health rows.
3. **Configuration / inputs / diagnostics (move under a parent, keep route).**
   Ideas & Sources, Review Sources, Customer Data Sources, Staff Schedules,
   Trust & Activity, Advanced Monitoring, Greplio Notifications.
4. **Superseded / instructional (deprecate or embed).** Overview is a legacy
   analytics wall titled "Dashboard"; Setup Greplio is an instructional setup
   guide whose functional twin already exists as Setup & Go-Live.

Evidence-backed headline findings:

- **Same model, two pages.** `GooglePostResource` and
  `LocationSeoSuggestionResource` both read `LocationSeoSuggestion`.
  Google Posts = `whereIn('suggestion_type', POST_TYPES)`; Suggestions =
  `where('suggestion_type','!=','event_post_draft')`. Suggestions is a superset
  of the Google Posts record set.
- **Same entity, two state machines.** `ReviewRiskAlert` and
  `ReviewReportabilityAnalysis` are `hasMany` children of `Review`, each with
  its own status lifecycle, and Reviews already links to both
  (`openRiskAlert`, `openReportability`) and already has an `is_risky` filter.
- **Overview is legacy.** It renders 12 stat cards + setup progress + at-risk
  scorecards + onboarding checklist (≈11,974 rendered characters) under the H1
  literally reading "Dashboard". Dashboard, HQ Intelligence and Your Summary
  already answer the same questions with canonical data.
- **Setup duplication is real but asymmetric.** Setup & Go-Live *performs*
  (readiness, bulk import, profile apply, activation, notification setup).
  Setup Greplio *explains* (checklist, "what you need first", "how Greplio
  works"). Only the instructional half is duplicated.
- **Greplio Notifications is more than a log.** It exposes
  mark read/unread/dismiss and a per-user unread count
  (`InAppNotificationService`), so it is also the in-app notification inbox,
  not only a delivery ledger.
- **Staff Schedules is used, not dead.** `AlertNotificationDispatcherService`
  reads `StaffWorkingSchedule` to gate notification delivery, so it is real
  configuration rather than a thin orphan page.

Recommendation shape: keep far more pages than the reverted Step24C design,
and target **8–10 clean consolidations**, of which only **2 are true
deprecations** (Overview, Setup Greplio).

---

## 2. Method, thresholds and evidence

### 2.1 Merge threshold (applied)

A merge is only recommended when **≥3 of 7** are true: same customer job, same
primary records/entities, same actions, same underlying services, same user
frequency, same decision, same workflow stage. Sharing vocabulary alone was
rejected as evidence.

### 2.2 Keep threshold (applied)

`KEEP_STANDALONE` requires a distinct customer objective AND meaningfully
different actions/data AND a customer-recognisable reason to visit
intentionally.

### 2.3 The simple question

"If this page vanished from the sidebar tomorrow, where would a customer
naturally expect to find everything it does?" A clear answer is consolidation
evidence; no clear answer is a keep signal. Answers are recorded in the
decision matrix.

### 2.4 Read-only browser evidence (Chromium, DEV, reference tenant)

| Page | Rendered chars | Records | Layout | Empty state | Density |
| --- | --- | --- | --- | --- | --- |
| Dashboard | 2,487 | 5 rows | KPIs + charts | no | HIGH |
| Locations | 842 | 5 | table | no | MEDIUM |
| Reviews | 3,849 | 10 | manager + table | no | HIGH |
| Google Profile Health | 1,759 | 0 | findings table | yes | MEDIUM |
| Risk Alerts | 5,066 | 10 | table | no | HIGH |
| Reportable Reviews | 3,394 | 9 | table (109 actions) | no | HIGH |
| Google Posts | 3,763 | 9 | manager + table | no | HIGH |
| Local Visibility | 5,091 | 0 | metric table | no | MEDIUM |
| Suggestions | 2,031 | 10 | table | no | MEDIUM |
| Ideas & Sources | 540 | 1 | table | no | LOW |
| Growth & Issues | 7,264 | 0 | report | yes | MEDIUM |
| Review Requests | 1,611 | 6 | workflow table | no | MEDIUM |
| QR Review Assets | 934 | 3 | table | no | MEDIUM |
| Your Summary | 1,258 | 0 | report | no | MEDIUM |
| Monthly Review | 371 | 1 | report index | no | LOW |
| HQ Reports | 1,358 | 10 | table | no | MEDIUM |
| Overview | 11,974 | 0 | legacy matrix (7 sections) | yes | HIGH (noisy) |
| HQ Intelligence | 5,454 | 0 | report | no | HIGH |
| Location Groups | 387 | 0 | config table | yes | LOW |
| Users | 523 | 2 | table | no | LOW |
| Invitations | 237 | 0 | table | no | LOW |
| Staff Tasks | 2,707 | 10 | table | no | HIGH |
| Staff Schedules | 407 | 1 | table | no | LOW |
| Alerts | 2,710 | 10 | table | no | HIGH |
| Trust & Activity | 255 | 0 | history | yes | LOW |
| Greplio Notifications | 2,290 | 10 | delivery table | no | MEDIUM |
| Setup & Go-Live | 1,897 | 0 | console | yes | MEDIUM |
| Customer Data Sources | 430 | 1 | connection table | no | LOW |
| Review Sources | 300 | 0 | mapping table | no | LOW |
| Brand Voice | 331 | 1 | config table | no | LOW |
| Autonomy | 1,509 | 0 | controls | no | MEDIUM |
| Notification Preferences | 1,767 | 10 | config table | no | MEDIUM |
| Advanced Monitoring | 806 | 0 | 4 status cards | no | LOW |
| Plan And Usage | 1,077 | 0 | billing | no | MEDIUM |
| Subscriptions | 289 | 1 | billing table | no | LOW |
| Payments | 352 | 3 | billing table | no | LOW |
| Orders | 165 | 0 | billing table | no | LOW |
| Setup Greplio | 4,672 | 0 | guide | no | MEDIUM |
| How Greplio Works | 2,436 | 0 | docs | yes | MEDIUM |
| Explore the demo | 1,244 | 0 | demo CTA | no | LOW |

Data volume is **not** customer value: Reportable Reviews exposes 109 actions
and Greplio Notifications logs delivery rows, but neither number alone justifies
a primary destination.

### 2.5 Automation coverage (scheduled commands)

Relevant schedulers: `greplio:monitor-daily`, `greplio:generate-location-seo-suggestions`,
`greplio:content-manager:automate`, `greplio:local-visibility:weekly`,
`greplio:review-growth-and-issues:refresh`, `greplio:customer-success:run`,
`greplio:monthly-value-review:run`, `greplio:send-weekly-reports`,
`greplio:advanced-monitoring-watchdog`, `greplio:operations:refresh`,
`greplio:send-overdue-task-reminders`, `greplio:portfolio-cycle:run`.
These prove the capabilities run without anyone opening the corresponding page.

---

## 3. Master decision matrix

Legacy column: `CAN_BE_DONE_ELSEWHERE` = can the customer's job be completed
from another existing page (YES / PARTLY / NO). `30D_OPEN` = does the capability
still run if the page is never opened for 30 days.

| PAGE | GROUP | CUSTOMER_JOB | PRIMARY_ENTITY | UNIQUE_ACTION | OVERLAP_WITH | CAN_BE_DONE_ELSEWHERE | 30D_OPEN | CURRENT_VALUE | RECOMMENDATION | TARGET_IF_MERGED | DISCOVERABILITY_PLAN | DISCOVERABILITY_RISK | IMPLEMENTATION_RISK |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Dashboard | — | Are we OK / what needs me / what changed | Tenant + Location rollup | read KPIs, deep links | Overview, HQ Intelligence, Your Summary | PARTLY | YES | HIGH | KEEP_STANDALONE | — | — | — | — |
| Locations | — | Which locations exist and are connected | Location | add/connect/sync | Location Groups, Overview | NO | YES | HIGH | KEEP_STANDALONE | — | — | — | — |
| Reviews | Reputation | Respond to reviews | Review | draft/approve/publish reply, report | Risk Alerts, Reportable Reviews, Reply Drafts | PARTLY | YES | HIGH | KEEP_STANDALONE | canonical Review workspace | — | — | — |
| Google Profile Health | Reputation | Find profile gaps | BusinessProfileSnapshot findings | read finding + recommended action | Suggestions (profile), Overview | PARTLY | YES | HIGH | KEEP_STANDALONE | — | — | — | — |
| Risk Alerts | Reputation | Triage risky reviews | ReviewRiskAlert | resolve/reopen/dismiss + AI triage | Reviews (`is_risky`, `openRiskAlert`) | YES | YES | MEDIUM | TAB_OR_FILTER_OF:Reviews | Reviews tab/filter | tab + count + dashboard deep link | MEDIUM | MEDIUM |
| Reportable Reviews | Reputation | Google-policy reportability | ReviewReportabilityAnalysis | mark reported, report status, copy note, export | Reviews (`openReportability`) | PARTLY | YES | MEDIUM | TAB_OR_FILTER_OF:Reviews | Reviews tab/filter | tab + review row action | MEDIUM | MEDIUM |
| Google Posts | Growth | Create/approve/publish posts | LocationSeoSuggestion (POST_TYPES) | compose, generate image, publish | Suggestions, Ideas & Sources | PARTLY | YES | HIGH | KEEP_STANDALONE | output workflow | — | — | — |
| Local Visibility | Growth | Where do we rank locally | LocalVisibility observation | read sampled positions | HQ Intelligence, Suggestions | NO | YES | MEDIUM | KEEP_STANDALONE | — | — | — | — |
| Suggestions | Growth | Opportunity queue | LocationSeoSuggestion (all non-event) | plan/complete/dismiss, prepare post | Google Posts (same model) | PARTLY | YES | MEDIUM | TAB_OR_FILTER_OF:Google Posts | Google Posts + Profile Health | post filter + profile section | MEDIUM | MEDIUM |
| Ideas & Sources | Growth | Maintain content inputs | LocationContentIdea | add/archive source | feeds Google Posts | YES | YES | LOW | CONTEXTUAL_LINK_FROM:Google Posts | Google Posts source panel | link from post composer | LOW | LOW |
| Growth & Issues | Growth | Recurring issues/outcomes | BusinessIssue + outcome signals | read/resolve | Alerts, Staff Tasks, Trust, Your Summary | PARTLY | YES | MEDIUM | NEEDS_MORE_EVIDENCE | lean Your Summary/Reports | outcome section in summary | MEDIUM | HIGH |
| Review Requests | Get More Reviews | Run review campaigns | ReviewRequestCampaign | import leads, send, track | growth loop, QR assets | NO | YES | HIGH | KEEP_STANDALONE | — | — | — | — |
| QR Review Assets | Get More Reviews | Printable review-link assets | ReviewRequestAsset | create/download PDF | Review Requests | PARTLY | YES | MEDIUM | KEEP_STANDALONE | — | — | — | — |
| Your Summary | Reports | Weekly proof + next step | WeeklyReport / summary facts | read brief | Dashboard, Monthly, HQ Reports | PARTLY | YES | HIGH | KEEP_STANDALONE | — | — | — | — |
| Monthly Review | Reports | Monthly value artifact | WeeklyReport (monthly) | read/export | Your Summary, HQ Reports | PARTLY | YES | HIGH | KEEP_STANDALONE | — | — | — | — |
| HQ Reports | Reports | Portfolio recurring report | WeeklyReport | generate | Your Summary, Monthly, HQ Intelligence | PARTLY | YES | MEDIUM–HIGH (multi) | KEEP_STANDALONE | — | — | — | — |
| Overview | Reports | Legacy analytics wall | many models | read | Dashboard, HQ Intelligence, scorecards | YES (most) | YES | LOW | DEPRECATE_CANDIDATE | Dashboard / HQ Intelligence | migrate unique bits, keep redirect | HIGH | MEDIUM |
| HQ Intelligence | Portfolio | Portfolio analysis | cross-location rollups | read, drill to location | Overview, Dashboard, HQ Reports | PARTLY | YES | HIGH (multi) | KEEP_STANDALONE | — | — | — | — |
| Location Groups | Portfolio | Grouping + scoped access | LocationGroup | create groups, assign access | Users/Settings | NO | PARTLY | MEDIUM | KEEP_STANDALONE | — | — | — | — |
| Users | Team | Workspace access | User | invite/manage | Invitations | NO | PARTLY | MEDIUM | ACCOUNT_SURFACE | — | — | — | — |
| Invitations | Team | Pending invitations | Invitation | invite/resend | Users | NO | PARTLY | LOW–MEDIUM | ACCOUNT_SURFACE | — | — | — | — |
| Staff Tasks | Team | Execute follow-up work | ReputationTask | create/assign/complete | Alerts, Growth & Issues, Needs You | PARTLY | YES (reminders) | MEDIUM–HIGH | KEEP_STANDALONE | — | — | — | — |
| Staff Schedules | Team | Working hours for notification gating | StaffWorkingSchedule | edit hours | Notification Preferences | YES | YES | LOW | SETTINGS_SUBPAGE | Notification Preferences section | section link, keep route | LOW | LOW |
| Alerts | Activity | Actionable findings inbox | GreplioAlert | acknowledge/resolve/dismiss | Risk Alerts, Notifications, Needs You | PARTLY | YES | MEDIUM–HIGH | KEEP_STANDALONE | canonical attention inbox | — | — | — |
| Trust & Activity | Activity | Factual audit history | GreplioTrustRecord | read | Advanced Monitoring, Your Summary | YES | YES | LOW | ADVANCED_DIAGNOSTIC | Advanced Monitoring / Reports | link from Advanced Monitoring | LOW | LOW |
| Greplio Notifications | Activity | Notification inbox + delivery log | AlertNotificationDelivery | mark read/unread/dismiss/retry | Alerts | PARTLY | YES | LOW–MEDIUM | MERGE_INTO:Alerts | Alerts → Deliveries tab | tab + unread badge + topbar | MEDIUM | MEDIUM |
| Setup & Go-Live | Settings | Readiness + activation | Tenant readiness | import, apply profile, activate | Setup Greplio | NO | NO | HIGH | KEEP_STANDALONE | functional setup console | — | — | — |
| Customer Data Sources | Settings | External data connections | CustomerDataConnection | add/revoke | Review Sources | PARTLY | YES | LOW | SETTINGS_SUBPAGE | Connections | one Connections page | LOW | MEDIUM |
| Review Sources | Settings | Map review platforms | ReputationSourceLocation | map source to location | Customer Data Sources | PARTLY (Google-primary) | YES | LOW | MERGE_INTO:Customer Data Sources | Connections | Connections → Review sources | LOW | MEDIUM |
| Brand Voice | Settings | How Greplio writes for us | BrandVoiceSetting | edit voice | Autonomy | NO | YES | MEDIUM | SETTINGS_SUBPAGE | — | — | — | — |
| Autonomy | Settings | What may run automatically | GreplioAutonomyPolicy | set per-capability modes | Notification prefs | NO | NO | MEDIUM–HIGH | SETTINGS_SUBPAGE | — | — | — | — |
| Notification Preferences | Settings | Which alerts reach me | AlertNotificationPreference | enable/test channels | Staff Schedules, Notifications | PARTLY | YES | MEDIUM | SETTINGS_SUBPAGE | — | — | — | — |
| Advanced Monitoring | Settings | Is monitoring working | sync runs / health | read diagnostics | Trust & Activity | NO | YES | LOW | ADVANCED_DIAGNOSTIC | — | — | — | — |
| Plan And Usage | Billing | Plan, capabilities, usage | Plan + entitlements | upgrade | Subscriptions | NO | YES | MEDIUM | ACCOUNT_SURFACE | SaaSykit canonical | — | — | — |
| Subscriptions | Billing | Manage subscription | Subscription | change/cancel | Orders, Payments | NO | YES | LOW–MEDIUM | ACCOUNT_SURFACE | SaaSykit canonical | — | — | — |
| Payments | Billing | Payment history | Transaction | view/download | Orders, Subscriptions | NO | YES | LOW | ACCOUNT_SURFACE | SaaSykit canonical | — | — | — |
| Orders | Billing | One-time purchases | Order | view | Payments | NO | YES | LOW | ACCOUNT_SURFACE | SaaSykit canonical | — | — | — |
| Setup Greplio | Help | Setup guide | Onboarding checklist | read + links | Setup & Go-Live | YES | NO | MEDIUM | MERGE_INTO:Setup & Go-Live | embedded guide section | embedded checklist + How Greplio Works link | MEDIUM | MEDIUM |
| How Greplio Works | Help | Product guide | Documentation | read | Setup Greplio | NO | YES | MEDIUM | HELP_SURFACE | — | — | — | — |
| Explore the demo | Help | See Greplio on a sample business | Demo tenant | open sample | sales demo only | NO | YES | LOW | HELP_SURFACE | — | — | — | — |

TOTAL_VISIBLE_DESTINATIONS: **40** (2 ungrouped + 38 across 10 frozen groups).

---

## 4. Domain analysis

### 4.1 Reviews cluster (Section 6)

Compared: Reviews, Risk Alerts, Reportable Reviews, Review Reply Drafts,
Review Reply Approvals, review-related Alerts, review-related Staff Tasks.

- All three visible surfaces key off `Review`:
  `Review hasMany riskAlerts`, `hasMany reportabilityAnalyses`,
  `hasOne latestRiskAlert`, `hasOne latestReportabilityAnalysis`.
- `ReviewResource` already contains a `SelectFilter::make('is_risky')` and row
  actions `openRiskAlert` and `openReportability`, i.e. the cross-links already
  exist in the canonical workspace.
- `ReviewRiskAlert` carries a distinct lifecycle (status resolve/reopen/dismiss,
  severity, AI triage summary) generated by the risk triage service.
- `ReviewReportabilityAnalysis` carries a distinct Google-policy lifecycle
  (status, recommended policy category, confidence, report status,
  `manually_reported_at`, CSV export, bulk analyze/reanalyze).
- `ReviewReplyDraftResource` and `ReviewReplyApprovalResource` are already
  hidden from navigation and are reached contextually from a Review.

Decision: Risk Alerts and Reportable Reviews are **filtered/augmented states of
a Review**, not independent workflows, but they own real sub-state machines.
Recommend `TAB_OR_FILTER_OF:Reviews` (preserve lifecycle exactly), not deletion.

Not lost by consolidating: risk triage model, severity, resolution state,
manager actions, reportability analysis, manual-report state, export.
Cost: Reviews becomes a heavier workspace; tab counts and permissions must be
kept equivalent to today's dedicated list queries.

REVIEWS_RECOMMENDATION: **KEEP Reviews canonical; make Risk Alerts and
Reportable Reviews first-class Reviews tabs/filters with counts and row
indicators. Keep Reply Drafts/Approvals contextual.**

### 4.2 Profile / SEO cluster (Section 7)

- Google Profile Health = "what is missing/wrong?" from
  `GoogleProfileHealthService` over latest Google profile data. Unique question.
- Suggestions = "what should I do?" but it is the same table (`LocationSeoSuggestion`)
  as Google Posts, mixing post types with `profile_optimization` / `photo` rows.
- Growth & Issues = "what problem/action/outcome is being tracked?" from
  `GrowthAndIssuesSummaryService` + `GreplioOutcomeIntelligenceService`, refreshed
  on schedule.
- Local Visibility = "where do I appear in local search?" from
  `LocalVisibilitySummaryService`, weekly scheduler, no overlap with the others.

Decision: Profile Health and Local Visibility are genuinely different questions
and stay. Suggestions does not deserve a third mental model; split it by record
type into Google Posts (post types) and Google Profile Health (profile types).

PROFILE_RECOMMENDATION: **KEEP Google Profile Health and Local Visibility
standalone; dissolve Suggestions into Google Posts + Google Profile Health;
move Growth & Issues to evidence-only pending a decided home.**

### 4.3 Google Posts / content cluster (Section 8)

Separation of concerns proven by code:

- OUTPUT WORKFLOW: Google Posts (`LocationSeoSuggestion::POST_TYPES`) with copy
  generation, image generation, publish and reconciliation.
- INPUT/SOURCE MANAGEMENT: Ideas & Sources (`LocationContentIdea`) consumed by
  `GooglePostCopyContextBuilder` and `LocationSeoSuggestionQueueService`.
- CONFIGURATION: Brand Voice.
- AUTOMATIC INTELLIGENCE: event opportunities/ideas/posts and suggestion
  generation (already hidden or scheduled).

Evidence: `GooglePostResource::getEloquentQuery()` =
`whereIn('suggestion_type', POST_TYPES)`; `LocationSeoSuggestionResource`
queries the same table excluding only `event_post_draft`. A normal customer does
not need to visit Ideas & Sources to get value; it is a source table.

CONTENT_RECOMMENDATION: **Google Posts stays the single content destination.
Suggestions becomes a Google Posts filter/tab. Ideas & Sources becomes a
contextual source panel reachable from Google Posts. Brand Voice stays in
Settings.**

### 4.4 Get More Reviews cluster (Section 9)

- Review Requests = active campaign workflow (`ReviewRequestCampaign` +
  recipients/templates/sending settings, all hidden contextual resources,
  scheduler `greplio:send-scheduled-review-request-campaigns`).
- QR Review Assets = persistent physical/digital asset workflow
  (`ReviewRequestAsset` + `ReviewRequestAssetScanEvent`, PDF/QR generation).
- Review Sources = review-platform mapping (`ReputationSourceLocation`), gated
  by the `multi_source_reputation` capability.

Decision: campaigns and QR assets share the objective but not the entity,
actions or lifecycle (campaign send pipeline vs printable asset library).
Merging them would not remove a mental model, it would remove a distinct tool.

REVIEW_GROWTH_RECOMMENDATION: **KEEP Review Requests and QR Review Assets as
two standalone pages inside Get More Reviews. Move Review Sources to
Connections/Settings.**

### 4.5 Reporting cluster (Section 10)

| Page | Horizon | Audience | Question | Persisted artifact | Unique history |
| --- | --- | --- | --- | --- | --- |
| Dashboard | now | owner | status + needs me | no | no |
| Your Summary | weekly | owner | what changed / what next | `WeeklyReport` brief | weekly brief |
| Monthly Review | monthly | owner | what value was delivered | monthly `WeeklyReport` | monthly artifact |
| HQ Reports | weekly/monthly | HQ | portfolio recurring report | `WeeklyReport` | multi-location history |
| Overview | ad-hoc | legacy | everything at once | no | no |
| HQ Intelligence | now | HQ | portfolio priorities | no | no |
| Growth & Issues | rolling | owner/HQ | issues + outcomes | yes | outcome timeline |
| Trust & Activity | history | owner/operator | what Greplio did | `GreplioTrustRecord` | audit history |

OVERVIEW specifically: it re-renders canonical metrics already served by
Dashboard (KPIs), HQ Intelligence (portfolio), Reports (artifacts) and the
location drill-down. Its H1 is "Dashboard" — a direct naming collision. No
unique persisted artifact and no unique action were found.

REPORTING_RECOMMENDATION: **KEEP Dashboard, Your Summary, Monthly Review, HQ
Reports, HQ Intelligence. DEPRECATE Overview after migrating any unique
scorecard/onboarding fragment. Trust & Activity is history, not reporting.**

### 4.6 Portfolio cluster (Section 11)

- Location Groups = configuration + scoped access (`LocationGroup`,
  `LocationGroupService`, `LocationAccessService`). Setup-frequency.
- HQ Intelligence = operational portfolio analysis; requires >1 accessible
  location (`canAccess`).
- HQ Reports = historical/reporting artifact.
- Dashboard all-location analytics = live status.

Four genuinely different roles (configure / analyse / report / monitor).

PORTFOLIO_RECOMMENDATION: **KEEP all four; they are not duplicates.**

### 4.7 Team cluster (Section 12)

- Users + Invitations are SaaSykit-standard access surfaces; keep.
- Staff Tasks = real operational workflow (`ReputationTask`,
  `ReputationTaskService`, `ReputationTaskEscalationService`,
  `greplio:send-overdue-task-reminders`, tasks fed by Business Issues and the
  Needs-You composition). Keep standalone.
- Staff Schedules: **exact usage references** —
  `app/Models/StaffWorkingSchedule.php`, table
  `staff_working_schedules`, and consumed at
  `app/Services/Greplio/AlertNotificationDispatcherService.php:301`
  (`StaffWorkingSchedule::query()->where('tenant_id',...)->where('user_id',...)->first()`,
  then `if ($schedule === null || ! $schedule->enabled) return true;`).
  So it gates notification quiet hours — real configuration, thin UI.

TEAM_RECOMMENDATION: **KEEP Users, Invitations, Staff Tasks. Move Staff
Schedules under Settings/Notification Preferences as a working-hours section.**

### 4.8 Activity cluster (Section 13)

- Alerts = actionable findings (`GreplioAlert`, acknowledge/resolve/reopen/
  dismiss, `viewReview` deep link). Broad alert-type inbox.
- Risk Alerts = review-specific risk child (Reviews cluster).
- Trust & Activity = factual audit history (`GreplioTrustRecordService`), no
  actions, low density.
- Greplio Notifications = per-user delivery inbox with read/unread/dismiss/retry
  (`InAppNotificationService::visibleDeliveriesQuery`, `unreadCount`,
  `markRead`, `markUnread`, `dismiss`).
- Dashboard Needs You = bounded composition (`GreplioNeedsYouService`, one NBA
  priority + up to 5 secondary + factual handling summary, zero writes on render).

So Alerts and Greplio Notifications are two layers of one attention concept
(finding vs its delivery/read state); Needs You is a dashboard projection of
both.

ACTIVITY_RECOMMENDATION: **KEEP Alerts as the canonical attention inbox;
consolidate Greplio Notifications as an Alerts → Deliveries tab with the unread
badge preserved. Move Trust & Activity to Advanced/history.**

### 4.9 Settings / connections cluster (Section 14)

- Setup & Go-Live = functional setup console.
- Customer Data Sources = `CustomerDataConnection` (customer-supplied feeds).
- Review Sources = `ReputationSourceLocation` (review-platform mapping), gated
  by `GreplioCapability::MULTI_SOURCE_REPUTATION` →
  `services.greplio.reputation_sources.yelp.enabled`.
- Social Accounts = hidden (`SocialDestinationResource`,
  `shouldRegisterNavigation = false`).
- Brand Voice, Autonomy, Notification Preferences = distinct configuration jobs.
- Advanced Monitoring = 4 operator diagnostics (Review Import History, Google
  Profile Data Updates, Google Live Checks, Policy Cache).

In the current Google-primary product state, Review Sources and Customer Data
Sources are two thin tables answering "what outside data do we trust?" with no
data migration required to present them under one Connections concept.

SETTINGS_RECOMMENDATION: **KEEP Setup & Go-Live, Brand Voice, Autonomy,
Notification Preferences. Merge Review Sources into a Connections page with
Customer Data Sources. Keep Advanced Monitoring as an advanced diagnostic.**

### 4.10 Setup duplication (Section 15)

Setup & Go-Live unique actions: readiness evaluation, bulk location import +
capacity, apply setup profile, activate, configure notifications, external
review-source readiness.

Setup Greplio unique content: onboarding checklist/progress, "What you need
first" (required/recommended/optional), "Google Business setup" link table,
"How Greplio works" narrative, links to Locations and Social Accounts.

Overlap: the Google-connection explanation, the location call-to-action, and
the "what to do next" guidance. All of Setup Greplio's useful content is
linkable/embeddable.

SETUP_RECOMMENDATION: **MERGE Setup Greplio into Setup & Go-Live as an
embedded "Setup guide" section; keep the general product guide as How Greplio
Works.**

### 4.11 Billing (Section 16)

Plan And Usage, Subscriptions, Payments, Orders map to `Plan`/entitlements,
`Subscription`, `Transaction`, `Order`. All SaaSykit-owned, none redundant.

BILLING_RECOMMENDATION: **KEEP as distinct SaaSykit account surfaces. Do not
redesign.**

### 4.12 Help (Section 17)

- Setup Greplio → new/onboarding customer (instructional) → embeds into Setup.
- How Greplio Works → existing customer reference → keep.
- Explore the demo → prospect/demo audience → keep.

HELP_RECOMMENDATION: **KEEP How Greplio Works and Explore the demo. Embed
Setup Greplio.**

---

## 5. Shared vs unique data and actions

Shared (evidence for consolidation):

- `LocationSeoSuggestion` — Google Posts + Suggestions (identical rows in a
  subset relationship).
- `Review` children — Risk Alerts + Reportable Reviews + Reply Drafts.
- `WeeklyReport` — Your Summary + Monthly Review + HQ Reports (same model,
  different generation cadence/scope).
- Alert vs delivery — `GreplioAlert` → `AlertNotificationDelivery`.
- Location data — Locations, Location Groups, HQ Intelligence, Overview,
  Dashboard.

Unique (evidence for keeping):

- `GoogleProfileHealthService` findings (Profile Health).
- `LocalVisibilitySummaryService` sampled positions (Local Visibility).
- `ReviewReplyDraft` human-approval/publish pipeline (Reviews).
- `ReviewRequestCampaign` send pipeline vs `ReviewRequestAsset` QR/PDF assets.
- `LocationContentIdea` content sources (input management).
- `ReputationTask` execution + escalation.
- `GreplioAutonomyPolicy`, `BrandVoiceSetting`, `AlertNotificationPreference`
  (distinct configuration decisions).
- SaaSykit billing entities.

---

## 6. Merge risk scoring

| Candidate | Discoverability risk | Implementation risk | Data/workflow risk | Reversibility |
| --- | --- | --- | --- | --- |
| Overview → Dashboard/HQ Intelligence | HIGH | MEDIUM | MEDIUM | EASY (redirect) |
| Risk Alerts → Reviews tab | MEDIUM | MEDIUM | LOW | EASY |
| Reportable Reviews → Reviews tab | MEDIUM | MEDIUM | LOW | EASY |
| Suggestions → Google Posts/Profile Health | MEDIUM | MEDIUM | LOW | MODERATE |
| Setup Greplio → Setup & Go-Live | MEDIUM | MEDIUM | LOW | EASY |
| Review Sources → Connections | LOW | MEDIUM | LOW | MODERATE |
| Greplio Notifications → Alerts tab | MEDIUM | MEDIUM | LOW | MODERATE |
| Ideas & Sources → contextual under Posts | LOW | LOW | LOW | EASY |
| Staff Schedules → Settings section | LOW | LOW | LOW | EASY |
| Trust & Activity → Advanced/history | LOW | LOW | LOW | EASY |

---

## 7. Top safe consolidations (ranked, not implemented)

1. **Risk Alerts + Reportable Reviews → Reviews tabs/filters.**
   Highest-evidence overlap (same entity, existing cross-links and filters).
2. **Overview → deprecate after fragment migration.**
   Superseded, no unique artifact, H1 collision with Dashboard.
3. **Setup Greplio → Setup & Go-Live embedded guide.**
   Instructional duplicate of a functional console.
4. **Suggestions → Google Posts (post types) + Google Profile Health (profile).**
   Same table as Posts, mixed mental model.
5. **Review Sources → Connections (with Customer Data Sources).**
   Two thin tables, one customer question.
6. **Greplio Notifications → Alerts (Deliveries tab).**
   Delivery/read layer of the same attention concept.
7. **Ideas & Sources → contextual source panel under Google Posts.**
   Input table, not a destination.
8. **Staff Schedules → Notification Preferences working-hours section.**
   Real config, thin standalone surface.
9. **Trust & Activity → Advanced/history.**
   Audit trail, no actions.

---

## 8. Strongly keep standalone

Dashboard, Locations, Reviews, Google Profile Health, Google Posts, Local
Visibility, Review Requests, QR Review Assets, Your Summary, Monthly Review, HQ
Reports, HQ Intelligence, Location Groups, Users, Invitations, Staff Tasks,
Alerts, Setup & Go-Live, Brand Voice, Autonomy, Notification Preferences, Plan
And Usage, Subscriptions, Payments, Orders, How Greplio Works, Explore the demo.

WHY_SEPARATE_PAGE_IS_BETTER (representative):

- **Reviews** — the only place a human approves and publishes a reply; the
  approval boundary is a product-safety rule and must stay obvious.
- **QR Review Assets vs Review Requests** — physical asset lifecycle vs send
  pipeline; different entities, actions and cadence.
- **Local Visibility** — the only place real sampled search positions are
  shown; not derivable elsewhere.
- **Staff Tasks** — execution + escalation + reminders; merging into a summary
  would remove assignment and completion.
- **Autonomy** — approval gates; burying it would weaken the human-in-the-loop
  guarantee.

---

## 9. Deprecation candidates

Only where functionality is obsolete/superseded (not merely rare):

1. **Overview** — superseded by Dashboard + HQ Intelligence + Reports;
   pre-migration parity check required; keep a redirect.
2. **Setup Greplio** — instructional content superseded by Setup & Go-Live plus
   How Greplio Works; keep a redirect.

---

## 10. Advanced / configuration candidates

- Advanced Monitoring (operator diagnostics) — stays a dedicated advanced page.
- Trust & Activity (audit history) — advanced/history.
- Customer Data Sources + Review Sources → Connections.
- Staff Schedules → Notification Preferences section.
- Ideas & Sources → Google Posts source panel.
- Greplio Notifications → Alerts Deliveries tab.

---

## 11. Exact conceptual merge blueprints

```
SOURCE: Risk Alerts
TARGET: Reviews
PRESERVE: risk model, severity, category, resolution state, AI triage summary, manager actions, history
SURFACE AS: Reviews "Risk" tab/filter, risk badge on review rows, risk section in review slide-over
OLD_ROUTE: keep route; redirect/embed decision deferred
CUSTOMER_LOSS: NONE (lifecycle and actions unchanged)
```

```
SOURCE: Reportable Reviews
TARGET: Reviews
PRESERVE: policy category, confidence, evidence, report status, manual-reported state, export
SURFACE AS: Reviews "Policy" tab/filter, row indicator, action from review row
OLD_ROUTE: keep route; redirect/embed decision deferred
CUSTOMER_LOSS: NONE
```

```
SOURCE: Suggestions
TARGET: Google Posts (post types) + Google Profile Health (profile types)
PRESERVE: type, priority, status, plan/complete/dismiss, prepare-post actions, export
SURFACE AS: Posts opportunity tab/filter; Profile Health recommendation rows
OLD_ROUTE: keep route; redirect/embed decision deferred
CUSTOMER_LOSS: LOW — only if profile rows are not surfaced in Profile Health
```

```
SOURCE: Overview
TARGET: Dashboard / HQ Intelligence
PRESERVE: any unique at-risk scorecard or onboarding fragment
SURFACE AS: migrate unique fragments first, then retire
OLD_ROUTE: redirect
CUSTOMER_LOSS: to be proven zero by a parity checklist before implementation
```

```
SOURCE: Setup Greplio
TARGET: Setup & Go-Live
PRESERVE: checklist/progress, required/recommended/optional guidance, Google setup links, how-it-works summary
SURFACE AS: "Setup guide" section inside Setup & Go-Live + link to How Greplio Works
OLD_ROUTE: redirect
CUSTOMER_LOSS: NONE
```

```
SOURCE: Review Sources
TARGET: Customer Data Sources (Connections)
PRESERVE: source mapping, capability gating, location scope
SURFACE AS: Connections → Review sources section/tab
OLD_ROUTE: keep/redirect decision later
CUSTOMER_LOSS: NONE
```

```
SOURCE: Greplio Notifications
TARGET: Alerts
PRESERVE: delivery rows, channel/status, read/unread, dismiss, retry, unread count
SURFACE AS: Alerts "Deliveries" tab + unread badge + topbar entry
OLD_ROUTE: keep/redirect decision later
CUSTOMER_LOSS: NONE (read-state semantics must be preserved exactly)
```

---

## 12. Recommended order of future changes

1. Overview parity audit → retire (highest confidence, clear supersession).
2. Reviews → add Risk and Policy tabs/filters (preserve lifecycles, add counts).
3. Google Posts → absorb Suggestions post types; add Profile Health recommendation rows.
4. Setup & Go-Live → embed Setup Greplio guide; retire Setup Greplio.
5. Connections → merge Review Sources with Customer Data Sources.
6. Alerts → add Deliveries tab; relocate Greplio Notifications.
7. Settings → fold Staff Schedules into Notification Preferences.
8. Advanced/history → relocate Trust & Activity.
9. Google Posts → surface Ideas & Sources contextually.
10. Revisit Growth & Issues with a dedicated evidence pass before touching it.

Each future step requires its own prompt, tests and browser QA. Nothing in this
list is implemented now.

---

## 13. Safety

PRODUCT_CODE_CHANGED: NO
NAVIGATION_CHANGED: NO
DATABASE_SCHEMA_CHANGED: NO
NEW_FEATURES: 0
AI_CALLS: 0
PROVIDER_CALLS: 0
EXTERNAL_WRITES: 0
MIGRATIONS_RUN: 0

NEXT: STOP. HUMAN DECISION REQUIRED BEFORE ANY MERGE.
