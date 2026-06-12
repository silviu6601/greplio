# Greplio Tenant Roles And Access

## App Admins vs Tenant Roles

SaaSykit app admin access is controlled by the user `is_admin` flag and app-level roles/permissions for `/admin`.

Greplio customer dashboard access is tenant-scoped. A paid customer does not need to be an app admin. The customer must belong to the tenant and have tenant roles/permissions on the `tenant_user` pivot.

## Tenant Owner / HQ Admin

Greplio uses the default SaaSykit tenant creator role, `admin`, as the tenant Owner / HQ Admin role.

After checkout creates a workspace, the owner should receive `admin` and see the MVP tenant modules:

- multi-location dashboard
- Locations
- Google review monitoring
- AI review reply drafts and settings
- risky review alerts
- QR review assets
- email/SMS review requests
- staff tasks/reminders
- Google profile/local SEO tasks
- weekly HQ reports and location scorecards
- industry onboarding templates
- brand voice settings
- Greplio notifications and preferences

The owner role includes all Greplio tenant permissions from `TenancyPermissionConstants::ownerPermissions()`.

## Default Tenant Roles

- Owner / HQ Admin: global tenant access through the `admin` tenant role.
- Regional Manager: location-scoped operational access plus review/request work.
- Location Manager: assigned-location operational access.
- Staff User: task and review-request helper access.
- Read-only Executive: read-only dashboards, reports, billing reference, and all-location visibility.
- Compliance Reviewer: review/risky-reply review and approval work.

Custom tenant roles are not overwritten by the repair command.

## Onboarding

The SaaSykit Filament Onboarding plugin is not currently registered as a mandatory tenant dashboard gate in this app. Greplio onboarding is represented by tenant industry/onboarding settings and dashboard checklist state.

Incomplete Greplio onboarding should show setup paths or empty states. It should not hide all MVP modules from the tenant owner.

Tenant owners and HQ admins see `Start Here` > `Setup Greplio` with the full first-use checklist. `Start Here` appears above Team Management. The dashboard shows one compact setup summary with progress and an `Open setup guide` link. The first action is `Connect Google Business Profile`; manual location add is a secondary More actions fallback.

The setup guide separates required steps from recommended and optional steps. Required: connect/sync Google Business Profile and confirm location details. Recommended: industry setup and brand voice. Optional/safe to skip: QR assets, review requests, team invites, SEO suggestions review, and growth plans. SEO suggestions are advisory and AI replies are drafts requiring human review.

The Google connection page saves a selected Google suggestion as a tenant-scoped monitored location. Primary save redirects to Locations. `Save and add another location` keeps the owner on the Google search page with a fresh form. Manual setup and provider/debug checks remain secondary under More actions, with debug checks hidden from normal tenant users.

The main dashboard also shows a compact `Getting started` card next to the welcome card. It links to `Setup Greplio` and `Documentation` > `How Greplio Works` without embedding the full setup guide.

`Documentation` is visible to tenant users who can access the workspace. It is plain customer guidance and does not expose provider credentials, debug checks, or app-admin-only actions.

Billing pages for Orders, Subscriptions, and Payments live under the `Billing` navigation group below `Settings`. Existing SaaSykit billing policies still decide who can open or mutate billing records.

Location managers see assigned-location and task guidance only. Staff users see task/review-request helper guidance. Read-only users see dashboard/report guidance only. These users should not see owner-only setup actions such as adding the first location, choosing industry setup, configuring brand voice, or configuring tenant sender settings unless their tenant permissions explicitly allow those actions.

## Location Scoping

Tenant Owner / HQ Admin can view all tenant locations, including before explicit location assignments exist.

Non-owner users remain scoped to assigned locations unless they have `tenancy: view all locations`. Empty tenants should still show owner-visible empty states for Locations, Reviews, Tasks, Brand Voice, and Reports.

Subscription seat/user count does not control Greplio feature visibility. Greplio billing is monitored-location based.

## Diagnostics

Audit a customer:

```bash
php artisan greplio:tenant-access-audit --email=tomtoe6600@gmail.com
php artisan greplio:tenant-access-audit --email=tomtoe6600@gmail.com --json
```

The audit reports tenant membership, tenant roles, tenant permissions, subscription summary, onboarding status, location access, and visible/denied Greplio resources. It does not print provider IDs or secrets.

## Repair

Preview missing owner access:

```bash
php artisan greplio:repair-tenant-owner-access --email=tomtoe6600@gmail.com
```

Apply the safe repair:

```bash
php artisan greplio:repair-tenant-owner-access --email=tomtoe6600@gmail.com --execute
```

The command creates missing Greplio tenant permissions, repairs the global tenant owner role permissions, and additively assigns the default owner role to the tenant owner. It does not remove custom roles.

## Troubleshooting Few Menu Items

1. Run `php artisan greplio:tenant-access-audit --email=<customer> --json`.
2. Confirm `belongs_to_tenant=true`.
3. Confirm `is_tenant_owner_admin_hq_admin=true` for the buyer/owner.
4. Confirm missing resources are not denied by `missing_permission`.
5. If owner permissions are missing, run the repair command first in dry-run mode, then with `--execute`.
6. Confirm the user is not being made an app admin only to reveal tenant features.
7. Confirm location-limited non-owner roles still only see assigned locations.
