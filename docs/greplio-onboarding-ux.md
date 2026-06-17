# Greplio Onboarding UX

## First-Use Flow

After checkout, a paid tenant owner should open the tenant dashboard and see the seven module sidebar: `Command Center`, `Reviews`, `Review Growth`, `Locations & Profiles`, `Actions`, `Reports`, and `Settings`. `Setup Greplio` remains a direct route and is linked contextually from `Command Center`.

The dashboard opens with an onboarding-first hero. The primary action is `Connect Google Business Profile`, with `View setup guide` as the secondary action. KPI waiting states appear before the lower action/activity summaries so new tenants understand metrics populate after setup and sync.

The dashboard also shows a compact `What needs attention` summary, canonical Google rating/review KPI cards, and recent monitoring activity. Official Google rating and total Google reviews must come from the latest Business Profile snapshot. Synced review rows are used for recent reviews, new reviews, unanswered reviews, risks, reply drafts, themes, and activity, but not for the official aggregate rating/count unless the UI clearly labels them as a synced sample.

The `Reviews` module is a compact workflow hub. It shows cards for All Reviews, Needs Reply, Risk Alerts, AI Reply Drafts, and Reportable Reviews. It should stay lightweight and should not show analytics KPI cards, charts, or large empty analytics sections.

The `Review Growth` module is a workspace, not a card-only hub. It shows Overview, QR Assets, Requests, Templates, Recipients, Sending Settings, and Performance sections. It should guide customers from Google review links and QR assets into honest-feedback request templates, consented recipients, compliant sender settings, and request campaigns without adding sidebar submenus.

Review Growth performance must show only real metrics. QR scans require actual QR/review link tracking, request sends require review request send records, clicks require click tracking, and new reviews come from synced review rows. If scan/click tracking is not implemented or has no data, show empty-state copy instead of fake scans, clicks, conversion, or request performance.

While setup is incomplete, dashboard setup guidance stays compact and action-first. The full explanation belongs on `Setup Greplio` and `Settings` > `Help` > `How Greplio Works`, not inline on the dashboard.

The first action is always: `Connect Google Business Profile`.

Greplio explains that Google profile connection is the normal path. It creates or confirms the location, imports profile and review data, starts monitoring automatically, and builds scorecards, tasks, reply drafts, and reports. Manual location add is secondary under More actions.

`Connect Google Business Profile` is a guided search page. The customer starts typing the public business/location name or address, chooses the Google suggestion, confirms the filled details, then saves the monitored location.

Primary save redirects back to the Locations list with confirmation that Greplio is starting review, profile, and SEO monitoring. `Save and add another location` saves the current location, clears the Google form, and keeps the customer on the Google search page for multi-location setup.

After a Google location is saved, `BootstrapLocationMonitoringJob` runs `LocationBootstrapService` to queue the initial review sync, business profile sync, SEO snapshot, local event discovery, and SEO suggestion jobs when provider settings are ready. If provider settings are missing, location creation still succeeds and the customer sees that monitoring will start once provider settings are ready.

## Setup Steps And Completion

- Step 1: Connect Google Business Profile. Required. Complete when a location exists and has external profile identity, review sync, or synced review data. The card shows the current monitored-location plan limit.
- Step 2: Confirm location details. Required. Complete when the tenant has at least one location.
- Step 3: Choose your industry. Recommended. Complete when the tenant has an industry onboarding setting.
- Step 4: Set brand voice. Recommended. Complete when the tenant has a brand voice setting.
- Step 5: QR Review Assets. Optional, easy first growth tool. Complete when the tenant has a QR review asset.
- Step 6: Configure review requests. Optional and safe to skip for now. Complete when email or SMS sender readiness is satisfied and compliance is acknowledged.
- Step 7: Invite your team. Optional for single-owner workspaces. Complete when the tenant has more than one user or an invitation.
- Step 8: View your dashboard. Available after setup starts. Complete when the first location exists; dashboard data fills in after sync.

Completion is calculated from existing tenant-scoped records. The setup page does not duplicate onboarding state.

