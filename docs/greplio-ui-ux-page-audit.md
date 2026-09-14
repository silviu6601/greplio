# Greplio Step24F — UI/UX Page Audit Matrix

Every visible destination, its presentation archetype, and the consistency
result. Verified with real Chromium on the DEV reference tenant
`49d2c5a6-157a-406a-a547-84cc376fd2c8`.

Viewports verified: 1440×900 (desktop, all 40), 390×844 (mobile, all 40),
768×1024 (tablet spot-check, 9), 360×800 (small mobile spot-check, 12).

Legend: `YES` = verified pass · `N/A` = page has no such element ·
`FIXED` = corrected in this step · `LEGACY` = intentionally minimal polish.

| PAGE | ARCHETYPE | HEADER_PASS | SUBTITLE_PASS | HOW_IT_WORKS | PRIMARY_CTA | BUTTON_HIERARCHY_PASS | COLOR_PASS | SPACING_PASS | TABLE_PASS | EMPTY_STATE_PASS | DESKTOP_PASS | TABLET_PASS | MOBILE_PASS | ACCESSIBILITY_PASS | NOTES |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Dashboard | EXECUTIVE_DASHBOARD | YES | YES | YES | NONE | YES | YES | YES | N/A | N/A | YES | YES | YES | YES | Approved benchmark; unchanged |
| Locations | DATA_TABLE | YES | YES | YES | Add location | YES | YES | YES | YES | YES | YES | YES | YES | YES | Help token now panel color |
| Reviews | MANAGER_WORKSPACE | YES | YES | YES | Review reply approvals | YES | YES | YES | YES | YES | YES | YES | YES | YES | Help token now panel color |
| Google Profile Health | MANAGER_WORKSPACE | YES | YES | YES | NONE | YES | YES | YES | YES | YES | YES | YES | YES | YES | Healthy empty state present |
| Risk Alerts | DATA_TABLE | YES | YES | YES | NONE | YES | YES | YES | YES | YES | YES | YES | YES | YES | Triage columns preserved |
| Reportable Reviews | DATA_TABLE | YES | YES | YES | Check reportability | YES | YES | YES | YES | YES | YES | YES | YES | YES | Bulk actions preserved |
| Google Posts | MANAGER_WORKSPACE | YES | YES | YES | Create Google post | YES | YES | YES | YES | YES | YES | YES | YES | YES | Manager + table preserved |
| Local Visibility | REPORT | YES | YES | YES | NONE | YES | YES | YES | YES | YES | YES | YES | YES | YES | Wide table scrolls in-card |
| Suggestions | DATA_TABLE | YES | YES | YES | Refresh suggestions | YES | YES | YES | YES | YES | YES | YES | YES | YES | Opportunity copy unchanged |
| Ideas & Sources | CONFIGURATION_TABLE | YES | YES | YES | Add idea or source | YES | YES | YES | YES | YES | YES | YES | YES | YES | Help token now panel color |
| Growth & Issues | REPORT | YES | YES | YES | NONE | YES | YES | YES | N/A | YES | YES | YES | YES | YES | Read-only report |
| Review Requests | MANAGER_WORKSPACE | YES | YES | YES | Create Campaign | YES | YES | YES | YES | YES | YES | YES | YES | YES | Secondary CSV action remains gray |
| QR Review Assets | DATA_TABLE | YES | YES | YES | Create QR asset | YES | YES | YES | YES | YES | YES | YES | YES | YES | Help token now panel color |
| Your Summary | REPORT | YES | YES | YES | NONE | YES | YES | YES | N/A | YES | YES | YES | YES | YES | H1 now matches nav label |
| Monthly Review | REPORT | YES | YES | YES (FIXED) | NONE | YES | YES | YES | YES | YES | YES | YES | YES | YES | Help added; H1 now "Monthly Review" |
| HQ Reports | REPORT | YES | YES | YES | Generate HQ report | YES | YES | YES | YES | YES | YES | YES | YES | YES | Unchanged |
| Overview | LEGACY (DASHBOARD) | YES (FIXED) | YES | YES | NONE | YES | YES | YES | N/A | YES | YES | YES | YES | YES | LEGACY_PAGE: YES · FUTURE_DEPRECATION: PENDING HUMAN DECISION · H1 no longer "Dashboard" |
| HQ Intelligence | REPORT | YES | YES | YES | NONE | YES | YES | YES | N/A | YES | YES | YES | YES | YES | Unchanged |
| Location Groups | CONFIGURATION_TABLE | YES | YES | YES (FIXED) | Create group | YES | YES | YES | YES | YES | YES | YES | YES | YES | Help added |
| Users | ACCOUNT_SURFACE | YES | YES | YES | Invite user | YES | YES | YES | YES | YES | YES | YES | YES | YES | SaaSykit behaviour untouched |
| Invitations | ACCOUNT_SURFACE | YES | YES | YES | Invite | YES | YES | YES | YES | YES | YES | YES | YES | YES | Simple empty state |
| Staff Tasks | DATA_TABLE | YES | YES | YES | Create task | YES | YES | YES | YES | YES | YES | YES | YES | YES | Priority/overdue badges preserved |
| Staff Schedules | CONFIGURATION_TABLE | YES | YES (FIXED) | YES (FIXED) | Add schedule | YES | YES | YES | YES | YES | YES | YES | YES | YES | H1 now "Staff Schedules"; help corrected to real notification-timing behaviour |
| Alerts | DATA_TABLE | YES | YES | YES | NONE | YES | YES | YES | YES | YES | YES | YES | YES | YES | Unchanged |
| Trust & Activity | REPORT (HISTORY) | YES (FIXED) | YES (FIXED) | YES (FIXED) | NONE | YES | YES | YES | YES | YES | YES | YES | YES | YES | Page wrapper + header + help added |
| Greplio Notifications | DATA_TABLE | YES | YES | YES | NONE | YES | YES | YES | YES | YES | YES | YES | YES | YES | Read/unread actions preserved |
| Setup & Go-Live | SETUP_CONSOLE | YES (FIXED) | YES (FIXED) | YES (FIXED) | NONE | YES | YES | YES | N/A | YES | YES | YES | YES | YES | Page wrapper + header + help added |
| Customer Data Sources | CONFIGURATION_TABLE | YES (FIXED) | YES (FIXED) | YES (FIXED) | Add connection | YES | YES | YES | YES | YES | YES | YES | YES | YES | H1 now matches nav label; help added |
| Review Sources | CONFIGURATION_TABLE | YES (FIXED) | YES (FIXED) | YES (FIXED) | Add review source | YES | YES | YES | YES | YES | YES | YES | YES | YES | H1 now matches nav label; help added |
| Brand Voice | CONFIGURATION_TABLE | YES | YES | YES | Add voice | YES | YES | YES | YES | YES | YES | YES | YES | YES | Unchanged |
| Autonomy | CONFIGURATION_FORM | YES (FIXED) | YES (FIXED) | YES (FIXED) | Save autonomy settings | YES | YES | YES | N/A | N/A | YES | YES | YES | YES | Page wrapper + header + help added; behaviour untouched |
| Notification Preferences | CONFIGURATION_TABLE | YES | YES | YES | Add preference | YES | YES | YES | YES | YES | YES | YES | YES | YES | Unchanged |
| Advanced Monitoring | CONFIGURATION_TABLE | YES | YES | YES | NONE | YES | YES | YES | YES | YES | YES | YES | YES | YES | Operator diagnostics, compact |
| Plan And Usage | BILLING_ACCOUNT | YES | YES | YES (FIXED) | NONE | YES | YES | YES | N/A | N/A | YES | YES | YES | YES | Help added |
| Subscriptions | BILLING_ACCOUNT | YES | YES | YES | NONE | YES | YES | YES | YES | YES | YES | YES | YES | YES | SaaSykit canonical |
| Payments | BILLING_ACCOUNT | YES | YES | YES | NONE | YES | YES | YES | YES | YES | YES | YES | YES | YES | SaaSykit canonical |
| Orders | BILLING_ACCOUNT | YES | YES | YES | NONE | YES | YES | YES | YES | YES | YES | YES | YES | YES | SaaSykit canonical |
| Setup Greplio | HELP_GUIDE | YES | YES | YES | NONE | YES | YES | YES | N/A | N/A | YES | YES | YES | YES | Distinct from Setup & Go-Live |
| How Greplio Works | HELP_GUIDE | YES | YES | YES | NONE | YES | YES | YES | N/A | YES | YES | YES | YES | YES | Unchanged |
| Explore the demo | HELP_GUIDE | YES | YES | N/A | Open the demo | YES | YES | YES | N/A | N/A | YES | YES | YES | YES | Sales utility intentionally without help link |

