# Business Growth Report permanent closure (27 December 2026)

DEV only. Ten reports rebuilt from held evidence. No provider search data bought: the purchase record holds 1,544 rows before and after, balance USD 48.1322, spending paused. Owner acceptance is open; no independent review was run on this revision.

## Requirement matrix

| ID | Requirement | Result | Proof |
|---|---|---|---|
| 2.1 | Veterinary intelligence | PASS | Cause: "veterinar" sat in `dental_health`. New `veterinary` type; services read from the clinic's website (10); pet owners as customers. Test `an_animal_practice_is_not_read_as_a_dental_one` |
| 2.2 | Hotel intelligence | PASS | "with" stopped "hotel with spa" matching the profile description. Profile and website are now named separately; booking and room advice; 4 unavailable map points kept. Test `a_hotel_spa_named_by_the_profile_is_not_called_unmentioned` |
| 2.3 | Keyword prioritization | PASS | Cause: a rule dropping one-word searches also dropped the business's own core term. Test `the_business_core_search_opens_the_report_and_neighbouring_sentences_name_it` |
| 2.4 | Personalized recommendations | PASS | One selection feeds the opening list and the sentences beside it; singular forms in the page script |
| 2.5 | Product intelligence | PASS | Suggested categories labeled by source; Google's list stated as unavailable. Test `a_missing_google_product_list_is_never_reported_as_no_products` |
| 2.5b | Connected-profile product verification | NOT VERIFIED | Future operational test; no connected live profile |
| 3 | Design preserved | PASS | 19 rows in all ten; browser checks |
| 4 | Cost protection | PASS | Ledger and concurrency tests in the full suite; admin spending view; pause on |
| 5 | Final verification | see Results | |
| 6 | Feature closed in roadmap, AGENTS.md, specification | PASS | `BUSINESS-GROWTH-REPORT-SPECIFICATION.md` |
| — | Owner interviews | OPEN (commercial) | Not a development blocker |

## Results

- Full test suite: 1,313 passed (7,784 assertions).
- Browser checks at 1440, 768, 390 and 320 px: 3,208 run, 0 failed.
- Registration and saved-report journey: 7 of 7 passed (labeled test accounts on DEV).
- Factual checks on all ten: 19 rows, no consistency violation, no other trade's wording, no "no products" claim, opening cards match stored demand and map points. S&D Plumbing shows no opening list by design until the owner confirms it is open.
- Report model tasks may have been asked again where search figures changed; no search data was bought.
