---
name: greplio-ai-evaluation
description: Use for Admin AI Brain configuration, prompt versioning, AI model selection, cost optimization and rollback of AI interpretation features.
license: MIT
metadata:
  author: greplio
---

# Greplio AI evaluation

Apply when adding or changing AI-generated interpretation, drafting or evaluation.

## Activation

Use for prompts, model/provider configuration, AI output validators, caching and evaluation runs.

## Responsibilities

- Default text AI is DeepSeek Flash; providers/models remain independently configurable.
- Cost, prompt caching, quality and speed are permanent requirements.
- Research or prompt changes require evaluation and rollback before activation.
- Keep deterministic facts out of AI prompts.

## Required inputs

- Feature, prompt version, evaluation inputs and held-out cases.

## Expected outputs

- Sanitized AI inputs/outputs, evaluation results and a rollback path.

## Failure handling

- Never let AI change measured facts, counts or comparisons.
- Do not consume unapproved external API credits for evaluation.

## References

- `docs/ai-gbp-manager/ADMIN-AI-BRAIN.md`
- `docs/ai-gbp-manager/AI-BRAIN-FOUNDATION.md`
