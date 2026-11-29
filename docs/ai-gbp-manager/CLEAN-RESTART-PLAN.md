# Clean Restart Plan

Date: 2026-11-30. No Phase 1 work has begun. This plan is proposed for approval.

## Principle

Rebuild on a clean SaaSykit foundation inside the existing repository. Old Greplio
functionality remains available through Git backups and is carried forward only
where it genuinely simplifies the new product.

## Post-acceptance initial baseline

Keep only:

- Authentication and registration.
- Essential SaaSykit infrastructure.
- Tenancy, user management, roles/permissions.
- Essential billing infrastructure.
- A minimal responsive customer interface.
- A minimal administration interface.
- Verified reusable integration foundations (bundle.social + DataForSEO adapters).

## First customer journey (Phase 1)

1. Welcome to Greplio.
2. Onboarding.
3. Add a new business location.
4. Identify and confirm the Google Business Profile.
5. Connect Google Business Profile.
6. Initial AI business discovery.
7. Initial business assessment.

## Test account onboarding state (preserved user)

The preserved account is `tomtoe6600@gmail.com`. Plan for Phase 1 (not executed in
Phase 0):

1. Keep the user's password hash and record unchanged.
2. Isolate the user in the isolated dev database to a single fresh tenant with no
   locations (do not delete unrelated users or production data).
3. Do not hardcode the email in application logic or committed seeders; seed only
   in the isolated environment via a non-committed mechanism.
4. The user then experiences Login -> Onboarding -> Add a new location from scratch.

The request's `tomtoe6600@yahoo.com` does not exist; see RISKS-AND-BLOCKERS.md.

## Sequencing (after Phase 0 approval)

- Phase 1: clean SaaSykit foundation + tenancy/location assignments + invitations
  + billing + shared notification/action skeleton + responsive app shell +
  onboarding/location-connection.
- Phase 2: Admin AI Brain foundation and feature registry.
- Subsequent: each feature ships with its registered intelligence module.
- Last: customer SMS/email review campaigns and CRM.

## Cleanup approval gate

Before any deletion or database reset, the Phase 0 evidence and this plan must be
independently reviewed and approved. Do not run `migrate:fresh` on real data.
