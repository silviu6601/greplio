# Audit UX reset — J1 design contract

Owner-directed redesign of the public homepage/entry and audit experience, based on the provided screenshots (20 Dec 2026). This supersedes any instruction to retain SaaSykit placeholder marketing or the current stacked audit flow. Preserve native components and existing brand identity where useful; do not rebuild global app, billing or accepted intelligence engine. The screenshots show generic SaaSykit copy/demo revenue, a tall purple hero, redundant CTA/confirmation, business selection repeated and a loading card appended under the confirmation. They do not establish network/worker behavior; inspect actual browser and implementation. Remove inherited sample testimonials/metrics and unrelated SaaSykit CTAs. Design and review first, then implement the real flow. This is a targeted customer journey reset, not a feature acceptance waiver.

## Public homepage
Greplio product-specific headline (e.g. "Find out how to get more local customers from Google"), supporting copy, prominent free audit/search CTA and secondary connect Google action. Concise sections explaining actual audit and AI Manager value; no fictitious proof, stale placeholder content or ranking guarantees. Keep brand purple as accent with restrained neutral space, readable typography, mobile layout. Primary CTA should open/focus a dedicated audit journey, not append hidden forms below a marketing hero. Keep existing authentication, pricing and SaaSykit billing intact. 

## Audit active surface
Separate focused audit route or dedicated in-place state replacing the hero. Persistent simplified header (Greplio, progress, exit/back where applicable). Render exactly one current primary step and one primary next action. Do not mount growing stacks of all prior forms/progress/results. Normal scrolling within a long step/report is fine; no forced scroll hunting for next content, no document-bottom jump, no trapping viewport or hiding controls. Follow focus management and reduced motion. Provide compact mobile layout, clear summary and sticky action only when needed; no overlay over content. Retain entered information on back, URL/history and refresh as appropriate without exposing secrets. 

| Step | Customer task | UI state / completion |
|---|---|---|
| 1 Find your business | Type name/address, select exact Google listing | Debounced real autocomplete, distinguish same-name branches by address/category where available; loading/empty/error. Selection shows compact name/address and Change business; one Continue, no duplicated confirmation. |
| 2 Review search focus | See intelligent recommended commercial keywords and relevant geographic area | Asynchronous real profile/website/demand discovery, rank priority up to three distinct useful terms, editable recommendations and area via advanced control, visible map if supported, defaults inferred/labelled. Owner need not research SEO. Show available facts and dated demand only; no invented volume. Review selection then Analyze my business; one paid analysis start. Full 10x10 grid per measured priority keyword. Reuse valid snapshots/cache and respect configured budget. |
| 3 Analyze | Wait while work actually executes | Start/resume durable audit ID; queued/running per real operation; structured backend status (pending/running/succeeded/partial/failed/skipped as appropriate, timestamps/results/coverage); asynchronous polling or existing event transport. Show only completed facts from completed stages, current operation, partial/errors/retry. Unknown progress indeterminate; numeric progress only if measurable defined units. No timer-driven fake progress, fake results or blocking page reload; disable double requests, cancel/leave safely and resume, no duplicate paid calls. Auto or clear CTA to standalone report when persisted and readable. |
| 4 Growth report | Understand findings and next action | Dedicated result route, concise first screen (identity, date/scope, verified strengths, top 1–3 opportunities, next step), expandable keyword/100-point maps/competitors/review/profile/site evidence. Clear connect/start management action, optional copy link/PDF. Healthy/partial result honest. Preserve report identity through authorized registration/connection; no unauthorized claim from share link. |

Connected owner enters with exact authorized business already selected (skip redundant first task), same review/analyze/report pipeline, enrich public data. Sales-assisted internal prospect finder reuses shared steps with suitable internal navigation, report sharing and manually reviewed outreach draft. Simulated connected QA never represented as Google authorization. 

## Acceptance
Before backend edits, produce original clickable design prototype/frames of all stages, including mobile/long listing/empty/error. Review customer journey first; then integrate with existing real runtime. Use normal browser entry, actual search, real async request/worker records, actual provider results and AI outputs, DOM/screenshots at 1440/390 with 320/768 checks. Verify state replacement, scroll/focus, no duplicate CTA, long named listing from screenshots, two branches, no-result, failed provider, double click, edit/back, slow worker, refresh/resume, partial/completed report and direct result/share route, authorized connection return where possible. Record network/job IDs and status timestamps sanitized; prove status follows backend state not a timer, report link opens, HTML/PDF/JSON agree. Test three real businesses (plumbing/HVAC plus contrasting, at least one unseen), fresh genuine data where necessary, retained evidence for unchanged regressions. Use existing workflow and safety $100/day shared/narrower configured guards; no real messages, Google writes, publication or billing changes. No further unrelated design or backend rewrite. Design proposal/implementation evidence must be separately labeled; no self acceptance. 


