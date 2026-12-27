# Business Profile Assessment Standard 1.7 (PROPOSED, not accepted)

The check registry below was generated from `config/profile_assessment.php` (version 1.6); the check list is unchanged in 1.7.
These are Greplio measurement weights, not Google ranking weights.

## Permanent rules (FINAL-CANDIDATE-02.3.1)

1. Customer acquisition comes first. The public report gives value before any connection.
2. Public and connected assessment are separate scopes of one engine. No connected score is shown without a genuine connected profile.
3. All nineteen areas are shown individually, in the permanent order, in the five-column table (cards on phones). Internal scoring groups never drive the layout.
4. Every row explains why it matters to customers.
5. Unknown is not failure. Not applicable is not unknown. No invented evidence, inflated score or duplicate deduction.
6. An area judged only on a narrower public question is never labelled Excellent.
7. Full-width headline, single column, numbered sections and rows, semantic colors.
8. Every business gets the same AI tasks. AI never sets weights or scores; unsupported output is rejected; external content is untrusted.
9. Ranking evidence is a genuine 10x10 sample. Provider cost is not capped arbitrarily.
10. Earlier report versions are preserved. Acceptance comes only from independent review.
11. Reply quality needs observed replies. A different phone number is a question, not a proven error. A service-area business is not asked to publish an address.
12. Listing images from Google Maps Platform are not downloaded or analysed.
13. The headline and priorities come from observed evidence, never from the score alone. No deficiency is invented.
14. A partly verified area is never shown as completely optimized. Coverage is weighted and labelled so.

## Version 1.7 rules (FINAL-CANDIDATE-02.3.2, proposed, not accepted)

No weight or point value changed from 1.6.

- Operating status: a review alleging closure or a disconnected phone is unconfirmed. Until the owner answers, contact, hours and booking rows read Needs confirmation, the score is marked On hold, and no review request, post or other outreach is suggested. Only the listing's own status is treated as established (`OperatingStatus`).
- Branch numbers: a phone number the website labels as another location is not compared with this listing (`WebsiteIdentity`).
- Search relevance: a search counts toward a weakness only if it shows buying intent for something the public evidence says the business offers. Excluded searches and their measurements stay visible. Ranking scans are never described as search demand (`SearchRelevance`).
- Services: services named on the business's own website are suggestions to confirm. A retailer whose website names repairs or trade-ins is assessed on services (`ServiceExtraction`).
- Reviews: themes are counted in the inspected sample only; recurring means three or more separate lower-rated reviews. Sensitive allegations go to a person. Unanswered reviews under a week old are not overdue (`ReviewIntelligence`).
- Drafts: a post or reply draft may not add an offer, accept an allegation or name a reviewer. Nothing is drafted for outreach while operating status is unconfirmed.
- Storage: prospect reports are kept in private storage and opened through expiring links. Pages with descriptions derived from listing images are not public.

## Eligibility and scope

Each check is classified before any business is assessed: PUBLIC_OBSERVABLE, PUBLIC_PARTIALLY_OBSERVABLE (a narrower documented question), CONNECTED_REQUIRED or OWNER_CONFIRMATION_REQUIRED.
Public scope scores only the first two. Connected scope scores every applicable check. Unreturned eligible public data stays UNKNOWN and stays in public coverage.

## Scoring

PASS 1, PARTIAL 0.5, FAIL 0. score = 100 x earned / assessed weight; coverage = 100 x assessed / applicable weight. A parent area in public scope counts only for its public share.

## Deduplication

One observation is deducted once. These checks are folded into another: reviews.new_90 into reviews.latest; posts.activity_90 into posts.latest; posts.consistency into posts.latest.
Checks reading the same observation as another are diagnostic.

## Category-capability registry
| Type | Category words | Features |
|---|---|---|
| dental_health | dentist, dental, clinic, doctor, hospital, medical, therapist, veterinar | Confirmed treatments, Appointment pathway, Accessibility, Verified credentials, Patient confidentiality, Regulated-content limits |
| hotel | hotel, motel, resort, inn | Amenities, Room and common-area photos, Booking destinations, Check-in and check-out, Offer posts are restricted for hotels |
| restaurant | restaurant, cafe, cafeteria, coffee, pizza, bakery, bar, diner | Menu, Dine-in, pickup and delivery, Ordering and reservations, Food photos, Dietary attributes, Service hours |
| automotive | auto, car , tire, mechanic | Repair services, Appointments, Facilities, Work photos |
| beauty | salon, barber, spa, beauty, nail | Treatment list, Appointment booking, Portfolio photos, Accessibility |
| home_services | handyman, plumber, electrician, contractor, roofing, locksmith, cleaning, painter, mover, landscap, heating, hvac | Service areas, Emergency availability, Specific repair services, Estimates, Work photos, Call or enquiry options |
| retail | store, shop, boutique, dealer, florist, supermarket | Product inventory, Product photos, Pickup or delivery, Payment options, Local inventory data |
| professional | lawyer, attorney, accountant, consultant, agency, advisor | Specializations, Enquiry or appointment pathway, Credentials, Service territory |

