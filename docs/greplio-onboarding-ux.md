# Greplio Onboarding UX

## First-Use Flow

After checkout, a paid tenant owner should open the tenant dashboard and see `Setup Greplio` under `Start Here`. The `Start Here` navigation group appears above Team Management.

The dashboard also shows a visible `Start here: set up Greplio` card while setup is incomplete.

The first action is always: `Connect Google Business Profile`.

Greplio explains that Google profile connection is the normal path. It creates or confirms the location, imports profile and review data, starts monitoring, and builds scorecards, tasks, reply drafts, and reports. Manual location add is secondary under More actions.

## Setup Steps And Completion

- Step 1: Connect your Google Business Profile. Complete when a location exists and has external profile identity, review sync, or synced review data. The card shows the current monitored-location plan limit.
- Step 2: Confirm your location. Complete when the tenant has at least one location.
- Step 3: Choose your industry. Complete when the tenant has an industry onboarding setting.
- Step 4: Set your brand voice. Complete when the tenant has a brand voice setting.
- Step 5: Configure review requests. Complete when email or SMS sender readiness is satisfied and compliance is acknowledged.
- Step 6: Invite your team. Complete when the tenant has more than one user or an invitation. This is safe to skip for a single-owner workspace.
- Step 7: View your dashboard. Complete when the first location exists; dashboard data fills in after sync.

Completion is calculated from existing tenant-scoped records. The setup page does not duplicate onboarding state.

## Empty-State Strategy

Empty Greplio pages should answer four questions in plain language:

- What is this page for?
- Why does it matter?
- What should I do next?
- What happens after I do it?

Important first-use empty states point back to connecting a Google Business Profile before asking the user to sync reviews, generate AI replies, create reports, or send review requests.

## UI Cues

- Numbered setup tiles explain what each step does and what happens next.
- Setup Greplio includes `How Greplio works`.
- Setup Greplio includes subtitles for Reputation Overview, Review Management, Business Profiles, Growth Assets, Operations, and Settings.
- Status legends explain `Complete`, `Needs setup`, `Waiting for sync`, and `Not configured`.
- Breadcrumbs use plain paths such as `Start Here > Setup Greplio` and `Setup Greplio > Connect Google Business Profile`.
- Tooltips/placeholders should explain Google search, location fields, review links, sender settings, compliance, CSV upload, selected leads, due dates, and task proof.
- DataForSEO/debug checks should be hidden from normal customer setup or kept secondary under More actions.

## Role-Aware Behavior

- Tenant Owner / HQ Admin: sees the full setup checklist and owner setup actions.
- Location Manager / Regional Manager: sees assigned-location and task guidance, not owner-only setup actions.
- Staff User: sees review request/task helper guidance.
- Read-only Executive: sees dashboard/report guidance and no setup mutation actions.
- App admin is not required for tenant onboarding.

## Troubleshooting

When a customer says, “I do not know where to start,” confirm they can see `Start Here` and `Setup Greplio`.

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
