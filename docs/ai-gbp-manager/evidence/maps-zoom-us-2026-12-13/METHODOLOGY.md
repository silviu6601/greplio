# US Maps zoom comparison (13 December 2026)

18 live requests, $0.036. Query `Dental clinic in Chicago`, English, desktop/Windows, depth 20.
Subject: Downtown Dental - Loop (CID 1054801607554788687). Points: the business and about 1 km NW, NE, SW, SE.
`raw.json` holds the full responses; `zoom-us.php` made them; `analyse.py` summarises them (run it from this folder).

## Subject position (organic)
| Zoom | centre | NW | NE | SW | SE | centre, search_places off |
|---|---|---|---|---|---|---|
| 10 (current) | 4 | 3 | 11 | 6 | 3 | 3 |
| 14 | 1 | 8 | 9 | 4 | 3 | 1 |
| 17 | 3 | not found | not found | not found | no results | 4 |

Mean result overlap between points: 0.17 at 10z, 0.24 at 14z, 0.0 at 17z.

## Decision
Keep zoom 10. 17z returns 0-7 venues away from the centre. 14z is usable but gives different positions, and these single
requests do not show which is more accurate (the Romanian comparison saw one point move between 1 and 4 across requests).
Changing zoom would also stop new scans being compared with earlier ones. No setting was changed.
