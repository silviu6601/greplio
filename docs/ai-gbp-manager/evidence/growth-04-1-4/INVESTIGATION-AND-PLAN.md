# GROWTH-04.1.4 — investigation and implementation plan

Tested baseline revision: `4cc357955f708af042d93be03050c64d797858bd` (verified against
`refs/heads/feature/customer-dashboard` on `origin`). This document was written before any
code edit.

## 1. What is actually wrong

The connected recurring-intelligence pipeline starts from `ObservationBuilder::fromReport()`.
That builder copies `business.categories` from the retained report snapshot's
`own_categories`, which holds **display labels** ("Dental clinic"), not canonical Google
category identities. Downstream:

- `ApiKeywordDiscovery::discover()` takes the first label and asks
  `SearchIntelligenceService::seedTerms()` for local terms.
- `SearchIntelligenceService::CATEGORY_TERMS` is a hand-maintained multilingual dictionary,
  and `categoryKey()` maps labels to dictionary keys with **broad substring matching**.
- `seedTerms()` falls back to the **English** entry whenever a language is absent from the
  dictionary, so an English-looking label can silently steer a non-English market.
- `KeywordRelevanceService` and `SearchQuality` derive their business vocabulary from the same
  labels and from the dictionary, so category-label leakage also affects relevance,
  competitor matching and recommendations.

Concrete evidence from the connected location 106 (Dental Clinic Demo Postify):

- The connected bundle.social profile already carries the canonical identity
  `primary_category.name = "categories/gcid:dental_clinic"` and
  `category_validation[0].name = "categories/gcid:dental_clinic"`.
- Its `displayName` is the English label "Dental clinic", because the profile read was
  requested with `field_observations.languageCode = "en"` even though the business address is
  `regionCode = "RO"` and `address.languageCode = "ro"` (locality `iasi`).
- The DataForSEO public listing does **not** return `categories.category_ids` for this
  business, so the only retained canonical identity is the bundle.social one.

## 2. Target architecture

Separate, and never conflate:

1. Canonical Google category identity (`categories/gcid:...`, DataForSEO `category_ids`).
2. Original provider category label (the label exactly as received).
3. Official localized category label (bundle.social `categories/available`, `regionCode` +
   `languageCode`).
4. Business country, locality, primary search language and secondary languages.
5. Dashboard language, content language, per-review language, per-keyword language.
6. Provider-specific measurement geography.

An English label must never establish English as the market language, and a real Google
category must never be changed just to translate its display label.

## 3. Implementation plan

### 3.1 Canonical category resolution (new)

- `GoogleCategoryLabel` model and migration: a localized-category cache keyed by
  `(canonical_id, region, language)`, with the original request source and timestamp.
- `BusinessCategoryResolver` service:
  - Reads the newest connected bundle.social snapshot for `primary_category.name`,
    `secondary_categories[].name`, `category_validation[].name` (canonical identities) and the
    corresponding `displayName` values (original labels).
  - Reads the public listing `categories.category_ids` and labels as a secondary retained
    source.
  - For each canonical identity, fetches the official localized label through the existing
    `BundleSocialClient::getGoogleBusinessAvailableCategories()` using the location team id,
    `regionCode` (RO), `languageCode` (ro) and the exact `names` identities. No substring
    matching; no invented label.
  - Caches the result, deduplicates identities, and reports an explicit resolution status:
    `authoritative_localized`, `canonical_id_only`, `label_only`, `ambiguous`, `unresolved`,
    `provider_unavailable`.
  - Historical label-only data recovers a canonical identity only from a retained authorized
    response or an exact, unambiguous catalog match; otherwise it stays `label_only`/`ambiguous`.

### 3.2 Market resolution (new)

- `BusinessMarketResolver` service resolves country, locality, primary language, secondary
  languages, plus a `source` and `confidence` for each decision.
- Precedence: explicit owner preference, first-party business evidence (address region and
  locality, profile language), actual Google search terms, website language when reliable,
  then a reasonable regional default.
