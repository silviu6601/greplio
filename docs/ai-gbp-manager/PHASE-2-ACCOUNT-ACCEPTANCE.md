# Phase 2 test-account and permission acceptance

Date: 2026-11-30. Branch: `refactor/ai-gbp-manager`.

## Root cause

The preserved user and workspace membership existed, but the tenant-user pivot
had no roles and therefore no tenant permissions. The preserved workspace also
had `created_by = null`, so a created-by-only repair could not identify it.

This was legacy preserved-data drift, not an authorization bypass in the new
location code. The seeded `admin` tenant role was intact with all 30 tenant
permissions.

## Existing account correction

The isolated `greplio_clean` database now has:

- Preserved user identity unchanged.
- Password hash unchanged.
- Platform super-admin: no.
- One workspace: `Tom Toe Workspace`.
- Workspace default: yes.
- Tenant role: `admin`.
- Tenant permissions: 30.
- Create, view, update and delete locations: allowed.
- Manage location identities and assignments: allowed.
- Invite members, manage team and workspace settings: allowed.
- One connected QA location: `Harbor & Bean Coffee Co.`
- Incomplete onboardings: 0.

Relevant role and permission caches were flushed after repair.

## Forward fixes

- `2026_11_30_125633_repair_missing_workspace_owner_roles.php` repairs a missing
  role for a workspace owner identified by `tenants.created_by`.
- `2026_11_30_125854_repair_orphaned_single_member_workspace_roles.php` repairs
  legacy single-member workspaces where `created_by` is null and the only member
  has no role.
- No email address is hardcoded in authorization or repair logic.
- New registrations create a default owner workspace and assign the tenant-admin
  role inside one transaction.
- Registration with a pending invitation does not create an unrelated owner
  workspace before the invitation is accepted.
- Workspace creation rolls back if creator role assignment fails.
- Invited location managers and viewers retain only their role-appropriate
  permissions.

## Acceptance matrix

| Requirement | Source | Tests | Result | Status |
| --- | --- | --- | --- | --- |
| Preserved account can add locations | role repair migrations, `TenantPermissionService` | `WorkspaceInitializationTest`, preserved browser audit | Add first location visible and onboarding opens | PASS |
| Preserved account can view/manage all locations | admin tenant role, `LocationAccessService` | workspace and location tests | All workspace locations visible with management actions | PASS |
| Preserved account can remove locations | native Filament removal action | `LocationManagementTest`, preserved browser audit | Cancel preserves the live QA location; confirmed removal is covered in isolated fixtures | PASS |
| Preserved account can connect/reconnect/disconnect | manager/admin connection paths | `GoogleLocationLifecycleTest`, preserved browser audit | Disconnect works; reconnect contract is covered with fake provider | PASS |
| Preserved account can invite and manage workspace | tenant admin permissions | `WorkspaceInitializationTest`, browser Users/settings access | Users and Workspace Settings accessible | PASS |
| New registration initializes owner role | `TenantCreationService`, registration listener | real POST registration test | Default workspace created with admin role and 30 permissions | PASS |
| Existing admin role and permission cache | repair migrations, `TenantPermissionService` | false-cache repair tests | Stale denial is cleared after role assignment | PASS |
| Invited manager permissions | `TenantService` | invitation tests | Can view/update locations; cannot create | PASS |
| Invited viewer permissions | `TenantService` | invitation tests | Can view assigned locations; cannot manage | PASS |
| Restricted member state | dashboard authorization | welcome/access tests | Add action hidden; assignment message shown only without permission | PASS |
| Removal edge cases | `LocationManagementService` | focused removal suite | Provider failure preserves data; repeated removal is idempotent; other locations preserved | PASS |
| Meaningful icons | dashboard/onboarding/access views | design-system and browser tests | Plus, link, reconnect, trash, user-group, check, warning and link-slash icons used with text labels | PASS |
| Provider-first onboarding | `AddLocation`; callback controller; externalId reconciliation; focused layout; native fallback choices | `GoogleBusinessConnectionSelectionTest`; `GoogleLocationLifecycleTest`; design browser audit | Provider selection completes once, returns directly to locations and only falls back to Greplio selection when the target is unverifiable | PASS |
| Contextual location management | dashboard locations list; native dropdowns and confirmations | `LocationManagementTest`; design browser audit | Manage access, reconnect, disconnect and remove actions share one authorized menu | PASS |

## Browser verification with the preserved account

The exact preserved account was used against the deployed development host
`https://dev.greplio.com`. Credentials were never printed or stored in evidence.

- Current preserved-account UX audit: 12 views, 5 interactions at 320/390/768/1440.
- Add Location opened the focused Google-first onboarding.
- Finish later retained setup; Continue setup resumed it; confirmed contextual Cancel removed it.
- Management actions rendered with icons and accessible text labels in one contextual menu.
- Removal confirmation explained that the public Google Business Profile is not
  deleted.
- Canceling removal and disconnect preserved the connected location.
- Live authorization initiation redirected to `bundle.social`; the pending setup was then removed and the existing location was preserved.
- The live account response contained two channels; `externalId` uniquely matched the connected business and the locally stored Google location identity.
- Hosted-flow returns use one-time, session-bound callback attempts; missing,
  replayed or cross-record attempts are rejected before provider state changes.
- Explicit reconciliation converts stale connected state to `Needs attention`
  when the provider account is missing or no longer matches the stored identity.
- Users and Workspace Settings pages were accessible.
- 0 horizontal overflow, console errors, page errors or CSP violations.

Evidence:

- `evidence/phase2-preserved-empty-audit.json`
- `evidence/phase2-preserved-manage-audit.json`
- `evidence/phase2-preserved-ux-audit.json`
- `evidence/phase2-live-google-initiation.json`
- `evidence/bundle-social-external-id-mapping.json`
- `evidence/bundle-social-hosted-flow-contract.md`
- `screenshots/phase2-preserved-empty-*.png`
- `screenshots/phase2-preserved-manage-*.png`
- `screenshots/phase2-preserved-ux-*.png`
- `phase2-account-acceptance-2026-11-30.zip`
- `phase2-account-acceptance-2026-11-30.sha256`

## Remaining blocker

Live Google OAuth consent still requires the approved account owner to sign in
to Google and grant the requested Business Profile permission. No public post
was published.
