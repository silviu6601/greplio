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

## Known Limitations

- The compact scorecard is on the Overview page and Location table, not a dedicated Location edit-page section.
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
