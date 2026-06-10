# Greplio MVP Readiness

## Areas Audited

- Navigation for core dashboard resources, hidden review-request support resources, onboarding links, and notification related-record links.
- Tenant and location scoping for reviews, reply drafts, risk alerts, review requests, QR assets, tasks, alerts, notifications, scorecards, and HQ reports.
- Empty states for the main Greplio list pages and dashboard scorecards.
- Readiness and settings surfaces for email, SMS, Slack, Teams, notification preferences, and onboarding.
- UX consistency for labels, status badges, destructive confirmations, and safe dashboard entry points.

## Fixes Made

- Added explicit empty states for Locations, QR Review Assets, Staff Tasks, and Greplio Notifications.
- Switched Location table scorecard columns to the tenant/user-scoped reporting scorecard service.
- Added MVP smoke coverage for core navigation, simplified review-request navigation, settings secret redaction, onboarding links, notification related-record links, scorecard scoping, and major empty states.
- Added a read-only Location view page with the location scorecard and safe location details.
- Browser walkthrough polish hid the DataForSEO connection check from users who cannot manage review syncs and added confirmation before skipping staff tasks.

## Known Limitations

- The compact scorecard is on Overview, Location table, Location edit, and Location view pages.
- Review-request support resources remain intentionally hidden from navigation and are reached from campaigns/settings flows.
- Manual browser verification is still recommended for Filament table action menus, modal copy, and responsive layout.

## Manual Browser Walkthrough

- Sign in as HQ/admin and open Overview, Locations, Reviews, Reply Drafts, Risk Alerts, Review Requests, QR Review Assets, Staff Tasks, Greplio Notifications, and HQ Reports.
- Sign in as an assigned location manager and confirm only assigned-location records, scorecards, notifications, and reports are visible.
- Sign in as an unassigned tenant user and confirm location-scoped lists are empty or inaccessible as expected.
- Open onboarding actions and confirm inaccessible actions are hidden.
- Open review request sending settings and confirm saved SMTP, Twilio, Slack, and Teams secrets show only configured/missing status.
- Create a test notification with a related record and confirm Open related record resolves only for authorized users.
- Check empty-list pages for concise guidance and no secret or customer-sensitive data.

## Browser Walkthrough Checklist Updated

- HQ/admin entry points resolve for Overview, Locations, Reviews, Review Requests, Staff Tasks, Notifications, and sending settings.
- Restricted location managers see assigned-location rows and safe View actions, but not unassigned-location records.
- Read-only users can inspect Location view pages but cannot edit, send campaigns, cancel campaigns, or run sync diagnostics.
- Empty tenant dashboards and list pages render without errors and keep onboarding links safe.
- Dangerous Staff Task skip action now asks for confirmation.

## Recommended Launch Smoke Test

- Log in as HQ/admin and click through the main Greplio navigation from Overview.
- Create or open a location, confirm View and Edit pages both show scorecards, then verify table View/Edit action visibility.
- Log in as a restricted assigned manager and confirm only assigned location data appears.
- Save fake sending settings in a non-production tenant and confirm secrets are masked in readiness views.
- Trigger or seed a notification with a related location/review/task and confirm Open related record resolves only when authorized.
