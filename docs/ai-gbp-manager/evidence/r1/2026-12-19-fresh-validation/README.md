# R1 fresh real-business functional validation

This folder contains the fresh, real-provider validation evidence for three
previously unseen US businesses. The reports were generated through the normal
public audit pipeline with genuine DataForSEO requests and genuine configured
AI generation. No manually constructed report was used.

## Revisions

- Starting branch head: `d3d4629b442c7bc53764dfd10aadb07f74ecd5bf`
- New testing-budget commit reviewed and merged:
  `5152d672bfe5f84be4651d2900a55f5175fc12f1`
- Final implementation commit: recorded in Git history after this evidence
  commit.

## Fresh businesses

| Business | Location | Category | Source report | Final report |
|---|---|---|---|---|
| Radiant Plumbing, Air Conditioning, & Electrical | Austin, TX | HVAC contractor | id 658 | id 661 |
| S & D Plumbing | Giddings, TX | Plumber | id 659 | id 662 |
| Terry Black's Barbecue | Austin, TX | Barbecue restaurant | id 660 | id 663 |

Each final report contains a self-contained HTML file, a matching PDF,
sanitized analytical JSON, desktop/mobile screenshots and section screenshots.

## Browser journey

`browser-journey/` shows the real logged-out journey: empty search,
autocomplete suggestions, selected business, audit generation, completed
report, expanded evidence, calculator interaction and the actual standalone
report CTA landing on `/register`.

## Budget

`BUDGET-VERIFICATION.md` records the effective shared `$100` development
ceiling and actual observed expenditure.

## Costs

`COSTS.md` separates DataForSEO spend, settled AI spend and worst-case failed
AI reservations.

## Test logs

`test-logs/prospect-intelligence.txt` is the full Prospect Intelligence budget
suite after the double-counting fix. `test-logs/budget-related.txt` is the
additional budget regression selection.
