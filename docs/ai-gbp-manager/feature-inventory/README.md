# Greplio feature inventory and delivery control

Owner-mandated pause on customer-feature construction. This directory holds the frozen inventory and the executable delivery gate.

- `feature-registry.json` — canonical machine-readable registry with stable IDs and separate status axes.
- `feature-coverage-matrix.md` — generated human-readable coverage with separate percentages.
- `feature-evidence-index.md` — generated index mapping every feature ID to evidence.
- `control-coverage-matrix.md` — generated control-level functional coverage.
- `screen-inventory.md` — observed customer-facing screens and defect categories.
- `feature-acceptance-contracts.md` — Given/When/Then contracts per feature group.
- `real-business-benchmark-plan.md` — six-business evaluation harness and rubric.
- `implementation-batches.md` — future delivery order (not started).
- `contracts/` — example passing and deliberately incomplete batch contracts.
- `evidence/` — screenshots, walkthrough reports and gate logs.

Commands:

```bash
npm run qa:coverage
npm run qa:feature-gate -- --contract <contract.json> --sha <sha> --evidence <dir>
npm run qa:feature-gate:test
```

A passing gate means the candidate is ready for independent review; it never awards acceptance.
