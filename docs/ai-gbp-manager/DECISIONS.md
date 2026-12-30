# Decisions

Date: 2026-11-30.

1. The audit target is the actual latest implementation: local branch
   `greplio/original-product-evolution` (`e4e1985d`), not the GitHub default.
2. Backups are stored encrypted outside Git under
   `/root/backups/greplio-phase0-2026-11-29/`; the passphrase is kept separately.
3. Credential rotation and Git-history remediation are documented but not executed
   (requires explicit human approval).
4. The preserved test account is the existing `tomtoe6600@gmail.com`; the
   `@yahoo.com` address is treated as a discrepancy to confirm with the requester.
5. No product source, migration, table, or test was deleted during Phase 0.
6. No provider write, live message, billing action, or scheduler run was performed.
7. The clean restart keeps the SaaSykit foundation and verified integration
   adapters, consolidates intelligence into one shared Admin AI Brain, and defers
   customer messaging/CRM.
8. Billing is per subscribed location, pending final billing verification.
9. Development agent independence (30 December 2026): one authoritative `AGENTS.md` with
   `CLAUDE.md`/`CLAUDE.MD` symlinked to it; one canonical skill source under `.agents/skills/`
   mirrored into `.claude/skills/` by symlink; one master plan (`MASTER-ROADMAP.md`) and one checkpoint
   register (`RELEASE-CHECKPOINTS.md`). Development-agent AI configuration stays separate from
   Greplio runtime AI configuration. See `AGENT-INDEPENDENCE.md`.
