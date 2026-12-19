# Growth Audit vNext — Development and Acceptance Contract

**Delivery rule · 19 December 2026.** Follow [Delivery proof](DELIVERY-PROOF.md)
for GitHub evidence, checkpoint decisions and timing. During feature construction,
independent acceptance for progression means verified functional completeness.
Record quality separately and enforce the 90/100 target in dedicated quality
review before production readiness. Retain all critical failure gates and
document missing evidence. This clarification supersedes conflicting timing
in earlier instructions and checklists. It does not accept any release.

Date: 2026-12-14. Branch: `refactor/ai-gbp-manager`. Status: governing
contract for the Growth Audit vNext workstream.

This document is canonical for the structured improvement of the existing
Greplio Growth Audit and its connection to the paid AI Manager. It does not
restate architecture, intelligence infrastructure or UI specifications that
already live in `TARGET-ARCHITECTURE.md`, `ADMIN-AI-BRAIN.md`,
`COMMUNICATION-PRINCIPLES.md` and `UI-UX-PRINCIPLES.md`; those documents remain
canonical for their domains.

The live implementation tracker is the "Growth Audit vNext tracker" section of
`FEATURE-ROADMAP.md`. The earlier six-delivery roadmap in that file is retained
as the accepted baseline for already-delivered work. Where this contract and
that six-delivery text differ, this contract wins for vNext work.

## 1. Product mission

Greplio is a premium, done-for-you Google Business Profile AI Manager for local
businesses. It helps businesses improve local Google visibility, collect more
genuine reviews, improve customer trust and useful business information, and
save owner time. The product sells ongoing management, not one-time SEO
advice: $99/month per location, with a commercial stretch target of 1,000
paying US locations within 90 days of launch, and the goal of beating Paige on
intelligence, customer experience and actual management.

The owner should not need SEO expertise, write prompts, or routinely log into
another dashboard. Greplio is a personal AI Manager that understands the
business and continuously works to improve its Google presence.

## 2. Core architecture principles

KISS. Continue with the existing Greplio application and reuse existing
infrastructure wherever it works correctly. Do not create a second audit
engine, unnecessary autonomous agents, duplicate evidence systems, or
unrelated architectural frameworks. Preserve existing environment
configuration, credentials, tenant isolation, billing, provider adapters and
operational safeguards.

Every intelligent feature must have corresponding intelligence in the Admin AI
Brain. The Admin AI Brain understands HOW to perform each feature effectively
through continuous research, approved knowledge, transparent prompts and
evaluation. The Business AI Manager understands the individual business and
determines WHAT work matters. Use shared infrastructure for intelligence
modules.

Use AI for business understanding, contextual interpretation, research,
discovery, opportunity identification, prioritization, planning, and content
and action preparation. Use deterministic application logic for calculations,
evidence validation, authorization, enforceable policy constraints, capability
availability, state transitions, execution and verification. Every feature has
its own intelligence, but every feature does not need its own autonomous agent
or infrastructure.

## 3. Research and continuous improvement

Before changing a feature, investigate the existing implementation and actual
generated outputs. Research relevant current official documentation, provider
capabilities, policies and credible best practices. Distinguish verified
facts, official requirements, practitioner observations, hypotheses and
competitor marketing claims.

Maintain versioned knowledge and complete application-owned prompt
transparency in the Admin AI Brain. Do not automatically activate new
production intelligence without appropriate evaluation and approval. Longer
prompts are not automatically better prompts. Investigate the actual cause of
quality problems before changing prompts or models. Keep production prompts
focused and inject only relevant knowledge, evidence and business context.
Avoid hardcoded industry-specific behavior when contextual intelligence can
solve the problem more effectively.

## 4. Customer experience principles

Every important finding should answer:

- What did Greplio discover?
- Why does it matter to this particular business?
- What can Greplio improve?
- What will Greplio manage on an ongoing basis?
- What does Greplio genuinely need from the owner?
- How will completed work and progress be measured?

These are intelligence requirements, not mandatory repetitive report
headings. Research available evidence before asking the owner questions. Do
not create unnecessary owner tasks. Do not manufacture improvements merely to
demonstrate subscription activity. The free Growth Audit and paid AI Manager
share the same underlying intelligence.

## 5. Evidence integrity and safety

Never invent facts about businesses, customer experiences, services, products,
hours, prices, rankings, competitors or results. Distinguish confirmed facts,
public observations, historical observations, reasonable inferences, unknown
information, confirmed absence, contradictory evidence and unsupported
hypotheses. Preserve exact business identity and evidence provenance.

Never allow AI to claim functionality that the actual capability registry does
not support. Do not guarantee ranking improvements, customer acquisition or
revenue. Preserve neutral review solicitation and current applicable Google
policies. Protect credentials and customer information. Do not perform
unauthorized writes to external services. Distinguish proposed, prepared,
approved, executed and verified work.

## 6. Implementation roadmap

## HTML-first development rules (Package 01C onward)

These requirements are permanent and apply to every subsequent implementation
package.

