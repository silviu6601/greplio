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

## Completion round (29 December 2026)

### Defects resolved

| ID | Requirement | What was done | Evidence on DEV and in tests | Status |
| --- | --- | --- | --- | --- |
| C-01 | Public pricing test | Two causes. The test still expected the old homepage headline, which the owner replaced by restoring the SaaSykit homepage (`eee819f5`); the test now asserts that homepage and both Greplio actions, so its `assertDontSee` became `assertSee`. In the full suite a usage price on a plan without a meter crashed the public pricing view; both pricing views are guarded | New regression test; full suite | PASS |
| C-02 | Redundant header queries | Business list, page business and opportunity states are loaded once per request; the bell no longer recalculates after lazy loading | Table below; query budget test | PASS |
| C-03 | "Add business" in the page header | Always shown to those allowed. With an unfinished setup it resumes it | Browser; test | PASS |
| C-04 | Competitor Intelligence after Keyword Research | Moved | Browser | PASS |
| C-05 | Unsynchronized is not zero | Figures appear only after a completed import or with stored reviews | Browser on the connected demo business; tests | PASS |
| C-06 | Design and functionality preserved | No visual redesign | Browser walk, before and after screenshots | PASS |

### Queries before and after (real DEV data)

| Measurement | `ce00e00c` | Now |
| --- | --- | --- |
| Notification list, three businesses with 22 to 24 opportunities | 37 / 37 / 34 | 14 / 14 / 14 |
| Notification list, owner business | 15 | 15 |
| Home page | 147 | 64 |
| Keyword Research page | 86 | 33 |
| Categories page | 157 | 59 |

Notification counts are unchanged.

### Further defects found and fixed in this round

- Removing the selected business started an endless request and error loop.
- "Synchronize reviews" had never imported anything: the provider lists only imported reviews, and the
  code did not read its import answers. Real ratings (`ONE` to `FIVE`) would have been stored as 0.
- Searching Members returned a server error.
- Profile Protection offered a check that could only fail on an unconnected business.
- Dark mode low-contrast labels and tabs; faint keyboard focus in the sidebar; scrolling tables not
  reachable by keyboard; business selector outside a landmark.

### QA

| ID | Requirement | Status | Note |
| --- | --- | --- | --- |
| Q-01 | Dark mode | PASS | Every sidebar screen at 1440 and 390, four account shapes |
| Q-02 | Keyboard | PASS | Tab order, skip link, visible focus, notifications, selector, mobile menu |
| Q-03 | Screen reader | NOT VERIFIED | axe scan and accessible names passed (one minor Filament table header remains); no test with real screen reader software |
| Q-04 | Zero, one, several businesses | PASS | |
| Q-05 | Switching and persistence | PASS | |
| Q-06 | Restricted members | PASS | Viewer and single-business manager, refusals checked in the browser |
| Q-07 | Settings, profile, invitations, Members search | PASS | Practice accounts; values restored |
| Q-08 | Review synchronization | PASS | Demo business: import completed with 0 reviews. An import that returns reviews is covered by tests only |
| Q-09 | New customer: register, verify, first screen | PASS | Verification link generated on the server; the email itself was not opened |
| Q-10 | Google connection | BLOCKED | Reaches Google sign-in and cancels cleanly; signing in needs a person |
| Q-11 | Publishing to Google | NOT TESTED | Excluded: no change to a real profile |
| Q-12 | AI drafting of posts and replies | NOT TESTED | Paid model calls, not approved |
| Q-13 | Independent second review | PASS with a limit | Run, then rechecked. Its last three findings (ratings, failed list, rate limit) are fixed and tested but were not re-reviewed |
| Q-14 | Widths 320, 390, 768, 1440, 1920; full suite | PASS | 115 loads per account with businesses; 1380 tests passed |
| Q-15 | Master Product Research and Implementation Plan | BLOCKED | The file is not on the server; please provide it |

### Open for the owner

- The public homepage shows SaaSykit marketing text and title. It was restored on purpose on 28
  December; confirm whether that is intended.
- New reviews arrive when "Synchronize reviews" is pressed. Automatic review sync is disabled on DEV and
  the weekly check only lists already imported reviews. The provider allows 200 imported reviews per
  account per month.

## Practice data on DEV

Workspaces "QA P00 ZERO / ONE / MANY (practice)", accounts `qa-p00-*@example.test`, businesses named
"(not real)". The password is only in the gitignored `.env.playwright`. Registration and invitation tests
sent mail only to reserved `example.test` addresses, and left one test registration behind.

## Rollback

Revert the Package 00 commits and run `npm run build`. No migration.
