# Greplio R2 feature coverage

Date: 20 December 2026 · Active implementation release R2 · Final functional
correction candidate is recorded in `RELEASE-CHECKPOINTS.md`; this matrix is
the implementer's record, not an independent acceptance verdict.

Status vocabulary: Implemented, Partially implemented, Missing, Blocked
externally, Tested, Evidence available, Awaiting independent verification.

| ID | Requirement | Implementation status | Evidence and notes |
| --- | --- | --- | --- |
| R2-01 | Claim lifecycle survives temporary expiry | Implemented and tested | `FreeAuditConnectionService::cleanupExpired()` excludes claimed rows and never disconnects a team used by a managed location. `FreeAuditCleanupTest` covers unclaimed, claimed, managed-team and repeated cleanup. |
| R2-02 | Secure, idempotent audit claiming | Implemented and tested | `FreeAuditClaimService` validates authenticated user, workspace, team, channel, report identity, status and existing claim under a lock; an unclaimed connection that has passed its temporary window is rejected while an already-claimed connection survives expiry. Repeated claims reuse the same location. `FreeAuditClaimTest` covers success, read failure, idempotency, expired first claim, claimed expiry survival, wrong channel and cross-tenant rejection. |
| R2-03 | Workspace selection without ambiguity | Partially implemented | A single eligible workspace is auto-selected; multiple eligible workspaces raise `workspace_selection_required`. No full workspace-picker UI was added in this package. |
| R2-04 | Registration continuity | Implemented and tested | `CreateTenantIfNeeded` claims a pending `free_audit_conversion` after registration and flashes a recoverable error on failure. |
| R2-05 | Existing login continuity | Implemented and tested | `ClaimFreeAuditOnLogin` retries pending conversions on `Illuminate\Auth\Events\Login`. Covered in `FreeAuditClaimTest`. |
| R2-06 | Public standalone report conversion continuity | Implemented and tested | `RegisterController` redirects a pending `prospect_conversion` to `/prospect/connect`, which explains the next Google connection step. `R2ConversionContinuityTest` covers the route and redirect. |
| R2-07 | Truthful connection status | Implemented and tested | A valid authorization whose first profile read fails stays `connecting`; a failed or unavailable latest read shows a distinct warning and never presents stale data as current. `checkGoogle` can retry and marks `connected` only after a successful read. |
| R2-08 | One authoritative opportunity/action lifecycle | Implemented and tested | Service identity is case-insensitive, so differently cased service names resolve to one identity. A confirmed service renders as “Ready to prepare” instead of “Needs your answer”, and an opportunity with an open or approved action is no longer offered for duplicate preparation. `GrowthActionBridge::actionable()` only returns confirmed, un-actioned opportunities; measurement-only opportunities stay excluded. |
| R2-09 | Decision memory after claim | Implemented and tested | `GrowthOpportunityEngine::adoptTeamDecisions()` copies team-scoped service decisions onto the claimed location before regeneration. Covered in `FreeAuditClaimTest`. |
| R2-10 | Successful unchanged approval | Implemented and tested | `R2ApprovalWorkflowTest` proves an unchanged service diff is approved, existing services are preserved, and approved state persists after reload. |
| R2-11 | Stale approval rejection and regeneration | Implemented and tested | Approval compares the current profile value and rejects a changed proposal as `needs_confirmation` with `stale_proposal`. Covered in `R2ApprovalWorkflowTest`. |
| R2-12 | Manual handoff | Implemented | Approved cards render copyable prepared content and manual steps; provider publishing remains disabled. There is no dedicated owner “I did this” button yet. |
| R2-13 | Opportunity-to-content consistency | Implemented and tested | Confirmed services are eligible for content topics; declined services are suppressed; differently cased duplicate service opportunities produce one topic; updated decisions change future topics. Covered in `ContentManagerServiceTest`. |
| R2-14 | External publishing disabled | Implemented | Publishing remains gated by `services.profile_optimization.public_write_enabled`. No live Google writes were attempted. |
| R2-15 | Live Google OAuth and DEV HTTPS | Blocked externally | No authorized live Google account or DEV HTTPS credentials were available in this environment. Simulated managed state is labelled accordingly. |
| R2-16 | Full regression suite | Tested with known baseline | See evidence test log. The unrelated `MetricServiceTest` ARPU baseline remains open and is recorded separately. |
| R2-F01 | Public evidence protection | Implemented and tested | Shared sanitizer strips CSRF/Livewire/private identifiers; stricter `evidence-verify` scan; previous closure folder re-sanitized and re-zipped; four node sanitizer tests. |
| R2-F02 | Mobile rendering and capture | Implemented | Drawer and dismiss overlay now stay below the topbar on all breakpoints; fresh mobile contexts and settled resize replace mid-transition shots. Visual judgment pending independent reviewer. |
| R2-F03 | Real customer location navigation | Implemented | DEV and simulated journeys click the actual `Manage location` → `Profile growth plan` menu; reload persistence and a two-location switch captured. |
| R2-F04 | AI budget block reconciliation | Implemented and tested | Root cause is `APP_ENV=production` on DEV/local hosts; `TestingSpend` now recognises configured development hosts. `TestingSpendEnvironmentTest` covers the fix. |
| R2-F05 | Profile facts and AI interpretation | Implemented | Failed AI review keeps verified profile facts visible with retry and an owner-friendly message. |
| R2-F06 | Authoritative service opportunity lifecycle | Implemented and tested | Cross-scope duplicate supersession; measurement-only excluded from preparation; stale proposal regenerates in place. |
| R2-F07 | Recommendation score and evidence correctness | Implemented | Unknown coverage no longer renders as 0%; applicable scoring weight is used as fallback; score meaning documented. |
| R2-F08 | Complete stale action recovery | Implemented and tested | `R2ApprovalWorkflowTest::test_stale_proposal_regenerates_without_dropping_existing_services`. |
| R2-F09 | Real Content Center functional proof | Implemented | One genuine DeepSeek Flash `gbp_post` draft generated, saved and verified after reload; sanitized output in `generated-content.json`. |
| R2-F10 | Deployment and HTTPS verification | Partially implemented | DEV HTTPS and authenticated journey verified; deployed revision parity remains open. |

## Requirement-to-evidence notes

- Browser evidence is application-rendered with a simulated connected location
  when live OAuth is unavailable. Provider state is labelled simulated; actual
  application interaction and persisted database state are labelled separately.
- The previous R1 evidence and independent review records are preserved and
  are not re-certified by this matrix.
- Independent functional acceptance is not self-awarded. Live OAuth, DEV HTTPS
  and actual owner observation remain open before R3.
- Evidence for this correction lives under
  `docs/ai-gbp-manager/evidence/r2/2026-12-20-r2-final/`; the requirement matrix
  there maps each R2-F/B id to its observed result and artifacts.