1. HTML is the primary Growth Audit customer experience.
2. Develop and perfect the HTML report section by section.
3. Defer detailed PDF redesign until the complete HTML report is accepted. The
   final PDF must reproduce the accepted HTML content, hierarchy and visual
   identity.
4. Preserve existing PDF functionality and analytical consistency during
   development.
5. Generate a complete actual HTML report after every implementation or
   remediation run affecting the report.
6. Every section must be state of the art in intelligence, evidence,
   presentation, actionability and commercial usefulness.
7. Research relevant best practices and leading competitor implementations
   before improving each section.
8. Paid AI and provider calls required for development, research, testing,
   experimentation and evaluation are explicitly authorized.
9. Do not impose arbitrary development spending limits or stop useful
   investigations because of API costs. No separate approval is required for
   in-scope paid calls.
10. Use actual AI generation and real provider calls whenever necessary to
    establish quality.
11. Report all costs transparently, including unsuccessful experiments.
12. Separate experimental development costs from estimated normal production
    costs.
13. Preserve production customer budget controls. Development spending
    authorization does not authorize unrelated expenditure.
14. Commit, push, deploy to DEV and provide verified accessible HTTPS report
    and evidence links after every completed functional implementation or
    remediation package.
15. Do not proceed to the next package without independent technical,
    intelligence and HTML acceptance.

Ten independently accepted packages:

01. Business Understanding Intelligence — reusable, evidence-grounded
    understanding of individual businesses, actual activities, customer needs,
    customer journeys, strengths, uncertainties and relevant business context.
02. Complete Profile Intelligence — comprehensive Google Business Profile
    field analysis, categories, services, attributes, opportunity discovery and
    trustworthy health assessment.
03. Local Search Intelligence — keyword research, customer search intent,
    validated geographic rankings, heatmaps and meaningful competitor
    intelligence.
04. Reputation and Review Intelligence — customer feedback understanding,
    professional human-quality review replies and genuine review growth.
05. Content and Photography Intelligence — personalized content strategy,
    authentic photography, relevant offers and events, and industry-specific
    policy intelligence.
06. Business Growth and Executive Intelligence — combine specialist
    intelligence into meaningful business priorities, executive summaries,
    prepared improvements and personalized first-month management plans.
07. Actual AI Manager Execution — minimal owner confirmations, approvals,
    supported Google profile updates, secure execution and verified read-back.
    May proceed as a separately authorized parallel workstream once its
    foundational contracts are established.
08. Recurring Management Intelligence — continuous monitoring, ongoing
    responsibilities, adaptive planning, meaningful measurements and monthly
    reporting.
09. Premium Growth Audit Customer Experience — audit entry, complete web and
    PDF report redesign, information architecture, calculator, personalized
    commercial offer and customer conversion experience.
10. AI Search Visibility Intelligence — research, validate and implement
    genuine AI search visibility measurement as a separate competitive
    enhancement. Must not delay the core Google-first product.

## 7. Implementation and acceptance process

Every implementation package requires:

1. Existing implementation investigation.
2. Relevant research.
3. Root-cause analysis.
4. Simple implementation design.
5. Actual implementation.
6. Automated regression testing.
7. Actual AI output evaluation.
8. Before-and-after comparison.
9. Independent review and acceptance.

Passing automated tests alone does not establish intelligence quality.
Evaluate three separate dimensions: technical correctness, actual AI
intelligence quality, and commercial usefulness to the business owner. Use
actual representative business outputs and held-out evaluation scenarios. Do
not optimize exclusively for La Umbreluțe. Include representative US
businesses such as dental clinics, HVAC companies, plumbing companies,
restaurants, hotels, automotive repair businesses and beauty salons. Include
strong profiles, sparse profiles, contradictory evidence and unfamiliar
business categories. Do not allow the same generator to be the sole judge of
its own work. Do not self-award perfect quality scores. Proposed quality
target: at least 90/100 with package-specific evaluation criteria.

Critical acceptance requirements: zero critical unsupported factual claims,
zero business identity contamination, zero invented business offerings, zero
false capability claims, zero unauthorized external writes, and zero critical
privacy or policy failures. Critical failures block acceptance regardless of
the overall quality score.

## 8. Evidence delivery

Every completed implementation package must provide:

- Application revision and branch.
- Existing implementation assessment.
- Root causes of identified weaknesses.
- Changed files and architectural decisions.
- Relevant research sources and conclusions.
- Effective sanitized AI prompts.
- Actual generated AI outputs.
- Supporting evidence and provider records.
- Automated test results.
- Independent quality evaluation results.
- Before-and-after examples.
- Actual costs and token usage.
- Known weaknesses and limitations.
- Relevant screenshots, HTML and native PDFs.
- Updated documentation and `REVIEW-INDEX.md`.
- Git commits and pushed branch.
- PR details where applicable.
- Verified evidence archive through the existing evidence delivery process.

Preserve immutable analytical revisions and HTML/PDF analytical parity. Reuse
retained evidence where appropriate. Do not increase budget caps or perform
unauthorized paid provider operations. Do not declare unverified external
execution successful. Do not overwrite existing accepted evidence.

