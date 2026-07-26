# Greplio Reportable Reviews Baseline

## Active owner actions

- Monitor
- Reply publicly
- Try reporting
- Report now

## Main table purpose

Tell the business owner:

1. Should I report this review?
2. Which Google category should I choose?
3. Why?
4. What chance does it have?
5. What should I do next?

## Strict safety

- Greplio does not auto-report reviews.
- Greplio does not call Google reporting endpoints.
- Strict policy gate remains internal.
- Normal customer complaints usually get Reply publicly.
- Rating-only/no-text reviews usually get Monitor.
- Hearsay/viral/off-topic-like reviews may get Try reporting with honest low expectations.

## Badge behavior

- Reportable Reviews sidebar badge counts active Report now + Try reporting rows.
- It excludes Monitor, Reply publicly, reported_manually, removed, and no_action rows.

## Tracking

- "Mark reported manually" is a manual tracking action only.
- It sets report_status=reported_manually and records manually_reported_at/by.
- It does not submit anything to Google.

## Exports

- Default export/dashboard uses rating <= reportability threshold, currently rating <= 3.
- Use --all for full audit exports including all analyzed reviews.

## AI config

Reportability uses its own env/config only:

- GREPLIO_REVIEW_REPORTABILITY_AI_ENABLED
- GREPLIO_OPENAI_REPORTABILITY_MODEL
- GREPLIO_OPENAI_REPORTABILITY_REASONING_EFFORT
- GREPLIO_OPENAI_REPORTABILITY_MAX_OUTPUT_TOKENS

It must not use review-reply AI config.
