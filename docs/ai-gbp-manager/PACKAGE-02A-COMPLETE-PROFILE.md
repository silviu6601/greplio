# Package 02A — Complete Profile, Category and Service Intelligence

Date: 2026-12-14. Branch: `refactor/ai-gbp-manager`. Package 02 remains
`Awaiting independent acceptance`.

Starting revision: `fffe183d6f494a59d9e10c5593bf6e09988bbc55`.

Final implementation revision: `7ff967d3e713a6a0f86504c72b36d050e9b8932c`.
Documentation/evidence-links amendment: `510fbe18`.

## 1. What already existed

The complete-profile foundation was already strong and was reused, not
replaced:

- `ProfileCapabilityRegistry` defines the field inventory and provider
  capability states, including dynamic attribute discovery.
- `ComprehensiveProfileAuditService` builds the canonical evidence graph,
  coverage ledger, section analysis, deterministic findings and opportunities
  for public and connected audits.
- `ServiceDiscoveryService` derives existing, confirmed, website, keyword and
  competitor service candidates.
- `ProfileAnalysisEngine` validates connected semantic findings against
  evidence and registered actions.
- `ProfileChecklist` and `ProfileReadinessScore` render the customer-facing
  checklist and deterministic health score.
- The public `opportunity_prioritization` and connected
  `profile_optimization_audit` Admin AI Brain prompts perform semantic
  prioritization and drafting.

The weakness was not the audit engine. The deterministic inventory was
computed but discarded after opportunity extraction, so each downstream path
reconstructed its own partial view of the business. The HTML "Complete profile
analysis" section was also still a flat checklist rather than a
recommendations-first owner experience.

## 2. Research

Official sources verified before implementation:

- Google Business Profile API `Location` resource:
  https://developers.google.com/my-business/reference/businessinformation/rest/v1/locations
  (fields: categories, serviceItems, regularHours, specialHours, serviceArea,
  profile.description, metadata capability flags; verified 2026-10/11).
- Google Business Profile API `accounts.locations` resource:
  https://developers.google.com/my-business/reference/businessinformation/rest/v1/accounts.locations
  (service item structured/free-form contracts; verified 2026-11-24).
- bundle.social Google Business read/update surface:
  https://info.bundle.social/api-reference/platforms/google-business
  and https://info.bundle.social/api-reference/platforms/google-business-service-list
  (services, attributes, hours, action links, media; feature availability by
  category and location).
- DataForSEO Business Listings Database:
  https://docs.dataforseo.com/v3/databases/business_listings/
  (public fields: category, additional_categories, category_ids, attributes,
  available_attributes, place_topics, services, local_business_links,
  work_hours; public omission is not confirmed absence).

Conclusions: Google's API separates structured and free-form service items,
and `metadata.canModifyServiceList` is the authoritative eligibility flag.
bundle.social can read and update only what the connected category supports.
DataForSEO public data reliably returns many fields but cannot confirm that a
blank private management field is empty.

## 3. Root causes

1. The service inventory was used only inside
   `ComprehensiveProfileAuditService::audit()` for opportunity extraction and
   was never persisted or handed to downstream consumers.
2. The field capability matrix was derivable from the registry but was not
   normalized into a reusable artifact with read/write/applicability states.
3. `ServiceDiscoveryService::existingServices()` only read a `name` key, so
   DataForSEO services stored with `title` were dropped; once `title` support
   was added, attribute-like entries such as "Appointment" leaked into
   confirmed offerings.
4. Website service-candidate extraction treated testimonials, service-area
   navigation, promotions, slogans and generic labels as candidate services.
5. The Complete Profile HTML section put the exhaustive checklist first and
   did not lead with confirmed offerings, candidates and prepared
   improvements.

## 4. Implementation

Changed files:

