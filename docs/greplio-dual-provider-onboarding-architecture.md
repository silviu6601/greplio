# Greplio Dual-Provider Onboarding Architecture

## Canonical direction

Greplio keeps both providers from the first customer interaction:

- DataForSEO remains the read, discovery, profile, review, and analytics provider.
- Bundle.social remains the authenticated Google connection, authorized GBP destination discovery, future publishing, writable review identity, and future owner-reply provider.

Greplio owns tenant scope, location identity, authorization, mappings, reconciliation, approvals, scheduling, audit, and failure handling.

## Provider responsibilities

### DataForSEO

- Google business and profile discovery input.
- Public Google Business Profile read sync.
- Google review discovery and read sync.
- Review analytics, reportability inputs, risk signals, and historical enrichment.
- Local SEO and business-update discovery.
- No Google writes, posts, or owner replies.

### Bundle.social

- Google Business OAuth.
- Authenticated Google Business connection.
- Authorized GBP destination discovery.
- Future Google Business post publishing.
- Google review import for authoritative writable review identity.
- Future Google review owner replies.
- No replacement for DataForSEO read analytics.

### Greplio

- Tenant and Location ownership.
- User and location authorization.
- DataForSEO read identity and sync state.
- Bundle provider workspace, identity, connection, destination, and binding state.
- Exact provider reconciliation.
- Review provider mapping.
- Approval, scheduling, audit, and failure handling.

## Onboarding flow

### Step 1: create account and tenant

- Customer action: create account and choose workspace name.
- Synchronous work: SaaSykit account/tenant enrollment.
- Asynchronous work: none.
- Provider: none.
- Persisted state: Tenant.
- Failure/resume: standard auth and tenant creation retry; onboarding starts after tenant exists.

### Step 2: create first Location

- Customer action: add business information or select a Google profile.
- Synchronous work: validate tenant scope, entitlements, and location uniqueness.
- Asynchronous work: queue initial onboarding dispatch after the Location is created.
- Provider: Google Places/DataForSEO discovery inputs when the location is added from Google.
- Persisted state: Location plus local business fields.
- Failure/resume: Location creation is atomic. If queued work fails, the Location remains and onboarding can resume.

### Step 3: DataForSEO discovery and read-side setup

- Customer action: review or correct the discovered business profile.
- Synchronous work: create or update the Location and its read-side Google identity.
- Asynchronous work: DataForSEO review sync, business-profile sync, local SEO sync, and monitoring bootstrap.
- Provider: DataForSEO.
- Persisted state: ExternalLocationIdentity, ReviewSyncRun, BusinessProfileSyncRun, BusinessProfileSnapshot, Review, LocationSeoSuggestion, and related sync state.
- Failure/resume: jobs are idempotent and lock-scoped. A failure leaves terminal sync-run state and the Location remains in read-only/setup-required state.

### Step 4: connect Google through Bundle.social

- Customer action: click Connect Google Business and complete OAuth.
- Synchronous work: create or reuse the Greplio-owned Bundle team, create a short-lived hosted portal URL, and redirect the customer.
- Asynchronous work: after callback, reconcile the team and discovered SocialAccount.
- Provider: Bundle.social.
- Persisted state: SocialWorkspace, SocialProviderIdentity, SocialConnection, and SocialDestination.
- Failure/resume: OAuth is skippable. Read-only DataForSEO features remain available. If OAuth is abandoned, resume at Connect Google.

### Step 5: discover and map GBP destinations

- Customer action: review available Google Business Profiles and map them to Greplio Locations.
- Synchronous work: resolve the selected destination, validate tenant/location scope, and create a primary binding.
- Asynchronous work: refresh provider truth and recalculate connection health.
- Provider: Bundle.social.
- Persisted state: SocialDestination and LocationSocialDestination.
- Failure/resume: mapping is resumable. Unmapped destinations remain candidates and do not make a Location fully connected.

### Step 6: verify exact writable destination

- Customer action: confirm the selected destination.
- Synchronous work: verify the connection's selected external destination exactly matches the binding.
- Asynchronous work: reconciliation and health refresh.
- Provider: Bundle.social.
- Persisted state: verified LocationSocialDestination with verified_at and audit event.
- Failure/resume: mismatch moves the binding to needs_review and blocks writes.

### Step 7: initial provider synchronization

- Customer action: return to the dashboard.
- Synchronous work: none.
- Asynchronous work: DataForSEO reads and Bundle reconciliation continue on Horizon.
- Provider: DataForSEO and Bundle.social.
- Persisted state: sync runs, snapshots, reviews, provider identity, connection health, and audit records.
- Failure/resume: sync jobs retry with backoff. Customer-facing states derive from persisted terminal/running state.

### Step 8: enter dashboard

- Customer action: view coverage and operational readiness.
- Synchronous work: aggregate connection and sync health.
- Asynchronous work: none required.
- Provider: none.
- Persisted state: no new writes except optional onboarding checklist completion.
- Failure/resume: dashboard remains usable with partial data.

## Location provider state model

Customer-facing states:

