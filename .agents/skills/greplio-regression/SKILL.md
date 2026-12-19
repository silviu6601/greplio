---
name: greplio-regression
description: Use for retained-data regression testing across the permanent Greplio regression library. No paid provider reruns.
license: MIT
metadata:
  author: greplio
---

# Greplio regression

Use retained genuine business evidence to catch regressions in identity, relevance and calculations.

## Activation

Use when changing audit, ranking, competitor, service, content or report logic.

## Responsibilities

- Run representative cases from `docs/ai-gbp-manager/REGRESSION-LIBRARY.md`.
- Cover healthy, sparse, conflicting and localized (Romanian and US) cases.
- Keep retained-data regression separate from fresh provider validation.

## Required inputs

- The changed engine and the retained cases that exercise it.

## Expected outputs

- Pass/fail evidence per case with the original measurement date and source preserved.

## Failure handling

- Do not rerun paid providers to satisfy regression tests.
- Do not hardcode business names or hashes into general checks.

## References

- `docs/ai-gbp-manager/REGRESSION-LIBRARY.md`
- `tests/e2e/support/qa/evidence-verify.mjs`
