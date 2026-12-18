# Package 03C.2 — Competitor Relationship Accuracy and Actionability

Date: 2026-12-18

Starting revision: `f25fa85d4b35081de5540d577dd3a3557866da0a`

## Root causes

1. Competitor identity deduplicated by place ID or CID, but rows that were
   observed only by name and address could remain separate from their
   place-ID/CID counterpart.
2. Internal attractions were classified as direct competitors whenever their
   category matched the audited business, even when Maps or Business Info
   evidence showed they belonged to the same business or to a listed
   competitor.
3. Legacy `competitor_comparison` still drove the full business comparison,
   creating two competing sources of truth for identities and benchmarks.
4. AI-generated summaries could overstate sampled differences and contradict
   the deterministic keyword evidence.
5. Empty competitor service lists produced a misleading "services do not
   match" difference.

## Changes

- Added `CompetitorIdentity` with transitive merging on place ID, CID,
  name-plus-address, and same-domain-plus-address.
- Retained Maps `url`, `domain`, `latitude` and `longitude` on competitor
  observations.
- Added `internal`, `co_located`, `competitor_branch_group` and
  `belongs_to_name` relationship signals.
- Added campus-proximity detection for same-category listings on venues that
  already have website evidence of internal listings.
- Consolidated `competitorRows` and `competitorStats` onto the authoritative
  competitor intelligence structure.
- Replaced the customer-facing summary with deterministic wording and fixed
  the empty-service profile difference.
- Versioned `competitor_interpretation` to v3.

## Validation

- 17 fresh provider+AI reports were generated through the normal application
  pipeline: La Umbreluțe, Roto-Rooter, Deljo, Downtown Dental, Blue Bottle,
  Chicago Music Exchange, The Godfrey, National Underground Group,
  Cramer-Krasselt, The Berghoff, Village West Veterinary, Lincoln Park Zoo,
  Manny's Cafeteria & Delicatessen, The Chicago Theatre, Rush University
  Medical Center, Chicago Athletic Association hotel, and The Art Institute of
  Chicago.
- Structural evaluation: 100/100 across all reports.
- Independent DeepSeek judge across rendered competitor sections: 57.5/100
  average. Remaining relevance and identity limitations are documented in the
  evidence archive; independent technical, intelligence and visual acceptance
  is still required.

## Cost note

Development provider and AI calls were run under an explicitly raised internal
benchmark allowance for this package. Production customer budget controls were
not changed in committed configuration.
