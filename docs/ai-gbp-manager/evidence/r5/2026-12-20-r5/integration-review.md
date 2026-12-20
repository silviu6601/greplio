# R5 integration review notes

- Report measurement scope: corrected. Headline, per-keyword table, history
  and comparison now derive from one authoritative dated measurement per
  keyword/configuration.
- Ranking comparator: the `unchanged_cells` count key was previously
  overwritten with the list of unchanged cell ids. The list is now
  `unchanged_cell_ids` and `unchanged_cells` remains the count, so the UI and
  JSON both render movement correctly without truncation.
- Print materials: designed PNG export raised to 300-dpi-class resolution,
  business names wrap instead of truncating, and the QR-only PNG is separate.
- Photo upload: token consumption is now an atomic pending→uploading claim;
  failed storage restores the pending state; owner preview is permitted for
  uploaded and approved states without implying approval or publication.
- Weekly manager: due provider operations now have stable identities,
  eligibility, start/finish, result or failure reason, retry eligibility and
  cost, and run outside the cycle transaction.
- Remaining integration quality items (visual review, DEV deployment, Stripe
  test lifecycle, ARPU root cause) stay in BACKLOG.md.
