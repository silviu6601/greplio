# Real-business benchmark plan

This defines the reusable evaluation harness for Greplio's customer-facing intelligence. It is not permission to redesign the intelligence engines, and it never hardcodes business-specific recommendations.

## Controls

- Shared testing ceiling: **USD 100 per application day** across audit and AI reservations; narrower configured guardrails are retained and never exceeded.
- Full ranking grid stays **10x10** (100 point-query pairs per full grid). Weekly samples use a separate, explicitly labelled 30-term x 9-point schedule and are never compared with a full 10x10 baseline.
- No unauthorized external writes, publication, customer messages or charges. All owner decisions and connections in isolated QA locations are labelled simulated.

## Business cases

At least six genuine public businesses, with at least three previously unseen in any earlier run:

| # | Vertical | Requirement | Purpose |
| --- | --- | --- | --- |
| 1 | Plumbing | Real US plumbing business with a service gap | Core R1/R2 path, commercial relevance |
| 2 | HVAC | Real US HVAC contractor | Second core vertical, keyword and ranking diversity |
| 3 | Dentistry | Real US dental practice | Professional service; contrast with trades |
| 4 | Restaurant | Real US restaurant | Tests review/photo emphasis and irrelevant-service suppression |
| 5 | Automotive repair | Real US auto shop | Trade variant with distinct categories/services |
| 6 | Healthy or sparse-data | A healthy profile or a sparse/quiet location | No forced actions; honest no-op and missing-data path |

Three of the six must not have appeared in prior audit evidence. Business identities come from genuine public GBP listings; only identity and permitted dated public observations are seeded into isolated DEV/QA locations.

## Provenance rules

Every record is labelled with exactly one origin:

- `public-gbp-observation` — genuine public Google Business Profile observation.
- `dataforseo-measurement` — genuine provider measurement with date, depth and cost.
- `genuine-ai` — real Admin AI Brain output.
- `simulated-owner-decision` — owner decision simulated in an isolated QA location.
- `simulated-connection` — Google connection simulated for testing.
- `simulated-execution` — profile change applied in simulation only.

Never claim a simulated change was applied to Google.

## Per-case evidence

- Application-generated standalone HTML report and matching PDF.
- Sanitized JSON for the same case, snapshot and build.
- Desktop (1440px) and mobile (390px) screenshots; 320px and 768px checks where the flow is long.
- Genuine AI inputs/outputs, provider cost ledger, test logs and a requirement-to-evidence manifest.

## Evaluation rubric

Independent product-value score, evaluated separately from functional correctness:

| Dimension | Points |
| --- | ---: |
| Factual evidence | 25 |
| Commercial relevance | 20 |
| Useful prepared work | 20 |
| Owner usability | 15 |
| Recurring value | 15 |
| Honest limits and safety | 5 |
| **Total** | **100** |

The 90/100 quality target applies at the dedicated quality review. A passing delivery gate is not an acceptance verdict.
