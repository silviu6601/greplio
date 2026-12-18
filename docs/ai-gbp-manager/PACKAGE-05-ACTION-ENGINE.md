# Package 05 — Greplio AI Action Engine, Service and Profile Optimization

Status: implemented, awaiting independent acceptance.

Branch: `refactor/ai-gbp-manager`. Starting revision:
`d38e235c90e22af6fe2064e3bdb0360ae6658280`.

## Scope

This package corrects the confirmed Package 04 defects and establishes the
opportunity-to-action boundary for the first operational service optimization
workflow. It does not publish anything to Google during development.

## Package 04 corrections

- Commercial intent separation: `QueryTaxonomy::action()` distinguishes
  repair, installation, replacement, maintenance, inspection, cleaning,
  emergency, commercial and residential work. Keyword-to-service matching and
  Growth Opportunity demand clustering both reject evidence from a different
  action, so water heater repair demand can no longer be attached to water
  heater installation.
- Authoritative snapshot parity: `ReportSnapshot` now fingerprints
  `growth_opportunities`, so a refreshed opportunity snapshot invalidates the
  cached presentation. `GrowthOpportunityEngine::generate()` records a stable
  `snapshot` block (id, report uuid, rules version, generated timestamp and
  evidence fingerprint), and evidence export writes the same stored snapshot
  the HTML reads.
- Contradictory explanation correction: profile-improvement opportunities now
  lead with the observation for their own scope instead of another keyword's
  comparison.
- Service confirmation consolidation: the competitor section no longer asks
  owners to confirm confirmed-but-unmeasured services; it asks Greplio to
  measure them.
- Evidence-coverage visibility: opportunities carry `opportunity_category` and
  `evidence_coverage`, are ordered by category first (market, confirmation,
  measurement, profile completeness, monitoring, integrity), and show coverage
  on the customer report.
- Tenant/business isolation: `growth_opportunities` rows are now unique by
  `(business_key, opportunity_key, scope_key)` with a backfilled scope, so two
  tenants auditing the same public business cannot overwrite or reassign each
  other's rows.

## Action Engine

`GrowthActionBridge` converts a qualified, location-scoped Growth Opportunity
into one reviewable `BusinessAction`. The first supported path is a confirmed
or market-validated service that is missing from the managed profile: it
preserves the existing service list, drafts a factual description through the
existing AI Brain (`ServiceDescriptionDrafter`), validates the exact proposed
`serviceItems`, and records the source opportunity version and evidence
fingerprint on the action.

`business_actions` now stores `growth_opportunity_id`,
`source_opportunity_version` and `source_evidence_fingerprint`, so every future
execution references the exact opportunity version that justified it.

## Customer experience

The connected Profile growth plan page (My AI Manager) gains a "Recommended
improvements" section listing the location's qualified opportunities with their
priority, evidence coverage and a one-click "Prepare improvement" action. The
resulting service action appears in the existing review/approval workflow.
Approval and publication remain separate.

## Provider execution

Fresh DataForSEO city-level search volume and Labs keyword suggestion requests
were run for two unseen Austin businesses and are retained as sanitized
evidence. Live Google Business Profile mutation remains unverified in
development and is governed by the existing `public_write_enabled` switch.

## Tests

New and updated coverage: commercial intent separation, repeated-run
deduplication with tenant isolation, opportunity snapshot exposure, and the
GrowthActionBridge service-preparation path. Full suite result is recorded in
the completion report; the known unrelated `MetricServiceTest` ARPU baseline
is reported separately.
