# Greplio Onboarding UX

## First-Use Flow

After checkout, a paid tenant owner should open the tenant dashboard and see `Setup Greplio` under `Start Here`.

The first action is always: `Add your first location`.

Greplio explains that a location is the business, property, or office being monitored. Once a location exists, Greplio can connect profile data, sync reviews, build scorecards, create reply drafts, surface risk alerts, and create tasks.

## Setup Steps And Completion

- Add your first location: complete when the tenant has at least one location. The card shows the current monitored-location plan limit.
- Connect or sync Google profile data: complete when the tenant has an external location identity, review sync run, or synced review data.
- Choose industry setup: complete when the tenant has an industry onboarding setting.
- Configure brand voice: complete when the tenant has a brand voice setting.
- Configure review requests: complete when email or SMS sender readiness is satisfied and compliance is acknowledged.
- Invite team: complete when the tenant has more than one user or an invitation. This is safe to skip for a single-owner workspace.
- View reputation dashboard: complete when the first location exists; dashboard data fills in after sync.

Completion is calculated from existing tenant-scoped records. The setup page does not duplicate onboarding state.

## Empty-State Strategy

Empty Greplio pages should answer four questions in plain language:

- What is this page for?
- Why does it matter?
- What should I do next?
- What happens after I do it?

Important first-use empty states point back to adding or connecting a location before asking the user to sync reviews, generate AI replies, create reports, or send review requests.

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
- the first incomplete setup card is `Add your first location`,
- Locations empty state says to add the first location,
- provider credentials are not exposed in the dashboard.
