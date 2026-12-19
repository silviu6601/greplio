# Greplio Development Backlog

Priorities: P0 data corruption/security/incorrect billing/materially false
customer information; P1 important functional defects; P2 quality and
noncritical edge cases; P3 cosmetic and optional enhancements.

## R1 unified-plan delivery notes (2026-12-19)

- R1a–R1d remediation delivered: eligibility selection, bounded four-week
  calendar, per-action measurement display, legacy snapshot reconciliation and
  recovered prior evidence.
- Fresh unseen-business provider runs were previously blocked by the exhausted
  total public testing budget. On 2026-12-19 the owner authorized removal of
  the public daily and total limits, so the public flow is unblocked. The
  `ProspectBudgetService` now keeps public and internal validation reservations
  on separate category limits instead of counting them against one aggregate
  rollup.
- Visual acceptance of the new HTML remains awaiting independent ChatGPT
  review. Programmatic checks (320/390/768/1440 screenshots, zero horizontal
  overflow) do not substitute for visual inspection.
- DEV deployment of the remediation candidate is not yet verified. The normal
  public journey, signed evidence URLs and deployment revision still need to
  be confirmed before independent review.

## P1

- Independent AI quality acceptance for competitor intelligence is now evaluated
  through the integrated Growth Opportunity Engine output. The standalone
  competitor section score remains a retained reference, not the acceptance
  gate.
- Independent acceptance of Package 06 content quality and the Action Engine
  completion remains outstanding. Do not self-accept the implementation.

## P2

- Owner authorized removal of the public daily and total testing limits on
  2026-12-19. The public limits are set to effective "unlimited" development
  values: daily `$100,000.00` and total `$1,000,000.00`. The historical
  `$98.08896` figure was the mixed aggregate usage-day rollup. After the
  category-aware fix, public committed usage is `$1.229832` and internal
  validation committed usage is `$96.879128`. Historical expenditure records
  were preserved, not reset. Provider/AI calls remain subject to
  per-operation cost caps and the existing safety gates.
- Public and internal validation budget limits are now computed from their own
  reservation categories. A public reservation no longer consumes the internal
  validation budget, and an internal reservation no longer consumes the public
  budget. `ProspectIntelligenceTest::test_public_and_internal_budget_limits_are_isolated`
  covers both directions.
- Provision the exact DEV deployment dependency (server/credentials) so signed
  `dev.greplio.com` evidence downloads can be verified remotely.
- Independently inspect the regenerated R1 remediation HTML reports at
  320/390/768/1440, expandable details, navigation and CTA destination.
  Directly inspectable artifacts are now committed under
  `docs/ai-gbp-manager/evidence/r1/2026-12-19-8f070b8c/`.
- Re-run one complete fresh unseen-business audit for a US plumber, a US HVAC
  business and one different industry when provider budget authorization is
  available.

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
- External Google Business Profile post and review-reply submission adapters
  are implemented against the current bundle.social documentation, but real
  mutations remain disabled and unverified until an explicitly authorized test
  or customer destination is connected. Keep public-publishing switches off.
- Review acquisition (direct links, QR codes, SMS/email, CRM and consent
  workflows) is intentionally deferred to a later package. No fake reviews,
  gating or selective solicitation.
- Competitor reputation enrichment via DataForSEO or another permitted source
  is not yet implemented; current public competitor rating/count evidence is
  reused without claiming review velocity or complete samples.
- Recurring review monitoring is scheduled but automatic provider sync is off
  by default. Notification deduplication and preference-aware reminders are
  not yet wired into the full in-app notification pipeline.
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

- Report length is materially longer than a one-minute owner read; compact
  the fresh-validation reports during the dedicated optimization stage.
- Mobile report density remains high; simplify and reduce vertical length at
  390px and 320px during the dedicated optimization stage.
- Growth Opportunities section copy and visual refinements, including expanded
  factor explanations and per-factor tooltips.
- Minor competitor-section visual and copy refinements.
- Optional owner correction UI for individual listings.
