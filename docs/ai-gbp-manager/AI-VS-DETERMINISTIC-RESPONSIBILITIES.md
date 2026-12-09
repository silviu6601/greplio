# AI vs deterministic responsibilities

Date: 2026-12-09. Owner decision: deterministic first.

## Rule

Anything that can be reliably determined from structured evidence is computed
with programming logic. AI is used only for genuine semantic intelligence, and
it never changes measured facts.

## Deterministic (no AI)

- Reading and normalizing provider JSON.
- Presence, absence, emptiness and explicit-zero checks.
- Counting items, reviews, posts, photos and categories.
- Numeric comparisons and thresholds.
- Date/timestamp differences and item age.
- Duplicate detection and exact identifier matching.
- Schema validation and required-field checks.
- Geographic top-3/top-10 coverage and rank aggregation.
- Field-change detection between snapshots.
- Demand source/scope labeling (national vs local vs impressions).
- Evidence-state classification of a raw value.

## AI (DeepSeek Flash by default)

- Business understanding from validated evidence.
- Commercial keyword relevance and intent interpretation.
- Interpreting customer feedback and review themes.
- Evaluating category and service opportunities semantically.
- Understanding competitor relevance.
- Prioritizing and grouping applicable findings into useful improvements.
- Preparing personalized descriptions, services, posts and review replies.
- Generating minimal owner-confirmation questions.
- Explaining verified findings in plain English.
- Researching new audit-rule improvements.

## Boundary rules

- AI input is compact normalized evidence, never complete raw provider JSON.
- AI output must not restate or alter a measured fact; deterministic values are
  passed through and only interpreted, grouped and explained by AI.
- If AI classification fails, independently validated candidates are preserved,
  unsupported candidates stay out of the acquisition portfolio, and degraded
  operation is labeled as incomplete — never as premium quality.
- A detected deterministic issue never auto-authorizes a Google profile change.

## Prompt construction (cache-friendly)

Stable prefix first: system instructions, feature instructions, approved
versioned knowledge, output schema and examples. Then business-specific
evidence, then the changing task. No timestamps, request ids or business names
before the reusable prefix.
