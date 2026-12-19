---
name: greplio-provider-verification
description: Use for Google Business Profile OAuth, bundle.social reconciliation, profile read/write capability inventory and truthful connection status. No live mutation unless explicitly authorized.
license: MIT
metadata:
  author: greplio
---

# Greplio provider verification

Use when claiming a location, reading profiles, preparing service diffs or verifying provider state.

## Activation

Use for OAuth, connection state, provider read-back, simulated connected state and publishing gates.

## Responsibilities

- Keep `services.profile_optimization.public_write_enabled` off unless authorized.
- Reconcile public findings with the managed profile; suppress resolved gaps; preserve owner decisions.
- A failed or stale profile read must never be presented as current.
- Label simulated provider state clearly; distinguish simulated from real provider operations.

## Required inputs

- The exact authorized tenant/location and the provider capability being exercised.

## Expected outputs

- Truthful connection status and an exact before/after payload with preserved existing fields.

## Failure handling

- No live Google writes, review replies, messages or charges without explicit owner authorization.

## References

- `docs/ai-gbp-manager/CUSTOM-OAUTH-ONBOARDING.md`
- `docs/ai-gbp-manager/RELEASE-CHECKPOINTS.md`
