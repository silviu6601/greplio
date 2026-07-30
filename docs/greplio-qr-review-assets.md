<!--
Generated: 2026-07-30
Feature: QR Review Assets (codename: Review Request Assets)
Scope: Implementation map and documentation only — no redesign, no behavior changes.
-->

# Greplio QR Review Assets — Current Implementation

## Purpose

QR Review Assets let a tenant create printable QR-code signs or cards tied to a single
location. The QR encodes a manually entered review link (typically a Google review URL).
Staff print the asset, customers scan the code, and are sent directly to the review link.

The feature is positioned as an optional, easy first growth tool that does not require
email or SMS setup. It lives under the "Growth Assets" navigation group in the dashboard.

## Current UI

### List page (`ListReviewRequestAssets`)

- Columns: Location, Asset Type (badge), Message (truncated 80 chars), Review Link (truncated 60 chars), Status (badge), Default (boolean icon), Updated At.
- Filters: Location, Asset Type, Status.
- Row actions: Download PDF, Edit, Delete.
- Bulk actions: Delete.
- Empty state: "No QR review assets yet" with description text.

### Create/Edit form fields

| Field | Type | Required | Default | Notes |
|---|---|---|---|---|
| Location | Select (searchable) | Yes | — | Scoped to tenant-accessible locations |
| Asset Type | Select | Yes | `front_desk_sign` | 4 types (see below) |
| Status | Select | Yes | `active` | `active` / `inactive` |
| Default Asset | Toggle | No | false | Deactivates existing default for same location+type+status |
| Review Link | Text input (url) | Yes | — | Max 2048 chars. Placeholder: `https://g.page/r/.../review` |
| Message | Textarea | No | "We'd love your honest feedback." | Max 500 chars. Sanitized for unsafe wording |

### Helper text displayed in the form

- "Creates printable signs or cards for honest feedback. No email or SMS setup required."
- "Paste the public review link customers should open after scanning the QR code."
- "Ask for honest feedback. Do not ask only for 5-star reviews or offer rewards."
- "Use this as the main review link for the selected location." (Default Asset toggle)

## Data model

**Table**: `review_request_assets`

**Model**: `App\Models\ReviewRequestAsset`

**Migration**: `database/migrations/2026_06_03_195618_create_review_request_assets_table.php`

### Columns

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | Auto-increment |
| `tenant_id` | FK → tenants | CASCADE on delete |
| `location_id` | FK → locations | CASCADE on delete |
| `asset_type` | varchar | Enum-backed string |
| `status` | varchar | `active` / `inactive` |
| `is_default` | boolean | Default false |
| `review_link` | text | The QR target URL |
| `custom_message` | text | Display message on printable |
| `qr_format` | varchar | Always `svg` |
| `qr_payload` | longText (nullable) | JSON: `{review_link, svg_data_uri}` |
| `metadata` | json (nullable) | Includes `safe_wording_applied` flag |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

### Indexes

- `tenant_id`, `location_id`, `asset_type`, `status`, `is_default`
- Composite: `[tenant_id, location_id]`, `[tenant_id, asset_type]`, `[tenant_id, status]`

### Relationships

- `tenant()`: BelongsTo Tenant
- `location()`: BelongsTo Location
- `reviewRequestCampaigns()`: HasMany ReviewRequestCampaign (campaigns can reference an asset)

### Tenant/location scoping

- Tenant ID is auto-set from the location's tenant on `saving` (model `booted` hook).
- The Filament resource query is scoped via `LocationScopedDashboardResource::scope()`, which
  filters by the current tenant and the user's accessible locations.
- The policy checks both `TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS` / `PERMISSION_MANAGE_REVIEWS`
  and `LocationAccessService::canAccessLocation()`.

### Required fields for creation

- `location_id`, `asset_type`, `review_link`
- `status` defaults to `active`; `is_default` defaults to `false`; `custom_message` defaults to safe wording.

## Asset types

Defined in `App\Constants\ReviewRequestAssetType`:

| Constant | Label |
|---|---|
| `front_desk_sign` | Front Desk Sign |
| `table_tent` | Table Tent |
| `receipt_insert` | Receipt Insert |
| `email_signature_button` | Email Signature Button |

All four are available in the create/edit form. The type is used in the PDF filename
and in the default-asset uniqueness scope (deactivation is scoped to matching type).

## Statuses

Defined in `App\Constants\ReviewRequestAssetStatus`:

| Constant | Label |
|---|---|
| `active` | Active |
| `inactive` | Inactive |

An asset can be deactivated manually or automatically (when another asset of the same
location+type is marked as default).

## Review link behavior

### Storage

