<!--
Generated: 2026-07-31
Feature: QR Review Assets (codename: Review Request Assets) — v2
Updated: Direct review link auto-population from Google Place ID (priority fix)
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

Available as a row action. Renders `resources/views/greplio/review-request-assets/printable.blade.php`.
The PDF shows: location name, custom message, "Scan to leave honest feedback" instruction,
QR code image (encoding the scan URL), and the scan URL text.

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

1. `test_tenant_can_create_asset_for_own_location` — CRUD, public_key, scan fields
2. `test_tenant_cannot_create_asset_for_another_tenants_location` — cross-tenant rejection
3. `test_unsafe_wording_is_sanitized` — blocklist enforcement
4. `test_qr_payload_contains_review_link` — payload structure: target_type, scan_url, review_link, svg_data_uri, generated_at
5. `test_public_key_is_generated_on_create` — UUID assigned, uniqueness
6. `test_invalid_review_link_is_rejected` — javascript: rejected, isScannable=false
7. `test_scan_increments_count_and_sets_last_scanned_at` — recordScan() behavior
8. `test_scan_route_redirects_active_asset` — GET /r/{key} → 302 to review_link, scan recorded
9. `test_scan_route_does_not_redirect_inactive_asset` — inactive → fallback, no scan increment
10. `test_scan_route_handles_missing_asset_gracefully` — unknown key → fallback
11. `test_duplicate_active_default_asset_is_handled_safely` — default uniqueness
12. `test_review_request_asset_resource_query_is_tenant_scoped` — cross-tenant isolation
13. `test_resolver_returns_direct_writereview_url_when_identity_has_place_id` — place_id → writereview URL
14. `test_resolver_falls_back_to_cid_when_no_place_id` — CID-only → Maps URL with verify warning
15. `test_resolver_prefers_place_id_over_cid` — place_id always wins over CID
16. `test_resolver_does_not_return_google_search_fallback_for_valid_location` — no Google Search fallback
17. `test_asset_creation_stores_review_link_source_in_metadata` — metadata tracks review_link_source
18. `test_scan_url_is_greplio_tracking_url_not_google_link` — QR encodes Greplio URL, not Google URL

## Privacy note

MVP tracks only `scan_count` and `last_scanned_at`. No IP addresses, user agents,
or individual scan event logs are stored.
