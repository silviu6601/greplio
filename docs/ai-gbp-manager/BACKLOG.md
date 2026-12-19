# Greplio Development Backlog

Priorities: P0 data corruption/security/incorrect billing/materially false
customer information; P1 important functional defects; P2 quality and
noncritical edge cases; P3 cosmetic and optional enhancements.

## P1

- Independent AI quality acceptance for competitor intelligence is now evaluated
  through the integrated Growth Opportunity Engine output. The standalone
  competitor section score remains a retained reference, not the acceptance
  gate.
- Independent acceptance of Package 06 content quality and the Action Engine
  completion remains outstanding. Do not self-accept the implementation.

## P2

- Opportunity job-value normalization is currently a coarse category/offering
  heuristic; replace with owner-provided or verified estimates where available
  without inventing values.
- The GrowthActionBridge currently prepares service-list improvements only.
  Category, description, attribute, phone, website and hours opportunities
  still rely on the existing owner-edited Profile growth plan flow; bridge the
  remaining safe profile fields after primary-category and identity-change
  controls are independently reviewed.
- Live Google Business Profile mutation remains unverified in development.
  Execution, provider read-back and Google pending-review behaviour are
  implemented but must be validated against an explicitly authorized test
  location.
- Package 05 demonstrated fresh DataForSEO keyword discovery and city demand
  for two unseen businesses, but not the complete unseen-business report
  pipeline (ranking, competitor and full HTML report) because that requires a
  controlled, larger provider spend. Schedule one complete end-to-end unseen
  business run when budget authorization is available.
- Repeated-execution and retry-idempotency integration for bridge-created
  service actions should be exercised against the queue and provider simulator
  once a dedicated authorized test location is connected.
- Recurring intelligence activation (scheduled keyword, ranking, competitor,
  website and profile checks) remains disabled by default pending Package 05/06;
  the opportunity lifecycle already deduplicates repeated runs.
- Content calendar generation is not yet scheduled automatically. The Content
  Center can prepare and schedule individual approved items; recurring topic
  planning remains disabled until an authorized publishing capability and a
  dedicated test location are available.
- External Google Business Profile post, offer and event publishing is
  unimplemented and unverified because the configured provider does not expose
  those operations. Keep public-publishing switches off until an authorized
  provider capability is added and validated.
- Ask-later decisions use one configured follow-up interval; add per-question
  follow-up configuration when real usage justifies it.
- Complete cost reconciliation between aggregate development spend and
  detailed reservation evidence; separate estimated, reserved, failed,
  reserved-unsettled and provider-confirmed amounts through one reproducible
  report.
- Advanced competitor identity edge cases: shared platforms, shared domains,
  chains, franchises, campuses, multi-tenant buildings and repeated
  observations with conflicting stable identifiers.
- Additional unseen-business validation across service-area, franchise,
  professional-service, hospital, multi-tenant and venue categories.
- Comprehensive independent AI judge improvements with full rendered content,
  coverage tracking and objective contradiction verification.
- Additional standalone report portability improvements, including optional
  local inline fonts and image assets.

## P3

- Growth Opportunities section copy and visual refinements, including expanded
  factor explanations and per-factor tooltips.
- Minor competitor-section visual and copy refinements.
- Optional owner correction UI for individual listings.