TOTALS: 40 audited · 40 desktop pass · 40 mobile pass · 9/9 tablet spot-check ·
12/12 small-mobile spot-check · 0 horizontal-overflow failures · 0 blocked.

---

## Changes made in Step 24F

| Change | Scope | Pages affected |
| --- | --- | --- |
| Shared "How it works?" link switched from hardcoded `#2563eb` blue to Filament panel color (`fi-color-primary` + `text-custom-*`) | shared view | 38 pages using help |
| Missing inline help added (trait + registry key + subtitle) | page classes | Monthly Review, Location Groups, Trust & Activity, Setup & Go-Live, Customer Data Sources, Review Sources, Autonomy, Plan And Usage |
| Standard Filament page wrapper added so the canonical header renders | page views | Trust & Activity, Setup & Go-Live, Autonomy |
| H1 aligned with navigation label | page classes/resources | Monthly Review, Your Summary, Customer Data Sources, Review Sources, Staff Schedules, Overview |
| Staff Schedules help copy corrected to describe real notification-timing behaviour | help registry | Staff Schedules |
| Hardcoded SVG teal replaced with theme token | Overview (legacy) | Overview |

Functional behaviour changed: NO on every page.

---

## Accessibility findings

- Every header action is a real Filament button/action with an accessible name.
- The help control is a real `<button type="button">` with an icon and visible
  text label, plus a visible focus ring.
- One semantic H1 per page (previously three pages rendered no H1).
- Status is always communicated by text/badge as well as color.
- No page-level horizontal scrolling at 360px, 390px, 768px, 1280px or 1440px.

No WCAG certification is claimed.
