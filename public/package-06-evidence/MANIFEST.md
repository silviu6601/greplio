# Package 06 evidence manifest

## Implementation

- `app/Services/ContentManager/ContentManagerService.php` — authoritative content workflow.
- `app/Services/ContentManager/ContentDrafter.php` — AI Brain-managed drafting.
- `app/Services/ContentManager/ContentPolicyGuard.php` — deterministic safety checks.
- `app/Models/BusinessContentItem.php` — persisted content history and approval state.
- `app/Filament/Dashboard/Pages/ContentManager.php` — customer-facing Content Center.
- `database/migrations/2026_12_19_134808_create_business_content_items_table.php`

## Evidence

- `fresh-ai/abc-home-services-gbp-post.json` — genuine fresh DeepSeek Flash Google post draft.
- `fresh-ai/abc-home-services-website-article.json` — genuine fresh DeepSeek Flash website article draft.
- `provider-capability-matrix.json` — supported/unsupported provider operations.
- `browser/content-manager-demo.html` — portable rendered content review artifact.
- `browser/content-manager-demo-390.png` — mobile-width screenshot.
- `browser/content-manager-demo-1440.png` — desktop-width screenshot.
- `browser/content-center-390.png` — authenticated Content Center at 390px.
- `browser/content-center-1440.png` — authenticated Content Center at 1440px.

The `content-center-*` screenshots were captured from the real authenticated
Filament page in the shared DEV environment using a temporary development
account. That account and its demo tenant were removed immediately after
capture.

## Constraints

External Google Business Profile post, offer and event publishing remains
disabled and unverified. The portable HTML artifact is local review evidence,
not a claimed DEV deployment.
