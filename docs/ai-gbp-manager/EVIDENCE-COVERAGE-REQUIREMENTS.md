# Evidence coverage requirements

Date: 2026-12-09.

## Evidence states

Canonical evidence states are defined once in `App\Constants\EvidenceState` and
shared by producers and the deterministic evaluator.

| State | Meaning |
| --- | --- |
| `observed` | A value was present with meaningful content. |
| `confirmed_empty` | The provider returned an explicit null, empty string or empty array. |
| `explicit_zero` | The provider returned a numeric zero. |
| `unknown` | The field was absent and no claim can be made. |
| `retrieval_failed` | The provider call failed. |
| `unsupported` | The provider/category cannot use the capability. |
| `not_applicable` | The capability does not apply to this business. |
| `contradictory` | Two trusted sources disagree. |
| `needs_owner_confirmation` | Only the owner can resolve the value. |

## Rules for every check

1. A rule declares its evidence paths, its completeness requirement, and what
   happens when evidence is missing, empty, zero or partial.
2. A missing or null provider property never automatically becomes a confirmed
   empty value or a defect.
3. Zero is distinct from missing.
4. Public absence never proves authorized absence.
5. A sampled collection never proves the complete population.
6. Historical ranking observations remain historical; they are never presented
   as newly measured results.
7. Evidence coverage is reported separately from profile quality; unknown is
   never scored as zero quality.

## Examples that must remain honest

- No public posts returned does not prove the business never posted.
- Public photo count does not establish owner-uploaded photo freshness.
- A ten-review sample does not establish the complete response rate.
- Missing public accessibility attributes do not prove inaccessibility.
- A hidden service-area address is not automatically a problem.
- National Labs volume is not local demand, and neither is GBP impressions.

## Completeness in the evaluator

`DeterministicAuditEvaluator` emits one of four results per rule:
`triggered`, `not_triggered`, `insufficient_evidence`, `not_applicable`.
Only `triggered` findings may drive a recommendation, and every triggered
finding carries its `evidence_ids`, `evidence_state`, `observation_date` and
`completeness`.

## Retention and redistribution

Raw provider payloads stay out of Git and out of unrestricted evidence
repositories. Only sanitized, normalized observations and the documented field
inventory are shared, respecting provider retention and redistribution terms.