- The review link is a manually entered URL, stored plain in `review_link`.
- No auto-detection from Google profile data or Location fields at asset creation time.
- The form uses `->url()` validation and a 2048-char max length.

### Usage in review request campaigns

- The `ReviewRequestReviewLinkResolver` uses QR assets as one of several fallback sources
  when resolving a review link for a campaign:
    1. Manual override URL
    2. Explicitly selected QR asset's `review_link`
    3. Default active asset for the location (status=active, is_default=true)
    4. Location Google review URL (synthesized from place_id/cid/snapshots)
- This means default QR assets act as the "primary review link" for a location in
  email/SMS review request campaigns if no Google link is available.

## QR generation behavior

- A QR code is generated at **create/update time** via `chillerlan/QRCode/QRCode`.
- The QR encodes the `review_link` value directly.
- The output is an SVG data URI (`data:image/svg+xml;base64,...`) stored in `qr_payload.svg_data_uri`.
- No separate QR image file is stored on disk.
- The QR is rendered in the downloadable PDF view (`resources/views/greplio/review-request-assets/printable.blade.php`)
  as an `<img>` tag with the data URI.
- Format is always SVG (hardcoded to `'svg'`).

## Default asset behavior

- The "Default Asset" toggle (`is_default`) marks one active asset as the primary review link
  for its location.
- When a new asset is created or updated with `is_default=true`, the service
  calls `deactivateExistingDefaultIfNeeded()`, which:
  - Finds all active, default assets for the **same tenant, location, and asset type**
  - Sets them to `status=inactive, is_default=false`
- **Uniqueness scope**: tenant + location + asset type. Different asset types for the same
  location can each have their own default.
- The default asset's review link is used by `ReviewRequestReviewLinkResolver` as the
  fallback link when no specific asset is selected for a campaign.

## Compliance behavior

### Message sanitization (`ReviewRequestAssetService::safeMessage()`)

- On every create/update, the custom message is checked against a blocklist of unsafe phrases.
- If any unsafe phrase is found (case-insensitive), the message is replaced with the safe default:
  "We'd love your honest feedback."
- The `metadata.safe_wording_applied` flag records whether sanitization occurred.

### Unsafe phrases blocklist

```
leave us a 5-star review
leave us a five-star review
5-star review
five-star review
positive review
good review
discount for a review
free gift for a review
gift card for a review
incentive
incentivize
incentivise
```

### What is NOT enforced

