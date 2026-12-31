# Remaining limitations

- **DataForSEO Google Ads keyword outage (`50301`).** `search_volume`, `keywords_for_keywords` and
  `keywords_for_site` were unavailable during the clean run. Demand is recorded as unavailable, not
  zero. Re-run demand when the endpoint recovers.
- **DataForSEO Maps queue (`40601`).** The nine submitted Maps tasks for `dental clinic near me`
  have not been enqueued by the provider yet. The location cannot finish its first cycle until the
  scheduled recovery pass collects them. Nothing is repurchased.
- **DEV deployment lag.** The pushed branch is not yet visible on `dev.greplio.com`, so the new
  gap section was verified in the local running application and the existing journey on DEV, not
  the new section on DEV.
- **Authenticated admin capture** remains open (no admin credential available in this environment).
- **Independent review** is required before this package can advance; this is an implementation and
  evidence handoff, not self-acceptance.
