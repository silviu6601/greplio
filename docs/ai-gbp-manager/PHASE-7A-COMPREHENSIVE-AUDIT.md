# Phase 7A — Comprehensive Intelligent GBP Audit

Date: 2026-12-03. Status: implemented and verified in protected DEV.

The independent review is authoritative for this implementation. No external
Google profile write, post, review reply, outreach message or additional paid
image generation was performed.

## Architecture

The implementation extends the existing profile-analysis path:

```text
authorized Google collectors -----\
public DataForSEO observations -----\
controlled website evidence --------\
owner-confirmed facts --------------+--> evidence graph
                                           |
                                           v
                                 ProfileCapabilityRegistry
                                           |
                                           v
                         ComprehensiveProfileAuditService
                                           |
                                           v
                         existing ProfileAnalysisEngine
                                           |
                    +----------------------+----------------------+
                    |                                             |
        Business AI Manager plan/action             public ProspectReport snapshot
                    |                                             |
                    +----------------------+----------------------+
                                           |
                         owner request / approval / read-back
```

The existing `ProfileAnalysisEngine` remains the single SEO analysis engine.
Phase 7A adds deterministic collection, coverage, capability and semantic
discovery around it. It does not create another SEO engine, provider client,
queue framework, AI framework or admin framework.

Core implementation:

- `ProfileCapabilityRegistry`: versioned base contracts plus dynamic,
  category/region-scoped attributes.
- `ControlledWebsiteCollector`: same-site evidence only; URL/IP validation,
  redirect limits, response-size limits, robots checks, page deduplication,
  source hash and observation date.
- `ComprehensiveProfileAuditService`: exhaustive applicable-definition
  coverage, source-aware evidence graph, deterministic opportunities and
  section summaries.
- `ProfileCapabilityDriftService`: added, removed, type/enum and deprecation
  candidates with validate/approve/reject lifecycle.
- PostgreSQL/MySQL-backed audit fields retain full coverage, evidence and
  semantic results outside the AI prompt.
- `ProfileAudits` Filament page exposes the registry, connected/public audit
  history, section coverage and research candidates.

## Corrected provider behavior

- `bundle.social` available attributes now use complete `pageSize`/`pageToken`
  pagination. Media pagination is handled the same way.
- An HTTP 400 is recorded as `documented_unverified`; it is not called
  unsupported.
- Omitted fields remain distinct from explicit empty and explicit false values.
- DataForSEO city resolution prefers City over DMA Region.
- Name/city discovery now uses Google Maps Live Advanced. Business Listings
  Search is not treated as keyword search because its actual contract uses
  category filters and coordinates.
- Exact public detail uses the documented `keyword=place_id:…` or
  `keyword=cid:…` contract.
- Structured Google-style audit calls use compact deterministic evidence and
  an explicit JSON chat contract. Provider model settings are pinned in the
  AI Brain prompt.
- Public opening hours now use the documented
  `work_time.work_hours.timetable` shape. Explicitly empty or unavailable
  hours remain distinct from failures; the hotel benchmark correctly records
  unavailable hours instead of inventing a schedule.

## Connected acceptance

Authorized location: Harbor & Bean Coffee Co.

- Registry version: `2026.12.02.1`
- Eligible definitions: 129
- Assessed definitions: 129
- Observed or explicit states: 117
- Unknown: 12
- Available attribute definitions: 102
- Deprecated attribute definitions: 3
- Available attribute pagination: complete
- Public/website evidence: no website configured for the test profile
- Prompt: `profile_optimization_audit` v4
- Knowledge: Profile Optimization knowledge v2
- Provider/model: OpenAI `gpt-5.2`
- AI result: success
- Input/output tokens: 18,382 / 112
- Estimated connected-audit AI cost: `$0.151536`
- External Google writes: 0

The comprehensive audit identified:

- description confirmation using customer-confirmed factual wording;
- absent primary phone;
- absent website;
- 24-hour-every-day opening hours needing confirmation;
- empty supported service content with confirmed service wording available;
- limited media inventory;
- unknown wheelchair-accessible entrance.

Unsupported/restricted/incomplete areas remain visible in the coverage ledger;
they are not converted into missing-field recommendations.

## Adaptive owner review

The mandatory review addendum is implemented through the existing secure
`BusinessRequest` route and action authorization services. When an audit
produces more than one actionable item, Greplio creates one small adaptive
review instead of a sequence of unrelated prompts. A single item still opens
directly.

The review:

- displays the actual business and location;
- shows each exact current/proposed value separately;
- provides typed Yes / No / Not sure / Defer or
  Approve / Request changes / Defer controls without preselection;
- preserves true, false, unknown, skipped, deferred and rejected states;
- saves partial decisions and does not require completing every item;
- rechecks request expiry, recipient location permission, connection status
  and pause status before accepting a decision;
- authorizes only the exact selected profile actions, each with its existing
  immutable action fingerprint;
