---
name: greplio-implementation
description: Use when implementing or modifying Greplio Laravel/Livewire/Filament code, migrations, services, jobs, routes or tests. Covers tenant scoping, deterministic-first rules, SaaSykit conventions and code quality.
license: MIT
metadata:
  author: greplio
---

# Greplio implementation

Apply before editing any Greplio application code.

## Activation

Use for controllers, models, migrations, services, actions, Filament pages/resources, Livewire
components, routes, jobs, schedulers and their tests.

## Responsibilities

- Read `AGENTS.md`, the active release and `docs/ai-gbp-manager/DELIVERY-PROOF.md` first.
- Preserve tenant scoping and permissions; do not expose provider names in normal customer UI.
- Deterministic first: counts, comparisons, eligibility and arithmetic use code, not AI.
- Keep AI for semantic work only; AI must never change measured facts.
- DeepSeek Flash is the default text model unless explicitly configured per feature.
- Follow existing conventions; use `vendor/bin/pint --dirty --format agent` after PHP edits.

## Required inputs

- Requirement IDs and acceptance scenarios before coding.
- The specific route/page, operator action and expected persisted state.

## Expected outputs

- Focused, passing tests for happy, failure and edge paths.
- Evidence that the real page/route works, not only helper methods.

## Failure handling

- Do not change billing calculations to force a green suite (known unrelated ARPU baseline).
- Do not guess SaaSykit route names or lifecycle hooks; inspect upstream docs/code first.

## References

- `AGENTS.md`
- `docs/ai-gbp-manager/DELIVERY-PROOF.md`
- `docs/ai-gbp-manager/RELEASE-CHECKPOINTS.md`
- SaaSykit docs and upstream code when touching SaaSykit-owned flows.
