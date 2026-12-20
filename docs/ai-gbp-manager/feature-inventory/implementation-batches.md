# Future implementation sequence

Derived from the observed inventory. Each batch groups three to six related customer outcomes and depends only on earlier batches plus already-accepted infrastructure. No batch starts without owner approval and an independent review of the previous batch.

## Batch A · Business knowledge and keyword intelligence

Closes gaps around G1-02, G1-03 and G5-02.

- Refresh business understanding from current provider data instead of retained snapshots.
- Restore measured keyword discovery for unseen businesses within budget.
- Make monthly focus reuse shared eligibility and exclude detected/pending rows.

## Batch B · Service opportunity discovery and owner decisions

Closes gaps around G2-04, G2-05 and the opportunity-to-content mismatch.

- Persist confirm/decline/defer exactly once per location with cross-tenant isolation.
- Show the same selected service in the authenticated UI as in the public report.
- Bind approval to the exact prepared payload and invalidate on edit.

## Batch C · Ranking and competitor intelligence

Closes gaps around G1-04, G1-05 and G3-03.

- One authoritative dated measurement per keyword and configuration; no pooled historical scope.
- Dedicated customer ranking-comparison presentation using the existing comparator.
- Competitor comparison on the same dated cells only, with explicit denominators.

## Batch D · Profile optimization

Closes gaps around G2-05, G2-06 and G3-01.

- Extend the growth-action bridge to the remaining safe profile fields after identity controls are reviewed.
- Add a dedicated owner-reported manual-completion state.
- Verify the simulated and manual paths with browser journeys and negative access.

## Batch E · Review intelligence and Review Growth

Closes gaps around G4-04, G4-05, G4-06 and G4-07.

- Enable authorized review sync and deduplication with honest empty states.
- Complete reply draft review, edit and approval with sensitive-review safeguards.
- Verify review growth materials and QR scans in the real application.

## Batch F · Content and photo management

Closes gaps around G4-01, G4-02 and G4-03.

- Exercise topic selection, draft approval and scheduling in the real UI with genuine AI output.
- Complete scoped photo upload atomicity, preview, approval and reload persistence.
- Keep publishing disabled and labelled until an authorized destination exists.

## Batch G · Recurring AI management

Closes gaps around G5-01, G4-08, G4-09 and G5-05.

- Implement daily/weekly/monthly/quarterly due orchestration with retry and idempotency.
- Run Profile Guard and weekly summaries on real inputs including a quiet location.
- Explicit location entitlement allocation without silent fallback.

## Batch H · Weekly and monthly owner reporting

Closes gaps around G5-03 and G5-04.

- Owner-facing monthly report page, PDF and Mailpit digest with period-correct attribution.
- Reconcile executive totals with detailed rows; add cross-month and no-data tests.

Billing (GB-01) remains deferred by owner decision and is not part of this sequence.