## Customer terminology
Met, Partly met, Not met, Not verified, Does not apply, Needs verification, Good so far, preliminary. No supplier, model, prompt or cost wording in customer pages.

## Recurring management (planned, not active)
| Area | Monitor | Possible today | Frequency | Draft | Publication | Verification |
|---|---|---|---|---|---|---|
| Business name and identity | Name and listing identity changes | Public re-check | Monthly | Recommended name | Not available in this prototype | Re-read the public listing |
| Business categories | Category changes and new relevant categories | Public re-check of the primary category | Quarterly | Category suggestion | Not available in this prototype | Re-read the public listing |
| Services | Service list against confirmed work | Owner confirmation only | Monthly | Service names and descriptions | Not available in this prototype | Connected profile read-back |
| Products | Catalogue accuracy | Owner confirmation only | Monthly | Product names and descriptions | Not available in this prototype | Connected or owner read-back |
| Keyword and search relevance | Customer search terms and demand | Keyword research exists | Monthly | Website and profile wording | Not available in this prototype | Same-scope research and ranking grid |
| Business description | Published description | Public re-check | Quarterly | Description from confirmed facts | Not available in this prototype | Re-read the public listing |
| Reviews and reputation | New reviews and unanswered reviews | Public review sample | Weekly | Reply drafts and neutral review requests | Not available in this prototype | Re-read public reviews |
| Phone and contact information | Listing and website contact details | Public re-check | Monthly | Correction list | Not available in this prototype | Re-read listing and website |
| Address and map accuracy | Address, map pin and business status | Public re-check | Monthly | Correction list | Not available in this prototype | Re-read the public listing |
| Service areas | Configured areas against real territory | Owner or connected only | Quarterly | Area list | Not available in this prototype | Connected profile read-back |
| Opening and special hours | Regular and holiday hours | Public re-check of regular hours | Weekly and before holidays | Holiday hours proposal | Not available in this prototype | Re-read the public listing |
| Photos and videos | New and missing photo subjects | Public sample without dates | Monthly | Photo request list | Not available in this prototype | Connected media read-back |
| Google posts, offers and events | Latest post and expired offers | Public post sample | Weekly | Post drafts from confirmed facts | Not available in this prototype | Re-read public posts |
| Website and landing pages | Important pages and enquiry links | Page loading only | Weekly | Page content suggestions | Not available in this prototype | Re-load the page |
| Booking, ordering and messaging | Action links | Page loading only | Weekly | Link suggestions | Not available in this prototype | Re-load the link |
| Business attributes | Attributes | Owner or connected only | Quarterly | Questions to confirm | Not available in this prototype | Connected profile read-back |
| Social media links | Social links | Website links only | Quarterly | Link list | Not available in this prototype | Re-load the link |
| Verification and profile integrity | Status, control and unexpected changes | Public claimed flag only | Weekly | Review notes | Not available in this prototype | Connected status read-back |
| Category-specific features | Which features apply | Category rules | On category change | Feature checklist | Not available in this prototype | Re-read the public listing |

## Monthly measurement
Kept separate: (A) profile score and completed work under one standard version, (B) same-scope 10×10 Maps grids, (C) authorized Google Performance counts (impressions are not unique customers; call clicks are not answered calls). Newly available evidence is reported as such, not as improvement.

