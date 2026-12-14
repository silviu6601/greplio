# Package 02D — Prepared Work Integrity and Fallback Safety

Date: 2026-12-14. Branch: `refactor/ai-gbp-manager`. Package 02 remains
`Awaiting independent acceptance`.

Starting revision: `f84b7903b7819942677b33f1b21384ea890fbe33`.

Implementation revision: recorded in Git history after the Package 02D push.

## 1. Root causes

1. The fresh Roto-Rooter audit fell back to deterministic mode because the
   global daily AI budget was nearly exhausted and one Maps provider call
   returned an unknown response.
2. Prepared profile changes displayed unchanged services as if they were new,
   producing meaningless approval requests and a shorter service subset.
3. Public post drafts used "drop in" language for service-area businesses,
   where visiting the premises is not the normal customer journey.

## 2. Changes

- `resources/views/components/prospects/report-content.blade.php` and
  `resources/views/prospects/report-pdf.blade.php` now compare prepared
  services and descriptions with the current observed profile. Identical
  values are not rendered as changes, and a "No profile changes are ready yet"
  message appears when the visible profile is already accounted for.
- `app/Services/Prospects/ReportEvidence.php` now uses contact/booking
  language instead of "drop in" for service-area business categories.
- `GROWTH-AUDIT-VNEXT-CONTRACT.md` records the shared fallback and
  prepared-action integrity rules, including the v8 photo heuristic label.

## 3. Fresh end-to-end AI audits

With runtime development budgets raised only for the in-process run, two
fresh public audits completed with actual AI generation:

- Roto-Rooter Plumbing & Water Cleanup: `completed_with_ai`, AI cost USD
  0.003027, provider cost USD 0.1208, 20 confirmed services.
- La Umbreluțe: `completed_with_ai`, AI cost USD 0.004833, provider cost USD
  0.3168, 47 readiness score.

These are real pipeline runs, not replays or isolated provider experiments.

## 4. Evaluation

The fresh Roto-Rooter HTML was inspected and contains "Offerings I can already
see" and "No profile changes are ready yet"; it does not contain "Drop in" or
unchanged prepared services. La Umbreluțe fresh HTML was generated and
preserved.

## 5. Regression

Full suite: 916 passed, 4,155 assertions. One known unrelated baseline failure
remains: `MetricServiceTest` ARPU (actual 10.0, expectation 0.51). It passes
in isolation, confirming order-dependent full-suite contamination.

## 6. Costs

- Fresh Roto-Rooter provider: USD 0.1208; AI: USD 0.003027.
- Fresh La Umbreluțe provider: USD 0.3168; AI: USD 0.004833.
- Earlier fresh Roto-Rooter deterministic runs: USD 0.1148 and USD 0.1208.
- Total Package 02D measured provider spend: USD 0.6732. AI spend: USD
  0.007860. Production budget controls were not changed.

## 7. Remaining limitations

Fresh end-to-end audits for Deljo, dental and a previously unseen business
were not completed in this package. Desktop/mobile screenshots were not
generated; visual acceptance remains with independent ChatGPT review.

## REPORT AND EVIDENCE LINKS

See the final completion report for the full verified HTTPS URL list.
