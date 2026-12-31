# Provider status and request evidence (2026-12-31)

Account balance at check: 46.3452 USD (free `v3/appendix/user_data`).

Endpoint-specific live verification before the fresh cycle:

| Endpoint | Result | Cost | Evidence |
| --- | --- | --- | --- |
| `serp/google/autocomplete/live/advanced` (`stomatologie`, Iasi, ro, country Romania) | 200, 10 suggestions | 0.002 | ledger row |
| `keywords_data/google_ads/keywords_for_keywords/live` (`stomatologie`, RO/ro/Iasi) | `50301 3rd Party API Service Unavailable` | 0 | ledger row `provider_status_code=50301` |
| `keywords_data/google_ads/keywords_for_site/live` | `50301 3rd Party API Service Unavailable` | 0 | ledger row `provider_status_code=50301` |
| `serp/google/maps/task_post` | available; 27/27 tasks completed | 0.0162 | recovered results |

Official error codes used: `50301` is an external data-source outage (Google Ads); `50000` is an
internal provider error whose task can still complete; `20100` task created; `40601/40602` still queued.

The Google Ads keyword dataset remains unavailable at this time; that is the documented live-verification
blocker for fresh keyword expansion. Maps, autocomplete, business info and business updates are available.