## Official sources (read 2026-12-24)
| Key | Title | URL |
|---|---|---|
| G-RANK | Tips to improve your local ranking on Google - Google Business Profile Help | https://support.google.com/business/answer/7091 |
| G-GUIDE | Guidelines for representing your business on Google - Google Business Profile Help | https://support.google.com/business/answer/3038177 |
| G-STRENGTH | Manage your Profile Strength - Google Business Profile Help | https://support.google.com/business/answer/15691556 |
| G-INFO | Edit your Business Profile - Google Business Profile Help | https://support.google.com/business/answer/3039617 |
| G-CAT | Manage your business category - Google Business Profile Help | https://support.google.com/business/answer/7249669 |
| G-SERV | Manage your services on your Business Profile - Google Business Profile Help | https://support.google.com/business/answer/9455399 |
| G-PROD | About product editor - Google Business Profile Help | https://support.google.com/business/answer/9124203 |
| G-MENU | About the menu editor - Google Business Profile Help | https://support.google.com/business/answer/9455840 |
| G-AREA | Manage your service areas for service-area & hybrid businesses - Google Business Profile Help | https://support.google.com/business/answer/9157481 |
| G-REV | Tips to get more reviews - Google Business Profile Help | https://support.google.com/business/answer/3474122 |
| G-REVLINK | Create a Google link or QR code to request reviews - Google Business Profile Help | https://support.google.com/business/answer/16816815 |
| G-PHOTO | Manage your Business Profile photos & videos - Computer - Google Business Profile Help | https://support.google.com/business/answer/6103862 |
| G-BIZPHOTO | Tips for business-specific photos on your Business Profile - Google Business Profile Help | https://support.google.com/business/answer/6123536 |
| G-POST | Create & manage posts on your Business Profile - Google Business Profile Help | https://support.google.com/business/answer/7342169 |
| G-CONTENT | Business Profile photos, videos & posts content policy - Google Business Profile Help | https://support.google.com/business/answer/7213077 |
| G-ATTR | Manage your business attributes - Google Business Profile Help | https://support.google.com/business/answer/9049526 |
| G-SOCIAL | Manage your social media links - Google Business Profile Help | https://support.google.com/business/answer/13580646 |
| G-LINKS | Manage your local business links - Google Business Profile Help | https://support.google.com/business/answer/6218037 |
| G-MSG | Chat with customers from your Business Profile - Google Business Profile Help | https://support.google.com/business/answer/15013580 |
| API-INFO | REST Resource: locations  /  Google Business Profile APIs  /  Google for Developers | https://developers.google.com/my-business/reference/businessinformation/rest/v1/locations |
| API-MEDIA | REST Resource: accounts.locations.media  /  Google Business Profile APIs  /  Google for Developers | https://developers.google.com/my-business/reference/rest/v4/accounts.locations.media |
| API-POSTS | REST Resource: accounts.locations.localPosts  /  Google Business Profile APIs  /  Google for Developers | https://developers.google.com/my-business/reference/rest/v4/accounts.locations.localPosts |
| API-REVIEWS | Method: accounts.locations.reviews.list  /  Google Business Profile APIs  /  Google for Developers | https://developers.google.com/my-business/reference/rest/v4/accounts.locations.reviews/list |
| API-ACTIONS | REST Resource: locations.placeActionLinks  /  Google Business Profile APIs  /  Google for Developers | https://developers.google.com/my-business/reference/placeactions/rest/v1/locations.placeActionLinks |
| API-VOM | Method: locations.getVoiceOfMerchantState  /  Google Business Profile APIs  /  Google for Developers | https://developers.google.com/my-business/reference/verifications/rest/v1/locations/getVoiceOfMerchantState |
| API-PERF | Business Profile Performance API  /  Google Business Profile APIs  /  Google for Developers | https://developers.google.com/my-business/reference/performance/rest |
| API-INV | Overview of Inventories sub-API  /  Merchant API  /  Google for Developers | https://developers.google.com/merchant/api/guides/inventories/overview |
| API-SUNSET | Deprecation schedule  /  Google Business Profile APIs  /  Google for Developers | https://developers.google.com/my-business/content/sunset-dates |
| API-PLACES | Place Details (New)  /  Places API (New)  /  Google for Developers | https://developers.google.com/maps/documentation/places/web-service/place-details |
| P-INFO | How to collect data on Google My Business (GMB) profiles? – DataForSEO | https://dataforseo.com/help-center/how-to-collect-data-on-google-my-business-gmb-profiles |
| P-POSTS | Setting Google My Business Updates Tasks / Business Data API / DataForSEO | https://docs.dataforseo.com/v3/business_data-google-my_business_updates-task_post/ |
| P-REVIEWS | How to collect Google Reviews? – DataForSEO | https://dataforseo.com/help-center/collect-google-reviews |

## Areas and check registry

### 1. Business name and identity (`identity`)

Customers recognize the correct business.

| Check | Meaning | Public access | Scored |
|---|---|---|---|
| identity.name_exists | A business name is published | PUBLIC_OBSERVABLE | yes |
| identity.trading_name | The name is the real trading name | OWNER_CONFIRMATION_REQUIRED | yes |
| identity.identity_agreement | The name agrees with other identity evidence | PUBLIC_OBSERVABLE | diagnostic |
| identity.no_keywords | No inserted search keywords | PUBLIC_OBSERVABLE | yes |
| identity.no_service_list | No list of services in the name | PUBLIC_OBSERVABLE | diagnostic |
| identity.no_promotion | No promotional claims in the name | PUBLIC_OBSERVABLE | yes |
| identity.no_location_padding | No unnecessary address or place names | PUBLIC_OBSERVABLE | yes |
| identity.no_contact_details | No phone number or website in the name | PUBLIC_OBSERVABLE | yes |
| identity.public_consistency | Public identity sources do not conflict | PUBLIC_OBSERVABLE | yes |
| identity.duplicate_listing | Possible duplicate listings | PUBLIC_OBSERVABLE | diagnostic |

### 2. Business categories (`categories`)

Customers searching for your kind of work can find you.