## Owner clarification: keep full technical audit; add a concise commercial report
The owner wants the existing detailed audit retained for inspection, not replaced. The public share/owner landing view should default to a 30–60 second personalized business opportunity report, derived from the exact same versioned evidence, with "View detailed audit" and technical PDF accessible. Provide a short commercial PDF (aim 1–2 pages) as a distinct export, no duplicate generation or paid provider calls. No technical score, bulk keywords, raw logs, internal package numbers or feature-readiness catalogue above the fold. Use real business facts, explain the business risk/opportunity in ordinary language, 1–3 prioritized findings, one prepared useful preview where actually generated, a specific first-month work plan and a transparent $99/location offer limited to actual supported capabilities. No imaginary testimonials, guaranteed jobs/ranking/revenue or unsupported lost-customer counts. Optional owner-entered contribution per job break-even, not assumed future customers. Healthy/no-evidence case must be honest. No fake urgency. Report signed/share context never grants management rights.

Example attached 20-page Vlad Can Fix Anything NYC report (20 Dec 2026): report states Google listing and website have different addresses and contact numbers (owner confirmation needed); for "handyman services" found 4/49 sampled searches within depth 20 and top-three 0/49, one reported public review with 5-star rating. These are retained report claims, not independently re-fetched or verified; sample is 7x7 historical, never re-label as 10x10. Full audit itself has contradictions: services field not observed vs empty service list, owner reply count 1/1 vs draft selected as unanswered on page 12, website slogans/navigation items treated as potential services, 7x7 despite canonical new 10x10 standard. Verify/resolve contradictions before surfacing affected claims in short sales summary; do not broaden to full audit redesign or repeat paid scans just for presentation. Use exact source scope/date/denominator and expose source detail on demand. Short report must also omit outdated partial-feature sales catalogue, preserve honest capability boundary instead. Show actual browser, concise HTML/PDF/JSON evidence for real varied businesses and technical-report parity; independently evaluate usefulness, clarity, credibility and owner action. 


## Owner-directed rule: customer acquisition first (21 Dec 2026)

**Start with the prospect's desired business outcome: more customers, especially the kinds of customers and jobs the owner actually wants and can serve.** Greplio is not selling SEO, audit scores, reports, post quotas or Google Business Profile administration as ends in themselves. Those are means of helping local businesses attract suitable customers. This is a mandatory design and independent acceptance rule for the public entry, Business Growth Report, conversion journey and the handoff to the AI Manager; it augments the existing evidence, capability, authorization and release gates.

Design from two perspectives: (1) the owner's buying decision — what business would I like more of, why should I care about this finding, what will Greplio do, what proof will I see, and why is it worth $99/month/location? (2) the owner's potential customer's decision — can I discover this business for the service I need, tell that it is suitable, trust it, and contact/book/visit it easily? Order the commercial report by these customer-acquisition stages (local demand, discovery, choice/trust, contact/action), not by the provider's data fields or product features. Adapt to the industry, service intent, service area, capacity and available evidence; ask the owner a focused optional question when the desired customer/service is unknown. A healthy or capacity-constrained business may need monitoring, qualification or no new action rather than more volume.

Every leading finding must establish a chain: observed evidence and scope → customer decision affected → specific business opportunity or risk → concrete supported Greplio action → measurable follow-up. Prioritize a small number of legitimate, actionable opportunities with commercial relevance, not the lowest audit scores. Use genuine customer search estimates, representative sampled visibility, relevant competitors, reputation and contact-path evidence only where available. Distinguish searches, visibility, profile views, contact-button interactions, qualified enquiries, bookings and won customers; do not treat them as equivalent or invent conversion rates, lost customers, revenue, counterfactuals or causality. If customer outcomes are unavailable before connection, say so plainly and explain how available metrics can be tracked after authorized connection. Do not promise rankings or customer acquisition.

The report's first screen and 30–60 second reading path must answer: what opportunity exists for THIS business; why it matters to prospective customers; what can Greplio actually do about it; and what the owner should do next. Demonstrate value with a real prepared improvement or a specific evidence-supported work plan, and a transparent offer limited to operational capabilities. Keep technical SEO terminology, scores and method detail in the preserved detailed audit or optional evidence. No generic checklist, gratuitous fear, artificial urgency or mandatory owner homework. Preserve exact identity and snapshot through registration and authorization.

Before coding, evaluate this customer-first approach against the existing report with real business examples (including a healthy/sparse case and distinct industries). Independently verify the evidence-to-customer-to-action chain for each primary finding and test whether a non-SEO owner can understand the growth opportunity, supported intervention and next step in under one minute. Track actual report-to-connect and eventual subscription/renewal behavior separately from design review; simulated testers are not real owners and no conversion uplift may be claimed without measured pilot evidence.

