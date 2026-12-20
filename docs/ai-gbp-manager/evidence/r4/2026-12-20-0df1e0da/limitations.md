# R4 limitations

## Confirmed not performed this pass

- No real authenticated DEV browser session. Browser/visual acceptance remains pending independent review.
- No new genuine DataForSEO 10x10 scans. The 10x10 geometry is tested with isolated fixtures only; two real comparable 100-point scans are required before claiming ranking evidence.
- No real AI generation for R4 content/review features; existing managed AI paths were exercised by their existing tests, not by a new paid generation.
- No external Google write, review reply, post, offer, event, photo publication or customer message.

## Implementation gaps

- R4-04 secure scoped mobile upload link with expiry is not implemented; `ContentManager::requestPhoto` records the request but no upload URL is issued yet.
- R4-03 external publication statuses are not yet connected to a real provider read-back.

## Independently recomputable ranking result

Replaying retained 7x7 scans through `RankingComparisonService` at `0df1e0da`
produces 49 matched cells and 28 changed ranking cells, with 21 historical
coordinate pairs reconciled by the documented bounded one-to-one tolerance.