- CONNECTED: active verified Bundle destination and healthy DataForSEO read identity.
- NEEDS_GOOGLE_CONNECTION: DataForSEO read identity exists, but no authorized Bundle connection.
- NEEDS_LOCATION_MAPPING: Google is connected, but no verified primary destination binding.
- NEEDS_RECONNECT: Bundle connection is disconnected or reauth-required.
- READ_ONLY: DataForSEO is available but Google publishing and replies are setup-required.
- NEEDS_ATTENTION: provider mismatch, stale sync, failed reconciliation, or ambiguous binding.

Transitions are derived, never stored as the only source of truth:

- no DataForSEO identity -> NEEDS_GOOGLE_CONNECTION or profile setup required.
- DataForSEO healthy + no Bundle -> READ_ONLY.
- Bundle connected but no mapping -> NEEDS_LOCATION_MAPPING.
- mapping verified + provider truth matches -> CONNECTED.
- disconnect/reauth event -> NEEDS_RECONNECT.
- mismatch/failure -> NEEDS_ATTENTION.

## Multi-location onboarding

One Google account may expose many GBP destinations. Greplio presents each destination with business name, address, and a map action. The customer maps each destination to an existing or new Greplio Location.

If additional Locations are not visible, the customer may connect another Google account. Greplio does not assume one Google identity equals one Location.

Overlapping access is allowed as discovery evidence, but a write binding requires one exact, verified primary destination. The same destination seen through another identity is not auto-promoted without explicit verification.

The customer never sees Bundle Team IDs, SocialAccount IDs, channel IDs, or DataForSEO internal identifiers.

## Data model

Keep:

- Tenant
- Location
- SocialWorkspace
- SocialProviderIdentity
- SocialConnection
- SocialDestination
- LocationSocialDestination
- ExternalLocationIdentity
- ReviewSyncRun
- BusinessProfileSyncRun
- BusinessProfileSnapshot
- Review
- ReviewReplyDraft
- SocialAuditEvent

Modify or refine:

- Extend connection-health derivation to combine DataForSEO read health and Bundle write health.
- Add a dedicated onboarding progress or resumable step record if the existing checklist is not sufficient for state transitions.
- Add Bundle review import state and writable-review mapping once the non-empty review source is certified.

Add:

- ReviewProviderMapping for exact writable review identity.
- BundleReviewImportRun for import idempotency, quota, and polling state.
- BundleReview if imported review rows need to be retained separately from the DataForSEO Review row.

Remove:

- None. Existing generic provider and location models are reused.

## Review architecture

### DataForSEO read path

Google review data flows through DataForSEO into the existing ReviewSyncService and Review model. This path continues to drive dashboards, alerts, analytics, reportability, and reply-draft generation.

### Bundle writable identity path

Bundle review import provides the authoritative writable Google review identity. A future ReviewProviderMapping persists:

- tenant_id
- location_id
- greplio_review_id
- provider
- provider_workspace_id
- provider_team_id
- provider_social_account_id
- provider_review_id
- external_review_id
- external_destination_id
- verified_at
- verification_method

Only verification_method=EXACT is eligible for an owner reply.

If DataForSEO and Bundle identifiers are later proven equivalent, Greplio may store that exact relationship. If not, Greplio keeps DataForSEO as the read source and Bundle as the writable review identity. No fuzzy bridge is allowed for a write.

## Publishing architecture

### Approval path

Greplio creates a draft or post request, scopes it to a Location, resolves the exact verified Bundle destination, validates tenant and location authorization, and requires human approval before any external write.

### Scheduled path

Greplio stores local scheduling state and calls the provider at execution time under the provider lock. Native Bundle scheduling is not assumed until the final team topology and selected-channel behavior are certified.

### Provider verification path

Every future post or owner reply follows:

authorize -> Tenant -> Location -> exact writable binding -> provider lock -> GET provider truth -> verify exact destination -> execute write -> fetch provider result -> verify -> audit.

## Customer UX

### Onboarding

The onboarding screen distinguishes:

- Location created.
- Google profile read identity present.
- DataForSEO read sync started.
- Google Business connection required.
- Google Business Profile mapping required.
- Fully connected.

### HQ coverage

The coverage view shows Location, Reviews, Google Connection, Posting, and Replies. It derives each column from provider facts and does not expose internal IDs.

### Location settings

Location settings separate read-side Google identity from write-side Google connection and destination mapping. Read-only and setup-required states are visible and actionable.

### Needs-attention states

Needs-attention surfaces provider mismatches, reconnect requirements, stale read data, and failed verification. It never auto-fixes or auto-publishes.

## Safety and invariants

Tenant:

- Tenant is always the authorization boundary.
- Provider Team or destination IDs do not authorize access by themselves.

Location:

- Every Location belongs to one Tenant.
- A write requires an active, verified primary destination binding.
- A read can proceed from DataForSEO without a Bundle write binding.

Provider:

- A SocialAccount is not a Location.
- A Bundle Team is not a Tenant.
- A selected GBP channel is not the same as a verified Greplio binding.
- Writes use exact Bundle destination identity.

