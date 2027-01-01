# GROWTH-05.2.1 investigation and root causes

Tested revision: b8cdaede. Branch: feature/customer-dashboard. DEV is served by
nginx from /root/project/greplio/public through php-fpm, so the PHP application
is the working tree at the tested revision.

## 1. Real current state

- Git HEAD at start: a965691e; implementation commits b8cdaede (classification
  and QA selector) and f0c02bc3 (admin QA).
- Horizon and the queue worker are active; the scheduler runs every minute via
  systemd `greplio-scheduler.timer`.
- Compiled assets were last built 2026-12-30; this package changes no frontend
  asset, so the existing build is current for the tested revision.

## 2. Misleading Growth Opportunities (Phase 2)

The previous GROWTH-05.2 evidence claimed "urgent dental appointment", "root
canal specialist" and "endodontic treatment" were searches for work the business
already shows. The persisted state disagreed:

- `measurement_needed` rows 1519 (`root canal specialist`), 1520 (`endodontic
  treatment`) and 1528 (`urgent dental appointment`) were still active.
- The retained observation held `discovered` rows with `confirmed=true` and
  `source=evidence`, produced by an older classification.

Root causes:

1. `SearchDiscovery::classified()` never re-derived `confirmed` from the source,
   so historical non-first-party rows stayed confirmed forever.
2. `OpportunityCandidates::discovered()` treated every confirmed discovered row
   as "work you already show" without checking that the wording names a distinct
   service.

Correction:

- `confirmed` is now true only for `primary_category`, `listed_service` and
  `owner_confirmed` sources.
- `discovered()` runs `SearchInterpretation` and only keeps confirmed rows that
  read as a distinct SERVICE.
- `intelligence:reconcile` reclassifies retained discovery before recomputing
  opportunities.

After running `intelligence:reconcile 106` twice, the three misleading
measurement-needed rows were superseded, the two endodontic wordings share one
owner decision, and both runs reported the same eight opportunities and
freshness (idempotent).

`pendingDecisions` for location 106 is now 6 (Teeth Whitening, Tratament
Pericoronarita, Tratament Retragerea Gingiilor, Tratamente Dentare Laser,
Tratamentul Endodontic, Emergency Dental Care). This differs from the historical
baseline of 5 because Emergency Dental Care was previously mislabeled as
confirmed "work you already show"; under the corrected rules it is correctly
surfaced as an unconfirmed service question. All other expected values hold:
primary category canonical id `categories/gcid:dental_clinic` (localized
`Clinică de stomatologie`), ranking latest 2027-01-01T10:24:42Z, oldest
2026-12-31T20:20:39Z.

## 3. Notification consistency (Phase 3)

`OwnerAttention` reads `ServiceInventoryService::pendingDecisions()` for service
counts and counts category-source opportunities separately, so Home and Services
share one concept-deduplicated number. The earlier nine-vs-seven short-question
mismatch was fixed in GROWTH-05.2 by using the single `ProfileQuestionService`
source on both screens.

## 4. Description editor (Phase 4)

The previous browser check looked for an "Edit description" control. The real
control is labeled "Tell me what to change" when no proposal exists. The QA
script now locates `button[wire:click="edit('description')"]` and exercises the
full open → enter → DeepSeek Flash draft → edit → cancel → reopen flow. The
generated draft was a real DeepSeek Flash execution (AiExecution id 3144,
`profile_description_draft`, provider deepseek, model deepseek-flash, estimated
cost USD 0.000058, 116 characters Romanian output). Cancel left no saved draft.

## 5. Previous acceptance evidence integrity (Phase 5)

All 80 rows of the previous GROWTH-05.2 matrix were inspected against their test
assertions. The eight examples named in the prompt are confirmed incorrect
mappings (for example 3.1.4 mapped to a practitioner-title test, 8.1.3 mapped to
a page-load HTTP 200). The generator still hardcoded `GROWTH-05.1.3` as the
package name; it now derives the package from the evidence directory. The
validator remains the single acceptance framework.

## 6. Administrator verification (Phase 6)

`team@greplio.com` is an existing administrator and the `ADMIN_PASS` value in
.env matches its password hash. The authenticated admin QA exercise loaded
AI Tasks, AI History and Provider Operations with zero console/page errors.
