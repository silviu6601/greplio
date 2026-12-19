# Greplio visual acceptance

Capturing a screenshot is not acceptance. Visual review must inspect the actual image.

## Procedure

1. Capture deterministic screenshots with `npm run qa:visual`.
2. Save application-generated HTML next to the screenshots.
3. Run `npm run qa:review` to index every screenshot into a structured review file.
4. Supply a separate vision-capable reviewer with requirements, expected workflow, business
   facts, expected UI state, before/after/mobile screenshots and sanitized HTML.
5. Record the reviewer's findings as exact visible evidence, never as the implementer's
   self-assigned verdict.

## What the reviewer must identify

Contradictory instructions, duplicate recommendations, wrong lifecycle labels, unexpected
errors, missing buttons, wrong disabled states, broken layout, overlapping/clipped content,
poor mobile readability, missing or unclear owner actions, incorrect business identity,
misleading financial claims and unhelpful generic AI output.

## Review schema

Each screenshot entry contains:

- `requirement_id`
- `screenshot_filename`
- `expected_result`
- `observed_result`
- `exact_visible_evidence`
- `severity`
- `recommended_correction`
- `confidence`
- `verdict`

## Scoring rubric

| Category | Points |
| --- | --- |
| Functional correctness | 25 |
| Business intelligence accuracy | 20 |
| Recommendation consistency | 15 |
| Owner usability | 15 |
| Visual hierarchy | 10 |
| Mobile experience | 10 |
| Accessibility | 5 |
| Total | 100 |

Critical failures override the numerical score. Deterministic assertions complement visual
review; they do not replace it. Use bounded reviewer invocations and never auto-approve
changed visual baselines merely to make tests pass.