- For RO the default is Romania / Iași / Romanian. There is **no** silent fallback to United
  States or English; an unresolved market is reported as such.
- A single location-level `search_language` preference (and optional secondary languages) is
  added to the Business Profile settings area. The dashboard language stays independent.

### 3.3 Business Twin extension (existing service)

- `BusinessIntelligenceContext::build()` gains:
  - `categories.canonical` — primary/additional identities with original and localized labels,
    source, observed time and resolution status.
  - `market` — the resolved country, locality, languages, source and confidence.
- Existing `categories.primary`/`categories.additional` keep working and now prefer the
  localized label when available, falling back to the original label.

### 3.4 API-first localized keyword discovery

- `SearchIntelligenceService` stops treating `CATEGORY_TERMS` as an authoritative source:
  - `categoryKey()` no longer broad substring-matches dictionary keys.
  - `seedTerms()`/`localizedQueries()` accept canonical + localized category context and prefer
    official localized labels, then confirmed/configured services, then actual Google search
    terms and website-supported services.
  - `CATEGORY_TERMS` remains only as documented supplementary seed hints for the legacy
    public prospect path; it never establishes a language and never wins over an official
    localized label.
- `ApiKeywordDiscovery` reads resolved canonical categories and localized labels instead of the
  first raw label, and records the market and category identities in the provider context.
- Relevance, quality and opportunity candidates keep reading the same effective business
  context, so confirmed/declined services behave consistently.

### 3.5 Provider geography and measurement integrity

- Keep DataForSEO per-family location resolvers separate (Google Ads vs Labs vs SERP Maps vs
  Autocomplete). Add tests that a country-level Google Ads code is never presented as city
  scope, and that unresolved city resolution does not reuse a country code.
- Preserve `country_code`, `language_code`, task ids, returned records and durations already
  added in `2026_12_31_000001_add_provider_operation_metadata.php`, and extend provider
  context with the canonical category identity and market source.

### 3.6 Competitor identity preparation

- Preserve DataForSEO Maps `category_ids` alongside localized labels in the retained scan and
  competitor profiles, so GROWTH-04.2 can compare identifiers without translating labels.
- Competitor services remain candidate evidence, never confirmation of the connected
  business's offering.

### 3.7 UI (KISS)

- Keyword Research states the research market and measurement scope.
- Business Twin advanced view exposes canonical categories, localized labels and market.
- Business Profile gains a simple search-language preference.
- Rankings already distinguish measured / outside-depth / unmeasured / provider-failure; keep
  those states and do not regress them.

## 4. Test and evidence plan

- Isolated QA fixtures for: RO dental, RO car repair, RO beauty salon, DE plumbing, FR
  restaurant, ES dental, US plumbing, Canadian EN/FR, an industry absent from the legacy
  dictionary, and an ambiguous/unresolved identity case.
- Cover Unicode normalization, diacritics, multilingual service identities, declined
  services, missing values, malformed provider payloads, duplicate categories, words shared by
  languages, partial failures and stale historical observations.
- The required phrase set (`cabinet stomatologic`, `clinică dentară`, `dentist`, `dentist Iași`,
  `detartraj preț`, `prețuri implant dentar`, `cabinet stomatologic aproape de Iași`,
  `cabinet stomatologic non-stop`, `radiografie dentară`, `dental implants`, `dentist near me`,
  `hosting space`, `cpanel hosting`, `manage hosting`, `array`, `demo`) is classified from
  business context, never hardcoded to pass the clinic.
- Run targeted tests, the full PHPUnit suite, and Pint.
- Real authenticated DEV walkthroughs and an independent QA pass remain separate from this
  implementation agent; live provider runs need separate authorization and are not executed
  here.

## 5. Explicit non-goals for this package

- No GROWTH-04.2 Competitor Gap Intelligence implementation.
- No second provider integration (bundle.social is reused).
- No prompt/model/routing changes; the DeepSeek Flash policy is untouched.
- No live paid DataForSEO run without separate authorization.
