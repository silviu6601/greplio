# Greplio Development Backlog

Priorities: P0 data corruption/security/incorrect billing/materially false
customer information; P1 important functional defects; P2 quality and
noncritical edge cases; P3 cosmetic and optional enhancements.

## R5.1 core completion notes (2026-12-20)

- Framework package: feature inventory, control walkthrough, delivery gate and
  CI delivered under `docs/ai-gbp-manager/feature-inventory/`. Customer-feature
  construction remains paused. Dashboard review-state reconciliation fixed in
  `8ac6b63d` (was R2 P2: BusinessAssessment vs ProfileAudit signal mismatch).

- Corrected: report scope pooling, monthly period attribution, monthly focus
  eligibility, entitlement product scoping and worker-time revalidation, print
  name clipping, ARPU fixture order-dependence. Tested
  `a706e8eed84fd520de036c2497b917d97877d251`; full suite green.
- Remaining P1/open gates: shared DEV deployment and authenticated Weekly
  Summary; Stripe test checkout/webhook lifecycle; owner-facing monthly
  HTML/PDF and Mailpit digests; complete R4 browser journeys; fresh recurring
  provider refetch for the monthly cycle; vision-capable visual acceptance.
  See [RELEASE-CHECKPOINTS.md](RELEASE-CHECKPOINTS.md#r51-core-completion--implementation-record).

## R1 unified-plan delivery notes (2026-12-19)

- R1a–R1d remediation delivered: eligibility selection, bounded four-week
  calendar, per-action measurement display, legacy snapshot reconciliation and
  recovered prior evidence.
- Fresh unseen-business runs and local browser journey evidence were delivered at `bb5e191a`. The current owner-authorized testing ceiling is **USD 100 per application day**, shared across audit and AI reservations in development environments. Historical ledger rows are preserved; production budget policy is separate.
- Independent artifact review cleared R1 to advance to R2 locally. The complete independent quality rubric, live reproduction, actual-owner proof and DEV HTTPS verification remain open. See [RELEASE-CHECKPOINTS.md](RELEASE-CHECKPOINTS.md#independent-r1-fresh-evidence-decision--19-december-2026).

## P1

- Independent AI quality acceptance for competitor intelligence is now evaluated
  through the integrated Growth Opportunity Engine output. The standalone
  competitor section score remains a retained reference, not the acceptance
  gate.
- Independent acceptance of Package 06 content quality and the Action Engine
  completion remains outstanding. Do not self-accept the implementation.

## P2

- R2 claim, cleanup, approval, decision adoption and content eligibility fixes are implemented with regression tests. Live Google OAuth, exact DEV HTTPS, a real owner observation and independent R2 functional acceptance remain open. See [RELEASE-CHECKPOINTS.md](RELEASE-CHECKPOINTS.md).
- The public standalone report conversion now lands on an authenticated Google connection step, but it does not yet automatically pre-select or verify the audited listing against the public report identity. Keep this as a P2 continuity improvement rather than a blocker.
- Approved profile changes render a manual handoff with copyable proposed content, but there is no in-app “I did this in Google” reporting button yet. Manual completion is currently reported by pressing “Check Google again”; a dedicated owner-reported state is deferred.
- Concurrent claim/cleanup ordering is protected by row locking and a claim cache lock, but no stress test exercises both operations at high contention. Add an integration test or queue worker test during the next hardening pass.
- Work through existing GoogleProfileReadService mocks only if profile refresh caching behavior changes; the current approval path intentionally reuses a recent snapshot to avoid unnecessary provider calls.

- R2 claim flow is implemented with a simulated connected location for browser
  evidence. Live Google OAuth, exact DEV HTTPS and actual-owner acceptance
  remain open. Do not claim a real connected customer journey until those are
  independently observed.

- Historical database overrides ($100,000 daily and $1,000,000 total) do not supersede the shared $100/day development ceiling when TestingSpend is active. Preserve production policy, historical accounting and operation guards. Verify isolated database and worker environment before R2 testing; do not use production for uncontrolled test writes.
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
- Three such source audits are now delivered; final HTML replays the fresh inputs. During R2 regression capture the actual queued/progress screen: fresh screenshots 05 and 06 have identical bytes. Reproduce the full journey independently when DEV is available.
- R1 quality optimization: Radiant's near-duplicate HVAC keyword variants; reconcile selected versus measured searches, including Terry Black's single grid; S & D deterministic fallback and sparse local evidence. Improve meaningful commercial diversity without fabricating data. Preserve strict competitor relevance gates and the 90/100 acceptance target. No separate polishing cycle before R2.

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

- R5 recurring provider reads remain disabled by default
  (`weekly_manager.provider_refresh_enabled=false`). Enable and verify against
  an authorized connected location before relying on scheduled review sync and
  Profile Guard refresh in the weekly cycle. The cycle records these
  operations as `deferred` until then.
- Shared DEV deployment origin/credentials remain unavailable. Provision the
  deployer/SSH access, apply the R4.1 migrations to the shared DEV database,
  and establish the served backend SHA before claiming DEV acceptance.
- Stripe test-mode checkout, entitlement activation, quantity changes,
  cancellation/grace and webhook reordering remain unimplemented in R5.
  Complete the R5-04 billing lifecycle and resolve or isolate the
  order-dependent `MetricServiceTest::test_average_revenue_per_user` failure.
- Monthly performance report has no customer-facing page or PDF yet; the
  `MonthlyPerformanceReportService` data contract is complete and needs a
  rendered owner view and digest.

## P3

- The authenticated profile page can still be long on mobile; defer density and visual simplification to the dedicated optimization stage.
- Service decision history renders as a simple list; a more visual confirmed/declined/deferred timeline is optional polish.

- Report length is materially longer than a one-minute owner read; compact
  the fresh-validation reports during the dedicated optimization stage.
- Mobile report density remains high; simplify and reduce vertical length at
  390px and 320px during the dedicated optimization stage.
- Growth Opportunities section copy and visual refinements, including expanded
  factor explanations and per-factor tooltips.
- Minor competitor-section visual and copy refinements.
- Optional owner correction UI for individual listings.
- R2 closure: visual layout of the new DEV dashboard states still needs an
  independent vision-capable review; DOM checks are not visual acceptance.
- R2 closure: the real DEV `NeoQRcode` profile review is blocked by the monthly
  AI budget; record the budget reset/authorization dependency and re-test the
  live connected journey when the budget is available.
- R2 closure: the DEV browser console records two resource 404s on the profile
  page; identify the missing assets during the optimization pass.

## R2 final correction notes (2026-12-20)

- P1 · Deployed DEV revision parity remains unverified from the development
  environment; the shared-budget fix must be deployed and the DEV profile
  review re-run before the live connected journey can be demonstrated. Tracked
  in `RELEASE-CHECKPOINTS.md`.
- P2 · The dashboard location card uses `BusinessAssessment` state while the
  Profile Growth Plan page uses `ProfileAudit` state; a failed latest business
  assessment can show "couldn't finish my review" on the dashboard next to a
  profile page that still renders the earlier completed audit. Reconcile the
  two assessment signals during the integration pass.
- P2 · On narrow screens Filament keeps the topbar inert while the drawer is
  open, so the topbar close button is not clickable; the drawer closes through
  the dismiss overlay. The drawer and overlay are now positioned below the
  topbar so the workspace name stays visible.
- P3 · The isolated simulated QA profile was historically seeded by hand. A
  `r2:reset-simulated` command now resets it deterministically; consider moving
  the full simulated fixture into a seeder for fresh environments.

## R2 safety gate notes (2026-12-20)

- P2 · `bootstrap/app.php` trusts `TRUSTED_PROXIES='*'` and forwarded host
  headers. The budget policy no longer depends on Host, but tightening the
  proxy allowlist to the actual Cloudflare ranges remains a deployment
  hardening item for the production handoff.
- P3 · The 320-search demand shown for the simulated Water Heater Repair topic
  is a synthetic fixture value; replace it with a retained genuine provider
  measurement when a fresh keyword validation is authorized.

## R3 implementation notes (2026-12-20)

- P1 · Live Google Business Profile service-list execution remains externally
  unverified. A real write requires owner authorization of the exact test
  location, operation and payload, followed by independent provider read-back.
- P2 · DEV backend revision parity is not proven from the development
  environment; the browser check confirms the profile page renders but not the
  served backend commit.
- P2 · The current ranking comparison is available as deterministic JSON and
  the historical application report HTML; there is no dedicated customer-facing
  ranking-comparison page yet. Reuse the existing report presentation in R5
  rather than building a second reporting surface.
- P3 · Consider moving the isolated simulated QA fixture into a seeder now that
  `r2:reset-simulated` and the R3 simulated-execution path depend on the same
  allowlist and team prefix.

## R4 implementation notes (2026-12-20)

- P1 · R4-04 secure scoped photo upload link (expiry, authorization, file
  validation) is not implemented yet; `requestPhoto` only persists the
  request.
- P2 · No customer-facing ranking-comparison page or heatmap PDF parity yet;
  deterministic JSON exists and the 10x10 geometry is covered by fixtures.
- P2 · Weekly manager is manually triggered and deterministic only; it does
  not yet dispatch the scheduled weekly job or emit the digest email preview.
- P3 · Review material PNG is the QR asset; a fully laid-out branded PNG card
  per material type can be added when the brand asset pack is approved.

## R4.1 completion notes (2026-12-20)

- P1 · Shared DEV deployment dependency remains unprovisioned: `dev.greplio.com`
  has no SSH origin reachable from this environment, so the R4 migrations and a
  served backend SHA cannot be applied/verified. Provision DEV server
  credentials before R5 browser verification.
- P1 · NeoQRcode has no retained verified Google `place_id`, so Review Growth
  remains honestly empty for that live location; isolate a verified destination
  when a real review-collection journey is required.
- P2 · No dedicated customer-facing ranking-comparison page; deterministic JSON
  and the report heatmap cover the data. Decide the comparison UI in R5.
- P2 · Weekly manager remains manually triggered/deterministic; scheduled
  dispatch and digest email preview are R5 scope.
- P3 · Photo upload page and print-material visuals await a vision-capable
  independent reviewer; automated tests do not establish visual acceptance.

## Provider cost control, open after review (27 December 2026)

- Keyword demand can be bought twice when a volume request is unanswered and the keyword set then changes, or two reports for one city run at the same moment.
- A resumed grid reserves the whole grid again in the prospect budget (overstates spending; the provider is not charged twice).
- The per-job safeguard resets at midnight and applies only where a job reference is set; the daily safeguard always applies.
- Competitor top-three totals pool points, so a 5×5 search weighs more than a 3×3 one.
- Alert email is off (`DATAFORSEO_ALERT_EMAIL` unset); alerts reach the log only.
- DataForSEO login is shared with DentalPostify. Recommended: a separate account per project, or at least per-API daily limits in the DataForSEO dashboard (they are account-wide, not per project). DentalPostify was not changed.
- The `queued` marker on a listing step is not cleared after a permanent failure; a permanently unreadable task keeps the report pending.

## Business Growth Report, minor findings (27 December 2026)

- Closed 27 December: singular wording in the page script, veterinary service suggestions, the hotel spa statements.

## Continuous Growth Intelligence, deferred (28 December 2026)

- A search that looks like a rival's brand ("pro handyman services", Vlad) can be recommended.
- The DEV QA provisioning command reuses a location by name, so twin listings with one name would merge.
- "Get ready for" seasonal items rest on one year of history.

## Package 08 completion (2026-12-28)

- Resolved 2026-12-28: approval wording is offered only when wording is prepared.
- Holiday-hours guard covers Thanksgiving and December 18 to January 3 only.
- Some discovered searches are near-duplicates or weak.

- A Business Growth Report build runs the latest draft keyword discovery prompt when none is active (pre-existing; the report is frozen). The weekly check does not.
- A search naming other work on the same thing ("transmission rebuild") is not tied to the listed service; rules cannot tell every job apart.

## Package 08 closure (2026-12-28)

- Resolved: discovered searches now reach measurement; report-build drafts no longer run outside development.
- `ai-brain:dispatch-research` fails for modules at their lifetime research cost limit (since 2026-12-15).
- Evaluations of five modules do not show a difference made by their principles; harder cases or
  principles the model does not already follow are needed.
- Superseded proposals 43, 45 and 46 remain listed on DEV.
- Career-intent searches ("dental hygienist") can be queued for a map measurement.
- Competitor branches sharing one name are not told apart.
- An edited advice wording stays a proposal; development runs can add a newer draft of the code wording.
- A stale demand refresh still includes searches waiting on an owner answer.
- A search naming only part of a service is not held for that service's question.
- In an approved run, a failed or empty paid request can be bought again within the cap.

## Customer dashboard review, 28 December 2026 (minor)

- A report linked to a business cannot be changed or unlinked from the dashboard.
- Without a Google place ID, same-named branches are offered each other's report; only the address tells them apart, and a different spelling offers none.
- "Open my report" opens the list of the user's reports, not this business's report.
- Simulated competitor data is marked by a page banner, not per field.