Research informing this rule (survey findings are context, not forecasts for individual businesses):
- Constant Contact, Small Business Now 2024: https://www.constantcontact.com/blog/small-business-now-2024/
- BrightLocal, Small Business Marketing Report 2026, Google chapter: https://www.brightlocal.com/research/smb-report-google/
- BrightLocal, 2026 consumer decision speed / shortlist study: https://www.brightlocal.com/research/consumer-search-behavior-speed/
- Google Business Profile performance metric definitions: https://support.google.com/business/answer/9918094
- Christensen Institute, Jobs to Be Done: https://www.christenseninstitute.org/theory/jobs-to-be-done/

## Owner clarification: earn trust, deliver real value, deserve referrals (21 Dec 2026)

Greplio must behave like a professional growth partner, not a high-pressure SEO sales product. The goal is to deliver useful, sustained management that helps owners attract suitable customers, earns voluntary renewals and makes satisfied owners willing to recommend Greplio to other businesses. A persuasive report that overpromises or hides material uncertainty fails acceptance, even if it increases initial signups.

- Prefer precise, fair, constructive language. Give honest strengths as well as opportunities. No unsupported loss claims, fear-based headlines, fabricated urgency, universal numerical targets or guaranteed improvement. Do not equate public search observations with prospects, inquiries, sales or causal revenue impact.
- Use industry-relevant consumer decision research to inform the analysis, not as a substitute for business evidence or as universal action-priority weights. Label survey population, date, exact question and limits where shown; do not imply survey percentages are conversion rates for an individual business.
- Deliver something concretely useful where supported (e.g. validated service draft, exact proposed correction, neutral review request or a suitable next investigation). Show what is prepared versus merely planned, who needs to act, and what the product can actually execute. Do not treat a draft, click, job started or scheduled task as work completed or a customer acquired.
- Use the fewest necessary owner actions, protect already accurate information, and avoid manufacturing tasks or repeating work solely to justify the subscription. For healthy/uncertain cases, honestly explain the appropriate monitoring or next verification.
- After authorized connection, establish an available, comparable baseline; measure completed and verified work, observed customer interactions, and owner-confirmed qualified inquiries/bookings/won customers where available. Explain gaps, changed measurement scope and unfavorable/unchanged results openly. No proof of causation without appropriate evidence.
- At the real owner pilot, evaluate perceived usefulness, time saved, voluntary renewal and referrals alongside report conversion and observed customer outcomes. Obtain actual consented feedback; do not substitute AI opinions for customer testimony, invent testimonials or auto-send referral requests. Independent acceptance must separately assess commercial clarity, factual accuracy, supported service delivery and limitations.

The supplied Claude owner-first audit mockup is design inspiration only, not an accepted specification or runtime evidence. Keep its useful customer-decision lens, plain-language maps and clear owner/Greplio responsibilities; independently verify its figures and claims before any adoption. Preserve the existing detailed audit and design-first approval gate.

## Active Business Growth Report baseline (V2.3, 22 December 2026)

- V2.3 is restored as the active cross-business Business Growth Report
  validation baseline.
- The approved V2.2 Vlad report remains available at its original public URL
  as an independent preserved version.
- V1.3 and the earlier report versions remain preserved unchanged.
- V2.0 and V2.1 remain archived under `public/design-archive/`.
- New full geographic scans remain 10x10 by default: 100 sampled locations per
  measured keyword, with the configured default grid size of 10 and maximum of
  100 points.
- V2.3 reports must keep their real measurement denominators, factual traces,
  category-specific copy, shared service-selection state, consistent competitor
  comparison, preparation synchronization and contribution calculator.
- The retained V1.3 Vlad snapshot remains a clearly labelled historical 7x7
  sample. It must not be relabelled as 10x10 or extrapolated.

## Design V2.4 — Additional commercial validation requirements (22 December 2026)

### Intelligent headline generation

- The opening headline must communicate the most commercially meaningful
  verified opportunity for the individual business.
- Do not generate the headline solely from the strongest ranking statistic.
  Recognise weak visibility, strong visibility, mixed service visibility,
  reputation opportunities and contact inconsistencies.
- Avoid generic praise, artificial urgency, unsupported negative claims and
  rigid headline templates.
- Words such as "all", "every", "most" and "never" require explicit supporting
  evidence within the stated measurement scope.
- Validate every generated headline against the structured evidence before
  rendering it. Record the evidence basis and validation result.

### Intelligent keyword selection

- Standardize full geographic measurement on genuine 10x10 grids: 100 unique
  sampled locations per measured keyword.