## 9. Development workflow

Complete only the currently requested implementation package. Stop after
delivery. Wait for independent acceptance before proceeding to the next
package. When defects are identified, implement targeted remediation rather
than unrelated refactoring. Maintain a permanent roadmap tracker distinguishing
Pending, Investigating, Implementing, Awaiting independent acceptance,
Remediation required, Accepted and Blocked.

Implementation completion does not automatically mean independent acceptance.
Preserve previously accepted work and existing feature statuses. The roadmap
concerns the Growth Audit vNext improvements, not a reset of the entire
Greplio project.

## Service-specific Growth Manager strategy (Package 02A)

Greplio's future service-specific Growth Manager reuses one reusable,
evidence-grounded service inventory rather than a separate service table per
feature. The inventory is produced deterministically by the shared profile
audit, persisted on both public prospect reports and connected profile audits,
and passed to the same Admin AI Brain prompts. It always separates:

- `confirmed_offerings`: provider-observed or customer-confirmed services.
- `candidate_offerings`: website, keyword or competitor hypotheses that must
  never be rendered as confirmed facts.
- `existing_preserved`: provider-observed services that were neither improved
  nor removed.

A normalized `profile_field_matrix` accompanies the inventory and records, for
each applicable field, public-read, connected-read, write-support,
applicability and deterministic coverage state. Downstream keyword grouping,
service-specific competitors, geographic visibility, prioritization and
content modules consume these two structures instead of reconstructing their
own field or offering definitions. This contract does not authorize a second
evidence store or a new autonomous agent framework; the existing shared audit
infrastructure remains the single source of truth.

## Shared fallback and prepared-action integrity rules (Package 02D)

Prepared work must never manufacture activity for a profile that is already
accounted for:

- A proposed profile value that is semantically identical to the current
  observed value must not become a change, an approval request or a
  completed-work claim.
- A complete existing service inventory must never be replaced by a shorter
  display subset in the customer-facing report.
- Personalized content, photography shot lists and optimization proposals are
  prepared only when enough applicable business evidence exists; otherwise
  they are deferred and the report says no change is ready.
- Storefront language such as "drop in" is used only for business types where
  visiting the premises is a normal part of the customer journey. Service-area
  businesses receive contact or booking language instead.
- Deterministic fallback preserves verified findings and honest limitations;
  it never invents facts, promises rankings or requests unnecessary owner
  input.

Scoring methodology v8 treats public photo count as a quantity-based coverage
heuristic, not verified visual quality or subject coverage. Visual quality
assessment is deferred to Package 05 and must never be inferred from a count.

## Package 03C.4 stabilization record

Package 03C.4 is a focused stabilization iteration. It corrected the
release-blocking audited-business zero measurements by invalidating stale
presentation snapshots, added deterministic classifier reconciliation so
confirmed competitor labels cannot contradict their explanations, removed the
default owner classification workload, corrected terminology between
direct/offering-specific/broader alternatives, removed remote scripts from
standalone HTML, and introduced a minimal corrected evaluation layer where
empty reference checks are `UNTESTED`. It also recorded the remaining
competitor and evaluation improvements in `BACKLOG.md` and prepared
`GROWTH-OPPORTUNITY-ENGINE-PLAN.md`.

The strategic next package is 04C — Growth Opportunity Engine, fed by the
minimum 04A/04B keyword-demand and service-mapping integration required.

## Package 00 record

Package 00 established this contract, the ten-package tracker and the
preserved baseline. It made no application functionality, production AI
prompt, provider configuration, paid audit or deployment change. Packages 01
through 10 were set to Pending. Package 01 has not started.

### Preserved baseline

- Repository: `git@github.com:silviu6601/greplio.git` (origin),
  `git@github.com:saasykit/saasykit-tenancy.git` (upstream).
- Branch: `refactor/ai-gbp-manager`; starting revision
  `33a9cbf74154f87bf56cec681ec181044a4214c9`.
- Application: Laravel 13 / Filament 5 / Livewire 4 / Tailwind 4 on the
  SaaSykit Tenancy fork, tenant scoping and permissions preserved.
- Analytical baseline to preserve: shared `ProfileAnalysisEngine`, the
  Admin AI Brain feature registry and lifecycle, deterministic audit rule
  catalogue/evaluator, Growth Audit web/PDF parity, Business AI Manager
  plan/action lifecycle, review reply drafts only, and the existing
  bundle.social / DataForSEO provider adapters.
- Existing accepted features and evidence remain accepted; see
  `REVIEW-INDEX.md`. The six-delivery text in `FEATURE-ROADMAP.md` is retained
  as the accepted baseline and is not reopened by this contract.

## Permanent delivery rule

Every completion report must:

1. Place all report and evidence links together at the very end of the report.
2. Print full literal HTTPS URLs, never hidden Markdown hyperlinks such as
   "open report" or "download ZIP".
3. Verify every URL before delivery.
4. Include downloadable, self-contained HTML artifacts as a fallback for
   independent review.
5. Include signed-link expiration information where applicable.
6. Do not place additional commentary after the links section.