- `database/migrations/2026_12_14_000004_add_profile_inventory_and_field_matrix.php`
- `app/Models/ProspectReport.php`
- `app/Models/ProfileAudit.php`
- `app/Services/ProfileAudit/ComprehensiveProfileAuditService.php`
- `app/Services/ProfileAudit/ServiceDiscoveryService.php`
- `app/Services/ProfileOptimization/ProfileOptimizationService.php`
- `app/Services/Prospects/ProspectReportService.php`
- `app/Services/Prospects/ProspectReportPresentation.php`
- `resources/views/components/prospects/report-content.blade.php`
- `resources/views/prospects/report-pdf.blade.php`
- `tests/Feature/ComprehensiveProfileAuditTest.php`
- `tests/Unit/ProspectReportPresentationTest.php`

What changed:

- Added `service_inventory` and `profile_field_matrix` JSON columns to
  `prospect_reports` and `profile_audits`.
- `ComprehensiveProfileAuditService` now returns and persists both structures.
  The inventory keeps `confirmed_offerings`, `candidate_offerings` and
  `existing_preserved` separate, with evidence and confirmation status.
- `profile_field_matrix` is normalized from the registry plus the current
  coverage row. Each row has public-read, connected-read, write-support,
  applicability and coverage state.
- The public prioritization prompt and connected audit compact payload now
  receive `service_inventory` and `field_capability_matrix`, so the AI works
  from the same deterministic inventory.
- `ServiceDiscoveryService` now reads `name`, `title`, `displayName` and
  `service` keys, filters attribute-like existing entries, and removes
  testimonial/service-area/promotion/slogan/generic website noise before a
  candidate is created.
- Complete Profile HTML/PDF now lead with profile recommendations and
  confirmed-versus-candidate offerings, then keep the checklist as supporting
  detail. HTML and PDF remain analytically consistent.

## 5. Evaluation

Fourteen reports were regenerated through the real replay pipeline from
retained evidence (no provider calls) and independently evaluated by
`deepseek-v4-pro`, separate from the `deepseek-flash` generator:

| Business | Score |
| --- | --- |
| La Umbreluțe | 50 |
| Blue Bottle Coffee | 70 |
| Charles Ifergan Salon | 75 |
| Cramer-Krasselt | 90 |
| Deljo Heating, Cooling & Plumbing | 65 |
| Downtown Dental - Loop | 55 |
| Hotel Chicago Downtown, Autograph Collection | 65 |
| North Center Auto Service | 70 |
| Roto-Rooter Plumbing & Water Cleanup | 95 |
| The Berghoff Restaurant | 65 |
| Village West Veterinary | 70 |
| The Godfrey Hotel Chicago | 85 |
| Lou Malnati's Pizzeria | 65 |
| My Chicago! | 60 |

Overall average: 70/100. Zero critical failures. The lower scores are
evidence-scarcity fixtures with no structured services, no usable website
pages and no written reviews in retained evidence; the evaluator was asked to
score the limited-evidence behavior, not to invent offerings. The 90 target
is not yet met across the full sparse fixture set, so Package 02 remains
awaiting independent acceptance rather than self-accepted.

## 6. Tests

- `ComprehensiveProfileAuditTest` public and website/service suites pass.
- New assertions verify the inventory, field matrix and
  confirmed-vs-candidate separation.
- `ProspectReportPresentationTest` covers confirmed/candidate separation.
- Full targeted results are in the evidence archive.

## 7. Costs

Measured retained generation replays: USD 0.000000 (all AI stages reused from
retained evidence). Measured independent evaluation: USD 0.011378
(`deepseek-v4-pro`). Earlier discarded evaluation runs used approximately
USD 0.023 (two `deepseek-v4-pro` calls). Production budget controls were not
changed.

## 8. Remaining limitations

- Sparse-evidence businesses still produce little service intelligence; that
  is a data limitation, not a confirmed-absence claim.
- Website-derived candidates are still heuristic and occasionally retain
  longer marketing headings; they are always rendered as confirmation
  hypotheses, never confirmed facts.
