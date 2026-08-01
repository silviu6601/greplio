# QR Review Assets — Visual Layout Fix Report

Date: 2026-08-01
Branch: visual-layout-fix (to be committed)

## Problems Found & Fixed

### 1. Unicode Font Rendering (Romanian Diacritics)
**Problem**: Minimal Clean template rendered "La Umbrelu?e" instead of "La Umbreluțe" when inspected via pdftotext.
**Root cause**: CSS `font-weight: 500` and `font-weight: 600` values caused DomPDF to fall back to the non-embedded base-14 font Times-Bold, which lacks Unicode support for Romanian diacritics (U+021B, U+0103).
**Fix**: Changed all `font-weight` values to only `normal` (400) and `bold` (700), which DomPDF maps correctly to the embedded DejaVuSans and DejaVuSans-Bold fonts.
**Verification**: All 8 targeted PDFs now embed only DejaVuSans fonts. pdftotext correctly extracts "La Umbreluțe" and "Berăria Veche".

### 2. CTA Hierarchy
**Problem**: Location name was the largest text element. "Review us on Google" was secondary.
**Fix**: CTA headline ("Review us on Google") is now the primary/largest text. Location name is smaller (reduced from ~24px to 16px for A4) and colored in muted gray (#64748b). Badge-pill sits between them when toggled on.

### 3. Fake Google "G" Icon Removed
**Problem**: The `google_review_text` template rendered a blue "G" character (`color: #4285f4`) inside `.badge-row`, imitating Google's brand mark.
**Fix**: Removed all `.g-icon`, `.badge-row`, `color: #4285f4` references. All templates now use only the `.badge-pill` with text "Review us on Google". The `google_review_text` template uses a slightly different pill shape (8px border-radius, gray border) but no fake logo.

### 4. Landscape Layout — CSS Tables Instead of Flexbox
**Problem**: Landscape used `display: flex; flex-direction: row; justify-content: space-evenly` which DomPDF renders unreliably — content appeared left-heavy with large blank right side.
**Fix**: Replaced all flexbox with CSS `display: table` / `display: table-cell` layout. Left column (location, badge, CTA, message, instruction) at 48-52% width, right column (QR, fallback URL, powered-by) at 48-52% width. Both cells use `vertical-align: middle`.

### 5. Portrait Vertical Centering
**Problem**: Content sat too high (vertical center ~30-38% from top).
**Fix**: Wrapped entire content in a CSS table with `display: table-cell; vertical-align: middle`. This ensures optically centered content regardless of DomPDF's flex limitations.

### 6. Minimal Clean Template
**Problem**: Thick teal QR frame (`background: $accentColor`) made it less minimal.
**Fix**: QR wrap now uses `border: 1px solid #e2e8f0` with transparent background. Subtle, clean framing.

### 7. Premium Centered Template
**Problem**: Accent bars too thick.
**Fix**: Reduced accent bar height from 5px to 4px (A4) and proportionally for other sizes.

### 8. QR Size Tuning
**Problem**: QR sizes produced weak A3 and awkward landscape.
**Fix**: Updated `ReviewRequestAssetPrintSize::qrSizeMm()`:
- A6/Card 4x6: 55mm → 52mm
- Table Tent: 55mm → 65mm
- A5: 75mm → 78mm
- A4: 100mm → 105mm
- A3: 140mm → 165mm

Added `qrSizeForOrientation()` that reduces QR by 12% in landscape to prevent overcrowding.

### 9. Tiny Format Cleanup
**Behavior preserved**: A6 and Card 4x6 still hide fallback URL and "Powered by Greplio" via CSS `display: none`.

### 10. Table Tent Layout
**Fix**: Table Tent landscape uses the same two-column table layout as other landscape sizes, ensuring balanced side-by-side composition.

## Files Changed

| File | Change |
|---|---|
| `resources/views/greplio/review-request-assets/printable.blade.php` | Complete rewrite: CSS tables, CTA hierarchy, font-weight fix, remove G icon, QR sizing |
| `app/Constants/ReviewRequestAssetPrintSize.php` | Updated QR size map, added `qrSizeForOrientation()` |
| `tests/Feature/ReviewRequestAssetFoundationTest.php` | Updated QR size assertions, added 8 new tests |

## Test Results

- **34 tests passed** (132 assertions)
- 8 new tests added covering: font embedding, diacritics, no fake G icon, CTA dedup, minimal clean frame, table layout, tiny format hiding, no Google logo images

## Targeted Verification Samples

Generated in `storage/app/greplio/exports/targeted-fix-verification/`:

| # | Sample | Times | Diacritics |
|---|---|---|---|
| 1 | beraria-veche__a4__portrait__minimal_clean__badge-off__url-on | OK | OK |
| 2 | beraria-veche__a6__portrait__minimal_clean__badge-off__url-off | OK | OK |
| 3 | beraria-veche__a3__portrait__premium_centered__badge-off__url-on | OK | OK |
| 4 | beraria-veche__card_4x6__landscape__premium_centered__badge-on__url-off | OK | OK |
| 5 | rooftop-at-exchange-place__a4__portrait__premium_centered__badge-on__url-on | OK | OK |
| 6 | rooftop-at-exchange-place__a4__landscape__premium_centered__badge-on__url-on | OK | OK |
| 7 | la-umbrelute__a6__portrait__premium_centered__badge-on__url-on | OK | OK |
| 8 | la-umbrelute__table_tent__landscape__google_review_text__badge-on__url-on | OK | OK |

All use only DejaVuSans fonts. No Times-font fallback.

## Accepted Behavior (Unchanged)

- Location auto-fills direct Google write-review URL from Google Place ID
- User can overwrite Review Link
- QR encodes Greplio `/r/{uuid}`, not Google directly
- Scan route records scan and redirects to review_link
- Active scan = 302, Inactive = 410, Unknown = 404
- PDF uses honest-feedback wording only
- No "5-star only" wording, no reward/incentive wording
- No Google logo image
- Badge uses text-only "Review us on Google"

## Full Matrix Results (2026-08-01)

Generated 672 combinations across 4 locations:
- Berăria Veche
- La Umbreluțe
- Rooftop Bars NYC
- RoofTop at Exchange Place

### Automated QA Results

| Metric | Result |
|---|---|
| Total PDFs | 672 |
| Generation errors | 0 |
| Font failures (Times font) | 0 |
| CTA duplicates | 0 |
| Tiny formats (A6/card) showing powered-by | 0 |
| Tiny formats (A6/card) showing fallback URL | 0 |
| Diacritics (Berăria/Umbreluțe) | All correct |

### Contact Sheets

Generated in `storage/app/greplio/exports/full-matrix-20260801-194159/contact-sheets/`:

| Sheet | Description |
|---|---|
| contact-a4-portrait-premium-centered-all-locations.png | All 4 locations A4 portrait premium centered |
| contact-beraria-a4-portrait-all-styles.png | Berăria Veche: all 3 template styles |
| contact-landscape-a4-premium-all-locations.png | All 4 locations A4 landscape |
| contact-a6-portrait-premium-all-locations.png | All 4 locations A6 portrait |
| contact-a3-portrait-premium-all-locations.png | All 4 locations A3 portrait |
| contact-table-tent-landscape-all.png | All table tent landscape variants |
| contact-la-umbrelute-a6-all.png | La Umbreluțe A6 all variants |
| contact-card-4x6-landscape.png | Card 4x6 landscape variants |

### Archive

`storage/app/greplio/exports/tenant-2-qr-review-assets-layout-fix-after-full-matrix-20260801-224804.zip` (528 MB)

Contains: 672 PDFs, 672 PNGs, 9 contact sheets, CSV/JSON reports, docs.
