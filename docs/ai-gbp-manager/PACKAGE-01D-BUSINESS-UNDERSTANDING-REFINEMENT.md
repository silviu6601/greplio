# Package 01D — Business Understanding Refinement

Date: 2026-12-14. Branch: `refactor/ai-gbp-manager`. Package 01 remains
`Awaiting independent acceptance`.

Starting revision: `e3b909a0df671df7b2f14eb5b5de4ec0dd02ba38`.

Final revision: recorded in Git history after the Package 01D push.

## 1. Root causes fixed

- `ProspectReportPresentation::ownerQuestions()` used only the raw snapshot
  `services` / `service_items` fields. When those were empty, it emitted the
  same generic "Which products or services do you offer today…" question for
  businesses whose offerings were already known in the shared
  `business_understanding.dimensions.services_products` contract.
- Owner questions did not reuse website-derived offerings, structured profile
  facts, or the shared understanding before asking the owner.
- The deterministic question builder appended a positive review theme older
  than 24 months to the offering question, which produced La Umbreluțe's
  2021 "cold beer price" question even though that review is not current.
- Prepared-work confirmation questions could repeat basic facts already known
  from the listing, such as opening hours, or phrase review-topic candidates as
  "Your profile shows…".

## 2. Changes

- `app/Services/Prospects/ProspectReportPresentation.php`: owner questions now
  use a `knownOfferings()` helper that merges structured profile services and
  the shared understanding, ask a business-specific offering question only
  when no offering evidence exists, suppress repeated basic-fact questions, and
  remove the outdated-review question path. Confirmation wording is adjusted
  from "Your profile shows…" to "Your listing and customer feedback mention…".
- `database/migrations/2026_12_14_000002_refine_business_understanding_prompt.php`:
  registered `business_understanding` v5 in the Admin AI Brain. The v5 prompt
  keeps the v4 evidence rules and adds: concise business-specific values;
  explicit observed signals for `how_customers_choose` and
  `customer_information_needs`; no category-only service inference; and a
  requirement to record website/description offerings as observed evidence
  when the structured services field is empty.
- `tests/Unit/PremiumAuditRegressionTest.php`: updated owner-question
  expectations and added coverage for shared-understanding reuse, no generic
  service question, and no outdated-review questions.

## 3. Owner questions before/after

Full before/after list:
`public/package-01d-evidence/owner-questions-before-after-01d.md`.

Representative result: the eight unrelated businesses no longer receive the
generic offering question when their offerings were already known. La
Umbreluțe keeps a business-specific offering question because its listing has
no description, website or structured services, but the 2021 beer-price review
question is removed.

## 4. Evaluation

The generator remains `deepseek-flash`; the independent evaluator is
`deepseek-v4-pro`, a separate model. All 11 retained fixtures were evaluated
with the same evidence context supplied to the generator, including listing
fields, website pages, review themes, search terms, competitor comparison and
the deterministic sampled-visibility summary.

Results:

| Business | Overall |
| --- | --- |
| Blue Bottle Coffee | 88 |
| Charles Ifergan Salon | 93 |
| Cramer-Krasselt | 94 |
| Deljo Heating, Cooling & Plumbing | 91 |
| Downtown Dental - Loop | 91 |
| Hotel Chicago Downtown, Autograph Collection | 90 |
| La Umbreluțe | 90 |
| North Center Auto Service | 80 |
| Roto-Rooter Plumbing & Water Cleanup | 91 |
| The Berghoff Restaurant | 86 |
| Village West Veterinary | 90 |

Overall average: 89.0/100. Zero critical failures. The remaining below-target
fixtures are sparse-evidence businesses (no usable website or written reviews
available in retained evidence), not factual-integrity failures. The evaluator
records are in
`public/package-01d-evidence/package-01d-evaluation-full-evidence.json`.

## 5. Costs

- Measured generation (`deepseek-flash`, 11 calls): `$0.026677`.
- Measured final independent evaluation (`deepseek-v4-pro`, 11 calls):
  `$0.049177`.
- Earlier retried/interrupted evaluation runs were not retained per-run; their
  approximate combined cost is `$0.15-0.20`.
- Production budget controls and per-audit cost controls were not changed.

## 6. Regression

- Targeted: 14 passed, 70 assertions.
- Full suite: 912 passed, 4,140 assertions, 1 known unrelated
  `MetricServiceTest` ARPU baseline failure (expected `0.51`, actual `10.0`).

## 7. Limitations

- Businesses with no usable website and no written review text still produce
  thinner customer-needs readings because retained evidence cannot support
  more; Greplio keeps those dimensions as hypotheses or unknown.
