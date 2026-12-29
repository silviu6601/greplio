# Business Twin (GREPLIO-BUSINESS-TWIN-01, 29 December 2026)

One versioned representation per location. Future features read it from
`App\Services\BusinessTwin\BusinessTwinService::json()` and do not fetch the profile themselves.

## Flow
Google connected → `PrepareConnectedLocation` → `SyncBusinessTwin` → `BusinessTwinSync`:
connected profile (bundle.social), public profile (exact Place ID, else CID, else corroborated name and
address), newest 100 reviews (queued task), connected review import. `business-twin:reconcile` (every minute)
reads queued tasks. It reads queued tasks and unfinished
connected review imports, and starts a collection again when it was stopped only by the spending pause.
Manual refresh: Advanced → Business Twin → Refresh now.
Daily and weekly paid schedules are **not** active; they will call the same `sync()` with trigger `schedule`.

## Storage
- `business_twin_versions`: identity, normalized public profile, review summary, changes.
- `business_twin_runs`: every acquisition attempt and its provider task.
- `business_public_reviews`: public review evidence, no reviewer names. Replies stay in `business_reviews`.
- Raw DataForSEO responses stay in `provider_purchases` and are not shown in the UI.
Rollback: `php artisan migrate:rollback --path=database/migrations/2026_12_29_180000_create_business_twin_tables.php`
drops only these three tables.

## Retention
Disconnecting removes connected-profile snapshots (existing rule). Public observations and history are kept
so a reconnect keeps them; removing the location deletes them. **Open:** DataForSEO's terms have not been
reviewed for a retention period. Owner decision needed before customer launch.

## Known limits
- Runs stopped by the spending pause resume by themselves once it is lifted; other failures need Refresh now.
- A business with no country in its Google profile is reported as `geography_unknown`; nothing is bought.
- DataForSEO Tasks Ready is not used; known task IDs are read directly.
- Edits or replies on reviews older than the newest 100 are not detected.
- A crash between submission and recording the task ID leaves `submit_unknown`.

## Sources
https://docs.dataforseo.com/v3/
https://docs.dataforseo.com/v3/business_data/google/my_business_info/live/
https://docs.dataforseo.com/v3/business_data/google/reviews/task_post/
https://docs.dataforseo.com/v3/business_data/google/reviews/task_get/
https://docs.dataforseo.com/v3/business_data-google-reviews-tasks_ready/
https://docs.dataforseo.com/v3/appendix/errors/
https://dataforseo.com/terms-of-service
https://dataforseo.com/help-center/quick-answers-to-frequently-asked-legal-questions
https://info.bundle.social/api-reference/introduction
https://info.bundle.social/knowledge/social-accounts/google-business
https://info.bundle.social/api-reference/connect-social-accounts/channel-management
https://developers.google.com/my-business/content/policies
https://developers.google.com/my-business/reference/businessinformation/rest/v1/locations

The endpoint shapes used here were checked against payloads already stored from real DEV calls, not
re-read from the pages above.

## Requirements and evidence
Tests are in `tests/Feature/BusinessTwinTest.php` unless named. "Fixture" means faked provider responses.
**No live Google authorization or live DataForSEO acquisition has been verified.**

| ID | Status | Proof |
|---|---|---|
| CON-01 | Existing flow kept | Existing onboarding tests; not re-run live |
| CON-02 | Fixture | `GoogleBusinessOnboardingTest::test_the_only_eligible_business_is_connected_without_asking` |
| CON-03, 04, 05 | Existing, fixture | `GoogleBusinessOnboardingTest`, `GoogleLocationLifecycleTest` |
| CON-06 | Fixture | Collection runs in a queued job |
| DATA-01 | Fixture | another business is never accepted |
| DATA-02 | Fixture | onboarding collects the listing |
| DATA-03 | Existing reader reused | Not verified live |
| DATA-04 | Fixture | field provenance: observed / empty / not_returned |
| REV-01, 02 | Fixture | depth 100, newest, distinct count |
| REV-03, 06 | Fixture | changes make new versions |
| REV-04 | Fixture | repeating a sync adds nothing |
| REV-05 | Fixture | counts 0, 1, 99, 100, over 100, partial |
| TWIN-01, 02, 03, 05 | Fixture + DEV empty state | JSON shown on DEV |
| TWIN-04, 06 | Fixture | failed pull keeps data; late task cancelled |
| TASK-01, 02, 03 | Fixture | pending task resumed; unanswered submission not resent |
| TASK-04 | Fixture | paused and partial statuses |
| ADV-01 | DEV Playwright | collapsed by default at 1440, 768, 390, 320 |
| ADV-02 | DEV Playwright + fixture | managers only; no supplier names for customers |
| ADV-03, 04 | DEV empty state + fixture | no real runs exist on DEV yet |
| SEC-01 | DEV Playwright + fixture | other workspace's business returns 404 |
| SEC-02 | Fixture | no credentials or task IDs shown to customers |
| SEC-03 | Partial | see Retention |
| REG-01 | Affected test files | full suite not run |

Not covered by a dedicated test: duplicate callbacks, expired sessions (existing onboarding tests),
simultaneous processing (guarded by locks and the unique job).

## GREPLIO-ONBOARDING-02 & BUSINESS-TWIN-02 (29 December 2026)

Tested: affected PHPUnit files and the full suite (faked providers); DEV Playwright for what is marked DEV.
"Render" means a local render of the real view with invented, labelled businesses.

| ID | Status | Proof |
|---|---|---|
| ONB-01, 02 | DEV | One button; one click reached Google's consent screen |
| ONB-03 | DEV + tests | Add business link carries `start=1` and goes to Google; the redirect itself is test-proven |
| ONB-04 | Tests | Callback and resumed setup connect the only eligible business and open Home |
| ONB-05, 06 | Render + tests | One Connect per business; connected ones have none, across workspaces |
| ONB-07, 08 | Tests | Every successful path opens that location's Home |
| ONB-09 | Existing tests | Not exercised live |
| ONB-10 | Partial | DEV: returned without authorizing, then cancelled the setup. Reconnect test-proven only |
| DATA-01, 02, 04, 06 | Tests | Not verified live. Unknown country is never searched as the United States |
| DATA-03, 05 | **Not verified** | DEV spending is paused and no real business is connected |
| REV-01, 02 | Tests | `place_id`, depth 100, newest, run identifier in the tag |
| REV-03 to 07 | Tests | Not verified live. A running connected import now waits instead of reading partial |
| TWIN-01 to 05 | Tests | No real populated JSON exists yet |
| TASK-01 to 04 | Tests | Pause resumes by itself |
| ADV-01 | DEV (previous package) | Unchanged |
| ADV-02 to 06 | DEV empty states only | Every tab opened; no live data |
| SEC-01 to 03 | Tests | |
| SEC-04 | **Open** | DataForSEO retention terms not reviewed |
| UI-01, 02 | DEV (welcome, Home card) + render (selection, none found) | 320, 390, 768, 1440 |
| Home status card | DEV with a temporary simulated connection on a QA practice clinic, restored afterwards | Not a real connection |