| Check | Meaning | Public access | Scored |
|---|---|---|---|
| categories.primary_exists | A primary category is set | PUBLIC_OBSERVABLE | yes |
| categories.primary_accurate | The primary category matches the core business | PUBLIC_OBSERVABLE | yes |
| categories.specificity | No clearly more specific category fits | PUBLIC_OBSERVABLE | yes |
| categories.additional_coverage | Confirmed offerings are covered by additional categories | OWNER_CONFIRMATION_REQUIRED | yes |
| categories.additional_opportunity | Missing category opportunities | PUBLIC_OBSERVABLE | diagnostic |
| categories.no_irrelevant | No irrelevant additional category | PUBLIC_OBSERVABLE | yes |
| categories.offering_consistency | Categories agree with advertised offerings | PUBLIC_OBSERVABLE | yes |
| categories.category_features | Category-specific features identified | PUBLIC_OBSERVABLE | diagnostic |

### 3. Keyword and search relevance (`keywords`)

Nearby customers searching for your work can connect with you.

| Check | Meaning | Public access | Scored |
|---|---|---|---|
| keywords.intent_alignment | Offerings match customer search intent | PUBLIC_PARTIALLY_OBSERVABLE | yes |
| keywords.intent_distinction | Urgent, repair, installation and maintenance needs are distinguished | PUBLIC_PARTIALLY_OBSERVABLE | yes |
| keywords.core_covered | Important confirmed services are represented | PUBLIC_PARTIALLY_OBSERVABLE | yes |
| keywords.customer_terms | Uses the terms customers in your field use | PUBLIC_PARTIALLY_OBSERVABLE | yes |
| keywords.geographic | Relevant location is described | PUBLIC_OBSERVABLE | yes |
| keywords.natural | Language reads naturally | PUBLIC_OBSERVABLE | yes |
| keywords.no_stuffing | No excessive keyword insertion | PUBLIC_OBSERVABLE | yes |
| keywords.website_content | Website content supports priority searches | PUBLIC_PARTIALLY_OBSERVABLE | yes |

### 4. Services (`services`)

Customers see whether you do the exact job they need.

| Check | Meaning | Public access | Scored |
|---|---|---|---|
| services.feature_supported | The service feature applies to this business | PUBLIC_OBSERVABLE | diagnostic |
| services.exists | A service list is published | PUBLIC_PARTIALLY_OBSERVABLE | yes |
| services.listed_count | Number of listed services | PUBLIC_OBSERVABLE | diagnostic |
| services.core_coverage | Confirmed core services listed | OWNER_CONFIRMATION_REQUIRED | yes |
| services.commercial_coverage | Confirmed commercial services listed | OWNER_CONFIRMATION_REQUIRED | yes |
| services.clear_names | Service names are specific and clear | PUBLIC_PARTIALLY_OBSERVABLE | yes |
| services.descriptions | Services have useful descriptions | CONNECTED_REQUIRED | yes |
| services.pricing | Pricing is shown where appropriate | CONNECTED_REQUIRED | yes |
| services.grouping | Services are grouped sensibly | CONNECTED_REQUIRED | yes |
| services.no_duplicates | No duplicate services | PUBLIC_PARTIALLY_OBSERVABLE | yes |
| services.current | No outdated or inaccurate services | OWNER_CONFIRMATION_REQUIRED | yes |
| services.consistent | Services agree with your website and your answers | OWNER_CONFIRMATION_REQUIRED | yes |
| services.compliant | Service names follow content rules | PUBLIC_PARTIALLY_OBSERVABLE | yes |

### 5. Business description (`description`)

Customers quickly decide whether you are the right choice.

| Check | Meaning | Public access | Scored |
|---|---|---|---|
| description.exists | A description is published | PUBLIC_OBSERVABLE | yes |
| description.offering_clear | Explains the business clearly | PUBLIC_OBSERVABLE | yes |
| description.confirmed_offerings | Includes important confirmed offerings | PUBLIC_PARTIALLY_OBSERVABLE | yes |
| description.useful_information | Includes useful customer information | PUBLIC_OBSERVABLE | yes |
| description.location_context | Gives geographic context where appropriate | PUBLIC_OBSERVABLE | yes |
| description.differentiators | Includes genuine, supported differences | OWNER_CONFIRMATION_REQUIRED | yes |
| description.readable | Natural and readable | PUBLIC_OBSERVABLE | yes |
| description.no_superlatives | No unsupported superlatives | PUBLIC_OBSERVABLE | yes |
| description.compliant_content | No prohibited or misleading content | PUBLIC_OBSERVABLE | yes |
| description.length | Within 750 characters | PUBLIC_OBSERVABLE | yes |
| description.no_links | No web addresses or HTML | PUBLIC_OBSERVABLE | yes |
| description.consistent | Agrees with verified business facts | PUBLIC_PARTIALLY_OBSERVABLE | yes |

