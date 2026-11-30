# Location access foundation

Date: 2026-11-30. Phase 1.

## Model

- `locations` is tenant-scoped (`tenant_id` required, cascade on tenant delete).
- `location_user` assigns a user to one or more locations inside the same
  tenant: `tenant_id`, `location_id`, `user_id`, `access_level`
  (`manager` or `viewer`), unique per location/user.
- Tenant owners/admins keep full tenant access. Other members only see the
  locations explicitly assigned to them.

## Rules

1. A user must belong to the location's tenant; assignments across tenants throw
   `AuthorizationException`.
2. `LocationAccessService::visibleLocations()` is the single read path for
   location-scoped lists: tenant admins get every tenant location, members get
   assigned locations, non-members get none.
3. `LocationAccessService::canAccess()` requires tenant membership and either
   the tenant `admin` role or a direct assignment.
4. Teams, invitations and billing remain SaaSykit-owned. Location-scoped team
   assignment and invitation pre-assignment are deferred until the onboarding
   phase needs them; the removed half-built relations were not carried forward.

## Deferred

- A location switcher and management UI (Phase 2+).
- Team-to-location assignment.
- Location-scoped invitation pre-assignment.

## Verification

`tests/Feature/LocationAccessTest.php` covers multi-location assignment,
cross-tenant rejection, admin visibility, member visibility and outsider
access.
