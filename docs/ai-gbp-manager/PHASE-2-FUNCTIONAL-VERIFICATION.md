# Phase 2 functional remediation verification

Date: 2026-11-30. Branch: `refactor/ai-gbp-manager`.

## Status

Requirements 1–9 are implemented and verified. Requirement 10 is implemented
and its non-destructive live API checks pass, but a live Google OAuth connection
cannot be completed without the account owner signing into Google. Phase 2 must
therefore not yet be reported complete.

The accepted turquoise theme, shared design-system roles and first-person
customer communication copy were preserved. No branding or visual redesign was
performed.

The preserved workspace owner had a legacy membership with no tenant role. The
isolated account has been repaired, and both existing-workspace and new
registration initialization are now covered in
`PHASE-2-ACCOUNT-ACCEPTANCE.md`.

## Acceptance matrix

| Requirement | Implementation source | Automated test reference | Actual functional result | Status |
| --- | --- | --- | --- | --- |
| 1. Dashboard uses visible locations | `app/Filament/Dashboard/Pages/Dashboard.php`; `app/Services/LocationAccessService.php` | `LocationAccessTest::test_dashboard_uses_visible_locations_for_non_admin_members` | Assigned members see only assigned locations; workspace admins see all | PASS |
| 2. Enforce location creation permission | `Dashboard.php`; `Onboarding/AddLocation.php`; `LocationAccessService.php` | `WelcomeOnboardingTest::test_dashboard_action_rejects_location_creation_without_permission`; `test_add_location_page_rejects_user_without_create_permission` | UI hides create controls and server actions return 403 without `PERMISSION_CREATE_LOCATIONS` | PASS |
| 3. Enforce manager vs viewer permissions | `LocationAccessService.php`; `Onboarding/ConnectGoogleBusiness.php`; dashboard and connection views | `LocationAccessTest::test_managers_can_change_a_location_while_viewers_cannot`; `GoogleBusinessOnboardingTest::test_viewer_cannot_connect_or_disconnect_a_location` | Managers can connect/disconnect; viewers are read-only; both checks are server-side | PASS |
| 4. Working Remove Location with confirmation | `Dashboard.php`; `LocationManagementService.php`; dashboard view | `LocationManagementTest::test_admin_can_remove_a_local_location_through_the_dashboard_action`; `test_viewer_cannot_remove_location_or_manage_its_access`; functional browser audit | Confirmed actions remove local access and location, clean the isolated remote team when present, and preserve data on provider failure | PASS |
| 5. Prevent duplicate Google locations/submissions | `LocationOnboardingService.php`; `GoogleBusinessConnectionService.php`; lookup-index migration | `GoogleLocationLifecycleTest::test_reopening_onboarding_resumes_the_same_pending_setup`; `test_duplicate_google_profile_is_rejected_without_creating_another_location`; `GoogleBusinessOnboardingTest::test_second_location_cannot_connect_the_same_google_profile` | One pending setup per user; one location per Google channel; repeated selection does not create a second location | PASS |
| 6. Retrieve business information from Google | `Onboarding/AddLocation.php`; `LocationOnboardingService.php`; `GoogleBusinessConnectionService.php`; callback controller | `GoogleBusinessConnectionSelectionTest`; `GoogleLocationLifecycleTest::test_google_callback_with_verified_external_id_completes_automatically` | The provider-selected `externalId` is mapped to exactly one channel and automatically imports its name/address; fallback selection is not shown on the verified happy path | PASS |
| 7. Cancel/resume incomplete onboarding | `AddLocation.php`; `Dashboard.php`; `LocationOnboardingService.php`; dashboard view | `GoogleLocationLifecycleTest::test_cancelling_onboarding_deletes_the_pending_remote_team_and_local_setup`; `test_cancel_keeps_the_setup_resumable_when_remote_cleanup_fails`; design browser audit | “Finish later” retains the setup; Continue resumes it; confirmed contextual Cancel removes it, or preserves it truthfully if remote cleanup fails | PASS |
| 8. Google disconnect/reconnect | `ConnectGoogleBusiness.php`; `Dashboard.php`; `GoogleBusinessConnectionService.php`; `BundleSocialClient.php` | `GoogleLocationLifecycleTest::test_connected_location_can_disconnect_and_reconnect_with_the_same_team`; `BundleSocialClientTest::test_google_disconnect_uses_the_documented_delete_contract`; functional browser audit | Disconnect clears remote/local connection state while retaining the location and team for reconnect | PASS |
| 9. Location manager assignment | `ManageLocationAccess.php`; location access view; `LocationAccessService.php` | `LocationManagementTest::test_admin_can_assign_and_update_manager_and_viewer_access`; `test_admin_can_remove_direct_location_access`; functional browser audit | Admins can assign, update and remove manager/viewer access using tenant members | PASS |
| 10. Verify bundle.social contract and live test | `BundleSocialClient.php`; `GoogleBusinessConnectionService.php`; contract evidence | `BundleSocialClientTest`; live health/team-list smoke | Current OpenAPI contract verified; non-destructive live health and authenticated team listing passed. Live Google OAuth needs human participation | BLOCKED |

