# GROWTH-04.4 — investigation, root causes and implementation

## Baseline

Location 106, tenant 1: "Dental Clinic Demo Postify", place id
`ChIJfx_KMpz7ykARATwionDgu34`, CID `9132139443784924161`, primary category
`categories/gcid:dental_clinic`. Linked report 677. The previous cycle held one
measured ranking (`dental clinic near me`: 9 points, top3 0, top10 1, best #9)
and 19 provider-observed competitor profiles with no visibility, only two with
rating/review counts.

## Root causes found and fixed

1. **Competitor reconciliation.** `ObservationBuilder::scan()` truncated scans to
   five `direct` competitors and deleted non-direct ones, so the five ranking
   leaders were never merged into the shared competitor collection. Fixed by
   keeping every observed Maps business with a `comparable` flag, merging all of
   them in `CompetitorProfiles`, normalizing identity by place id and CID, and
   sorting comparable businesses first. Comparisons, trust and competitor-detail
   purchases now use only comparable businesses.

2. **Field merging.** `CompetitorProfiles::refresh()` could let a held provider
   source overwrite a newer Maps observation. Fixed so a newer valid observation
   wins and a missing one never erases a held value.

3. **Keyword classification.** `SearchInterpretation` did not include the
   original/localized category labels themselves in phrase matching, so branded
   business-type phrases (e.g. "white dental clinic preturi") became service
   questions. Informational and navigation wording was also forced to "credible"
   by measured volume in `SearchDiscovery::classified`. Fixed by including labels,
   detecting informational/own-brand/competitor-brand wording deterministically,
   keeping single unknown words as ambiguous research, and never forcing
   informational wording credible.

4. **Keyword-to-ranking.** `KeywordResearch::groups()` only read discovered and
   demand rows, so a measured search with neither row disappeared. Fixed by adding
   ranking, pending and unavailable searches and sorting measured ones first.

5. **Owner questions.** The same offering could be asked as several raw keyword
   questions. After the classification fixes only the two category-comparison
   questions remain for the demo clinic, and a shared service inventory now gives
   one confirm/decline/not-sure list on Services and Business Twin.

## What was deliberately not done

- No new engine, no architecture restart, no destructive reset.
- No Google writes; publishing remains off.
- No AI/model/prompt changes; all new classification is deterministic.
- The 18 fresh Romanian Maps grids were not repurchased. The provider has not
  returned results yet; the every-minute free recovery keeps retrying.