### 6. Reviews and reputation (`reviews`)

Customers feel confident choosing you.

| Check | Meaning | Public access | Scored |
|---|---|---|---|
| reviews.count | Review count against comparable businesses | PUBLIC_OBSERVABLE | yes |
| reviews.rating | Rating, adjusted for the number of reviews | PUBLIC_OBSERVABLE | yes |
| reviews.latest | Date of the newest accessible review | PUBLIC_OBSERVABLE | yes |
| reviews.new_30 | New reviews in 30 days | PUBLIC_OBSERVABLE | diagnostic |
| reviews.new_60 | New reviews in 60 days | PUBLIC_OBSERVABLE | diagnostic |
| reviews.new_90 | New reviews in 90 days | PUBLIC_OBSERVABLE | yes |
| reviews.consistency | Reviews arrive steadily | PUBLIC_OBSERVABLE | diagnostic |
| reviews.reply_coverage | Share of reviews with a reply | PUBLIC_OBSERVABLE | yes |
| reviews.unanswered | Unanswered reviews | PUBLIC_OBSERVABLE | diagnostic |
| reviews.reply_timing | Replies arrive promptly | PUBLIC_OBSERVABLE | yes |
| reviews.reply_quality | Replies are relevant and polite | PUBLIC_OBSERVABLE | yes |
| reviews.request_process | A neutral review request process is confirmed | OWNER_CONFIRMATION_REQUIRED | yes |
| reviews.praise_themes | Recurring praise | PUBLIC_OBSERVABLE | diagnostic |
| reviews.complaint_themes | Recurring complaints | PUBLIC_OBSERVABLE | diagnostic |

### 7. Phone and contact information (`phone`)

Contacting the right business is straightforward.

| Check | Meaning | Public access | Scored |
|---|---|---|---|
| phone.primary_method | A primary contact method is shown | PUBLIC_OBSERVABLE | yes |
| phone.primary_phone | A primary phone number is shown | PUBLIC_OBSERVABLE | yes |
| phone.website_match | Listing and website numbers match | PUBLIC_OBSERVABLE | yes |
| phone.no_conflicts | No conflicting contact details | PUBLIC_OBSERVABLE | diagnostic |
| phone.additional_numbers | Additional numbers | PUBLIC_OBSERVABLE | diagnostic |
| phone.format | Number is formatted correctly | PUBLIC_OBSERVABLE | yes |
| phone.location_specific | The number belongs to this location | OWNER_CONFIRMATION_REQUIRED | yes |
| phone.click_to_call | Website call link matches | PUBLIC_OBSERVABLE | yes |
| phone.messaging | Messaging option information | PUBLIC_OBSERVABLE | diagnostic |
| phone.confirmed_channel | Preferred contact channel confirmed | OWNER_CONFIRMATION_REQUIRED | yes |

### 8. Address and map accuracy (`address`)

Customers reach the correct location.

| Check | Meaning | Public access | Scored |
|---|---|---|---|
| address.address_available | Address shown where appropriate | PUBLIC_OBSERVABLE | yes |
| address.visit_suitability | The address is one customers can visit | OWNER_CONFIRMATION_REQUIRED | yes |
| address.location_type | Correct location type | OWNER_CONFIRMATION_REQUIRED | yes |
| address.complete | Address is complete | PUBLIC_OBSERVABLE | yes |
| address.website_match | Website shows the same address | PUBLIC_OBSERVABLE | yes |
| address.no_conflicts | No conflicting location details | PUBLIC_OBSERVABLE | diagnostic |
| address.pin | Map pin is correct | OWNER_CONFIRMATION_REQUIRED | yes |
| address.open_status | No closure conflicting with real status | PUBLIC_OBSERVABLE | yes |
| address.moved | Moved-business information | PUBLIC_OBSERVABLE | diagnostic |
| address.listing_identity | The audited listing is identified | PUBLIC_OBSERVABLE | yes |

### 9. Service areas (`service_areas`)

Customers see where you are available.

| Check | Meaning | Public access | Scored |
|---|---|---|---|
| service_areas.business_type | Business type configured correctly | OWNER_CONFIRMATION_REQUIRED | yes |
| service_areas.address_visibility | Address visibility suits the business type | OWNER_CONFIRMATION_REQUIRED | yes |
| service_areas.configured | Service areas are configured | CONNECTED_REQUIRED | yes |
| service_areas.confirmed_places | Cities or ZIP codes confirmed | OWNER_CONFIRMATION_REQUIRED | yes |
| service_areas.missing_areas | Relevant missing areas | PUBLIC_OBSERVABLE | diagnostic |
| service_areas.accurate | Coverage matches real territory | OWNER_CONFIRMATION_REQUIRED | yes |
| service_areas.website_consistency | Website states the same area | PUBLIC_PARTIALLY_OBSERVABLE | yes |
| service_areas.realistic | No unrealistic coverage claim | OWNER_CONFIRMATION_REQUIRED | yes |
| service_areas.compliant | Within Google service-area rules | OWNER_CONFIRMATION_REQUIRED | yes |

