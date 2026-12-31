# Clean reset — location 106

Command: `php artisan greplio:reset-location-research 106 --force`

## Before

| Record | Count |
| --- | --- |
| Growth opportunities | 42 |
| Growth opportunity decisions | 0 |
| Business actions | 79 |
| Business content items | 1 |
| Owner questions (business requests) | 15 |
| Business growth plans | 16 |
| Weekly manager cycles | 1 |
| Photo requests | 0 |
| Business facts | 46 |
| Active `intelligence.source_report` fact | 1 |
| Active `intelligence.analysis` fact | 1 |

## After

| Record | Count |
| --- | --- |
| Growth opportunities | 0 |
| Growth opportunity decisions | 0 |
| Business actions | 0 |
| Business content items | 0 |
| Owner questions (business requests) | 0 |
| Business growth plans | 0 |
| Weekly manager cycles | 0 |
| Photo requests | 0 |
| Business facts | 46 |
| Active `intelligence.source_report` fact | 0 |
| Active `intelligence.analysis` fact | 0 |

## Preserved

- Google connection: `connected` (`accounts/113955601912219533478/locations/5052982974503891187`).
- 46 business facts (identity, category, phone, website, search terms, provider observations).
- Owner confirmations and declines (`growth_opportunity_decisions` untouched; 0 rows for this
  location).
- Profile snapshots, profile audits, provider purchases, cost events, AI execution history and
  business assessments.
- 28 retained prospect reports for the same Google place id were archived by setting `revoked_at`;
  rows and evidence files remain for audit.

## Verification

- No other location shares this Google place id (`ChIJfx_KMpz7ykARATwionDgu34`).
- No outstanding paid provider tasks were found before the reset (7 purchases, all `completed`).
- Location 106 returned to `not_started`, then a new report (677) was created and ran from zero.
