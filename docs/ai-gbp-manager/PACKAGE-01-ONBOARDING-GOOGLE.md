# Package 01: business onboarding and Google integration

Owner brief of 29 December 2026. On DEV, awaiting independent and owner acceptance. Package 02 not started.

The master plan the brief names (`Greplio_Master_Product_Research_and_Implementation_Plan.md`) is not on
the execution server. Work follows the brief and `DESIGN-FIRST-LOCAL-SEARCH-GROWTH-ENGINE.md`.

## Behaviour

| ID | Behaviour | Code | Regression test |
| --- | --- | --- | --- |
| P01-01 | A new customer lands in the dashboard after registering; audit claims, invitations and intended URLs are unchanged | `RegisterController::redirectPath` | `LocationAnalysisTest`, `R2ConversionContinuityTest` |
| P01-02 | Connecting (new, reconnect, audit claim) imports the profile and starts the first analysis on the queue | `PrepareConnectedLocation`, `GoogleBusinessConnectionService::assignChannel`, `FreeAuditClaimService` | `LocationAnalysisTest`, `FreeAuditClaimTest` |
| P01-03 | A matching analysis is reused; otherwise one is queued from the Google identity, once | `LocationAnalysisService`, `ProspectReportService::reusableFor` | `LocationAnalysisTest` |
| P01-04 | A built report is linked to the location and the existing weekly cycle fills the research screens | `GenerateGrowthReportJob`, `LocationAnalysisService::reportReady` | `LocationAnalysisTest` (reuse case) |
| P01-05 | Home, Opportunities, Keywords, Competitors and Rankings show preparing, paused, failed or missing profile, with retry | `LocationAnalysisStatus` | `LocationAnalysisTest` |
| P01-06 | Only managers of the location can start; other workspaces cannot look | `LocationAnalysisStatus` | `LocationAnalysisTest` |
| P01-07 | Category search works against Google | `BundleSocialClient` | `BundleSocialClientTest` |
| P01-08 | No zero filter badge, no permanent "Loading...", "No matches" differs from empty, shorter phone records | `TableStandard`, `greplio-ui.css` | `DashboardTableTest` |

State is one `business_facts` entry, `intelligence.analysis` (report id and the user who connected). No
migration. Rollback: revert the commit and restart `greplio-horizon.service`.

## QA

An AI reviewer that had not written the code tested by execution on DEV. This is not owner or ChatGPT
acceptance. Its first pass failed registration and analysis correctness with 8 defects (homepage after
registering, dead "Cancel setup" with no locations, name-only linking, stale failed state, double
purchase, build queued while paused, unhandled errors, small wording gaps). All 8 passed its recheck,
which found 2 more (outdated AI wording reused, a background job able to buy); both are fixed and
covered by `LocationAnalysisTest` and passed a second recheck (probes and tests, no browser).

Open, minor: with collection paused, a retained report that has its snapshot but no page still queues the
page build from that held evidence.

Not tested in a browser: the preparing, failed and connected-without-profile states.

## Provider capabilities

Read-only calls on 29 December 2026 against the connected demo clinic (location 91). Nothing was
written to Google.

| Capability | Status | Observed |
| --- | --- | --- |
| Connected account and locations | live read verified | 2 locations offered |
| Name, address, phone, website, category, hours | live read verified | imported, 7 hour periods |
| Categories by exact name | live read verified | |
| Categories by search word | live read verified after fix | bare word answered HTTP 400 |
| Attributes, current and available | live read verified | 2 set |
| Service list | live read verified | empty; Google says the list can be edited |
| Media | live read verified | 0 items |
| Booking and ordering links | live read verified | 0 links |
| Monthly search phrases | live read verified | 2 phrases, threshold only, no exact count |
| Performance analytics | call succeeds, no data | provider returned no items |
| Reviews | live read verified | 0 reviews, 1 finished import |
| Food menus | not tested | the demo business is not a restaurant |
| Posts, review replies, profile, hours, attribute, service, media and link writes | documented and simulated only | no live write authorised |

Sources: https://bundle.social/google-business-profile-api and
https://info.bundle.social/api-reference/platforms/google-business-location

## Evidence

1406 tests passed; 100 of 100 interaction flows; 36 screens at 320, 390, 768 and 1440 px without sideways
scroll, console or request errors. Screens: https://dev.greplio.com/ui-review/package-01-2026-12-29/index.html

## Not proven

- Signing in to Google and picking a location: needs a person with a Google account. The journey is
  verified up to Google's sign-in page.
- A real new analysis: DataForSEO spending is paused on DEV, and no retained report exists for the demo
  clinic. Queueing, reuse and linking are covered by tests with faked providers.

## Found, not changed

- The public homepage still carries SaaSykit's sample text; homepage changes need the owner's word.