### 10. Opening and special hours (`hours`)

Customers know when you can serve them.

| Check | Meaning | Public access | Scored |
|---|---|---|---|
| hours.regular | Regular hours are shown | PUBLIC_OBSERVABLE | yes |
| hours.all_days | All days are stated | PUBLIC_OBSERVABLE | yes |
| hours.valid_times | Opening and closing times are consistent | PUBLIC_OBSERVABLE | yes |
| hours.split_shifts | Split shifts | PUBLIC_OBSERVABLE | diagnostic |
| hours.accurate | Times are accurate | OWNER_CONFIRMATION_REQUIRED | yes |
| hours.website_match | Website states the same hours | PUBLIC_OBSERVABLE | yes |
| hours.temporary_closure | Temporary closures are reflected | OWNER_CONFIRMATION_REQUIRED | yes |
| hours.holiday | Holiday and special hours maintained | CONNECTED_REQUIRED | yes |
| hours.seasonal | Seasonal hours maintained | CONNECTED_REQUIRED | yes |
| hours.additional_hours | Relevant additional hours | CONNECTED_REQUIRED | yes |
| hours.availability | Real availability confirmed | OWNER_CONFIRMATION_REQUIRED | yes |
| hours.emergency | Emergency availability separated from general hours | OWNER_CONFIRMATION_REQUIRED | yes |

### 11. Website and landing pages (`website`)

Interested visitors can turn into enquiries.

| Check | Meaning | Public access | Scored |
|---|---|---|---|
| website.exists | A website or destination is linked | PUBLIC_OBSERVABLE | yes |
| website.owned | The destination belongs to this business | PUBLIC_OBSERVABLE | yes |
| website.loads | It loads | PUBLIC_OBSERVABLE | yes |
| website.no_broken_pages | Important pages are not broken | PUBLIC_OBSERVABLE | yes |
| website.mobile_usable | Usable on a phone | PUBLIC_OBSERVABLE | yes |
| website.readable | Readable | PUBLIC_OBSERVABLE | yes |
| website.mobile_navigation | Mobile navigation works | PUBLIC_OBSERVABLE | yes |
| website.contact_visible | Contact and location are visible | PUBLIC_OBSERVABLE | diagnostic |
| website.call_link | Tap-to-call works | PUBLIC_OBSERVABLE | diagnostic |
| website.enquiry_path | Clear enquiry path | PUBLIC_OBSERVABLE | yes |
| website.booking_link | Booking link destination works | PUBLIC_OBSERVABLE | yes |
| website.offering_information | Relevant service or product information | PUBLIC_OBSERVABLE | yes |
| website.https | Uses HTTPS | PUBLIC_OBSERVABLE | yes |
| website.performance | Acceptable public performance | PUBLIC_OBSERVABLE | yes |

### 12. Photos and videos (`photos`)

Real pictures help customers judge your work.

| Check | Meaning | Public access | Scored |
|---|---|---|---|
| photos.quantity | Photo count against the suggested number for this kind of business | PUBLIC_OBSERVABLE | yes |
| photos.total_count | Total public photo count | PUBLIC_OBSERVABLE | diagnostic |
| photos.customer_uploads | Customer-uploaded photos | PUBLIC_OBSERVABLE | diagnostic |
| photos.latest_business_upload | Newest business-uploaded photo | CONNECTED_REQUIRED | yes |
| photos.activity_30 | Business uploads in 30 days | PUBLIC_OBSERVABLE | diagnostic |
| photos.activity_90 | Business uploads in 90 days | PUBLIC_OBSERVABLE | diagnostic |
| photos.category_coverage | Relevant photo subjects are covered | PUBLIC_OBSERVABLE | yes |
| photos.offering_photos | Photos show actual offerings | PUBLIC_OBSERVABLE | yes |
| photos.sharpness | Sharp and well lit | PUBLIC_OBSERVABLE | yes |
| photos.no_duplicates | No repeated images | PUBLIC_OBSERVABLE | yes |
| photos.videos | Useful videos | PUBLIC_OBSERVABLE | diagnostic |
| photos.real_business | Images look like the real business | PUBLIC_OBSERVABLE | yes |
| photos.relevant | No misleading or unrelated images | PUBLIC_OBSERVABLE | yes |
| photos.privacy | No privacy or content concerns | PUBLIC_OBSERVABLE | yes |
| photos.logo | A recognizable logo | PUBLIC_OBSERVABLE | yes |
| photos.cover | A relevant cover photo | PUBLIC_OBSERVABLE | yes |

