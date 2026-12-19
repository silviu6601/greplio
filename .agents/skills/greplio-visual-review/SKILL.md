---
name: greplio-visual-review
description: Use to inspect actual Greplio screenshots with a vision-capable reviewer, apply the 100-point rubric, and record structured visual acceptance findings without self-acceptance.
license: MIT
metadata:
  author: greplio
---

# Greplio visual review

Capturing screenshots is not acceptance. A separate reviewer must inspect the images.

## Activation

Use after browser QA captures screenshots, and before claiming visual acceptance.

## Responsibilities

- Supply the reviewer with requirements, expected workflow, business facts, expected UI state,
  before/after/mobile screenshots and sanitized rendered HTML.
- Never pass the implementer's own verdict as evidence of correctness.
- Look for contradictory instructions, duplicate recommendations, wrong lifecycle labels,
  missing/disabled controls, broken layout, clipped content, poor mobile readability,
  incorrect identity, misleading financial claims and generic AI output.
- Use `npm run qa:review` to index screenshots, then fill observed fields with exact visible evidence.

## Required inputs

- Screenshot directory plus `tests/e2e/support/qa/review-requirements.json`.

## Expected outputs

- `visual-review.json` with requirement_id, filename, expected/observed result, exact evidence,
  severity, correction, confidence and verdict.
- A 0–100 score: functional 25, business intelligence 20, consistency 15, owner usability 15,
  visual hierarchy 10, mobile 10, accessibility 5. Critical failures override the score.

## Failure handling

- Missing visual inspection is a blocker, not an implementation blocker to ignore.
- Do not auto-approve changed baselines to make visual tests pass.

## References

- `docs/ai-gbp-manager/VISUAL-ACCEPTANCE.md`
- `docs/ai-gbp-manager/DELIVERY-PROOF.md`