The preserved owner now sees the authorization-correct UI. Removal,
disconnect, cancellation and access management use native Filament confirmation
modals with meaningful icons and text labels.

## Automated regression

```text
php artisan test --compact
505 passed, 0 failed, 0 risky
1,966 assertions
58.72s
```

Provider tests use `Http::fake`. No paid AI provider or public social publishing
call was made.

## Browser verification

Design/responsive audit:

- 59 views at 320/390/768/1440 CSS px
- 67 interactions
- Google-first onboarding, pending resumption, confirmation cancellation,
  connection screen, preserved account and admin views
- 0 overflow, console errors, page errors or CSP violations

Preserved-account browser audits:

- 10 views at 1440 and 390 CSS px
- 9 interactions: add-location onboarding, pending resumption, cancel-modal
  dismissal, confirmed cancellation, management-action/icon visibility,
  disconnect, canceled removal, confirmed removals and final welcome restoration
- 0 overflow, console errors, page errors or CSP violations

Evidence:

- `evidence/design-consistency-audit.json`
- `evidence/phase2-functional-audit.json`
- `evidence/phase2-preserved-empty-audit.json`
- `evidence/phase2-preserved-manage-audit.json`
- `screenshots/design-*.png`
- `screenshots/phase2-functional-*.png`
- `screenshots/phase2-preserved-*.png`
- `phase2-functional-verification-2026-11-30.zip`
- `phase2-functional-verification-2026-11-30.sha256`

## Live bundle.social result

- Development API key/configuration detected without exposing it.
- `GET /api/v1` succeeded.
- `GET /api/v1/team/?offset=0&limit=10` authenticated successfully and reported
  14 total teams.
- No team, account, OAuth session or post was created, changed or deleted.

Live Google authorization steps requiring the account owner:

1. Confirm an approved Google Business Profile test account may be connected.
2. Log in to the deployed Greplio dashboard with a user who has
   `PERMISSION_CREATE_LOCATIONS`.
3. Select **Connect Google Business Profile** for the first location or
   **Add location** when one is already connected.
4. Greplio should redirect directly to Google; confirm that bundle.social's
   hosted portal is not shown as an intermediate selection page.
5. In Google’s consent screen, choose the approved test account and grant
   “See, edit, create and delete your Google business listings”.
6. Return directly to Greplio, choose the intended Google location when asked, and confirm that its
   Google-owned name and address appear without manual entry.
7. Use the location actions menu for **Disconnect Google**, then reconnect to
   verify reconnect, then report the result for independent verification.

Do not publish a public Google post during this test.

## Database and external safety

- Development database only: `greplio_clean`.
- Added `location_onboardings` and a Google-location lookup index.
- Preserved test account remains at 1 workspace / 1 connected QA location.
- Temporary browser users, workspaces, onboardings and locations were removed
  after the audit.
- No production or customer-tenant data was modified.