### 13. Google posts, offers and events (`posts`)

Customers get current information and another reason to choose you.

| Check | Meaning | Public access | Scored |
|---|---|---|---|
| posts.latest | Newest live post | PUBLIC_OBSERVABLE | yes |
| posts.activity_90 | Posts in the last 90 days | PUBLIC_OBSERVABLE | yes |
| posts.activity_30 | Posts in the last 30 days | PUBLIC_OBSERVABLE | diagnostic |
| posts.activity_60 | Posts in the last 60 days | PUBLIC_OBSERVABLE | diagnostic |
| posts.post_types | Post types used | PUBLIC_OBSERVABLE | diagnostic |
| posts.consistency | Posts in each recent month | PUBLIC_OBSERVABLE | yes |
| posts.relevance | Relevant to confirmed offerings | PUBLIC_PARTIALLY_OBSERVABLE | yes |
| posts.important_offerings | Important offerings covered | PUBLIC_PARTIALLY_OBSERVABLE | yes |
| posts.useful | Useful text and pictures | PUBLIC_OBSERVABLE | yes |
| posts.accurate | Accurate content | PUBLIC_PARTIALLY_OBSERVABLE | yes |
| posts.in_date | No expired offer or event shown as current | PUBLIC_OBSERVABLE | yes |
| posts.not_repetitive | Not repetitive | PUBLIC_OBSERVABLE | yes |
| posts.compliant | Follows content rules | PUBLIC_OBSERVABLE | yes |
| posts.action_share | Posts offer a next step | PUBLIC_OBSERVABLE | yes |
| posts.link_destination | Post links go to the right place | PUBLIC_OBSERVABLE | yes |

### 14. Products (`products`)

Customers understand what they can buy from you.

| Check | Meaning | Public access | Scored |
|---|---|---|---|
| products.exists | A product catalogue is published | CONNECTED_REQUIRED | yes |
| products.total | Number of verified products | CONNECTED_REQUIRED | diagnostic |
| products.coverage | Important confirmed products listed | CONNECTED_REQUIRED | yes |
| products.names | Product names are accurate | CONNECTED_REQUIRED | yes |
| products.descriptions | Products have useful descriptions | CONNECTED_REQUIRED | yes |
| products.grouping | Products are grouped sensibly | CONNECTED_REQUIRED | yes |
| products.no_duplicates | No duplicate products | CONNECTED_REQUIRED | yes |
| products.current | No outdated products | CONNECTED_REQUIRED | yes |
| products.images | Products have relevant pictures | CONNECTED_REQUIRED | yes |
| products.price | Prices are accurate | CONNECTED_REQUIRED | yes |
| products.availability | Availability is accurate | CONNECTED_REQUIRED | yes |
| products.destination | Product links lead to the current page | CONNECTED_REQUIRED | yes |
| products.enquiry | Customers can see how to buy or ask | CONNECTED_REQUIRED | yes |
| products.compliant | Products follow content rules | CONNECTED_REQUIRED | yes |

### 15. Booking, ordering and messaging (`booking`)

Fewer steps between finding you and becoming a customer.

| Check | Meaning | Public access | Scored |
|---|---|---|---|
| booking.action_available | A relevant action is offered | PUBLIC_OBSERVABLE | yes |
| booking.action_type | The action type suits the business | PUBLIC_OBSERVABLE | yes |
| booking.preferred_link | Preferred action link set | PUBLIC_OBSERVABLE | diagnostic |
| booking.messaging | Supported messaging option | PUBLIC_OBSERVABLE | diagnostic |
| booking.correct_business | Right business | PUBLIC_OBSERVABLE | yes |
| booking.correct_location | Right location | PUBLIC_OBSERVABLE | yes |
| booking.accessible | Link loads | PUBLIC_OBSERVABLE | yes |
| booking.clear_journey | The customer journey is clear | PUBLIC_OBSERVABLE | yes |
| booking.not_expired | No expired transaction link | PUBLIC_OBSERVABLE | yes |
| booking.owner_suitability | Owner confirms the action suits the business | OWNER_CONFIRMATION_REQUIRED | yes |

### 16. Business attributes (`attributes`)

Practical questions are answered before customers contact you.

| Check | Meaning | Public access | Scored |
|---|---|---|---|
| attributes.discovered | Applicable attributes discovered | PUBLIC_OBSERVABLE | diagnostic |
| attributes.relevant_populated | Relevant attributes are filled in | PUBLIC_PARTIALLY_OBSERVABLE | yes |
| attributes.missing | Attributes worth confirming | PUBLIC_OBSERVABLE | diagnostic |
| attributes.accurate | Attributes are accurate (an accurate "No" counts) | OWNER_CONFIRMATION_REQUIRED | yes |
| attributes.consistent | Website agrees | PUBLIC_PARTIALLY_OBSERVABLE | yes |
| attributes.customer_fit | Useful for this kind of business | PUBLIC_PARTIALLY_OBSERVABLE | yes |

