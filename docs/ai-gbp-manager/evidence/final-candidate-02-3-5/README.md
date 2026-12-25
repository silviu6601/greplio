# FINAL-CANDIDATE-02.3.5: requirement-to-evidence checklist

Date: 2026-12-25. Assessment standard 1.7, weights unchanged. No prospect data, provider responses
or access links are recorded here; the reports and evidence are in protected storage.

| ID | Requirement | Code | Proof |
|----|-------------|------|-------|
| 235-V | Typed services judged by meaning, with form rules only for links, contacts, money amounts, percentage discounts and buy-one-get-one | `ServiceEntryCheck`, `ReviewServiceCheckController` | `ReviewServiceCheckTest`, 66 live cases (`scripts/verify-service-entries.php`), browser checks |
| 235-X | Nothing unchecked or rejected reaches a list or draft; a failed check adds nothing | report script | browser checks, agent review |
| 235-N | Findings carry no grading notes; reading limits and tests that do not apply are not scored as faults | `ProfileAssessmentAi::plain`, `::settle` | `ReportCommercialStrategyTest` |
| 235-P | Retail product discovery, hotel direct booking, inquiry wording where it is recommended | `GrowthPriorities`, report builder | browser checks, agent review |
| 235-J | Named contact obstacle instead of a vague next step; call link in the first-month plan | `GrowthPriorities`, report builder | agent review |
| 235-H | Holiday-week hours wording | `ProfileObservationCollector` | agent review |
| 235-Q | Six reports at 1440/768/390/320 with controls | `scripts/qa-design-final-candidate-02-3-5.mjs` | 1,771 checks, 0 failed |
| 235-T | Full test suite | | 1,236 passed |

Build order: `scripts/assess-design-candidate.php`, `scripts/verify-service-entries.php`,
`scripts/build-design-final-candidate-02-3-5.py`, then the QA script.

## Service check

`POST /review-access/{set}/{expires}/{signature}/service-check`. The signed report link authorizes it
(no session, so it is excluded from CSRF verification). 30 requests a minute per visitor, 500 a day per
report set, business context read server side, verdicts cached 30 days. Model: DeepSeek
`deepseek-flash` through the AI Brain budget guard and execution records. A downloaded HTML file cannot
use it, so typed entries are not added there. The model prompt is a draft version, like the other
assessment prompts; it has not been approved in the Admin AI Brain.

## Limits

Model classification is not deterministic for new entries. Anything billed as free or complimentary is
treated as an offer. Listing photos were not analyzed. Some product searches have no map measurement.
Connected-profile checks need the owner's Google connection. Purchase of the plan and automated
publishing are not claimed to work. Checked over HTTPS on dev.greplio.com; no signed-in journey applies.
No production deployment, billing change, Google write, message or review request.

## Reviews

Two agent reviewers found no blockers in the final revision (all six reports). Non-blocking items are on the
protected review page. No person has reviewed or accepted this revision.