- Do not standardize an arbitrary set or number of keywords across unrelated
  businesses. Choose commercially relevant searches from verified services,
  categories, website evidence, local demand, search intent and competitor
  intelligence.
- Cover the important services the business actually offers.
- Clearly distinguish owner-confirmed services from evidence-backed services
  and potential services that still require owner confirmation.
- Do not make visibility claims about unmeasured services. Unmeasured searches
  remain explicitly unclaimed.

### Realistic prospect validation

- Preserve the existing five business reports for regression testing.
- Select ten independent local businesses representative of Greplio's
  $99/month target customer across multiple industries and existing visibility
  levels.
- Generate each new report from genuine data using the actual Greplio
  intelligence pipeline.
- Keep every review report unlisted and prevent search-engine indexing with
  `noindex, nofollow, noarchive`.

### Commercial acceptance rubric

Evaluate every report independently against:

- Commercial relevance: 20 points.
- Customer acquisition opportunities: 20 points.
- Personalization: 15 points.
- Factual accuracy: 15 points.
- Prepared-work usefulness: 10 points.
- Opening clarity: 10 points.
- Recurring subscription value: 5 points.
- Visual design and usability: 5 points.

Factual accuracy is a mandatory acceptance gate regardless of total score. An
unsupported material claim blocks acceptance. For each report, identify what
the owner receives immediately and what genuine recurring value Greplio can
provide. Implementer scoring is provisional; only an independent reviewer may
award acceptance.

### Permanent design preservation

- Apply the mandatory single-column vertical storytelling strategy.
- Preserve all previously approved sections, interactive questionnaires,
  calculators, semantic chart colours and evidence-backed comparisons.
- Do not introduce unrelated redesigns.

### Delivery and review gate

- Provide working HTTPS report links, a central review index, desktop and
  mobile screenshots, factual evidence, AI provenance, the cross-business
  commercial evaluation and the complete downloadable ZIP with SHA-256.
- Record these requirements in the permanent project specification.
- STOP for independent ChatGPT review and owner approval.
- Do not begin production implementation.

## Business Growth Report V2.2 recovery baseline (23 December 2026)

The approved starting design is the complete V2.2 Business Growth Report:

https://dev.greplio.com/design-v2-2-vlad-growth-report/index.html

V2.4 and V2.5 are not the approved design direction.

### Permanent customer-first rules

- The report exists to help local businesses identify genuine opportunities to
  attract more customers.
- Think from the business owner's perspective. The owner wants more customers,
  not technical SEO metrics.
- Use only verified business evidence. Never fabricate search volume, rankings,
  customer losses, revenue, acquisition figures or expected outcomes.
- Every recommendation must have meaningful commercial value and a traceable
  evidence chain: observed evidence, customer decision affected, supported
  Greplio action, owner confirmation or next step.
- Never guarantee rankings, reviews, customers, calls, revenue or other
  commercial results.
- Distinguish observed evidence, reasonable opportunities, owner-confirmation
  items, unavailable data and planned capabilities.
- Preserve the complete report and all approved functionality. Do not remove,
  replace or simplify approved sections while working on another section.
- Future iterations must deliver the entire functioning report while modifying
  only the currently authorized section.
- Keep one clear primary action per screen and make the customer's next step
  unambiguous.

### Layout rules

- Apply the single-column vertical storytelling strategy throughout the report.
- Side-by-side layouts are permitted only for direct data comparisons.
- Preserve the semantic ranking and business-indicator color system.
- Never rely on color alone; include readable labels, numbers, shapes or a clear
  legend.

### Measurement rules

- New full ranking measurements use genuine 10×10 grids: 100 unique geographic
  sampling locations per measured keyword.
- Select commercially relevant keywords from verified business information,
  services, categories, search intent and local evidence.
- Never reuse historical 3×3 or 7×7 grids as current measurements.
- Recompute ranking counts, maps, competitor comparisons and supporting
  statements from the new snapshot.
- Never mix historical and new denominators as a single current measurement.
- Do not ask for repeated approval for routine measurement cost already
  authorized by the owner.

### Scope and delivery

- Preserve V2.2 and all previous versions.
- Preserve all seven sections, the competitor table, questionnaire, prepared
  work, calculator and conversion journey.
- Do not change billing, production functionality or PDF functionality.
- Deliver the complete report, desktop and mobile full-page screenshots,
  measurement provenance, factual verification, browser QA and a complete
  evidence ZIP.
- Always provide the full, clickable HTTPS URL for every delivered report,
  screenshot, evidence file, ZIP and checksum. Never hand off a bare local
  path or filename as the only reference.
- Stop for independent review and owner approval before modifying Section 1.

## Permanent customer-first and design rules (V2.2.1 record)

Every report section must help the owner understand at least one of:

- Be discovered by more potential customers.
- Be chosen instead of competing businesses.
- Make it easier for customers to call, book or visit.
- Discover new opportunities and improve continuously.

Design requirements:

- Single-column vertical storytelling on desktop, tablet and mobile.
- Side-by-side layouts only for meaningful direct comparisons.
- Plain, natural language for local business owners.
- Personalized headlines generated from verified evidence.
- Strong visual hierarchy and the standard semantic colors: green, light green,
  orange, red, blue and gray.
- Never rely on color alone; include readable labels, numbers, shapes or a
  legend.
- Body text approximately 16px or larger.
- Remove unnecessary repetition and internal engineering terminology.
- Preserve the detailed technical audit separately; no PDF functionality.

Factual accuracy:

- Every factual claim must be traceable to evidence.
- Never invent search volume, ranking positions, competitors or customer
  losses.
- Never guarantee customers, calls, rankings or revenue.
- Distinguish observed facts, AI interpretations, suggestions and
  owner-confirmed information.
- Never claim that correlation proves causation.
- Never represent planned functionality as currently available.

Development discipline:

- Work on one report section at a time.
- Every delivery contains the complete functioning report, not an isolated
  section.
- Previously approved sections remain unchanged unless explicitly authorized.
- No general redesigns.

### Section 1 permanent rules (V2.2.2 record)

- Customer acquisition is the primary objective.
- Personalization must use verified evidence.
- AI interprets evidence; deterministic code calculates it.
- Standard ranking measurement is a genuine 10×10 grid.
- Default storytelling layout is vertical and single-column.
- Direct data comparisons may use compact visual layouts.
- Charts use semantic colors, not decorative brand colors.
- Never confuse one listing with the entire business.
- Never manufacture problems or promise customer growth.
- Keep technical implementation details in evidence files.
- Improve and independently approve one section at a time.
- Preserve previously approved sections.
- No arbitrary provider-cost caps or repeated approval requirements for
  authorized measurements.

## Approved improvement roadmap (future packages)

Recorded 23 December 2026. Do not implement all of these in this package.

### Future Section 1 — Personalized opening

- Five-second comprehension.
- Short personalized headline.
- Clear visual evidence.
- Three meaningful growth opportunities.
- One clear primary CTA.

### Future Section 2 — Be discovered

- Local search demand intelligence.
- Commercially relevant keywords.
- Genuine ranking measurements.
- Service-specific opportunities.
- Personalized owner questions.
- Relevant profile optimization proposals.

### Future Section 3 — Be chosen

- Complete competitor comparison.
- Reputation intelligence.
- Genuine review opportunities.
- Meaningful competitive differences.
- No unsupported conclusions about ranking causes.

### Future Section 4 — Be contacted

- Verify relevant contact information.
- Interactive confirmation of business details.
- Storefront versus service-area business distinction.
- Booking and contact opportunities.
- Possible duplicate listing investigation where applicable.

### Future Section 5 — Growth plan and prepared work

- Preserve the four-part recommendation structure.
- Eliminate repeated explanations.
- Show useful evidence-backed drafts immediately.
- Clearly distinguish suggested and confirmed services.
- Ensure every owner question corresponds to its recommendation.
- Generate category-appropriate prepared work.

## Business Growth Report V3.0 owner-first record (23 December 2026)

Owner-directed full-report implementation using the original owner-first
audit mockup as the primary visual and structural reference, and V2.2.3 as the
verified data and functionality reference. The complete V3.0 report is
delivered as a new static design package:

`public/design-v3-0-vlad-growth-report/index.html`

V2.2.3 and all previous report versions remain preserved unchanged. The
current production report is not replaced until independent review and owner
acceptance.

### Permanent V3.0 design rules

- Customer acquisition is the primary objective of every section.
- Use the original owner-first mockup’s commercial simplicity: compact,
  vertical, single-column storytelling.
- Permit side-by-side layouts only for direct data comparisons.
- Use the standard semantic chart colors only: green 1–3, light green 4–10,
  orange 11–20, red not found in the first 20, gray unavailable, and blue
  informational. Never rely on color alone.
- Keep body text at least 16px; never add repetitive explanations, decorative
  labels or cards, generic AI marketing filler, or fabricated urgency.
- Never fabricate data or promise customers, rankings, reviews or revenue.
- Distinguish available today, available after connecting and planned
  functionality; never claim unfinished work is operational.
- Keep the detailed technical evidence in expandable sections or the preserved
  technical audit, never mixed into the main business report.
- Keep the opening purple, with the primary CTA visible in the first mobile
  viewport; do not duplicate the full three-action summary in the opening.
- Keep one shared ranking legend only, and make detailed coordinate maps
  expandable beneath the compact keyword comparisons.