Required, recommended, and optional setup are labeled separately. QR Review Assets are a simpler first growth tool. Review Requests are optional until sender settings and compliance are ready.

## Empty-State Strategy

Empty Greplio pages should answer four questions in plain language:

- What is this page for?
- Why does it matter?
- What should I do next?
- What happens after I do it?

Important first-use empty states point back to connecting a Google Business Profile before asking the user to sync reviews, generate AI replies, create reports, or send review requests.

## UI Cues

- Numbered setup tiles explain what each step does and what happens next.
- Page subtitles are short, one-sentence explanations of what the page does and what to expect.
- Setup Greplio includes `How Greplio works`.
- Setup Greplio includes subtitles for Command Center, Reviews, Review Growth, Locations & Profiles, Actions, Reports, and Settings.
- Status legends explain `Complete`, `Needs setup`, `Waiting for sync`, `Not configured`, and `Safe to skip`.
- Breadcrumbs use plain paths such as `Command Center > Setup Greplio` and `Setup Greplio > Connect Google Business Profile`.
- Tooltips/placeholders should explain Google search, location fields, review links, sender settings, compliance, CSV upload, selected leads, due dates, and task proof.
- DataForSEO/debug checks should be hidden from normal customer setup or kept secondary under More actions.
- Greplio starts monitoring active connected locations automatically and refreshes them daily by default.
- Monitoring Settings are advanced; normal tenant users should not need them for daily monitoring.
- Google search unavailable messages are friendly for normal users. Admin/API key details are shown only to app admins or debug users.
- SEO suggestions are advisory and are not posted to Google automatically.
- AI replies are drafts and require human review before publishing.
- Rating and total review count may show `Waiting for sync` until the Business Profile snapshot exists; do not show a fake `0.00` rating.
- Reviews hub cards should link to existing resource pages and stay permission-aware. Detailed tables and analytics belong in the resources or Command Center, not in the hub.
- Review requests and QR assets do not affect rating directly; they help ask customers for honest feedback.
- Review Growth request copy must mention honest feedback, no incentives, and no gating requests to only happy customers.
- Review Growth QR/request/template/recipient/sending links should use existing direct routes and existing permissions. If a role cannot access a route, hide the link or show a safe disabled state.
- Review Growth performance should say QR scan tracking appears after QR assets are used when scan tracking is unavailable.
- The tenant navigation keeps business work first. Billing pages live inside the `Settings` module. Customer help lives under `Settings` > `Help`.
- Customer-facing documentation must be updated whenever Greplio modules, setup order, safety copy, or navigation labels change.

## Documentation Page

`Settings` > `Help` > `How Greplio Works` is tenant-facing help content, not technical docs. It explains what Greplio does, first steps, reviews and reply drafts, QR assets and review requests, SEO suggestions, staff tasks, reports, alerts, billing, location limits, and what empty pages mean.

The page should use plain business language, avoid provider names and secrets, link back to `Setup Greplio` and `Locations`, and stay current with the visible product modules.

## Role-Aware Behavior

- Tenant Owner / HQ Admin: sees the full setup checklist and owner setup actions.
- Location Manager / Regional Manager: sees assigned-location and task guidance, not owner-only setup actions.
- Staff User: sees review request/task helper guidance.
- Read-only Executive: sees dashboard/report guidance and no setup mutation actions.
- App admin is not required for tenant onboarding.

## Troubleshooting

When a customer says, “I do not know where to start,” confirm they can see `Command Center` and the `Setup Greplio` link.

For `tomtoe6600@gmail.com`, run:

```bash
php artisan greplio:tenant-access-audit --email=tomtoe6600@gmail.com --json
```

Then confirm:

- the user belongs to the paid tenant,
- the user has the tenant owner/HQ admin role or equivalent tenant permissions,
- `Setup Greplio` is visible,
- the first incomplete setup card is `Connect Google Business Profile`,
- Locations empty state primary CTA is `Add location from Google`,
- provider credentials are not exposed in the dashboard.