- The evaluator is a separate model, but final acceptance still requires owner
  and independent reviewer approval.
- No Google write, provider configuration change, budget-cap change or
  unrelated report-section redesign was performed.

## REPORT AND EVIDENCE LINKS

New La Umbreluțe HTML report:

`https://dev.greplio.com/prospect/report/KKfkp9AkQzeOoiHd2zveo7XWWpVwhJ2airPxIP6YRgMICOFhUaPVRAQD0sJ8Q9C9`

Previous La Umbreluțe HTML report:

`https://dev.greplio.com/prospect/report/waW0ndgvdsbBcUHpbgI1ZCTOfzTreMdKRLWrzfdJqlEv3OP84k56wxuycb4FB7uq`

Exact archived original La Umbreluțe HTML:

`https://dev.greplio.com/package-01c-evidence/la-umbrelute-original-report.html`

Cross-industry reports:

`https://dev.greplio.com/prospect/report/NWnXkWYPmWrnwebq0gBnzVZrcPdSI9J9OiNorBQv25cn87UikZiRyP6RiOHtegZM`

`https://dev.greplio.com/prospect/report/PtwV7Q4Q5HJKJbRwXQiVfCHpc8O8Jb8arARVIdSDMNqi5JIFJqDwkP7IZjPiAgbB`

`https://dev.greplio.com/prospect/report/ApxrSL5rmL4KESVUaJtAHnqby8OhnmFziFd2jSPcj6iToxVyI2l6VeSDt4F4hsgO`

`https://dev.greplio.com/prospect/report/gXW8UZYveETApiL3bY63VjlCCk6T0867F7wxwbRmRLlBMsgFH6yAxfWSL8sgO8jm`

`https://dev.greplio.com/prospect/report/T1IxwCJ0ZwB9IRcmdR24LgH70X5YT60XgXeQXteTDSMPOIMAC5d65kybeZWJoRF0`

`https://dev.greplio.com/prospect/report/KutcX4sMEGxcB3ibXKbLzuEfzWAZDUZW2fGSzvww6xbYAHnvbiysQpGwOLfzpHWu`

`https://dev.greplio.com/prospect/report/MGvB1lw8CfgxelZpFyEacqsX064S9RGFj6GGd8c1JAYSKISXQK6oTxTocjyaEs5W`

`https://dev.greplio.com/prospect/report/WxWqqqKufZbh5KIYY2eAP66zGkNdPbIV3lKqu60Fq0vgQjXPH80EWZstuGKCVD1A`

`https://dev.greplio.com/prospect/report/rOSth12Yjwr8ldFTFQX3oTueHgSu0nd0wsjLA7sQSMTStUd3yQxBqACbHzNKNbrN`

`https://dev.greplio.com/prospect/report/gPfOsZQQopL5JpFLxupso1TgdfKtouBNRZOoXjEXzANmzgGKcGwIzywhSxeaa4rf`

Downloadable HTML artifacts:

`https://dev.greplio.com/package-01d-evidence/reports/la-umbrelute-report.html`

`https://dev.greplio.com/package-01d-evidence/reports/cramer-krasselt-report.html`

Evaluation results:

`https://dev.greplio.com/package-01d-evidence/package-01d-evaluation-full-evidence.json`

Before/after intelligence outputs:

`https://dev.greplio.com/package-01d-evidence/before-after-business-understanding.json`

Owner questions before/after:

`https://dev.greplio.com/package-01d-evidence/owner-questions-before-after-01d.md`

Effective sanitized prompt:

`https://dev.greplio.com/package-01d-evidence/la-umbrelute-effective-prompts.json`

Cost records:

`https://dev.greplio.com/package-01d-evidence/costs-01d.json`

Screenshots:

`https://dev.greplio.com/package-01d-evidence/screenshots/la-umbrelute-1440-full.png`

`https://dev.greplio.com/package-01d-evidence/screenshots/la-umbrelute-390-full.png`

`https://dev.greplio.com/package-01d-evidence/screenshots/la-umbrelute-1440-business-overview.png`

`https://dev.greplio.com/package-01d-evidence/screenshots/la-umbrelute-390-business-overview.png`

Complete evidence archive (signed, expires 2026-12-21 16:00:23 Europe/Bucharest):

`https://dev.greplio.com/evidence/download/greplio-package-01d-business-understanding.zip?expires=1797861623&signature=ca1e627bb420e4c5496eb25b5a4903c8eb91fbe5750522d47b1f5743b1d45740`