- Show the website-derived service suggestions as visibly unconfirmed, with
  zero preselected, even when no service has been confirmed.
- Make secondary draft and questionnaire details expandable rather than
  repeating instructions or showing large empty cards.

### Required V3.0 section order and owner question

1. Personalized opening — why this report matters to this business.
2. What customers compare before they call — what customers weigh.
3. Where customers find you — where genuine visibility opportunities exist.
4. Who customers see instead — who else appears in the same searches.
5. Your first three moves — what Greplio can do and what the owner does.
6. What Greplio does each month — why it is worth $99/month per location.
7. What would one extra job mean — transparent break-even illustration.
8. One question for you — which services the business actually offers.
9. Get started — how to take the next working step.

Every section must answer a meaningful owner question or help the owner take
an action. Confirmed services update the proposed-services list, prepared-work
draft and business description through the shared selection state; unconfirmed
services are never treated as established facts.
- Keep owner approval mandatory.

## Business Growth Report V3.0.1 — owner-first refinement (23 December 2026)

Owner-directed refinement of the accepted V3.0 structure. The nine sections
and technical appendix are preserved; V3.0, V2.2.3 and all previous report
versions remain unchanged. The current production report is not replaced.

Delivered as a new static design package:

`public/design-v3-0-1-vlad-growth-report/index.html`

### V3.0.1 refinements

- Restored the original mockup’s strong purple opening with the primary CTA
  “Show me my 3 growth opportunities” linking to the action plan, visible in
  the first mobile viewport. The full three-action summary is no longer
  repeated in the opening.
- The measurement is explained as three searches across 100 nearby locations
  around the audited listing, not as 300 Google Maps results.
- Fixed top-three ranking markers so they no longer draw a white centre over
  the ranking number. Every observed ranking marker shows its actual number
  with sufficient contrast; no labels or legends are duplicated.
- Detailed coordinate maps are now expandable beneath the compact keyword
  comparisons; one concise shared legend remains.
- Customer decision and competitor tables are preserved with compact factual
  rows; the second Vlad listing remains clearly separated and no competitor
  findings are repeated across the report.
- Three four-part actions are condensed to one or two sentences per part while
  preserving all factual findings.
- Prepared-work secondary details are expandable, and the proposed-services
  draft now shows all nine website-derived suggestions as visibly unconfirmed
  when zero services are confirmed.
- Monthly value and the $99/month planned offer are preserved with accurate
  current, connection-dependent and planned capability status.
- Break-even calculator and shared service-selection state are preserved;
  repeated questionnaire instructions are removed while all nine suggestions,
  zero-initial confirmation, additional-service entry and draft
  synchronization remain.
- Closing conversion section is visually distinct, with the free-account CTA
  and honest next steps that do not claim unimplemented persistence or
  publishing.

### V3.0.1 verification record

- Browser QA passed at 1440, 768, 390 and 320 px: 3/3 ranking keyword cases,
  300/300 map cells, service synchronization, 7/7 calculator cases, zero
  browser errors, zero horizontal overflow, zero clipped or unnamed controls.
- Mobile 390px page length reduced from 15,918px to 14,648px; main visible
  words reduced from about 2,410 to about 2,158, with no loss of the nine
  sections or technical evidence.
- STOP for independent ChatGPT visual/commercial review and explicit owner
  acceptance. No production replacement, billing or PDF work.

### Future Section 6 — Monthly management

- Demonstrate genuine recurring value.
- Continuous service and keyword intelligence.
- Competitor monitoring.
- Ranking progress.
- Reputation management.
- Meaningful profile improvements.
- Transparent capability status.
- Preserve the interactive revenue-minus-direct-cost break-even calculator.

### Future Section 7 — Conversion journey

- Free account creation.
- Preserve report context during registration.
- Carry forward owner-confirmed information.
- Minimize unnecessary onboarding friction.
- Design email capture without implementing unrelated backend functionality
  prematurely.

## Business Growth Report V2.2.1 — genuine 10×10 delivery record (23 December 2026)

- The complete V2.2 report is preserved and delivered as V2.2.1 with
  single-column storytelling and every affected statistic recomputed from a
  genuine 10×10 measurement snapshot.
- Three commercially selected Vlad keywords were measured through the real
  Greplio DataForSEO pipeline: handyman plumber, handyman services and
  handyman rates. Each has 100 unique sampled locations; 300 search-location
  combinations total.
- Verified business identity: place ID
  `ChIJna-z0TJZwokRbQ5OlIo_Q1w`, CID `6648227339355164269`, 158 W 72nd St,
  New York, NY 10023.
- Scan settings: center 40.778028, -73.980971; radius 5,000 m; depth 20;
  desktop; English; United States.
