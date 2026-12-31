# Market and language resolution matrix

## Concepts kept separate

| Concept | Source | Example for location 106 |
| --- | --- | --- |
| Canonical Google category identity | bundle.social `primary_category.name` / DataForSEO `category_ids` | `categories/gcid:dental_clinic` |
| Original provider category label | provider `displayName` exactly as received | `Dental clinic` |
| Official localized category label | bundle.social `categories/available` with exact names, RO/ro | `Clinică de stomatologie` |
| Business country | connected `address.regionCode` | `RO` / `Romania` |
| Business locality | connected `address.locality` | `iasi` |
| Primary customer search language | owner preference, then first-party evidence, then regional default | `ro` |
| Secondary search languages | explicit preference / profile evidence | `[]` (multilingual fixture uses en/fr) |
| Dashboard language | Laravel/Filament locale | independent (`en`) |
| Provider measurement geography | DataForSEO per-family resolvers | separate for Ads vs Maps |

## Fixture coverage

| Fixture | Category | Language | Expected seeds |
| --- | --- | --- | --- |
| RO dental clinic | dental clinic | ro | `Clinică de stomatologie` + ro hints |
| RO car repair | auto repair shop | ro | `service auto` |
| RO beauty salon | beauty salon | ro | `salon de infrumusetare` |
| DE plumbing | plumber | de | `klempner`, `installateur` |
| FR restaurant | restaurant | fr | `restaurant` |
| ES dental clinic | dentist | es | `dentista` |
| US plumbing | plumber | en | `Plumber` (no English dictionary entry) |
| Canadian multilingual | plumber / owner preference | fr + en | `fr` primary, `en` secondary |
| Industry absent from dictionary | Tire shop | en | `Tire shop` (original label only) |
| Unresolved language | Restaurant | xx | `Restaurant` (original label only) |

## Rules enforced by tests

- Exact category identity match only; no substring re-identification.
- No English dictionary fallback for a missing language.
- No United States / English fallback for an unresolved market.
- Unicode/diacritics normalized for matching but preserved for display.
- Official localized label wins over the provider label; original label is not seeded when a
  localized label or market-language hint exists.
