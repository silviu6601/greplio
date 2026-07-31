<!--
Generated: 2026-07-31
Feature: QR Review Assets (codename: Review Request Assets) — v3
Updated: Print template redesign with 3 styles, dynamic sizing, and Google review text badge
-->

# Greplio QR Review Assets — Implementation

## Purpose

QR Review Assets let a tenant create printable QR-code signs or cards tied to a single
location. The QR encodes a Greplio tracking URL. When a customer scans the QR:
1. Greplio records the scan (increments `scan_count`, sets `last_scanned_at`).
2. Greplio immediately 302-redirects the customer to the real Google review link.

The customer sees a direct redirect — no intermediate landing page. The feature lives
under the "Growth Assets" navigation group in the dashboard.

## Data model

**Table**: `review_request_assets`

**Model**: `App\Models\ReviewRequestAsset`

### Columns

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | Auto-increment |
| `public_key` | uuid (unique) | Public identifier for scan URL. Auto-generated on create. |
| `tenant_id` | FK → tenants | CASCADE on delete |
| `location_id` | FK → locations | CASCADE on delete |
| `asset_type` | varchar | One of 4 types |
| `status` | varchar | `active` / `inactive` |
| `is_default` | boolean | Default false |
| `review_link` | text | The destination URL (Google review link) |
| `custom_message` | text | Display message on printable |
| `qr_format` | varchar | Always `svg` |
| `qr_payload` | longText (nullable) | JSON: `{target_type, scan_url, review_link, svg_data_uri, generated_at}` |
| `scan_count` | unsigned int | Default 0. Incremented on each scan. |
| `last_scanned_at` | timestamp (nullable) | Set on each scan. |
| `metadata` | json (nullable) | Includes `safe_wording_applied`, `review_link_source`, `review_link_source_label` |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

### QR payload structure

```json
{
  "target_type": "tracked_redirect",
  "scan_url": "https://greplio.example.com/r/{uuid}",
  "review_link": "https://search.google.com/local/writereview?placeid=...",
  "svg_data_uri": "data:image/svg+xml;base64,...",
  "generated_at": "2026-07-30T19:00:00+00:00"
}
```

The QR code encodes `scan_url` (the Greplio tracking URL), not `review_link`.

### Accessors

- `$asset->scan_url` — returns `url('/r/'.$this->public_key)`

## Review link auto-population

When a Location is selected in the create/edit form, the review link auto-populates
immediately using `ReviewRequestReviewLinkResolver`. The resolver checks multiple
data sources in priority order:

### Resolution priority (highest to lowest)

1. **Manual override** — if user provides a URL directly, it is used as-is.
2. **Existing asset review_link** — if editing an asset that already has a stored link.
3. **Asset share link** — from asset metadata.
4. **Default asset for location** — other active assets with review_link for this location.
5. **Location stored review URL** — `google_review_url` or `review_url` fields on the Location model (if populated).
6. **ExternalLocationIdentity `place_id`** → direct `https://search.google.com/local/writereview?placeid={PLACE_ID}`.
   This is the **preferred** auto-population source because it opens the Google review form directly.
   Label: *"Auto-populated from Google Place ID. You can overwrite it."*
7. **Location `google_place_id`** → direct writereview URL (same format as above).
8. **Asset metadata `place_id`** → direct writereview URL.
9. **Location CID** (from `google_maps_url` or `cid` field) → `https://maps.google.com/?cid={CID}`.
   Lower confidence — this opens the Maps listing, not the review form directly.
   Label: *"Auto-populated from Google CID. Please verify it opens the review form. You can overwrite it."*
10. **ExternalLocationIdentity CID** → same Maps URL format.
11. **BusinessProfileSnapshot `place_id`** → direct writereview URL.
12. **BusinessProfileSnapshot CID** → Maps CID URL.
13. **No link found** → field remains empty, helper text: *"No review link found for this location. Paste it manually."*

### Form behavior

- Selecting a location triggers `afterStateUpdated` on the Location Select.
- If `review_link` is **empty**, the resolver runs and auto-fills the field.
- If `review_link` already has a value (from a manual edit), it is **not overwritten**
  when the user changes the location — the existing value is preserved.
- A source label appears as helper text below the Review Link field, indicating
  where the URL came from and confirming the user can overwrite it.
- The user can always manually edit or replace the auto-filled value.