- The historical 7×7 snapshot remains only in the preserved V2.2 baseline and
  was not pooled, extrapolated or relabelled.
- Live report:
  https://dev.greplio.com/design-v2-2-1-vlad-growth-report/index.html
- STOP for independent ChatGPT review and explicit owner approval before
  beginning the Section 1 package.

## Business Growth Report V2.2.1.1 — baseline corrections (23 December 2026)

- V2.2.1.1 is a separate complete report that preserves V2.2.1 and applies
  the six mandatory baseline corrections accepted after independent review.
- The two Google listings that use the name and website `vladfix.nyc` are
  distinguished at listing level. The audited 158 W 72nd St listing remains
  1 review and 16 of 300 combined top-three appearances; the 254 W 98th St
  listing is reported separately as 68 reviews and 81 of 100 top-three
  appearances for "handyman plumber". Common ownership is not assumed and the
  two listings are not merged into a business-level result.
- The latest Google business information returned `services: null`, which is
  treated as unknown, not as a confirmed empty service list.
- The competitor review range is computed dynamically from the five displayed
  competitors (10–158).
- The report-sharing link points to the V2.2.1.1 report.
- Upper West Handyman & Repair's classification change is explained: it is
  shown as a separately listed comparison business, not a confirmed duplicate
  or confirmed unrelated business.
- The redundant technical measurement banner is removed; measurement details
  remain in the supporting evidence.
- Live report:
  https://dev.greplio.com/design-v2-2-1-1-vlad-growth-report/index.html
- STOP for independent review and explicit owner approval before Section 1.

## Business Growth Report V2.2.2 — Section 1 personalized growth summary

- V2.2.2 is a separate complete report that preserves V2.2.1.1 unchanged and
  improves only Section 1.
- Opening uses the exact headline "Customers near you often see other
  handymen first.", the supporting statement "Here are three changes to help
  more customers find and choose you.", and the plain introduction "We
  checked how easily customers can find your 72nd Street Google listing when
  searching nearby.".
- Visibility is shown as two vertically stacked segmented bars for "handyman
  plumber" and "handyman services", using the retained 10×10 measurements and
  the standard semantic colors with one shared legend.
- A compact "Something worth checking" card reports the second listing at
  254 W 98th St with 68 reviews without assuming ownership.
- Three growth opportunities are shown vertically and link to the existing
  contact, service and review actions in Sections 4 and 5.
- Primary CTA: "Show me my 3 growth opportunities", with the reassurance
  "Free report. Nothing is published without your approval."
- Sections 2–7, the competitor table, action plan, questionnaire, calculator
  and monthly table are preserved unchanged.
- Live report:
  https://dev.greplio.com/design-v2-2-2-vlad-growth-report/index.html
- STOP after Section 1 for independent ChatGPT review and explicit owner
  approval before beginning Section 2.

## Business Growth Report V2.2.3 — Section 2 be discovered

- V2.2.3 is a separate complete report that preserves V2.2.2 unchanged and
  improves only Section 2.
- Section 2 heading is "Help more customers discover the jobs you do." The
  opening explains that the latest profile services field is unknown rather
  than empty and that the three measured searches are sampled map positions,
  not search volume, customer traffic or lost sales.
- The interactive numbered coordinate grid, keyword selector and real
  coordinates are preserved. All 300 retained 10×10 cells remain tied to the
  audited 158 W 72nd St listing.
- Plain-language results explain each measured search and are followed by one
  shared semantic ranking legend.
- Service intelligence heading: "We found nine possible services on your
  website." with the supporting line "Confirm which services you currently
  offer, so Greplio can prepare a more detailed Google profile for you."
- Nine website-derived suggestions are shown unconfirmed with zero initially
  confirmed and no preselected checkboxes. The proposed-services list stays
  visibly populated, shows confirmed/unconfirmed states live, keeps the
  owner-provided additional service option, and links to the existing
  prepared-work section.
- Shared selection state still updates the Section 5 prepared drafts. Only
  confirmed services enter the generated business description; unconfirmed
  suggestions never become established business facts.
- Section 1 and Sections 3–7, the competitor table, action plan, calculator
  and monthly table are preserved unchanged.
- Live report:
  https://dev.greplio.com/design-v2-2-3-vlad-growth-report/index.html
- STOP after Section 2 for independent ChatGPT review and explicit owner
  approval before beginning Section 3.

## Permanent product principle: customer outcomes first (24 December 2026)
Every customer-facing Greplio feature must explain the customer problem it
addresses, why it matters and how it can help the business attract, convert or
retain customers. Communicate business outcomes before technical functionality.
Never guarantee new customers, rankings or revenue.

