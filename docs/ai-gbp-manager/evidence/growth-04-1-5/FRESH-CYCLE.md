# Fresh provider cycle — location 106 (2026-12-31)

Run `growth-04-1-5-fresh`, ceiling $1.00, three ranking keywords and three competitors, owner-approved.

## Result

- Market resolved Romania / RO / Iași / `ro`; category `Clinică de stomatologie`
  (`categories/gcid:dental_clinic`).
- `autocomplete` succeeded (10 suggestions). `keywords_for_keywords` and `keywords_for_site` failed with
  the provider's `50301` Google Ads outage and were recorded with that code, uncharged.
- 27 Maps tasks submitted asynchronously and all completed; 4 business-info reads and 3 business-update
  reads completed. Ledger: 37 rows, $0.0443.
- The first cycle recorded the three ranking measurements as pending (status `partial`, pending list), and
  the scheduled free recovery completed them. A later cycle collected the completed measurements with no
  new purchase; rankings advanced and the cycle ended `completed`.
- Customer screens updated automatically (verified on DEV): Keyword Research shows the RO market,
  Rankings/Competitors/Home render the refreshed data, Business Twin shows the resolved market and category.

## Blocker

Fresh Google Ads keyword expansion could not complete because the provider's Google Ads dataset returns
`50301 3rd Party API Service Unavailable`. The application recorded the failure with the numeric status
code, left demand intact, and demonstrated the recovery path with the Maps tasks. This external outage is
the explicit live-verification blocker for keyword expansion only.
