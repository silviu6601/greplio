# Risks and Blockers

Date: 2026-11-30.

## Blockers requiring user/owner input

1. Credential exposure: `docs/old greplio env/.env.save` (and two storage copies)
   contains live-looking secrets in Git history. Rotation and history remediation
   require an approved plan; cannot proceed without human sign-off.
2. Off-host backup: the encrypted archive currently exists only on this host. A
   manual copy to separate storage must be performed and verified.
3. Test account email mismatch: the request says `tomtoe6600@yahoo.com`, but the
   only preserved test account is `tomtoe6600@gmail.com`. Confirm which to use.

## Risks

- The baseline test suite has 160 failures; the clean foundation must re-verify
  each reused piece rather than assume green.
- PHPStan reports 1000+ errors at level 3; this is a quality signal, not a blocker
  for restart, but must be addressed in the new code.
- The legacy surface is very large (511 Greplio services, 121 commands); removal
  without a dependency audit risks breaking SaaSykit billing/auth.
- The scheduler runs 37 jobs, including the deferred review-request campaign
  command every minute; it must be disabled in any isolated runtime.
- Historical docs (e.g., `docs/greplio-current-state.md`) may be stale relative to
  the local branch.

## Assumptions

- The local `greplio/original-product-evolution` branch is the intended latest
  implementation and must be preserved remotely.
- `greplio_testing_lv` is a stale test schema and does not need separate
  long-term preservation beyond the backup.