- No server-side validation beyond the blocklist (no AI/content analysis).
- The helper text is advisory only ("Ask for honest feedback. Do not ask only for 5-star
  reviews or offer rewards.").
- The review link itself is not validated for Google ownership or policy compliance.
- No review gating detection.

### Policies / permissions

| Action | Permission | Location scope |
|---|---|---|
| viewAny, view | `view reviews` | Yes (LocationAccessService) |
| create, update, delete | `manage reviews` | Yes (LocationAccessService) |
| restore, forceDelete | Always false | — |

## Tracking / scans

- **No scan tracking exists.** There is no `scan_count` column, no scan events table, and
  no analytics logging.
- The QR code points directly to the review link URL — there is no intermediate Greplio
  redirect page that would enable counting scans.
- No "total scans" or "recent scans" metrics are displayed anywhere in the dashboard.

## Downloads / print assets

### PDF download (single asset)

- Available as a row action on the list page: "Download PDF".
- Uses `barryvdh/laravel-dompdf` to render `resources/views/greplio/review-request-assets/printable.blade.php`.
- The PDF contains: location name (H1), custom message, QR code image (SVG data URI), review link URL.
- Filename format: `{location-name}-{asset-type}.pdf` (slugified).
- Streaming download via `response()->streamDownload()`.

### What is NOT available

- No batch/print-all action.
- No PNG or other image format export.
- No pre-designed printable templates per asset type (same PDF layout for all types).
- No brand/location customization (logo, colors).
- No print-ready layout optimizations (it's a simple centered page with DejaVu Sans font).

## Key files

| File | Role |
|---|---|
| `app/Models/ReviewRequestAsset.php` | Eloquent model |
| `app/Constants/ReviewRequestAssetType.php` | Asset type enum |
| `app/Constants/ReviewRequestAssetStatus.php` | Status enum |
| `app/Services/Greplio/ReviewRequestAssetService.php` | Business logic (create, update, sanitize, QR gen, default deactivation) |
| `app/Services/Greplio/ReviewRequestReviewLinkResolver.php` | Resolves review link for campaigns (uses asset as fallback) |
| `app/Filament/Dashboard/Resources/ReviewRequestAssets/ReviewRequestAssetResource.php` | Filament resource (form, table, actions) |
| `app/Filament/Dashboard/Resources/ReviewRequestAssets/Pages/ListReviewRequestAssets.php` | List page |
| `app/Filament/Dashboard/Resources/ReviewRequestAssets/Pages/CreateReviewRequestAsset.php` | Create page |
| `app/Filament/Dashboard/Resources/ReviewRequestAssets/Pages/EditReviewRequestAsset.php` | Edit page |
| `app/Policies/ReviewRequestAssetPolicy.php` | Authorization policy |
| `database/migrations/2026_06_03_195618_create_review_request_assets_table.php` | Migration |
| `database/factories/ReviewRequestAssetFactory.php` | Model factory |
| `resources/views/greplio/review-request-assets/printable.blade.php` | PDF layout |
| `app/Services/Greplio/Onboarding/GreplioOnboardingChecklistService.php` | Onboarding step 5 integration |

## Tests

### Dedicated test file

`tests/Feature/ReviewRequestAssetFoundationTest.php` — 6 tests, all passing:

1. `test_tenant_can_create_asset_for_own_location` — CRUD, QR payload generated
2. `test_tenant_cannot_create_asset_for_another_tenants_location` — AuthorizationException
3. `test_unsafe_wording_is_sanitized` — Blocklist enforcement + metadata flag
4. `test_qr_payload_contains_review_link` — QR payload structure and SVG data URI format
5. `test_duplicate_active_default_asset_is_handled_safely` — Old default deactivated, uniqueness enforced
6. `test_review_request_asset_resource_query_is_tenant_scoped` — Cross-tenant isolation

### Tests in other files that reference ReviewRequestAsset

- `GreplioLocationCascadeDeleteTest` — verifies assets are cascade-deleted with location
- `ReviewRequestCampaignTest` — campaign uses default asset link
- `ReviewRequestReviewLinkResolverTest` — asset link resolution in resolver
- `LocationScopedResourceAccessTest` — location scope filtering
- `GreplioPermissionVisibilityTest` — permission-based visibility
- `GreplioEmptyStatesTest` — empty state copy check
- `GreplioDemoSeederTest` — demo seeder creates 4 active assets
- `GreplioNavigationSmokeTest` — navigation label check
- `GreplioStagingSmokeTestCommandTest` — staging smoke test count
- `GreplioDocumentationPageTest` — docs page references
- `GreplioOnboardingUxTest` — onboarding UX references
- `LocationScopedPolicyTest` — policy enforcement per location
- `LocationScorecardServiceTest` — scorecard `qr_asset_exists` metric
- `GreplioBulkDeleteActionsTest` — bulk delete action presence
- `GreplioTenantOwnerDashboardAccessTest` — dashboard access check
- `GreplioTenantAccessAuditCommandTest` — access audit resource listing

### Test coverage gaps

- No test for the PDF download action (Filament action rendering)
- No test for the printable Blade view in isolation
- No test for edit/update flow
- No test for deactivation via status change (only via default toggle)
- No test for the "Email Signature Button" asset type specifically

## Current product gaps

These are observations only — no redesign implied:

1. **Manual review link entry is friction.** Users must find and paste their Google review
   URL. No auto-detection from Location profile data at asset creation time, even though
   the `ReviewRequestReviewLinkResolver` can synthesize Google review links from
   place_id/cid/snapshot data for campaigns.

2. **No QR preview in the form.** Users cannot see what the QR code will look like before
   saving.

3. **No downloadable PNG image.** Only PDF, and only one asset at a time. No batch export.

4. **No brand/location customization.** The PDF uses a generic DejaVu Sans font with no
   logo, color, or layout customization per asset type or location.

5. **No scan tracking.** QR codes point directly to the review link with no intermediate
   Greplio landing page, so scan counts cannot be measured.

6. **Compliance enforcement is limited to a blocklist.** There is no AI or semantic
   analysis of the custom message; users can bypass the blocklist with creative wording.
   The review link itself is not validated for Google TOS compliance.

7. **Default asset uniqueness is scoped to asset type.** It's technically possible to have
   one default Front Desk Sign and one default Table Tent for the same location, each with
   a different review link, which could be confusing.

8. **Unclear purpose of non-printable types.** "Email Signature Button" is listed as an
   asset type but there is no email signature integration — the QR code is just rendered
   inside a PDF like every other type.

9. **No print-ready layout differentiation.** All four asset types render the same PDF
   layout (centered page, no trim marks, no card-sized output).

10. **No public landing page.** The QR goes directly to Google, so Greplio has no
    opportunity to show branding, a thank-you message, or track the scan.

11. **No asset preview image in the list.** Users see text columns only — no thumbnail
    of the QR code or the printable asset.
