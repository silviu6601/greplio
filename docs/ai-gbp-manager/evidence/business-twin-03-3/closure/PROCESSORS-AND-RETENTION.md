# AI processors and data retention (closure, 30 December 2026)

Engineering reading of published terms, not legal advice.

## Processors

| Processor | Published position | Used for | Not verified |
|---|---|---|---|
| OpenAI API | Not used for training unless opted in; abuse logs up to 30 days; DPA incorporated into the Services Agreement. https://developers.openai.com/api/docs/guides/your-data and https://openai.com/policies/data-processing-addendum | identifiable reviews, connected business data | this account's data-sharing setting; data is processed in the US by default; no Zero Data Retention |
| DeepSeek Open Platform | Chinese platform policy allows training on API inputs and outputs unless agreed otherwise; the English terms of use name an opt-out ("Improve the model for everyone"), and whether it applies to API accounts is not stated | public and invented data only | any written API opt-out or DPA |
| bundle.social | DPA on request; does not train on customer data; imported reviews kept for the life of our account; no endpoint deletes an imported review; team deletion removes accounts, posts and uploads and does not mention reviews. https://bundle.social/trust | connected profile and reviews | a signed DPA; review deletion |
| DataForSEO | no client retention limit | public observations | - |

## Retention by source

| Source | Expiry | Disconnect | Status |
|---|---|---|---|
| Google content via bundle.social: profile readings | snapshot expiry | deleted | existing |
| Google content via bundle.social: reviews | 30 days unread | **deleted at once (new)** | done |
| Listing name and address chosen at connection | none | kept for reconnection | open: owner or legal decision |
| DataForSEO public listing and reviews, Twin history | full answers 30 days; results and history kept | kept | no provider limit; no period chosen for reviewer names |
| Owner-confirmed information | none | kept | intended |
| Website evidence | 7-day freshness, expiry | removed | existing |
| AI-derived (audits, assessments, plans, actions) | content cleared at 30 days | cleared | existing |
| AI execution metadata | content fields cleared at 30 days | cleared | existing |
| Recommendations (`growth_opportunities`) | none | kept | derived text; open |

Correction to the earlier inventory: Business Twin versions do not contain connected Google content.

## Dry run on DEV (nothing changed)

One disconnected location holds connected reviews: location 92, "QA Practice Clinic 1 (not real)", 32 invented
reviews. Removed with `php artisan data-retention:inventory --apply` after the owner's approval; 0 remain.

## Requests to send (drafts; nothing has been sent)

**To privacy@deepseek.com:** "We use your Open Platform API. Please confirm in writing that our API inputs and
outputs will not be used to train or improve models, state how long they are kept and where they are processed,
and tell us whether you offer a data processing agreement."

**To contact@bundle.social:** "Please send your data processing agreement and subprocessor list. Can imported
Google reviews be deleted for one team or social account, and are they deleted when a team is deleted?"
