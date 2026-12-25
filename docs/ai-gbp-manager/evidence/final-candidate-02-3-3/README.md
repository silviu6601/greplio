# FINAL-CANDIDATE-02.3.3: requirement-to-evidence checklist

Date: 2026-12-25. Assessment standard 1.7 (weights unchanged). No prospect data, provider responses
or access links are recorded here; the reports and evidence are in protected storage.

| ID | Requirement | Code | Proof | State |
|----|-------------|------|-------|-------|
| 233-H | Hours states: open, closed, 24 h, overnight, split, unknown, not returned, holiday week | `HoursSchedule` | `CommercialAccuracyTest` | Tested |
| 233-D | Publish-ready descriptions; selections control the compiled description | prompt, `publishable()`, report builder | browser checks, agent review | Minor open: website-based draft lists unconfirmed services (labelled) |
| 233-C | Contact states; no choice between identical numbers | report builder, presentation | agent review | Reviewed |
| 233-K | Demand, intent and map positions kept separate; unconfirmed and price searches not ranked as gaps | `SearchDemand`, `GrowthPriorities` | `CommercialAccuracyTest`, demand verification page | Tested |
| 233-L | Listings sharing a website, or an address and name, are not competitors | `RelatedListings` | `CommercialAccuracyTest` | Tested |
| 233-O | No outreach drafts while operating status is unconfirmed | builder, presentation | browser check | Checked |
| 233-Q | Six reports at 1440/768/390/320 with controls | `scripts/qa-design-final-candidate-02-3-3.mjs` | 1,133 checks, 0 failed | Passed |
| 233-T | Full test suite | | see handoff | |

## Reviews

Two agent reviewers (factual/commercial, visual/technical) found no blockers on the final revision and
passed most reports "with fixes". Open minor items: the description draft point above; the added-service
field accepts "buy one get one free"; two handyman searches are marked not relevant although offered as
suggestions; a hotel wording mismatch sits under the business name row; some technical-report wording.
No human has reviewed or accepted this revision.

## DEV testing

The report pages were checked over HTTPS on dev.greplio.com with real public business data. No signed-in
customer journey applies. No production deployment, billing change, Google write, message or review request.

## External limits

Listing photos were not analyzed (map provider terms). Connected-profile checks need the owner's Google
connection. Purchase of the planned plan and automated publishing are not claimed to work.
