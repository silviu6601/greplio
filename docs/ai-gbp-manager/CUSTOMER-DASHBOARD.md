# Customer dashboard

Owner direction, 28 December 2026. This is the permanent structure and acceptance list for the
customer dashboard. The Business Growth Report stays frozen.

## Header and sidebar

Revised by Package 00 (29 December 2026), which replaces the sidebar selector of 28 December.

- Header: Greplio brand top-left; business selector, notifications and user menu top-right. On phones
  the selector is a full-width row under the header. The workspace switcher stays in the sidebar.
- Notifications list what already waits on the owner for the selected business. There is no stored
  notification centre.

| Group | Screens |
| --- | --- |
| Main | Home, Businesses & Locations |
| Growth | Growth Opportunities, Keyword Research, Competitor Intelligence, Google Maps Rankings |
| Google Profile | Business Profile, Categories, Services, Products |
| Reputation | Reviews, Get More Reviews |
| Content | Posts & Calendar, Photos & Media |
| Monitoring | Profile Protection, Performance, Reports |
| Management (folded at first) | Members, Invitations, Subscriptions, Payments, Settings, Orders, team screens |

No feature sits behind a dropdown. `/dashboard` opens Home for the selected business, or
Businesses & Locations when there is none. The selector shows name and connection status, searches when
there are more than five businesses, switches keeping the same screen, and offers Add business.

## Rules

- The whole sidebar shows before the first business too. Each item opens `/dashboard/{workspace}/start/{feature}`,
  which says what the screen will hold and leads to connecting a business (owner direction, 29 December 2026).
- Every business screen lives at `/dashboard/{workspace}/locations/{id}/…` and checks access to that
  business. The selector links to the same screen for the other business, so no state is carried over.
- The last chosen business is remembered for the session.
- A figure that was not measured is shown as not measured or not reported, never as zero.
- Nothing changes on Google without the owner's approval of the exact text.
- Screens read what existing services stored; opening one calls no paid provider.

## Acceptance

| ID | Outcome | Code | Test |
| --- | --- | --- | --- |
| D01 | Every sidebar screen opens for the selected business | `CustomerNavigation`, `Pages/Location/*` | `CustomerDashboardTest::test_every_sidebar_feature_opens_for_the_selected_business` |
| D02 | The chosen business survives navigation and reload | `LocationContext`, `RememberSelectedLocation` | `…test_the_chosen_business_is_kept_between_screens` |
| D03 | Another workspace's business is refused and never listed | `LocationPage`, `LocationAccessService` | `…test_another_workspaces_business_is_refused_and_never_listed` |
| D04 | A member sees only assigned businesses | `LocationAccessService::visibleLocations` | `…test_a_member_only_sees_businesses_assigned_to_them` |
| D05 | 320/390/768/1440: no sideways scroll, one heading, named controls, no console errors | shared views | DEV browser walkthrough |
| D06 | Calls, clicks and directions appear only when Google reports them | `GoogleProfileReadService::performanceSummary`, `Performance` | `…test_performance_shows_only_figures_google_reported` |

| D07 | A manager can use their own report for the same business, which starts the first check | `ContinuousIntelligenceService::linkable`, `GrowthOpportunities::useReport` | `ContinuousIntelligenceTest::test_an_owner_can_use_only_their_own_report_for_the_same_business` |

No database migration. Rollback is reverting the commits.

## Depends on something outside the code

- Performance figures need bundle.social to keep raw Google Business analytics for the organization
  (their team switches it on) on a plan that includes analytics.
- Anything written to Google needs a connected, authorized profile and publishing switched on.
- New keyword, map and competitor measurements need paid DataForSEO collection; DEV keeps it paused.

## Feature status, 28 December 2026 (awaiting owner review)

| Feature | Status | What it still needs |
| --- | --- | --- |
| Business selector, Businesses & Locations | Operational | |
| Overview | Operational | Score and opportunities appear once a report is linked |
| Growth Opportunities, Keyword Research, Maps Rankings, Competitors | Operational on linked report data | Owner saves and confirms the report; new measurements need paid DataForSEO, paused on DEV |
| Reports | Operational | |
| Business Profile, Categories, Services | Reads proven on one connected profile | Editing and approval not exercised on it; publishing to Google is switched off |
| Products | Owner list only | Google offers no way to read or write products |
| Photos & Media | Partly | Needs a connected profile; publishing is switched off |
| Reviews, Posts & Calendar, Get More Reviews, Profile Protection | Existing screens, unchanged in behavior | Google connection for live data; publishing is switched off |
| Performance | Not operational yet | bundle.social must keep raw Google Business analytics; the response shape is unverified |
| Settings, team screens, Subscription | Existing SaaSykit screens | |

Not exercised: registration with email verification, and a new Google connect, reconnect or cancel on a real account.
