# GROWTH-05.2 investigation and root causes

Tested revision: 53e4dc71. Branch: feature/customer-dashboard. Deployed DEV revision
could not be changed from this environment (no deployer host/credentials), so DEV
browser verification was run against the existing deployment and is recorded as
BLOCKED for any requirement that depends on the new revision being served.

## 1. Existing-data discrepancies (from GROWTH-05.1.3)

### Home showed 7 service decisions while Services showed 6

Root cause: Home's OwnerAttention counted raw open `unconfirmed_service` Growth
Opportunity rows (plus a catalogue-pending helper), while Services derived its
suggestion count from `ServiceInventoryService::sections()`, which deduplicates by
the shared `ServiceConfirmationKey` concept and excludes configured, confirmed and
declined names. Two differently-shaped counts described the same business fact.

Correction: `OwnerAttention` now reads `ServiceInventoryService::pendingDecisions()`,
and that method computes the same concept-deduplicated count from the retained
snapshot, service decisions and open opportunities. The full-suite query-count guard
still passes (61 queries on the tested screen).

### Separate Endodontic Treatment / Tratamentul Endodontic / Root Canal Specialist rows

Root cause: the older intelligence cycle had persisted one row per wording before the
current classification rules were active, and those derived rows were never
reprocessed. `Root Canal Specialist` was also wrongly treated as a service candidate.

Correction: a new `intelligence:reconcile {location}` command reprocesses the latest
retained observation through the current relevance, candidate, planner and Growth
Opportunity Engine rules. Equivalent wordings collapse to one concept and obsolete or
non-qualifying rows are superseded through the existing engine lifecycle. The
original phrases remain retained evidence and are never deleted.

### December 31 summary vs January 1 ranking grids

Root cause: the stored cycle `plan.freshness.ranking` had been computed before the
two January 1 grids completed, while the `observation.ranking` section held the newer
scans. Replanning from the retained observation restored the correct values:
`observed_at` 2027-01-01T10:24:42Z (latest successful), `oldest_observed_at`
2026-12-31T20:20:39Z (oldest active).

## 2. Provider integration research

The existing integration is sufficient and was reused:

- `BundleSocialClient` already exposes location read, `locations.patch`-based
  location update (including `validateOnly`), available-category catalogue, service
  list read and service list update.
- `GoogleProfileReadService` reads all authorized fields and derives
  `service_list_editable` from `metadata.canModifyServiceList`.
- `ProfileProposalService` proposes exact owner-entered or catalogue-validated
  changes; `GrowthActionBridge` prepares service additions from confirmed
  opportunities; `ProfileChangeExecutionService` executes approved actions and
  verifies them only after an authorized read-back.

Greplio tenant/location mapping: a `Location` stores `tenant_id`,
  `bundle_team_id` (the bundle.social team owning the OAuth token) and
  `google_location_id` (the authorized Google listing, for example
  `accounts/1/locations/2`). Bundle.social API calls use `bundle_team_id` as the
  `teamId`; the provider resolves the authorized listing for that team.

## 3. Implementation corrections

- `GrowthActionBridge::prepareService` now writes a verified predefined service as
  a `structuredServiceItem` with its official `serviceTypeId` when the location's
  category catalogue provides one, and preserves the complete existing list plus the
  one approved addition.
- `ProfileChangeExecutionService` behavior was covered by provider-fixture tests:
  success only after read-back, waiting for Google review, provider rejection,
  timeout reads state before failing, stale state, unsupported capability and
  duplicate execution prevention.
- The acceptance validator now parses structured PHPUnit, Playwright, Node and
  manual artifacts, validates exact test identities, recorded outcomes and revision
  consistency, and rejects requirement-ID-only or older-revision failed evidence.