Idempotency:

- Location creation is tenant-scoped and unique.
- ExternalLocationIdentity is unique by tenant, provider, and external ID.
- SocialProviderIdentity is unique by tenant, provider, and provider_user_id.
- SocialConnection is unique by workspace and provider.
- SocialDestination is unique by connection and external channel.
- LocationSocialDestination is unique by Location, provider, and primary role.
- ReviewProviderMapping is unique by review and provider review identity.

Resumability:

- OAuth callback, Google reconnect, DataForSEO retry, Bundle reconciliation, and mapping refresh are repeatable.
- Interrupted onboarding resumes at the first incomplete provider step.

## Scale

The design supports 100 customers and approximately 1,000 Locations without coupling UX to Team cardinality.

- DataForSEO work remains queue-scoped and rate-limited by existing Horizon jobs.
- Bundle reconciliation remains async and team-scoped.
- Connection-health aggregation is batched or cached by tenant.
- Provider identity and destination discovery are bulk-safe.

## Recommended implementation phases

### Phase 1: dual-provider Location foundation

Deliver:

- canonical read-side and write-side Location provider relationships.
- resumable onboarding steps for Location, DataForSEO, Google OAuth, and destination mapping.
- connection-health service and customer-facing Location states.
- HQ coverage view.
- idempotent reconciliation and mapping foundations.

### Phase 2: authenticated Google provisioning

Deliver:

- production-safe hosted portal flow for additional Google identities.
- multi-destination discovery and mapping UX.
- reconnect and disconnect state handling.
- provider mismatch detection without changing final Team topology.

### Phase 3: writable review identity

Deliver:

- Bundle review import state.
- ReviewProviderMapping with exact verification.
- DataForSEO read pipeline preservation.
- no owner-reply write until a non-empty certified review source exists.

### Phase 4: publishing and owner replies

Deliver:

- approval mode post publishing.
- approval mode owner replies using exact writable mappings.
- provider verification and audit trail.
- scheduled publishing after lock and selected-channel behavior are certified.

## Final readiness

This document is architecture and implementation-planning only.

PRODUCTION_TOUCHED=NO

ARCHITECTURE_READY_FOR_ONBOARDING_IMPLEMENTATION=YES

## Phase 1 implementation status

Delivered:

- LocationConnectionHealthService derives read, Google connection, destination verification, posting, and review-reply dimensions from persisted facts.
- LocationOnboardingProgressService derives resumable onboarding stages without a redundant progress table.
- SocialCoverageService now renders Reviews, Google Connection, Posting, and Replies from local persisted state.
- Location View exposes a customer-safe provider-connection status modal.
- Setup Greplio surfaces the Google Business setup path without provider terminology.
- Bundle OAuth return pages trigger idempotent background reconciliation.

Review-reply readiness remains false until exact writable review identity is certified in a later phase.

## Phase 2 implementation status

Delivered:

- Canonical BundleSocialWorkspaceResolver hides provider workspace cardinality from customer flows.
- BundleSocialPortalService creates fresh GOOGLE_BUSINESS portal sessions through the canonical connection service.
- Customer actions distinguish Connect Google, Choose Business Profile, Change Business Profile, and Reconnect.
- Exact Business Profile changes update the existing primary binding instead of creating duplicate Location bindings.
- Disconnect fails closed when a provider workspace scope is ambiguous.
- Bundle return handling remains debounced and idempotent.
- HQ and Location provider modals use operational actions without exposing provider IDs.

Google posts and review owner replies remain unimplemented.

## Seamless Add Location integration

The canonical customer entry point is Add Location.

- DataForSEO discovery and read setup begin immediately after Location save.
- Bundle OAuth is optional and occurs after the Location is persisted.
- Save Location continues to the Location-scoped Connect Google Business step.
- Save and add another Location does not force OAuth.
- Do this later remains a first-class skip path.
- One Google connection can later discover destinations for multiple existing Locations.

Initial Google authentication does not originate from Social Accounts; that screen remains an advanced management destination.

## Phase 3 implementation status

Delivered:

- BundleReviewImportRun persists provider import state, quota evidence, and terminal status.
- ReviewProviderMapping persists exact Bundle writable review identity separately from DataForSEO review rows.
- BundleGoogleReviewClient and BundleGoogleReviewImportService provide one canonical review import/reconciliation path.
- Imported review mappings require exact externalReviewId-to-destination identity and are idempotent.
- LocationConnectionHealthService now treats owner replies as ready only when an exact eligible writable mapping exists.
- DataForSEO review reads remain unchanged.

No owner-reply write is implemented. A real non-empty Google review source is still required before the controlled write test.

## Provider client-selection rule

ArrayBundleSocialClient is test/fake infrastructure only.

The real DEV UI resolves HttpBundleSocialClient when Bundle.social is enabled, even with APP_ENV=local. ArrayBundleSocialClient is selected only in automated tests or explicit fake mode.

Fake-looking persisted provider teams are repaired through the canonical workspace resolver before portal creation.
