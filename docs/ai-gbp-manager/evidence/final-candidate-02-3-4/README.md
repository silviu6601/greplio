# FINAL-CANDIDATE-02.3.4: requirement-to-evidence checklist

Date: 2026-12-25. Assessment standard 1.7, weights unchanged. No prospect data, provider responses
or access links are recorded here; the reports and evidence are in protected storage.

| ID | Requirement | Code | Proof |
|----|-------------|------|-------|
| 234-S | A different strategy and goal per business; listing question first when the website points elsewhere | `GrowthPriorities` | `ReportIntelligenceTest`, browser checks |
| 234-N | Nine-part order; main opportunity (measured searches only) in the opening | report builder | browser checks |
| 234-V | Offers, slogans, contacts and statements rejected as service names | `scripts/report-service-name.cjs` | `ReportCommercialStrategyTest`, browser checks |
| 234-D | A draft naming a suggested service cannot be copied until the owner confirms it | report builder | browser checks |
| 234-R | No reply advice for answered reviews; small or short samples stated | `ReviewIntelligence`, presentation | `ReportCommercialStrategyTest`, browser checks |
| 234-C | Direct competitors separated from other results | `RelatedListings` | `ReportCommercialStrategyTest` |
| 234-K | Advertised services never called irrelevant; website judged only on customer searches | `SearchDemand`, assessment script | `ReportCommercialStrategyTest`, pipeline page |
| 234-F | Faulty tap-to-call link in the contact section; description finding under description; 1 of 400 shown as 0.25% | builder, presentation | browser checks |
| 234-Q | Six reports at 1440/768/390/320 with controls | `scripts/qa-design-final-candidate-02-3-4.mjs` | 2,068 checks, 0 failed |
| 234-T | Full test suite | | 1,230 passed |

Build order: `scripts/assess-design-candidate.php`, `scripts/build-design-final-candidate-02-3-4.py`, then the QA script.

## Provider and model

Demand, map positions, listing, reviews and posts: DataForSEO. Search intent classification, findings and
drafts: DeepSeek (`deepseek-flash`). Scores, counts, priorities and strategy: application code.
Demand and map measurements were reused from 02.3.3; only the search-intent findings were rerun. Website pages are now read up to 8,000 characters each (was 2,500).

## Score changes against 02.3.3

Handyman 72 to 73, retail 82 to 83, hotel 85 to 87. Cause: the website check no longer
counts irrelevant searches or expects "near me" wording. No business profile changed.

## Limits

The service-name filter is a word list and cannot judge every phrase. Listing photos were not analyzed
(map provider terms). Connected-profile checks need the owner's Google connection. Purchase of the plan and
automated publishing are not claimed to work. Checked over HTTPS on dev.greplio.com; no signed-in journey
applies. No production deployment, billing change, Google write, message or review request.

## Reviews

Two agent reviewers found no blockers; minor items are open. The factual reviewer checked the exact final
revision; the visual reviewer did not recheck the last small change (name-filter patterns, three sentences).
No human has reviewed or accepted it.
