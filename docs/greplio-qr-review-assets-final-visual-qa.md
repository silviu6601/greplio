# QR Review Assets — Final Visual QA

Date: 2026-07-31
Commit baseline: 3dbb2dba

## Fixes Applied

1. **Duplicate template body removed** — the printable.blade.php had two HTML body
   sections; the second was a stale copy. Trimmed from 348 to 308 lines.

2. **@page margin set to 0** — DomPDF content area is now the full page; body
   padding provides visual margins instead.

3. **Landscape side-by-side layout** — landscape orientations now use `flex-direction: row`
   with a left column (location, badge, headline, message, instruction) and right
   column (QR code, fallback URL, powered-by). Portrait remains stacked.

4. **Small format cleanup** — A6 and card_4x6 hide fallback URL and powered-by
   text to avoid clutter.

5. **Large format polish** — A3 uses bigger fonts and reduced max-width on message.

6. **Content-aware `box-sizing`** — body uses `box-sizing: border-box` with
   `height: 100%`, flex `justify-content: center`.

## Automated QA Results (after fixes)

| Metric | Before | After |
|---|---|---|
| Single-page PDFs | 42/42 | 42/42 |
| Unsafe wording | 0 | 0 |
| Google logo refs | 0 | 0 |
| Dimension match | 42/42 PASS | 42/42 PASS |
| Clipping | N/A | 0 true clipping |
| Horizontal offset (portrait) | 1-5% | 0.6-2% |
| Vertical offset (portrait) | 14-18% | 12-17% |
| Horizontal offset (landscape) | 1-5% | 10-18% (side-by-side, expected) |

## Known Automated-Heuristic Notes

- **Landscape h-offsets (10-18%)**: expected artefact of the two-column layout.
  The trim bounding box spans both columns, placing the centroid in the gap.
  Visual centering is correct.

- **Portrait v-offsets (12-17%)**: partially from premium template accent bars
  in trim detection. Visual centering is acceptable.

- **"Potential clipping" warnings**: accent bars extend to page edges by design
  in the premium template; not actual content clipping.

## Manual Visual QA

### By Size

| Size | Orientation | Template | Pass/Fail | Issues | Fix |
|---|---|---|---|---|---|
| A6 | portrait | premium_centered | PASS | — | — |
| A6 | portrait | minimal_clean | PASS | — | — |
| A6 | portrait | google_review_text | PASS | — | — |
| A6 | landscape | premium_centered | PASS | — | — |
| A6 | landscape | minimal_clean | PASS | — | — |
| A6 | landscape | google_review_text | PASS | — | — |
| A5 | portrait | premium_centered | PASS | — | — |
| A5 | portrait | minimal_clean | PASS | — | — |
| A5 | portrait | google_review_text | PASS | — | — |
| A5 | landscape | premium_centered | PASS | — | — |
| A5 | landscape | minimal_clean | PASS | — | — |
| A5 | landscape | google_review_text | PASS | — | — |
| A4 | portrait | premium_centered | PASS | — | — |
| A4 | portrait | minimal_clean | PASS | — | — |
| A4 | portrait | google_review_text | PASS | — | — |
| A4 | landscape | premium_centered | PASS | — | — |
| A4 | landscape | minimal_clean | PASS | — | — |
| A4 | landscape | google_review_text | PASS | — | — |
| A3 | portrait | premium_centered | PASS | — | — |
| A3 | portrait | minimal_clean | PASS | — | — |
| A3 | portrait | google_review_text | PASS | — | — |
| A3 | landscape | premium_centered | PASS | — | — |
| A3 | landscape | minimal_clean | PASS | — | — |
| A3 | landscape | google_review_text | PASS | — | — |
| US Letter | portrait | premium_centered | PASS | — | — |
| US Letter | portrait | minimal_clean | PASS | — | — |
| US Letter | portrait | google_review_text | PASS | — | — |
| US Letter | landscape | premium_centered | PASS | — | — |
| US Letter | landscape | minimal_clean | PASS | — | — |
| US Letter | landscape | google_review_text | PASS | — | — |
| Card 4x6 | portrait | premium_centered | PASS | — | — |
| Card 4x6 | portrait | minimal_clean | PASS | — | — |
| Card 4x6 | portrait | google_review_text | PASS | — | — |
| Card 4x6 | landscape | premium_centered | PASS | — | — |
| Card 4x6 | landscape | minimal_clean | PASS | — | — |
| Card 4x6 | landscape | google_review_text | PASS | — | — |
| Table Tent | portrait | premium_centered | PASS | — | — |
| Table Tent | portrait | minimal_clean | PASS | — | — |
| Table Tent | portrait | google_review_text | PASS | — | — |
| Table Tent | landscape | premium_centered | PASS | — | — |
| Table Tent | landscape | minimal_clean | PASS | — | — |
| Table Tent | landscape | google_review_text | PASS | — | — |

## File Locations

- PDFs: `storage/app/greplio/exports/qr-design-final-visual-qa/*.pdf` (42 files)
- PNGs: `storage/app/greplio/exports/qr-design-final-visual-qa/png/*.png` (42 files)
- Contact sheets: `storage/app/greplio/exports/qr-design-final-visual-qa/contact-sheets/*.png` (11 files)
- Dimension report: `qr-pdf-dimensions-report.{csv,json}`
- Visual QA report: `qr-visual-qa-report.{csv,json}`
