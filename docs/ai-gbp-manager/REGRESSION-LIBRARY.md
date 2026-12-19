# Greplio regression library

Retained genuine business evidence for deterministic regression checks. Fresh provider
validation stays separate; this library does not authorize new paid provider calls.

Each case records source, original measurement date where known, business identity,
expected behaviors and historical defects. Business names here are public local businesses
already referenced in Greplio's retained evidence.

| Case | What it validates |
| --- | --- |
| Radiant Plumbing | Healthy US plumbing/HVAC identity, keyword relevance, commercial intent and no forced action |
| S & D Plumbing | Deterministic fallback, consistent priorities and sparse-evidence honesty |
| Roto-Rooter | Chain identity, sample denominators, no review-theme extrapolation |
| Deljo | Phone discrepancy that may be call tracking; verify before recommending replacement |
| Terry Black's Barbecue | Single-measured-query honesty; no fabricated extra grids |
| Lincoln Park Zoo | Healthy no-action case with no filler tasks |
| The Art Institute of Chicago | Distinguishing investigations from required decisions |
| Blue Bottle Coffee | Coffee/retail identity and relevance gates outside plumbing |
| Downtown Dental | Non-HVAC service identity and commercial-intent separation |
| La Umbreluțe | Romanian localization and non-US preservation |

## Expected behaviors

- Business identity must match the source business exactly.
- Keyword relevance and commercial intent must be measured separately.
- Geographic ranking denominators (found, top-three, top-ten) must be explicit.
- Competitor identity must exclude other branches, internal listings and irrelevant venues.
- Duplicate detection must catch same-service casing and near-duplicate keywords.
- Confirmed and declined services must be lifecycle-consistent.
- Evidence limitations must be stated rather than extrapolated.
- HTML and PDF facts must match; localization must preserve USD/US-first behavior while
  retaining already-working international display.

## Historical defects

The retained R2 cases exposed: a confirmed service still asking for confirmation, an
approved action still offering duplicate preparation, duplicate content topics differing
only by casing, a failed profile read presented next to current-profile claims, and a
test-count summary that did not match the delivered log. These are validated with generic
checks in `tests/e2e/support/qa/evidence-verify.mjs`, not hardcoded business names.
