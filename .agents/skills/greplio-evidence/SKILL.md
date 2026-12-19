---
name: greplio-evidence
description: Use to package, validate and hand off Greplio delivery evidence: manifests, checksums, ZIPs, HTML/PDF/screenshots, test logs, costs and remote verification.
license: MIT
metadata:
  author: greplio
---

# Greplio evidence

Evidence must be real, inspectable and independently verifiable.

## Activation

Use before any implementation handoff and before requesting independent review.

## Responsibilities

- Follow `docs/ai-gbp-manager/DELIVERY-PROOF.md` exactly.
- Produce a requirement-to-evidence checklist, sanitized artifacts, checksums and a ZIP with SHA-256.
- Run `npm run qa:verify` on the evidence folder and fix real failures before handoff.
- Never turn a failed check into a pass by deleting evidence or weakening an assertion.

## Required inputs

- Tested SHA, environment, operator, business cases, test counts, costs and blockers.

## Expected outputs

- Pinned GitHub links, a downloadable ZIP, checksum sidecar, and a passing validation report.

## Failure handling

- Missing proof stays unverified; record it explicitly rather than claiming completion.

## References

- `docs/ai-gbp-manager/DELIVERY-PROOF.md`
- `tests/e2e/support/qa/evidence-verify.mjs`
- `docs/ai-gbp-manager/QA-COMMANDS.md`
