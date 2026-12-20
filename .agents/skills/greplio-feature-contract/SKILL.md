---
name: greplio-feature-contract
description: Use to create frozen feature contracts, maintain the feature registry and coverage matrix, run the deterministic feature delivery gate, and prepare real-business laboratory evidence.
license: MIT
metadata:
  author: greplio
---

# Greplio feature contract and delivery gate

A feature is a customer outcome, not a class, table or test. Status is earned from actual browser and real-data evidence, never declared from source inspection.

## Activation

Use before any customer-feature batch and before any implementation handoff.

## Responsibilities

- Maintain `docs/ai-gbp-manager/feature-inventory/feature-registry.json` as the canonical machine-readable registry with stable IDs and parent IDs.
- Regenerate `feature-coverage-matrix.md` with `npm run qa:coverage`; keep the frozen denominator and report implementation, browser, real-data and independent acceptance coverage separately.
- Write concrete Given/When/Then acceptance criteria per feature. Reject vague criteria such as "works correctly", "feature completed", "tests pass".
- Freeze a batch contract under `docs/ai-gbp-manager/feature-inventory/contracts/` with mandatory feature IDs, previously approved scope, test mappings, browser scenarios, required artifacts and honest completion claims.
- Run `npm run qa:feature-gate -- --contract <file> --sha <tested-sha> --evidence <dir>`. A passing gate means the candidate is reviewable, not accepted.
- Run `npm run qa:feature-gate:test` after changing the gate. Keep known-bad fixtures plus one healthy control.

## Required inputs

- The active release from `RELEASE-CHECKPOINTS.md`.
- The frozen feature registry and the batch being delivered.
- Tested Git revision, evidence folder and actual test logs.

## Expected outputs

- A passing gate result and a reviewable evidence candidate.

## Failure handling

- Missing mandatory IDs, reduced scope, missing evidence, failed or skipped tests, stale revision, duplicate screenshots, invalid checksums or self-awarded acceptance must exit non-zero.

## References

- `docs/ai-gbp-manager/FEATURE-DELIVERY-CONTROL.md`
- `docs/ai-gbp-manager/DELIVERY-PROOF.md`
- `docs/ai-gbp-manager/feature-inventory/feature-registry.json`
- `tests/e2e/support/qa/feature-gate.mjs`
- `tests/e2e/support/qa/feature-gate.test.mjs`