- records facts separately from permission to publish; and
- never executes or claims a public Google change in this phase.

The protected DEV evidence used the authorized Harbor & Bean location. It
reviewed the exact description proposal, the unknown wheelchair-accessible
entrance attribute and the unusual public opening-hours observation. The
description was approved for future execution, accessibility was saved as
confirmed unavailable and hours were deferred. No public Google profile change
was made.

Service discovery combines branch-specific website evidence with an optional
country-scoped DataForSEO Keyword Ideas observation. The benchmark found
website-listed dental services that the public profile did not list. It also
found national commercial interest for “affordable dentures and implants,” but
kept that as an owner-confirmed market hypothesis because neither the website
nor profile established that the practice offers dentures. Keyword volume is
not described as local Maps demand, GBP impressions or customer count.

## Public benchmark

Seven exact public listings were analyzed through the internal-validation path
without attesting public redistribution rights:

| Category | Business | Observed AI opportunities |
| --- | --- | --- |
| Dental | Downtown Dental - Loop | 5 |
| Plumber / multi-branch | Roto-Rooter Plumbing & Water Cleanup | 5 |
| Restaurant | The Berghoff Restaurant | 3 |
| Coffee shop | Intelligentsia Coffee Monadnock Coffeebar | 4 |
| Retail | My Chicago! | 3 |
| Hotel | Hotel Chicago Downtown, Autograph Collection | 3 |
| Second market restaurant | Vasili's | 2 |

All seven reports:

- completed with AI analysis;
- used exact place-ID identity;
- include a section-by-section public audit;
- distinguish observed, unavailable and unknown information;
- include competitor comparisons and sampled Maps positions;
- include PDF output generated from the same snapshot;
- generated no outreach and made no Google modification.

The Berghoff and Intelligentsia examples were treated as strong profiles; no
universal ranking improvement or invented commercial loss was claimed.

## Costs

No paid image generation was used. Final seven-report provider cost was
DataForSEO `$0.0938` and estimated AI `$0.683472`, a combined
`$0.777272` and an average `$0.111039` per report.

Across all Phase 7A implementation research, diagnostics, failed structured
attempts and successful live validation:

- DataForSEO internal validation: `$0.530960`;
- estimated AI execution: `$5.631144`;
- settled budget reservations: `$3.860640`;
- ambiguous reservation worst case: `$0.006000`;
- conservative total estimate: `$6.168104`;
- authorized ceiling: `$100.00`;
- remaining authorization: approximately `$93.83`.

AI costs are estimates from configured published token prices. DataForSEO
costs use provider task values where returned. Three MySQL restart interruption
outcomes were marked ambiguous and retained at reserved worst-case cost; they
were not automatically retried.

## Verification

- Full PHPUnit suite: 607 passed, 2,522 assertions.
- Focused Phase 3-7A regression: 99 passed, 471 assertions.
- Pint: passed.
- Composer validation: passed.
- Vite production build: passed.
- Browser: 28 page views and 12 interactions at 320/390/768/1440.
- Browser result: zero horizontal overflow, console errors, page errors or CSP
  violations.
- Adaptive review browser: six page views at 320/390/768/1440 plus a real
  selective submission, zero horizontal overflow or browser errors.
- PDF validation: seven A4 PDFs, 4-5 pages each, with business identity,
  section analysis, priority opportunities and limitations.
- Downloaded browser PDF response validated as `%PDF`.

## Continuous improvement

The existing Profile Optimization / GBP SEO Intelligence module now owns
capability research, feature discovery, service discovery, description
analysis, attribute analysis and media opportunity prompts. All active prompts,
versions, model settings, checksums, knowledge and schemas are visible in Admin
AI Brain.

Synthetic capability drift demonstrated:

- newly available attribute;
- changed attribute type;
- newly deprecated attribute;
- removed attribute;
- validate, approve and reject lifecycle transitions.

No candidate becomes executable automatically.

## Remaining limitations

- Only one authorized connected category was available live. Additional
  connected-category behavior is covered by deterministic fixtures.
- Public benchmark evidence is internal-only because public redistribution
  rights remain unconfirmed.
- Reviews, performance metrics, place actions, media mutation, posts and
  specialized lodging/health execution remain deferred or unverified according
  to the capability matrix.
- Google Q&A management is retired and is not implemented.
- Website extraction is intentionally bounded to a few same-site pages.
- Image semantic analysis is not enabled in this phase; specific media requests
  are based on inventory/category evidence.
- No ranking improvement is claimed. The benchmark establishes audit quality,
  evidence handling and cost, not causal SEO lift.

## Evidence

Canonical source and structured evidence are delivered in:

- `docs/ai-gbp-manager/evidence/`;
- `silviu6601/dentalpostify-evidence`,
  `greplio-comprehensive-profile-audit/`.

The final handoff records exact commit hashes, archive checksum, size and direct
download URL.
