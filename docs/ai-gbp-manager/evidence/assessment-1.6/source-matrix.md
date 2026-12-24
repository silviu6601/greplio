# Source capability matrix (runtime status: six businesses, 2026-12-24)

| Field | Source | Request parameters | Returned fields | Of 6 with data | Status | Blank, empty and timestamp meaning |
|---|---|---|---|---|---|---|
| Category, address, phone, website | DataForSEO business info | place_id or cid, location, language | category, address, phone, url | 6 | RUNTIME_VERIFIED | null means not returned |
| Additional categories | DataForSEO business info | place_id or cid, location, language | additional_categories | 2 | PARTIALLY_AVAILABLE | null does not mean none |
| Services | DataForSEO business info | place_id or cid, location, language | services | 1 | PARTIALLY_AVAILABLE | null does not mean none |
| Description | DataForSEO business info | place_id or cid, location, language | description | 5 | PARTIALLY_AVAILABLE | null does not mean none |
| Attributes | DataForSEO business info | place_id or cid, location, language | attributes | 4 | PARTIALLY_AVAILABLE | absent attribute is unknown |
| Hours | DataForSEO business info | place_id or cid, location, language | work_time | 4 | PARTIALLY_AVAILABLE | no holiday hours |
| Total photo count | DataForSEO business info | place_id or cid, location, language | total_photos | 6 | RUNTIME_VERIFIED | count of all uploaders |
| Photo images | Google Places media | not requested | none | 0 | UNSUPPORTED | Maps Platform terms 3.2.3: no extraction or content creation from Maps content |
| Posts | DataForSEO business updates | place_id or cid, location, language, depth 20 | post_text, timestamp, links | 2 | PARTIALLY_AVAILABLE | empty list does not mean none; no status field |
| Reviews and replies | DataForSEO Google reviews | place_id or cid, location, language, newest 50 | timestamp, owner_answer, owner_timestamp | 6 | RUNTIME_VERIFIED | sample; edited reply dates can precede the review |
| Map rankings | DataForSEO Maps live | keyword, coordinate, depth 20 | rank_group | 6 | RUNTIME_VERIFIED | sampled positions, not traffic |
| Website and social links | Greplio read-only visit | listed website, phone viewport | pages, tel links, social links | 5 | RUNTIME_VERIFIED | single visit; blocked social pages stay unknown |
| Upload dates, media categories | Google Media API | connected location | createTime | 0 | DOCUMENTED_ONLY | 1970-01-01 is a placeholder and is rejected |
| Services, attributes, special hours, service areas | Google Business Information API | connected location | locations | 0 | DOCUMENTED_ONLY | configured values may differ from published |
| Post status | Google Local Posts API | connected location | state | 0 | DOCUMENTED_ONLY | only LIVE counts |
| Action links | Google Place Actions API | connected location | placeActionLinks | 0 | DOCUMENTED_ONLY |  |
| Verification and control | Google Verifications API | connected location | hasVoiceOfMerchant | 0 | DOCUMENTED_ONLY | public claimed flag is not verification |
| Interactions | Google Performance API | connected location | daily metrics | 0 | DOCUMENTED_ONLY | clicks are not sales |
| Products | Owner or Merchant Center | authorized inventory | products | 0 | UNSUPPORTED | no public source used |
