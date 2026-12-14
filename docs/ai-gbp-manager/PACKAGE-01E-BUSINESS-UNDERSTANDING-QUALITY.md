# Package 01E — Business Understanding Quality and Regression

Date: 2026-12-14. Branch: `refactor/ai-gbp-manager`. Package 01 remains
`Awaiting independent acceptance`.

Starting revision: `e1e09e5e0e00fb9a1ab1c0e306b0260160bcfe12`.

Final revision: recorded in Git history after the Package 01E push.

## 1. Regression root causes

The Package 01D `business_understanding` v5 prompt was too restrictive in one
direction and too permissive in another:

- It told the model not to infer services from categories, which caused North
  Center Auto Service to drop its structured `category_ids` candidates such as
  `auto_parts_store`, `brake_shop` and `oil_change_service`, reducing useful
  offering coverage.
- It forced a named signal for `how_customers_choose` and
  `customer_information_needs`, which caused The Berghoff Restaurant to return
  an unknown target-customer dimension and an empty customer-decision reading.
- The model sometimes labeled place-topic and review-topic inferences as
  `observed_evidence`, notably for Blue Bottle Coffee and North Center Auto
  Service, even though those are popularity/candidate signals.

The owner-question improvements from Package 01D were presentation-level and
did not cause the regression; they are preserved.

## 2. Controlled v4/v5/v6 comparison

The same independent evaluator, evidence builder and rubric were used on the
three regressed fixtures. Results are in
`package-01e-controlled-v4-v5-v6.json`. The v6 candidate was selected because
it restores v4's useful coverage while enforcing candidate-signal statuses.

## 3. Selected solution

- `business_understanding` prompt v6: v4 evidence rules plus explicit
  candidate-signal discipline. Place topics, review topics and additional
  Google categories may be proposed as hypotheses, but are not marked as
  confirmed offerings. `how_customers_choose` and
  `customer_information_needs` are always hypotheses.
- `BusinessUnderstandingService::normalize()` enforces the epistemic statuses
  deterministically, so the model cannot accidentally turn a candidate or
  customer-decision inference into a confirmed fact.
- Review-theme enrichment now keeps only themes with a latest date within 24
  months, preventing historical reviews from becoming current decision factors
  while preserving the full review activity elsewhere in the report.
- `ProspectReportPresentation::openingHours()` no longer renders an unobserved
  null day as "closed".
- The Business Overview presentation now shows only customer-facing basics and
  a dedicated "What stands out" callout; internal schema fields are no longer
  rendered as raw fact rows.

## 4. Evaluation

Fourteen reports were independently evaluated by `deepseek-v4-pro`, separate
from the `deepseek-flash` generator: the 11 retained fixtures and 3 previously
unseen businesses.

| Business | Overall |
| --- | --- |
| Blue Bottle Coffee | 84 |
| Charles Ifergan Salon | 90 |
| Cramer-Krasselt | 85 |
| Deljo Heating, Cooling & Plumbing | 92 |
| Downtown Dental - Loop | 92 |
| Hotel Chicago Downtown, Autograph Collection | 82 |
| La Umbreluțe | 90 |
| North Center Auto Service | 80 |
| Roto-Rooter Plumbing & Water Cleanup | 90 |
| The Berghoff Restaurant | 92 |
| Village West Veterinary | 87 |
| The Godfrey Hotel Chicago | 87 |
| Lou Malnati's Pizzeria | 82 |
| My Chicago! | 88 |

Average: 87.2/100. Zero critical failures. Remaining below-target scores are
sparse-evidence fixtures; no unsupported factual, privacy, capability or
authorization failures were found.

## 5. Costs

Retained measured generation cost since Package 01E start: `$0.048393`.
Retained final evaluation cost: `$0.080134`. Retained controlled v4/v5/v6
evaluation cost: `$0.032136`. Two earlier full evaluation runs were overwritten
and are estimated at approximately `$0.20-0.25` combined. Production budget
controls were not changed.

## 6. Regression

- Targeted: 16 passed, 75 assertions.
- Full suite: 914 passed, 4,145 assertions, 1 known unrelated
  `MetricServiceTest` ARPU baseline failure (expected `0.51`, actual `10.0`).

## 7. Limitations

- Businesses with no usable website or written review text still produce
  thinner customer readings because retained evidence cannot support more.
- The evaluator is a separate model, but final acceptance still requires owner
  and independent reviewer approval.
- No Google write, provider configuration change, budget-cap change or
  unrelated report-section redesign was performed.

## REPORT AND EVIDENCE LINKS

New La Umbreluțe HTML report:

`https://dev.greplio.com/prospect/report/WIdAqu619HSR4E2CE1xuXvUPItuFkcG3Z7567Yjfo8w369p3R5aDcBBa54IcuJRb`

Previous La Umbreluțe HTML report:

`https://dev.greplio.com/prospect/report/waW0ndgvdsbBcUHpbgI1ZCTOfzTreMdKRLWrzfdJqlEv3OP84k56wxuycb4FB7uq`

Cross-industry reports:

