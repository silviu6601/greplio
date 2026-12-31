# Before and after — connected location 106

## Before (previous `BusinessIntelligenceContext` output)

The Twin kept only the display label, and there was no market or canonical section:

```json
{
  "categories": {
    "primary": "Dental clinic",
    "additional": [],
    "public_primary": "Dental clinic",
    "public_additional": []
  }
}
```

The connected profile actually contained `primary_category.name = "categories/gcid:dental_clinic"`
but the context discarded that identity. Keyword discovery therefore worked from the English
label through a hand-maintained dictionary.

## After (same location, after this package)

```json
{
  "categories": {
    "primary": "Clinică de stomatologie",
    "additional": [],
    "public_primary": "Dental clinic",
    "public_additional": [],
    "canonical": {
      "primary": {
        "canonical_id": "categories/gcid:dental_clinic",
        "original_label": "Dental clinic",
        "localized_label": "Clinică de stomatologie",
        "source": "bundle_social:profile",
        "localized_source": "bundle_social:categories/available",
        "observed_at": "2026-12-31T10:58:12+00:00",
        "localized_observed_at": "2026-12-31T11:43:41+00:00",
        "resolution": "authoritative_localized"
      },
      "additional": [],
      "status": "authoritative_localized"
    }
  },
  "market": {
    "country": "Romania",
    "country_code": "RO",
    "locality": "iasi",
    "language": "ro",
    "secondary_languages": [],
    "source": "connected_profile",
    "confidence": "high"
  }
}
```

## What this means for keyword research

- The English label `Dental clinic` is no longer the seed. The official Romanian label
  `Clinică de stomatologie` is authoritative, followed by the documented Romanian seed hints and
  the business's services.
- Relevance, competitor matching and recommendations now read the same canonical identity and
  localized label instead of a translatable string.
- The market is explicit: Romania / Iași / Romanian, independent of the dashboard language.
