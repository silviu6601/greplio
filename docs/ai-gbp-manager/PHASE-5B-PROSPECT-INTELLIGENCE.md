# Phase 5B — Public Prospect Intelligence

Date: 2026-12-03. Status: engineering complete; live public activation is
gated pending provider-rights confirmation and a separately authorized paid
validation run.

Owner-directed correction: a dated owner review recorded through Admin ->
Prospect Intelligence may establish the applicable environment-specific use
scope. A provider support email is not the only path. The owner attestation
must identify sources, covered uses, exclusions, retention/attribution limits
and unresolved questions, and must not override provider terms.

## Product boundary

Greplio provides one no-login entry point at `/free-business-analysis` and one
administrator Prospect Desk at `/admin/prospect-desk`.

The visitor can enter a business name and city or paste a direct supported
Google Maps listing URL, select the exact public listing, read the report
without an account or contact details, open an opaque share link, download the
PDF and optionally provide contact details after useful findings are shown.

Selecting a listing establishes only which public identity was selected. It
never proves ownership or grants management access.

## Shared analysis architecture

```text
Public search
    -> exact listing selection
    -> bounded DataForSEO reads
    -> normalized public observation
    -> shared ProfileAnalysisEngine comparison
    -> deterministic competitor, numeric and opportunity checks
    -> compact Prospect Intelligence prioritisation (optional AI)
    -> one versioned report snapshot
         -> web report
         -> PDF
         -> future video adapter
         -> admin outreach draft
```

There is no second SEO analysis engine. Prospect mode uses the tenant-free
`ProfileAnalysisEngine` boundary introduced in Phase 5. Connected profile
optimization remains a separate persistence and authorization adapter.

AI failure does not erase a usable deterministic report. The report records
`analysis_status=deterministic_fallback`, while the failed paid call remains in
the provider ledger and Central Admin AI Brain. Successful prioritisation
records `analysis_status=completed_with_ai`.

## Provider operations and cost basis

| Operation | Endpoint | Use |
| --- | --- | --- |
| Location resolution | `GET /v3/serp/google/locations` | Resolve a city to a provider location code |
| Candidate search | `POST /v3/business_data/business_listings/search/live` | Bounded business-name discovery |
| Exact public detail | `POST /v3/business_data/google/my_business_info/live` | Exact place-ID or CID detail after selection |
| Sampled Maps visibility | `POST /v3/serp/google/maps/live/advanced` | Up to three searches at bounded depth |

Official references:

- <https://docs.dataforseo.com/v3/business_data/business_listings/search/live/>
- <https://docs.dataforseo.com/v3/business_data/google/my_business_info/live/>
- <https://docs.dataforseo.com/v3/serp/google/maps/live/advanced/>
- <https://support.google.com/business/answer/7091>
- <https://developers.google.com/my-business/content/policies>
- <https://developers.google.com/my-business/content/location-data>
- <https://dataforseo.com/terms-of-service>

Published Live base prices used for conservative reservations are:

- candidate search: `$0.012/task + $0.00036/item`;
- public detail: `$0.0054/profile`;
- Maps SERP: `$0.002/search`.

Provider-reported task costs are stored when available. Unknown outcomes are
charged at the reserved amount rather than treated as free. A representative
four-profile/three-search analysis is `$0.0276` before discovery and AI, but
this is not claimed as measured production unit cost.

Paid POST requests are not automatically retried after ambiguous outcomes.
Bounded depth and query count, request throttles, durable daily counters,
atomic reservations, report freshness reuse and per-listing reuse reduce abuse
and duplicate spend.

## Identity and comparison rules

GBP resource IDs, Maps place IDs and CIDs remain separate. Candidate cards show
name, address, category, rating and review count. The selected place ID or CID
anchors detail retrieval.

Competitors are selected from sampled Maps results using category, city and
repeated intent overlap first. Review count is a comparison metric, not the
selection rule. At most three comparators are stored.

Every sampled search records query, origin, language, observation time, depth
and exact observed position or `not_observed_within_sampled_depth`. The report
states that this is a sample, not a universal ranking.

Review, rating and position comparisons are calculated deterministically in
PHP. The model cannot invent competitor rows, ranks or numeric values. Unsafe
claims such as guaranteed rank, lost revenue or invented number-one rankings
are rejected.

Public absence is labeled observed, unavailable or unknown. It is not treated
as proof that a private Google management field is missing.

## Security and public delivery

- URLs accept only direct `google.com` Maps hosts and paths.
- Credentials, ports, arbitrary hosts, lookalike domains and redirect-following
  short links are rejected. Greplio never fetches pasted URLs.
