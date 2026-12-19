---
name: greplio-dataforseo
description: Use for DataForSEO provider integration, cost control, budget ceilings, request batching and provider response handling. Never authorizes live paid calls.
license: MIT
metadata:
  author: greplio
---

# Greplio DataForSEO

Use the provider carefully and preserve the shared testing ceiling.

## Activation

Use when touching DataForSEO adapters, budgets, retries, caching or provider fixtures.

## Responsibilities

- Respect the owner-authorized USD 100/day shared testing ceiling in development environments.
- Record billed, reserved, failed and settled amounts separately.
- Batch, deduplicate and cache only where permitted; no unnecessary reruns of paid providers.
- Keep fresh provider validation separate from retained-data regression.

## Required inputs

- Exact endpoint, geography, depth, language and expected cost before any paid call.

## Expected outputs

- Cost ledger updates plus sanitized provider evidence with date and scope.

## Failure handling

- No external provider calls in tests.
- If budget or access is blocked, record the exact missing proof and continue safe local work.

## References

- `docs/ai-gbp-manager/DATAFORSEO-JSON-FIELD-INVENTORY.md`
- `docs/ai-gbp-manager/DATAFORSEO-LIVE-CATALOGUE-VALIDATION.md`
- `docs/ai-gbp-manager/RELEASE-CHECKPOINTS.md` (budget decision)