### Direct review URL format

When a Google Place ID is available (from `ExternalLocationIdentity`, `BusinessProfileSnapshot`,
or Location fields), the resolver generates a direct write-review URL:

```
https://search.google.com/local/writereview?placeid={PLACE_ID}
```

This opens the Google review form/write-review page directly, rather than a generic
Maps business listing. This is the preferred destination for QR scan redirects.

When only a CID is available, the resolver falls back to a Maps URL:

```
https://maps.google.com/?cid={CID}
```

This URL opens the Maps business listing (which may show reviews but does not
open the review form directly). The source label warns the user to verify it.

## Tracked redirect (public scan route)

**Route**: `GET /r/{publicKey}` — named `review-request-asset.scan`

**Controller**: `App\Http\Controllers\Greplio\ReviewRequestAssetScanController`

**Behavior**:
- Looks up `ReviewRequestAsset` by `public_key`.
- If asset not found: → returns 404 Not Found with an unavailable page.
- If asset status is not `active`: → returns 410 Gone with an unavailable page.
- If asset is found but `review_link` is invalid: → returns 404 with an unavailable page.
- If asset is active and link is valid:
  → calls `$asset->recordScan()` (increments `scan_count`, sets `last_scanned_at`).
  → 302 redirects to `$asset->review_link` with `Cache-Control: no-cache` and `X-Robots-Tag: noindex`.

**No auth required.** The route is public.

**No redirect to Google Search for inactive/unknown assets.** The unavailable page is shown instead.

## Link validation

`ReviewRequestAsset::isValidReviewLink()` validates:
- URL is non-empty
- `filter_var($url, FILTER_VALIDATE_URL)` passes
- Scheme is `http` or `https`

Invalid URLs (`javascript:`, `data:`, `file:`, `mailto:`, `tel:`) are rejected:
the `review_link` is set to empty string and `isScannable()` returns false.

## Scan tracking

- `scan_count`: unsigned integer, increments atomically via `$this->increment()`.
- `last_scanned_at`: timestamp, set to `now()` on each scan.
- No IP/user-agent logging (MVP privacy approach).
- Scan counts are visible in the list table columns: "Scans" and "Last Scanned".

## Default asset behavior

Unchanged from original: creating a new default asset for the same tenant+location+type
deactivates the previous default. Uniqueness is scoped to asset type.

## Compliance

Unchanged: blocklist of 12 unsafe phrases checked case-insensitively on `custom_message`.
Violations silently replace with safe default. `metadata.safe_wording_applied` flags this.

## PDF download

Available as a row action. Renders a print-ready PDF from
`resources/views/greplio/review-request-assets/printable.blade.php`.

### Print template system

Three template styles are available, each rendering at any supported print size:

| Template | Description |
|---|---|
| `premium_centered` | Accent-color bars top and bottom, centered QR, professional layout |
| `minimal_clean` | Lightweight border on QR, subdued typography, small footprint |
| `google_review_text` | "Review us on Google" text badge with stars, ideal for customer-facing signs |

### Print sizes

| Size | Dimensions | Best for |
|---|---|---|
| A6 | 105 × 148 mm | Small cards, receipt inserts |
| A5 | 148 × 210 mm | Table tents, medium signs |
| A4 | 210 × 297 mm | Front desk signs, posters |
| A3 | 297 × 420 mm | Large posters |
| US Letter | 8.5 × 11 in | North American offices |
| Card 4×6 | 4 × 6 in | Photo-size cards |
| Table Tent | 148 × 210 mm | Foldable table displays |

Both portrait and landscape orientations are supported for all sizes.

### Google review text badge

A text-only "Review us on Google" badge with neutral star symbols is available in all
templates when `show_google_review_text_badge` is enabled. The badge does **not** use
Google's logo imagery — it is a plain text reference to the Google review platform.

