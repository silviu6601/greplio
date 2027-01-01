# GROWTH-05.1.3 — Investigation and root-cause findings

Tested local revision: `c623ba1cf6c802f4ce69d9a1df6f60792fbad828` (start) with
GROWTH-05.1.3 corrections applied on top. The final tested revision is recorded in
the delivery commit and in the acceptance matrix.

## 1. Category localization

**Symptom.** The Categories table showed the resolver-localized Romanian label
`Clinică de stomatologie`, while the category editor inside the same screen showed
the raw connected-profile label `Dental clinic`.

**Root cause.** `ProfileOpportunityService::primaryCategoryLines()` and
`additionalCategoryLines()` already resolve localized labels through
`BusinessCategoryResolver`, but `ProfileOptimization::edit()` populated
`categoryChoices` directly from the raw snapshot's `displayName`. The canonical
`categories/gcid:dental_clinic` identity was kept, so only the display string
diverged.

**Fix.** `ProfileOptimization` now builds the editor's existing choices through the
same `BusinessCategoryResolver`, keeping the canonical id as the key and using the
localized label for display. Raw snapshot values remain only as a fallback when no
canonical identity can be resolved.

## 2. Canonical service identities

**Symptom.** Location 106 showed seven service suggestions including both
`Endodontic Treatment` and `Tratamentul Endodontic`, plus `Root Canal Specialist`
as if it were an offered service.

**Root cause.**

- `OpportunityCandidates::confirmationKey()` removed generic heads only when the
  exact word was in the language list. The Romanian definite form `tratamentul`
  was not recognized, so `tratamentul endodontic` and `endodontic treatment`
  produced two identities.
- `ServiceInventoryService` grouped candidates by raw `ServiceIdentity::canonical`
  instead of the shared confirmation concept, so persisted equivalent rows stayed
  separate on Services even after the engine was corrected.
- `SearchInterpretation` had no distinction for practitioner titles, so
  `root canal specialist` survived modifier stripping and became an
  `unconfirmed_service` question.

**Fix.**

- Added `ServiceConfirmationKey`, one shared deterministic concept key used by both
  `OpportunityCandidates` and `ServiceInventoryService`. It removes only generic
  head words (including common inflected forms) and the business's own category
  vocabulary; distinct procedures stay distinct.
- `ServiceInventoryService` groups and suppresses candidates by that concept key,
  preserves the original wordings as `alternate_names`, and marks equivalent
  persisted opportunities together when the owner confirms.
- `SearchInterpretation` now classifies practitioner-title offerings as unknown
  rather than services to confirm.

## 3. Maps measurement freshness

**Symptom.** Growth Opportunities summarized Maps measurements as December 31 while
Google Maps Rankings correctly showed January 1 for two of the three grids.

**Root cause.** `CollectionPlanner` deliberately set the displayed freshness to the
oldest measurement of a kind. The three grids have observed timestamps
`2027-01-01T10:24:42`, `2027-01-01T10:24:42`, and `2026-12-31T20:20:39`, so the
summary showed December 31 while the per-keyword table showed each grid's own date.

**Fix.** `CollectionPlanner` now records both `observed_at` (latest successful
measurement, for display) and `oldest_observed_at` (oldest still-active measurement,
which governs staleness). The Growth Opportunities summary displays the latest
successful measurement and, when different, the oldest active measurement. Failed
or pending scans still never advance either timestamp.

## 4. Owner attention

**Symptom.** The header and Home summed to 26 attention items with overlapping
profile recommendations and short questions.

**Root cause.** `OwnerAttention` counted `BusinessRecommendations` profile topics
and `ProfileQuestionService` questions independently. For location 106 the nine
short questions overlapped opening hours, booking, description, photos and
attributes topics that were already counted as recommendations.

**Fix.** `OwnerAttention` now computes the short-question areas first and excludes
any profile recommendation topic that already has a corresponding short question.
Services and categories are still counted separately, and the final count is
derived from the remaining distinct owner decisions rather than a fixed number.

## 5. Verified Google profile change workflow

The existing workflow already separates fact confirmation, proposal approval,
execution and provider read-back. No live Google write was performed.
`public_write_enabled` remains off. Existing positive and negative provider-fixture
tests cover simulated read-back, stale provider state, duplicate/idempotent
execution, explicit approval, rejection, timeout reporting and read-back mismatch.
Live publication is BLOCKED separately from the fixture-tested implementation.

## 6. Acceptance evidence system

**Symptom.** The previous matrix generator contained hardcoded PASS outcomes, and
the validator accepted a non-existent evidence filename.

**Fix.** The generator now defaults every requirement to NOT RUN and derives PASS,
FAIL or NOT RUN only from a `TEST-MAP.json` mapping plus actual PHPUnit, Playwright,
manual or Node artifacts. The validator now resolves each PASS evidence reference
inside the evidence directory, requires the artifact to exist, and for text
artifacts requires it to contain the requirement or test identifier. Negative node
tests cover invented files, empty artifacts, unrelated artifacts, mismatched
revisions and fabricated PASS rows.

## Evidence and costs

No provider or AI calls were purchased for this package. The only external action
was the authenticated DEV Playwright run, which did not publish, message, charge or
start paid provider work.