### 17. Social media links (`social`)

Customers find more genuine information about you.

| Check | Meaning | Public access | Scored |
|---|---|---|---|
| social.correct_account | Correct account | OWNER_CONFIRMATION_REQUIRED | yes |
| social.no_impostor | No incorrect or impersonating page | OWNER_CONFIRMATION_REQUIRED | yes |
| social.channels_identified | Existing channels identified | PUBLIC_OBSERVABLE | diagnostic |
| social.profile_links | Used channels are linked on the profile | OWNER_CONFIRMATION_REQUIRED | yes |
| social.accessible | Links load | PUBLIC_OBSERVABLE | yes |
| social.consistent_identity | Consistent public identity | OWNER_CONFIRMATION_REQUIRED | yes |

### 18. Category-specific features (`category_features`)

The assessment fits your kind of business.

| Check | Meaning | Public access | Scored |
|---|---|---|---|
| category_features.vertical | Business type determined | PUBLIC_OBSERVABLE | diagnostic |
| category_features.menu | Menu availability (scored under booking and ordering) | PUBLIC_OBSERVABLE | diagnostic |
| category_features.features | Applicable features (scored in their parent area) | PUBLIC_OBSERVABLE | diagnostic |

### 19. Verification and profile integrity (`integrity`)

Problems that stop customers finding you are noticed.

| Check | Meaning | Public access | Scored |
|---|---|---|---|
| integrity.identity_established | Profile identity established | PUBLIC_OBSERVABLE | diagnostic |
| integrity.verification | Verification status | PUBLIC_OBSERVABLE | diagnostic |
| integrity.merchant_control | Merchant control | PUBLIC_OBSERVABLE | diagnostic |
| integrity.ownership_conflict | Ownership conflicts | PUBLIC_OBSERVABLE | diagnostic |
| integrity.possible_duplicate | Possible duplicate profiles | PUBLIC_OBSERVABLE | diagnostic |
| integrity.confirmed_duplicate | Confirmed duplicate profiles | PUBLIC_OBSERVABLE | diagnostic |
| integrity.unexpected_changes | Unexpected changes | PUBLIC_OBSERVABLE | diagnostic |
| integrity.configured_published | Configured and published values differ | PUBLIC_OBSERVABLE | diagnostic |
| integrity.pending_edits | Pending edits | PUBLIC_OBSERVABLE | diagnostic |
| integrity.rejected_edits | Rejected changes | PUBLIC_OBSERVABLE | diagnostic |
| integrity.closure | Closure or relocation information | PUBLIC_OBSERVABLE | diagnostic |
| integrity.guideline_concern | Specific guideline concerns | PUBLIC_OBSERVABLE | diagnostic |

## Source capability matrix

See `evidence/assessment-1.6/source-matrix.md`.

## AI task definitions

See `evidence/assessment-1.6/ai-tasks.md`.

## Version history and monthly comparison

- 1.3: first 19-area draft. 1.4: atomic checks and AI tasks (02.2). 1.5: public and connected scopes, deduplication, integrity alerts, published-post states, website visits. 1.6 (02.3.1): contact, reply-quality, address and photo rules; evidence-based priorities and cross-section checks.
- Scores are comparable month to month only within the same standard version and scope, with coverage shown beside each. A change of version is a method change, not a business change.

## Business Growth Report: geographic intelligence (27 December 2026)

- The map radius is decided from what the business is (`config/growth_geography.php`, `GeographicScope`), before any ranking is read. Primary category decides; an additional category wins only when the business name also says it. Catering searches use the catering radius.
- Radius is the distance from the business to each edge of a square 10x10 grid (100 coordinates, spacing radius x 2/9, corners radius x 1.41). Desktop Google Maps, depth 20, English, identity by place id.
- The report states the measured area in miles and matches the stored geometry.
- A search keeps the radius it was first measured over. A new radius is a new baseline: old scans stay in use until every selected search is measured at the new one, then are kept under `baselines`.
- The wider area is measured for the three main searches, stored apart, and never mixed into report figures.
- Unavailable points are never zero, and nothing is extrapolated.
- Not used: population or business density (no reliable evidence held), owner-confirmed coverage (not collected from prospects), AI interpretation (rules suffice). A hidden service-area address is not shown; the grid centers on the listing position.

## Business Growth Report: commercial presentation

- The opening states what customers search for, where the business can improve, and what Greplio will do, in at most three benefits, each with its true availability.
- The free report is one point in time; ongoing management is described as planned where it is, and the $99 per month AI Manager as not yet purchasable.
- Strong businesses are told their strengths; no weakness is manufactured. Optimization score and search visibility stay separate.
- Early and final "create account" buttons keep the report attached; "Share by email" stays secondary.