Blue Bottle Coffee:
`https://dev.greplio.com/prospect/report/xjYOXGZfXXiXyHWhJfGjqXjTxBlXywBvabVOsfvsQaUfMZ9gEKjzoDgz3Sy9yKJ0`

Charles Ifergan Salon:
`https://dev.greplio.com/prospect/report/Nm0NA4P1tXnbLbPzxxBF9Uvq5Y60LL4U0uLe6mg7p8YouqJPuIsQbjXDPIRpCKPB`

Cramer-Krasselt:
`https://dev.greplio.com/prospect/report/pDdS6dGsaRo7sr3OKhtRKyhjKqhtKQtAdXp94zyl4lKO76azuHDcUaB94oCOwGVP`

Deljo Heating, Cooling & Plumbing:
`https://dev.greplio.com/prospect/report/A9jru9uaeW9Ii8jDmDLGc7X0CMW2JBOgZZ2bdmSL1FlrY0V3qCQY74ZELOZTvd8i`

Downtown Dental - Loop:
`https://dev.greplio.com/prospect/report/3ULNOzy9mzmQNTT57ooztpq3V1I5Wem0Dpcn9xRHzWqbH5KmWAbfj2yCPwA6z4n9`

Hotel Chicago Downtown, Autograph Collection:
`https://dev.greplio.com/prospect/report/QqKSOTwETt8HNpe1haZTJFsjReIOlpNsL04CD0xk7shoWDwhy3CNY7U1xbfRbpp7`

North Center Auto Service:
`https://dev.greplio.com/prospect/report/SI2OCLMFSpBq1mEirXRq3S3BQKG9HzF8QJn1nbR5ddJW6EYrwktvJvWA3kwqF58e`

Roto-Rooter Plumbing & Water Cleanup:
`https://dev.greplio.com/prospect/report/bE9xfLX5vy81JQd48QNPcdHf7SIVjzpaBCSHFRvWFLhRmmulmVBy1LlRCnPsrZrH`

The Berghoff Restaurant:
`https://dev.greplio.com/prospect/report/xx0P7iNs2FXHv1B0xF76IPNl9JwH7hZLnVaq9fetFtsHAbcoNtEK2pySuavVHSVB`

Village West Veterinary:
`https://dev.greplio.com/prospect/report/OgoDdBhrkiMyxsmJCHs86UVGkLti2qrFFEgriC0dNYGiV1aGiRUOrhntAy6JBQka`

Previously unseen reports:

The Godfrey Hotel Chicago:
`https://dev.greplio.com/prospect/report/7AOkzpBR5jJDMTaZT8R6j3sKSnoUOJ5GfMBe30BLRQFYl4QgmLvFWYW1nBUseoMl`

Lou Malnati's Pizzeria:
`https://dev.greplio.com/prospect/report/dYIaC4l3oKKPKi2mFkogCi7jFsDVtajomO6ctZCQ0WLN5zsiPK1mizJfJbT6vi6b`

My Chicago!:
`https://dev.greplio.com/prospect/report/IeuwNhpZcqCl1oTD3Ubu0F4PI6ub0hF7YYAyASRC23n8eIblq3A0mXzXzQhkXFE0`

Downloadable HTML artifacts:

`https://dev.greplio.com/package-01e-evidence/reports/la-umbrelute-report.html`

`https://dev.greplio.com/package-01e-evidence/reports/the-godfrey-hotel-chicago-report.html`

`https://dev.greplio.com/package-01e-evidence/reports/lou-malnatis-pizzeria-report.html`

`https://dev.greplio.com/package-01e-evidence/reports/my-chicago-report.html`

Desktop/mobile screenshots and Business Overview close-ups:

`https://dev.greplio.com/package-01e-evidence/screenshots/la-umbrelute-1440-full.png`

`https://dev.greplio.com/package-01e-evidence/screenshots/la-umbrelute-390-full.png`

`https://dev.greplio.com/package-01e-evidence/screenshots/la-umbrelute-1440-business-overview.png`

`https://dev.greplio.com/package-01e-evidence/screenshots/la-umbrelute-390-business-overview.png`

Evaluation results:

`https://dev.greplio.com/package-01e-evidence/package-01e-evaluation-full-evidence.json`

Controlled v4/v5/v6 comparison:

`https://dev.greplio.com/package-01e-evidence/package-01e-controlled-v4-v5-v6.json`

Before/after intelligence outputs:

`https://dev.greplio.com/package-01e-evidence/before-after-business-understanding-01e.json`

Before/after owner questions:

`https://dev.greplio.com/package-01e-evidence/owner-questions-before-after-01e.md`

Effective sanitized prompts:

`https://dev.greplio.com/package-01e-evidence/la-umbrelute-effective-prompts-01e.json`

Cost records:

`https://dev.greplio.com/package-01e-evidence/costs-01e.json`

Complete evidence archive (signed, expires 2026-12-21 17:47:50 Europe/Bucharest):

`https://dev.greplio.com/evidence/download/greplio-package-01e-business-understanding.zip?expires=1797868070&signature=4ed0284c40912e8970ae4e95bfbf998d107b472e026d1a2731b2a4994ada596d`