- Shared report links use 64-character opaque tokens; only SHA-256 hashes are
  stored.
- Report responses send `X-Robots-Tag: noindex, nofollow, noarchive` and
  `Cache-Control: private, no-store`.
- Links expire, can be revoked, and stop resolving after retention expiry.
- Reports contain no tenant, customer, invoice, contact or authorized-profile
  data.
- Provider and AI credentials remain server-side.
- Prospect records remain separate from subscribed tenant locations.
- Anonymous searches and inline report state are bound to a high-entropy
  session hash. Tampering with a report ID cannot expose another anonymous
  session's inline report.
- An issued share token remains stable until explicit revocation. Only its
  SHA-256 hash and an encrypted copy are stored.
- DEV may require a temporary access code before search without requiring a
  Greplio account. Share-token holders do not need that code.

## Provider execution and budget checkpoints

Every paid discovery, exact-detail and Maps call has a durable database
checkpoint keyed by search, report and operation. A succeeded call is replayed
from its normalized result. A running, failed or ambiguous call is not
automatically repeated. This prevents duplicate paid requests during retries,
worker restarts and crashes.

Budgets have both daily and lifetime limits. Reservations and settlements are
durable and count DataForSEO and prospect AI costs against the same testing
ceiling. Provider failures are recorded as `provider_failure`, separate from a
successful search that did not show the business within sampled depth.

## Retention

Public provider content exists only in the selected report snapshot. Default
report life is 14 days and provider-content retention is at most 30 days.
Expiry deletes outreach derivatives, non-suppressed contact records and share
access, then redacts provider-derived fields. Minimal operational cost and
event records remain without provider payloads.

Connected profile retention redacts provider snapshots, provider/public
business facts, historical audits, assessments, plan evidence, action values,
approval-request details and AI execution summaries. Applied/verified outcomes
remain minimal audit history without provider values.

## Prospect Intelligence AI Brain module

`prospect_intelligence` is registered in the existing Central Admin AI Brain
with active versioned knowledge and prompts for shared research, knowledge
synthesis, opportunity prioritisation, report synthesis, outreach drafting,
opportunity evaluation and outreach evaluation.

The feature has a deterministic evaluation specification and participates in
the existing research, proposal, evaluation, approval, activation, controlled
experiment and rollback lifecycle. Shared research fixtures contain no prospect
identity or personal data. Outreach always remains a stored `draft`; no send
path exists.

## Launch gate — unresolved rights

Written provider/data-use confirmation is still required for:

- no-login free public reports;
- derived competitor comparisons;
- shareable report links;
- downloadable PDFs;
- future personalized video;
- prospect-acquisition use;
- storage/cache duration and attribution.

DataForSEO public material distinguishes derived analytics from raw dataset
redistribution, but does not settle every public/external use or upstream
Google data requirement. The application therefore defaults to:

```text
PROSPECT_PUBLIC_ENABLED=false
PROSPECT_PROVIDER_RIGHTS_CONFIRMED=false
PROSPECT_DAILY_COST_LIMIT_USD=0.00
PROSPECT_AI_ENABLED=false
```

No live DataForSEO scan, paid AI comparison, outreach or public Google profile
modification was performed while preparing this implementation.

## Owner administration

Admin -> Prospect Intelligence provides:

- public-analysis enable/disable;
- environment-scoped rights confirmation;
- AI enable/disable;
- daily and lifetime testing budgets;
- pause-new-scans control;
- report and provider retention periods;
- DEV access-code/public access mode;
- DataForSEO, AI, reserved, daily and total spend;
- dated rights-review history and administrative audit records.

Configuration uses the existing `ConfigService`; no secrets are committed.
Public access and rights cannot be enabled through the settings page until its
rights-review confirmation is recorded.

## Verification

- Focused tests cover validation, fingerprints, exact evidence, URL safety,
  rights/budget gates, provider normalization, report/PDF reuse, expiry,
  revocation, retention, outreach drafting and the AI Brain lifecycle.
- Browser QA uses a local DataForSEO protocol mock, not the live provider, at
  320, 390, 768 and 1440 px.
- The workflow exercises search, exact selection, inline report, actual PDF
  download, Admin Prospect Desk and the AI Brain module.
- Console errors, page errors and horizontal overflow are recorded in
  `docs/ai-gbp-manager/evidence/phase5b-browser-audit.json`.

## Known limitations

- No live provider-rights sign-off or authorized paid validation run exists.
- Commercial conversion measurement is instrumented, not proven.
- Sampled Maps results do not establish a universal rank.
- Public data cannot verify ownership or private management fields.
- Video generation is intentionally not implemented.
- Full geo-grid rank tracking and full competitor intelligence remain later
  phases.