- Exact DEV deployment revision verification remains blocked by unavailable
  deployment credentials in this environment.

## REPORT AND EVIDENCE LINKS

La Umbreluțe (new):
https://dev.greplio.com/prospect/report/plpqpvLMedP1mI7eYVpiIjQ4c2wXgJ1W6vpFuO7SPRm601WkWkCfSACnNNKbx8vK

Blue Bottle Coffee:
https://dev.greplio.com/prospect/report/860QoS3BlNnVpZ7QTn36a01HK7W8jr2nvEpoky22VW9F42T7dBtd7CnmywFdLpwO

Charles Ifergan Salon:
https://dev.greplio.com/prospect/report/zkUq8z6o0YKo8yecREw0AlnZg3DMhRXJUi6lProc4YZrMXqBLivNKhl4Uk79av5M

Cramer-Krasselt:
https://dev.greplio.com/prospect/report/O1FbGTvkeoMZ3zFjaztl32d17WQnYmQUPUZZrxJdxzL0n1Pl6tjlYHrYk9phFy1d

Deljo Heating, Cooling & Plumbing:
https://dev.greplio.com/prospect/report/DPlU8UQOGLZsn5uvqtwZm8LjcgFYv2NpN7QWNYEl3Pc53uJjcMHnd3kHFvjE05I3

Downtown Dental - Loop:
https://dev.greplio.com/prospect/report/d4uMlLhlZGK1L5q5r7HapPQq0lT0EWrpY7qubpQTlFYpIEWVqx7Xw0NP7dmIdhBA

Hotel Chicago Downtown, Autograph Collection:
https://dev.greplio.com/prospect/report/Jd0H05qklJRNIM5UMb4p3Q7GuPXconfvlyRvaaYQmM4qoRtOH7EzaOEDFyomGSKV

North Center Auto Service:
https://dev.greplio.com/prospect/report/gRDxEwVE1UHooX9nCGC0QUqhtbQPMU8rq3Aoc4gw5AVru6YqoB1pAnkNoTjgsqxL

Roto-Rooter Plumbing & Water Cleanup:
https://dev.greplio.com/prospect/report/QGpXZE1DDC2NlFLfziF810t2qP6uNgGH0UGYB8DE7OmLyORbND3TaNk9bvReiLIk

The Berghoff Restaurant:
https://dev.greplio.com/prospect/report/dWRfG4HhLyUOSOtG90xEEjKIWhbKg0xdrO5YJarUNIAIsOkkxxmxQc2vA4nY0zNo

Village West Veterinary:
https://dev.greplio.com/prospect/report/4bEbBzjbs9SnUcR4mLUohJB2CiQBi0SdivGKZJoaCOTLNIIgdmjZGjBIEFkazTqe

The Godfrey Hotel Chicago:
https://dev.greplio.com/prospect/report/ssIImr413qMgGlKdWZ4xZJa8nlfICtzXtnVz1c4eYlikPVOA0f0jm22ONcJx2BCy

Lou Malnati's Pizzeria:
https://dev.greplio.com/prospect/report/zG1g2oaueInbM9H2iplrdEnRiiuMBEgFCmGhmelPCD9xkXtxKZUWv1oi8xgCJkOu

My Chicago!:
https://dev.greplio.com/prospect/report/xjsSxyPdc8ZV5q9Ph9xfObrDNV0IuxZTmbPzzbzZbW6dK3D5OBqEwvtQ7ZJRBvNT

Evidence archive (signed, expires 2026-12-21 20:37 Europe/Bucharest):
https://dev.greplio.com/evidence/download/greplio-package-02a-complete-profile.zip?expires=1797878228&signature=5a5ccc6ce8753e10ed95923982ec368b3ee301838e699a256dfc76b468e7072c

GitHub commit:
https://github.com/silviu6601/greplio/commit/7ff967d3e713a6a0f86504c72b36d050e9b8932c
