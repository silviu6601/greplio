# Package 00: UI/UX foundation

29 December 2026. Owner brief: header, sidebar, Home and consistent screens. No new business engine,
provider call, Google write, billing change or database migration. **Awaiting owner and independent
review. Not accepted.** Package 01 is not started.

Baseline `96dc130a`, branch `feature/customer-dashboard`. The master plan named in the brief
(`Greplio_Master_Product_Research_and_Implementation_Plan.md`) is not on the server, so the brief
itself was used.

## Changes by screen

| Screen | Change |
| --- | --- |
| Home, header | Notifications include open protection findings, update after page actions and are empty for view-only members |
| All | Header with brand, selector, notifications, user menu; one 7xl frame; one heading style; teal active item |
| Home (was Overview) | Shortcuts, attention, what Greplio is doing, opportunities, work completed, visibility |
| Businesses & Locations | Renamed from "Your locations"; "Add business" |
| Reviews, Posts & Calendar, Get More Reviews, Profile Protection, Profile growth plan, Weekly summary | Native heading and short subtitle instead of a custom header |
| Reviews | No zero-filled figures before there is anything to count; empty text matches connection state |
| Competitors | Renamed Competitor Intelligence |
| Members | Renamed from Users |
| Settings | Added to the sidebar for those allowed |
| Subscriptions | Says there are no plans, instead of an empty tab bar |
| Other sidebar screens | Shared width and shell; content and operations unchanged |

## Acceptance

| ID | Outcome | Evidence | Status |
| --- | --- | --- | --- |
| P00-01 | Brand top-left, selector top-right (full width on phones), workspace separate | `act.mjs` 1440 and 390 | PASS |
| P00-02 | Selector: 0, 1 and 7 businesses, search, Escape, switch keeps screen and survives reload | `act.mjs` | PASS |
| P00-03 | Another workspace's business is refused | `act.mjs` (404), `CustomerDashboardTest` | PASS |
| P00-04 | Sidebar groups; Management folded and opens | `act.mjs`, walk | PASS |
| P00-05 | `/dashboard` and sign-in open Home; list when there is no business | `act.mjs`, `CustomerDashboardTest` | PASS |
| P00-06 | 320/390/768/1440/1920: no sideways scroll, one heading, no console or request errors | walk, 115 loads per account | PASS |
| P00-07 | Full test suite | 1372 passed, 1 failed (`ProspectAuditJourneyTest` homepage, public pricing view not changed here; cause not confirmed) | FAIL |
| P00-08 | Dark mode, full keyboard pass, screen reader | | NOT VERIFIED |
| P00-09 | Saving forms, review sync, publishing, Google connect | Not exercised | NOT VERIFIED |

## Independent review

An agent review by execution found nine defects (missing protection finding, Home contradicting Reports,
stale notification count, cancelled drafts counted as work, panel cut off at 320, no brand on Add
business, current page hidden in the folded group, selector keyboard handling, wording and labels).
All nine were fixed and rechecked on DEV (`fix.mjs`, 19 checks). The reviewer did not re-run the review.

Open: the header adds roughly 30 database queries per page for notifications; a restricted member was
tested in PHPUnit only.

## Practice data on DEV

Workspaces "QA P00 ZERO / ONE / MANY (practice)", accounts `qa-p00-*@example.test`, businesses named
"(not real)". The password is only in the gitignored `.env.playwright`.

## Rollback

Revert the Package 00 commit and run `npm run build`. No migration.