## Permanent intelligence rules: opening summary (24 December 2026)
- Verify which listing is being evaluated before presenting business-wide conclusions.
- Explain the commercial meaning of ranking measurements.
- Distinguish top-three visibility from appearances in the first 20 results.
- Never treat sampled locations as customers.
- Never infer actual lost sales from ranking observations.
- Display every selected measured search, including weak and zero-visibility results.
- Generate personalized explanations dynamically for future businesses.

## Profile Optimization Score in Section 1 (FINAL-CANDIDATE-02, 24 December 2026)

- Owner brief supersedes the earlier opening-summary rule: the second-listing comparison is not
  in Section 1; it stays in Section 4.
- Customer name: "Greplio Profile Optimization Score". Purple is brand and calls to action only.
- No overall percentage below the coverage threshold. See `PROFILE-OPTIMIZATION-SCORE.md`.

## Permanent report rules (FINAL-CANDIDATE-02.1, 24 December 2026)

- Owner-first communication; helping the business attract customers is the main commercial objective.
- Profile optimization, Google Maps rankings and customer activity are separate measures.
- Rankings are genuine 10x10 measurements.
- Scoring is deterministic; findings are personalized and evidence-based; unknowns are stated truthfully.
- Semantic colors with readable labels; blue is informational only.
- Vertical single-column storytelling. No artificial score inflation. No arbitrary provider budget caps.
- Accepted or delivered versions are preserved; changes go into a new version.
- Customer-facing and downloadable reports carry no AI model names, prompt or execution identifiers, provider costs, infrastructure or development terms.

- The optimization table keeps five columns: Evaluated element, Optimization score, What we found, Why it matters to customers, Recommended improvement. On mobile each row stacks all five. Rows are not removed to shorten the report (owner preference, 24 December 2026).

## Report layout rules (owner, 24 December 2026)

- The hero headline uses the full report container width, with natural wrapping.
- Vertical single-column storytelling.
- Primary sections are numbered sequentially.
- Assessment rows are numbered in their displayed order, inside the first column.
- Five-column optimization assessment table.
- Semantic percentage colors.
- Clear customer-oriented explanations.

## Permanent report rules (FINAL-CANDIDATE-02.3, proposed)

- Full-width headline, single column, numbered sections.
- "How well is your Google profile optimized?" always shows 19 individual numbered rows in the permanent order with five columns: element, score, finding, why it matters, improvement. On phones each row is a card with all five.
- Unknown reads "Needs verification"; not applicable reads "Not applicable"; integrity uses status words.
- The public report gives value before connection; every area explains the customer consequence.
- A strong business gets no invented problem. Priorities that are only confirmations are labelled "Needs confirmation".

## Permanent report rules (FINAL-CANDIDATE-02.3.1, proposed)

- The headline and priorities come from observed evidence (visibility, reputation, contact, booking, content), never from the score alone.
- Each priority answers: what was found, why the owner should care, how it could help, what Greplio can do, what the owner confirms.
- A strong business gets maintenance or a supported opportunity, not an invented problem.
- The build fails when one section contradicts a fact established in another.

## Permanent report rules — Business Growth Report, application version (customer growth first, 25 December 2026)

These govern where they differ from the earlier report rules above.

Opening order: business identity; personalized evidence-backed headline; short explanation of the main customer-growth opportunity; "Where you could attract more customers"; the most important growth opportunities (up to three); the public profile optimization score (prominent, circular, methodology unchanged); the 19-area assessment.

- Sell customer growth, not profile completeness. The score is never the opening message and is never altered or hidden.
- Each opportunity shows: search, estimated monthly volume and market, top-three results across the 10×10 grid, appearances within the first 20 where measured, a plain-English meaning and a next step.
- Types: Untapped search, Visibility gap, New opportunity, Existing strength. An unmeasured search is never called missing. An unconfirmed service is never stated as offered. Volume is not presented as lost customers. No invented growth percentage.
- Uncertain operating status is confirmed first; no promotion is prepared until then.
- All seven benefits stay visible: pain, why it matters, what Greplio does, what the owner confirms, availability.
- "Create my free account" is the only primary button, full width; "Share by email" is a small text link under it.
- The live page and the offline copy come from the same snapshot; the offline copy carries no access token and makes no AI call.
- Access links, signed URLs and tokens are never committed (`.githooks/pre-commit`; enable per clone with `git config core.hooksPath .githooks`).
- A place that could not be checked is left out of "of N places"; an unmeasured search is shown as unmeasured, and a stored AI judgment made from other ranking figures is asked again.
- A four or five star review is thanked, never answered with an apology or a request to get in touch about a problem.
- The offline copy carries no link to a page that only exists online.
- A visitor's report stays with the account they register or sign in to, and only that account reaches it (`/my-report`).
- A second visitor for the same business waits for the build in progress; nothing is bought twice.