Google brand assets (logos, "Google" wordmark in Google's font/colors) should only be
enabled with approved brand usage. A future feature flag or config option may allow
official Google brand asset usage if later approved.

### QR scannability

QR size adapts to print size automatically:
- A6 / Card / Table Tent: ~55 mm
- A5: ~75 mm
- A4: ~100 mm
- A3: ~140 mm

All QR codes maintain high contrast (black on white), sufficient quiet zone, and
vector SVG quality in the PDF output.

### PDF filename

Format: `{location-name}-{asset-type}-{print-size}-{template-style}.pdf`

Example: `beraria-veche-front-desk-sign-a4-premium-centered.pdf`

### Design fields (stored in metadata)

| Field | Type | Default | Notes |
|---|---|---|---|
| `print_size` | string | `a4` | One of `ReviewRequestAssetPrintSize` constants |
| `orientation` | string | `portrait` | `portrait` or `landscape` |
| `template_style` | string | `premium_centered` | One of `ReviewRequestAssetTemplateStyle` constants |
| `accent_color` | string/null | null | Hex color (e.g., `#0d9488`) |
| `headline` | string | "Review us on Google" | Main call-to-action text |
| `show_fallback_url` | bool | true | Show tracking URL below QR (hidden on small sizes) |
| `show_google_review_text_badge` | bool | true | Show text badge with stars |
| `show_business_logo` | bool | false | Reserved for future logo upload feature |

## Asset types

| Constant | Label |
|---|---|
| `front_desk_sign` | Front Desk Sign |
| `table_tent` | Table Tent |
| `receipt_insert` | Receipt Insert |
| `email_signature_button` | Email Signature Button |

## Statuses

| Constant | Label |
|---|---|
| `active` | Active (scannable) |
| `inactive` | Inactive (not scannable) |

## Permissions

| Action | Permission | Location scope |
|---|---|---|
| viewAny, view | `view reviews` | Yes (LocationAccessService) |
| create, update, delete | `manage reviews` | Yes (LocationAccessService) |

## Key files

| File | Role |
|---|---|
| `app/Models/ReviewRequestAsset.php` | Model with scan_url accessor, validation, scan recording |
| `app/Constants/ReviewRequestAssetType.php` | Asset type enum |
| `app/Constants/ReviewRequestAssetStatus.php` | Status enum |
| `app/Services/Greplio/ReviewRequestAssetService.php` | Business logic + review link resolver integration |
| `app/Services/Greplio/ReviewRequestReviewLinkResolver.php` | Resolves Google review link from location data |
| `app/Http/Controllers/Greplio/ReviewRequestAssetScanController.php` | Public scan redirect controller |
| `app/Filament/Dashboard/Resources/ReviewRequestAssets/ReviewRequestAssetResource.php` | Filament resource with auto-population |
| `app/Filament/Dashboard/Resources/ReviewRequestAssets/Pages/CreateReviewRequestAsset.php` | Create page |
| `app/Filament/Dashboard/Resources/ReviewRequestAssets/Pages/EditReviewRequestAsset.php` | Edit page |
| `app/Filament/Dashboard/Resources/ReviewRequestAssets/Pages/ListReviewRequestAssets.php` | List page |
| `app/Policies/ReviewRequestAssetPolicy.php` | Authorization |
| `database/migrations/2026_06_03_195618_create_review_request_assets_table.php` | Original migration |
| `database/migrations/2026_07_30_192126_add_scan_tracking_to_review_request_assets.php` | Scan tracking migration |
| `database/migrations/2026_07_30_192347_backfill_review_request_asset_public_keys.php` | Backfill for existing assets |
| `database/factories/ReviewRequestAssetFactory.php` | Factory with `withScans()` state |
| `resources/views/greplio/review-request-assets/printable.blade.php` | PDF layout |
| `routes/web.php` | Public `GET /r/{publicKey}` route |

## Tests

`tests/Feature/ReviewRequestAssetFoundationTest.php` — 18 tests:
`tests/Feature/ReviewRequestAssetFoundationTest.php` — 23 tests:

1-12. Foundation tests (CRUD, validation, scanning, tenant scoping)
13-18. Resolver tests (place_id priority, CID fallback, metadata)
19. `test_new_asset_has_default_design_metadata` — defaults for print_size, orientation, template_style
20. `test_asset_stores_custom_design_metadata` — custom design options stored in metadata
21. `test_print_size_constants_return_correct_dimensions` — dimension map correctness
22. `test_qr_size_recommendations_are_reasonable` — QR size recommendations per print size
23. `test_pdf_view_uses_metadata_for_design` — PDF contains no unsafe wording, encodes scan_url not Google URL

## Privacy note

MVP tracks only `scan_count` and `last_scanned_at`. No IP addresses, user agents,
or individual scan event logs are stored.
