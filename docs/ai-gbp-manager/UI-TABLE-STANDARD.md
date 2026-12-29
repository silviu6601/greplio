# UI component standard: data tables

29 December 2026. Owner direction. Baseline `370d7211`. No new business logic, provider call,
Google write, prompt change or migration.

One shared root, `app/Filament/Dashboard/Support/TableStandard.php`: stacked rows on phones, 10/25/50
pagination, search, filters and sort kept for the session, and the same handling for rows that are not
database records. Every dashboard table goes through it. Actions reuse the methods the screens already
have, so authorization is unchanged.

| ID | Screen | Rows | Filters | Row actions (primary; more) |
| --- | --- | --- | --- | --- |
| T02 | Businesses & Locations | authorized locations | Google status | Open; connect, review, access, disconnect, remove |
| T03 | Growth Opportunities | current opportunities | priority, status | Review (details and decisions) |
| T04 | Keyword Research | observed searches | status, trend | See map |
| T05 | Competitor Intelligence | ranked competitors | in top three | Details |
| T06 | Google Maps Rankings | measured searches | in top three | Show map (the grid stays a map) |
| T07 | Categories, Services, Products | profile lines, current and proposed | status | Edit |
| T08 | Reviews | stored reviews | rating, reply status, attention | Open, prepare/approve; edit, preview, reject, later, manual; bulk later |
| T09 | Posts & Calendar | content queue | status, type | Open, approve; reject, schedule, preview, photo, later, cancel; bulk later |
| T10 | Profile Protection | latest scan findings | severity, status | Resolve; details, snooze, dismiss; bulk snooze |
| T11 | Reports | weekly summaries | result | Open |
| T12 | Members, Invitations, Orders, Payments | as before | role or status | as before, secondary in a menu |
| F01 | Offer, event, article, schedule, photo, reply forms | | | labelled dialogs with Save and Cancel; input kept on error |
| F02 | Destructive actions | | | confirmation first |

Cards stay for summaries and the profile approval workflow, the map grid stays geographic, and the
accepted header and navigation are unchanged.

Pass for each table: search, filter, sort, paging and actions work on DEV; empty state says why;
320/390/768/1440 without sideways scroll; another workspace's records are refused.

Open: the DentalPostify screenshots named in the direction are not on the server. This follows the
written standard and the existing Greplio components.

Rollback: revert the commits and rebuild assets.

## Results on DEV (29 December 2026)

Practice records in the QA P00 practice workspaces (illustrative, not business data). Owner and
restricted accounts: read-only pass over every screen. Status is implementer evidence, not acceptance.

| ID | Result | Exercised |
| --- | --- | --- |
| T02 | PASS | search, sort, Open, remove confirmation and cancel |
| T03 | PASS | search, sort, priority filter, paging, Review dialog, answer persists, next-action link |
| T04 | PASS | search, sort, status and trend filters, See map |
| T05 | PASS | search, sort, top-three filter, Details |
| T06 | PASS | search, sort, top-three filter, Show map |
| T07 | PASS | categories and services: search, sort, status filter, Edit list. Products: empty state only |
| T08 | PASS | search, sort, rating filter, paging, approve, edit reply, bulk later, all persisting |
| T09 | PASS | search, sort, type filter, offer add, approve, schedule, cancel, all persisting |
| T10 | PASS | search, sort, severity filter, paging, details, resolve, dismiss with confirmation |
| T11 | PASS | weekly summary dialog |
| T12 | PARTIAL | members and invitations search and filter; orders and payments empty state only, no records |
| F01 | PARTIAL | offer and reply dialogs; event, article and photo dialogs not submitted |
| F02 | PASS | remove location, dismiss finding, cancel item ask first |

Layout: 320, 390, 768 and 1440 px, no sideways scroll, console errors or failed requests. axe: no
violations at 1440 and 390, light and dark. Keyboard: table controls reachable; dialog opens with
Enter, closes with Escape, focus returns. 100 of 100 interaction checks. Full suite: 1387 passed.

Not tested: publishing to Google (none), paid AI actions (Prepare reply, Find recurring themes,
article writing, Check my opportunities), real orders or payments, a real phone.

## Defect found and fixed: paid AI call on opening Reviews

Opening Reviews ran review theme analysis (DeepSeek) on every load and every table update. It now runs
only when the owner selects "Find recurring themes" and the result is reused while reviews are
unchanged. Testing before the fix made 96 such calls on DEV, estimated USD 0.07.
