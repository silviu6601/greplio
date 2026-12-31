# International category and market regression matrix

Statuses are implementation/test status, not acceptance.

| Case | Expected | Status | Test |
| --- | --- | --- | --- |
| RO dental clinic category | `categories/gcid:dental_clinic` + official RO/ro label `Clinică de stomatologie` | Live-verified (location 106) | `InternationalCategoryResolutionTest` + Business Twin |
| Identity normalization across formats | `gcid:x`, `categories/gcid:x`, trailing spaces -> one identity | Pass | `test_category_identity_normalizes_across_provider_formats` |
| Numeric DataForSEO category id | never compared equal to gcid | Pass | same test |
| Primary category duplicated in additional | primary never repeated | Pass | `test_the_primary_category_is_not_repeated_among_additional_categories` |
| Missing/empty localized label | resolution stays `canonical_id_only`, label not invented | Pass | existing `test_category_resolver_keeps_identity_and_label_separate_without_network` |
| Label-only public data | `label_only`, no invented identity | Pass | existing `test_category_resolver_marks_label_only_data_honestly` |
| Market never falls back to US/en | unresolved country preserved | Pass | existing `test_market_resolver_reports_an_unresolved_country_without_a_us_fallback` |
| Owner search-language preference | wins over profile language | Pass | existing `test_market_resolver_prefers_the_owner_language_and_never_assumes_us` |
| Multilingual market (CA en/fr) | secondary languages preserved | Pass | existing `test_market_resolver_supports_a_multilingual_canadian_business` |
| Website-language provenance | used only when profile language absent | Pass | `BusinessMarketResolver::evidence` |
| City-only lookup disambiguation | same-named city in another country not selected | Pass | `test_resolve_location_code_keeps_the_market_country_when_cities_share_a_name` |
| Seeds use official localized label, no English fallback | Pass | existing `test_seed_terms_use_the_official_localized_label_and_never_fall_back_to_english` |
