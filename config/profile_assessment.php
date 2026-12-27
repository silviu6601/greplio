<?php

/*
 * Greplio Business Profile Assessment Standard 1.4 (PROPOSED - awaiting owner approval).
 * 19 assessment areas on top of the eleven parent weights of standard 1.3. These are Greplio
 * measurement weights, never Google ranking weights. 1.3 remains unchanged and accepted nowhere.
 * Change the version whenever a check, weight, rule or threshold changes.
 *
 * Criterion: [share of the area in percent, recommended improvement, [check => "label|rule|class|sources|flags"]].
 * Rules: bool, state, ratio, recency:{photos|posts}, age (review recency), flag (diagnostic, never scored).
 * Class: A Google requirement, B Google recommendation, C Greplio commercial standard,
 *        D evidence rule, E AI qualitative evaluation, F category-specific rule.
 * Flags: owner (needs owner-confirmed or connected evidence), ai (AI finding with validated evidence).
 * A criterion's weight is shared equally by its applicable checks.
 */
$area = fn (?string $parent, float $points, string $title, string $outcome, array $monitor, array $criteria): array => compact('parent', 'points', 'title', 'outcome', 'monitor', 'criteria');
// [what is monitored, can it be monitored today, frequency, Greplio can prepare a draft, publication, independent verification]
$watch = fn (string $what, string $can, string $frequency, string $draft, string $verify): array => compact('what', 'can', 'frequency', 'draft') + ['publish' => 'Not available in this prototype', 'verify' => $verify];

return [
    'version' => '1.7',
    'status' => 'proposed',
    // Greplio targets, not Google requirements.
    'review_activity_target_90_days' => 3,
    // An unanswered review younger than this has not yet had a reasonable chance of a reply.
    'reply_grace_days' => 7,
    // A reply within this many days counts as prompt.
    'reply_prompt_days' => 7,
    // Severity once an integrity concern is confirmed by the owner or a connected profile.
    'integrity_severity' => [
        'ownership_conflict' => 'critical', 'confirmed_duplicate' => 'critical', 'closure' => 'critical',
        'verification' => 'critical', 'merchant_control' => 'critical', 'guideline_concern' => 'critical',
        'possible_duplicate' => 'important', 'unexpected_changes' => 'important', 'configured_published' => 'important',
        'rejected_edits' => 'important', 'pending_edits' => 'informational', 'identity_established' => 'important',
    ],

    // Public report scope. Checks listed nowhere here are observable from public sources.
    'access' => [
        // Only an authorized profile can show these.
        'connected' => [
            'services.descriptions', 'services.pricing', 'services.grouping', 'photos.latest_business_upload', 'hours.holiday', 'hours.seasonal',
            'hours.additional_hours', 'service_areas.configured', 'products.*',
        ],
        // Public evidence can answer a narrower question, stated here.
        'partial' => [
            'services.exists' => 'Whether the public listing data returns a service list.',
            'services.clear_names' => 'Names in the publicly returned service list only.',
            'services.no_duplicates' => 'Duplicates in the publicly returned service list only.',
            'services.compliant' => 'Prices or phone numbers in publicly returned service names only.',
            'keywords.intent_alignment' => 'Services advertised on the website against what customers search for.',
            'keywords.intent_distinction' => 'Whether website wording separates repair, installation, emergency and maintenance work.',
            'keywords.core_covered' => 'Core services advertised on the website.',
            'keywords.customer_terms' => 'Customer terms used in public listing and website wording.',
            'keywords.website_content' => 'Public website content for advertised services.',
            'description.confirmed_offerings' => 'Whether the public description names services the website advertises.',
            'description.consistent' => 'Agreement between the public description and the website.',
            'posts.relevance' => 'Public posts against advertised services.',
            'posts.important_offerings' => 'Advertised services mentioned in public posts.',
            'posts.accurate' => 'Public posts against website statements.',
            'attributes.relevant_populated' => 'Attributes returned by public listing data.',
            'attributes.consistent' => 'Public attributes against website statements.',
            'attributes.customer_fit' => 'Whether publicly returned attributes answer customer questions.',
            'service_areas.website_consistency' => 'Area wording on the website only.',
        ],
    ],

    // When both fail, the second is the same deficiency and is not deducted again.
    'implied' => ['reviews.new_90' => 'reviews.latest', 'posts.activity_90' => 'posts.latest', 'posts.consistency' => 'posts.latest'],

    // Greplio target: Google suggests three photos of each relevant kind.
    'photo_targets' => ['home_services' => 6, 'restaurant' => 12, 'hotel' => 13, 'retail' => 12, 'dental_health' => 9, 'veterinary' => 9, 'beauty' => 9, 'automotive' => 9, 'professional' => 6, 'default' => 9],

    // Permanent customer-facing order.
    'order' => ['identity', 'categories', 'keywords', 'services', 'description', 'reviews', 'phone', 'address', 'service_areas', 'hours', 'website', 'photos', 'posts', 'products', 'booking', 'attributes', 'social', 'category_features', 'integrity'],

    'areas' => [
        'identity' => $area('contact', 2, 'Business name and identity', 'Customers recognize the correct business.', $watch('Name and listing identity changes', 'Public re-check', 'Monthly', 'Recommended name', 'Re-read the public listing'), [
            'authenticity' => [40, 'Confirm your real-world business name, as shown on your signage and website.', [
                'name_exists' => 'A business name is published|bool|A|G-GUIDE',
                'trading_name' => 'The name is the real business name|bool|A|G-GUIDE|owner',
                'identity_agreement' => 'The name agrees with other identity evidence|flag|C|G-GUIDE',
            ]],
            'guidelines' => [40, 'Use only your real business name, without services, places or contact details.', [
                'no_keywords' => 'No inserted search keywords|bool|A|G-GUIDE',
                'no_service_list' => 'No list of services in the name|flag|A|G-GUIDE',
                'no_promotion' => 'No promotional claims in the name|bool|A|G-GUIDE',
                'no_location_padding' => 'No unnecessary address or place names|bool|A|G-GUIDE',
                'no_contact_details' => 'No phone number or website in the name|bool|A|G-GUIDE',
            ]],
            'consistency' => [20, 'Use the same public identity on your listing and website.', [
                'public_consistency' => 'Public identity sources do not conflict|bool|C|G-GUIDE',
                'duplicate_listing' => 'Possible duplicate listings|flag|D|G-GUIDE',
            ]],
        ]),
        'categories' => $area('categories', 15, 'Business categories', 'Customers searching for your kind of work can find you.', $watch('Category changes and new relevant categories', 'Public re-check of the primary category', 'Quarterly', 'Category suggestion', 'Re-read the public listing'), [
            'primary' => [45, 'Set the primary category that names your main business.', [
                'primary_exists' => 'A primary category is set|bool|A|G-CAT',
                'primary_accurate' => 'The primary category matches the core business|state|E|G-CAT,G-GUIDE|ai',
            ]],
            'specificity' => [15, 'Choose the most specific category that is still accurate.', ['specificity' => 'No clearly more specific category fits|state|E|G-CAT|ai']],
            'additional' => [25, 'Add only categories for work you actually provide.', [
                'additional_coverage' => 'Confirmed offerings are covered by additional categories|state|B|G-CAT|owner',
                'additional_opportunity' => 'Missing category opportunities|flag|E|G-CAT',
            ]],
            'irrelevant' => [10, 'Remove categories that do not describe your business.', ['no_irrelevant' => 'No irrelevant additional category|state|A|G-GUIDE']],
            'consistency' => [5, 'Keep categories consistent with what you offer.', [
                'offering_consistency' => 'Categories agree with advertised offerings|state|E|G-CAT|ai',
                'category_features' => 'Category-specific features identified|flag|F|G-CAT',
            ]],
        ]),
        'services' => $area('services', 12, 'Services', 'Customers see whether you do the exact job they need.', $watch('Service list against confirmed work', 'Owner confirmation only', 'Monthly', 'Service names and descriptions', 'Connected profile read-back'), [
            'existence' => [10, 'Publish a service list.', [
                'feature_supported' => 'The service feature applies to this business|flag|F|G-SERV',
                'exists' => 'A service list is published|bool|B|G-SERV',
                'listed_count' => 'Number of listed services|flag|D|G-SERV',
            ]],
            'core' => [30, 'List every core job you confirm you do.', ['core_coverage' => 'Confirmed core services listed|ratio|C|G-SERV|owner']],
            'commercial' => [20, 'List the jobs that matter most to your business.', ['commercial_coverage' => 'Confirmed commercial services listed|ratio|C|G-SERV|owner']],
            'text' => [20, 'Use plain service names with a short description and price where appropriate.', [
                'clear_names' => 'Service names are specific and clear|state|C|G-SERV',
                'descriptions' => 'Services have useful descriptions|ratio|C|G-SERV',
                'pricing' => 'Pricing is shown where appropriate|state|C|G-SERV',
                'grouping' => 'Services are grouped sensibly|state|C|G-SERV',
            ]],
            'accuracy' => [15, 'Remove duplicated, outdated or inaccurate entries.', [
                'no_duplicates' => 'No duplicate services|bool|D|G-SERV',
                'current' => 'No outdated or inaccurate services|bool|A|G-GUIDE|owner',
                'consistent' => 'Services agree with your website and your answers|state|C|G-GUIDE|owner',
            ]],
            'compliance' => [5, 'Remove prices, phone numbers and prohibited text from service names.', ['compliant' => 'Service names follow content rules|bool|A|G-SERV']],
        ]),
        'products' => $area('products', 3, 'Products', 'Customers understand what they can buy from you.', $watch('Catalogue accuracy', 'Owner confirmation only', 'Monthly', 'Product names and descriptions', 'Connected or owner read-back'), [
            'existence' => [10, 'Publish your product catalogue.', [
                'exists' => 'A product catalogue is published|bool|B|G-PROD',
                'total' => 'Number of verified products|flag|D|G-PROD',
            ]],
            'coverage' => [25, 'List your important products.', ['coverage' => 'Important confirmed products listed|ratio|C|G-PROD|owner']],
            'text' => [20, 'Give each product an accurate name, description and group.', [
                'names' => 'Product names are accurate|state|C|G-PROD|owner',
                'descriptions' => 'Products have useful descriptions|ratio|C|G-PROD',
                'grouping' => 'Products are grouped sensibly|state|C|G-PROD',
                'no_duplicates' => 'No duplicate products|bool|D|G-PROD',
                'current' => 'No outdated products|bool|C|G-PROD|owner',
            ]],
            'images' => [15, 'Add a real picture to each product.', ['images' => 'Products have relevant pictures|ratio|C|G-PROD']],
            'pricing' => [15, 'Show accurate prices and availability.', [
                'price' => 'Prices are accurate|state|A|G-PROD|owner',
                'availability' => 'Availability is accurate|state|A|G-PROD,API-INV|owner',
            ]],
            'purchase' => [10, 'Show customers how to buy or ask.', [
                'destination' => 'Product links lead to the current page|ratio|C|G-PROD',
                'enquiry' => 'Customers can see how to buy or ask|state|C|G-PROD',
            ]],
            'compliance' => [5, 'Remove products that break content rules.', ['compliant' => 'Products follow content rules|bool|A|G-PROD']],
        ]),
        'keywords' => $area('keywords', 10, 'Keyword and search relevance', 'Nearby customers searching for your work can connect with you.', $watch('Customer search terms and demand', 'Keyword research exists', 'Monthly', 'Website and profile wording', 'Same-scope research and ranking grid'), [
            'intent' => [30, 'Confirm your offerings so customer searches can be matched to them.', [
                'intent_alignment' => 'Offerings match customer search intent|state|E|G-RANK|ai,owner',
                'intent_distinction' => 'Urgent, repair, installation and maintenance needs are distinguished|state|C|G-RANK|ai,owner',
            ]],
            'services' => [25, 'Cover each important confirmed service in plain words.', [
                'core_covered' => 'Important confirmed services are represented|state|C|G-RANK|owner',
                'customer_terms' => 'Uses the terms customers in your field use|state|E|G-RANK|ai,owner',
            ]],
            'geography' => [15, 'Say clearly which area you serve.', ['geographic' => 'Relevant location is described|state|C|G-RANK']],
            'language' => [15, 'Write titles and text for people, without keyword lists.', [
                'natural' => 'Language reads naturally|state|A|G-GUIDE',
                'no_stuffing' => 'No excessive keyword insertion|bool|A|G-GUIDE',
            ]],
            'website' => [15, 'Give each priority service real content on your website.', ['website_content' => 'Website content supports priority searches|state|E|G-RANK|ai,owner']],
        ]),
        'description' => $area('description', 10, 'Business description', 'Customers quickly decide whether you are the right choice.', $watch('Published description', 'Public re-check', 'Quarterly', 'Description from confirmed facts', 'Re-read the public listing'), [
            'existence' => [10, 'Add a business description.', ['exists' => 'A description is published|bool|B|G-STRENGTH,G-INFO']],
            'clarity' => [20, 'State plainly what your business does.', ['offering_clear' => 'Explains the business clearly|state|E|G-INFO|ai']],
            'offerings' => [25, 'Name your main confirmed services or products.', ['confirmed_offerings' => 'Includes important confirmed offerings|state|E|G-INFO|ai,owner']],
            'useful' => [15, 'Add the information a customer needs: area, differences you can support.', [
                'useful_information' => 'Includes useful customer information|state|C|G-INFO|ai',
                'location_context' => 'Gives geographic context where appropriate|state|C|G-INFO|ai',
                'differentiators' => 'Includes genuine, supported differences|state|C|G-INFO|ai,owner',
            ]],
            'language' => [15, 'Use natural, readable language.', ['readable' => 'Natural and readable|state|E|G-INFO|ai']],
            'compliance' => [15, 'Remove unsupported claims, links and promotions; stay within the length limit.', [
                'no_superlatives' => 'No unsupported superlatives|state|A|G-GUIDE',
                'compliant_content' => 'No prohibited or misleading content|state|A|G-GUIDE,G-INFO|ai',
                'length' => 'Within 750 characters|bool|A|G-INFO,API-INFO',
                'no_links' => 'No web addresses or HTML|bool|A|G-INFO',
                'consistent' => 'Agrees with verified business facts|state|C|G-GUIDE|owner',
            ]],
        ]),
        'reviews' => $area('reviews', 15, 'Reviews and reputation', 'Customers feel confident choosing you.', $watch('New reviews and unanswered reviews', 'Public review sample', 'Weekly', 'Reply drafts and neutral review requests', 'Re-read public reviews'), [
            'count' => [20, 'Ask real customers for honest reviews.', ['count' => 'Review count against comparable businesses|ratio|C|G-RANK']],
            'rating' => [15, 'Resolve recurring problems customers describe.', ['rating' => 'Rating, adjusted for the number of reviews|ratio|C|G-RANK']],
            'recency' => [15, 'Keep inviting customers so new reviews arrive.', ['latest' => 'Date of the newest accessible review|age|C|G-REV']],
            'activity' => [10, 'Invite every customer, steadily.', [
                'new_30' => 'New reviews in 30 days|flag|D|G-REV',
                'new_60' => 'New reviews in 60 days|flag|D|G-REV',
                'new_90' => 'New reviews in 90 days|ratio|C|G-REV',
                'consistency' => 'Reviews arrive steadily|flag|C|G-REV',
            ]],
            'replies' => [20, 'Reply to unanswered reviews.', [
                'reply_coverage' => 'Share of reviews with a reply|ratio|B|G-REV,G-RANK',
                'unanswered' => 'Unanswered reviews|flag|D|G-REV',
            ]],
            'timing' => [5, 'Reply within a few days.', ['reply_timing' => 'Replies arrive promptly|ratio|C|G-REV']],
            'quality' => [10, 'Write short, personal, polite replies.', ['reply_quality' => 'Replies are relevant and polite|state|E|G-REV|ai']],
            'requests' => [5, 'Use a neutral review request with every customer.', [
                'request_process' => 'A neutral review request process is confirmed|bool|B|G-REV,G-REVLINK|owner',
                'praise_themes' => 'Recurring praise|flag|E|G-REV',
                'complaint_themes' => 'Recurring complaints|flag|E|G-REV',
            ]],
        ]),
        'phone' => $area('contact', 4, 'Phone and contact information', 'Contacting the right business is straightforward.', $watch('Listing and website contact details', 'Public re-check', 'Monthly', 'Correction list', 'Re-read listing and website'), [
            'primary' => [25, 'Show the phone number you answer.', [
                'primary_method' => 'A primary contact method is shown|bool|B|G-STRENGTH',
                'primary_phone' => 'A primary phone number is shown|bool|B|G-GUIDE',
            ]],
            'consistency' => [30, 'Use the same number on your listing and website.', [
                'website_match' => 'Listing and website numbers match|state|C|G-GUIDE',
                'no_conflicts' => 'No conflicting contact details|flag|C|G-GUIDE',
                'additional_numbers' => 'Additional numbers|flag|D|G-GUIDE',
                'format' => 'Number is formatted correctly|bool|D|G-GUIDE',
            ]],
            'location' => [20, 'Use a number that reaches this location.', ['location_specific' => 'The number belongs to this location|bool|A|G-GUIDE|owner']],
            'links' => [15, 'Make your number tappable on your website.', [
                'click_to_call' => 'Website has a working tap-to-call link|bool|C|G-GUIDE',
                'messaging' => 'Messaging option information|flag|D|G-MSG',
            ]],
            'owner' => [10, 'Confirm your preferred contact channel.', ['confirmed_channel' => 'Preferred contact channel confirmed|bool|D|G-GUIDE|owner']],
        ]),
        'address' => $area('contact', 3, 'Address and map accuracy', 'Customers reach the correct location.', $watch('Address, map pin and business status', 'Public re-check', 'Monthly', 'Correction list', 'Re-read the public listing'), [
            'display' => [25, 'Show your address only if customers visit it.', [
                'address_available' => 'Address shown where appropriate|bool|A|G-GUIDE,G-AREA',
                'visit_suitability' => 'The address is one customers can visit|bool|A|G-AREA|owner',
                'location_type' => 'Correct location type|bool|A|G-AREA|owner',
            ]],
            'completeness' => [20, 'Complete the street, city, state and ZIP code.', ['complete' => 'Address is complete|bool|A|G-GUIDE']],
            'consistency' => [25, 'Use one address on your listing and website.', [
                'website_match' => 'Website shows the same address|bool|C|G-GUIDE',
                'no_conflicts' => 'No conflicting location details|flag|C|G-GUIDE',
            ]],
            'map' => [15, 'Check the map pin position.', ['pin' => 'Map pin is correct|bool|C|G-GUIDE|owner']],
            'status' => [15, 'Keep open, closed and moved status accurate.', [
                'open_status' => 'No closure conflicting with real status|bool|A|G-INFO',
                'moved' => 'Moved-business information|flag|D|G-INFO',
                'listing_identity' => 'The audited listing is identified|bool|D|G-GUIDE',
            ]],
        ]),
        'service_areas' => $area('contact', 3, 'Service areas', 'Customers see where you are available.', $watch('Configured areas against real territory', 'Owner or connected only', 'Quarterly', 'Area list', 'Connected profile read-back'), [
            'type' => [25, 'Set up your profile as a storefront, service-area or hybrid business, whichever is true.', ['business_type' => 'Business type configured correctly|bool|A|G-AREA|owner']],
            'visibility' => [20, 'Hide the address if customers never visit.', ['address_visibility' => 'Address visibility suits the business type|bool|A|G-AREA|owner']],
            'coverage' => [25, 'List the cities or ZIP codes you really serve.', [
                'configured' => 'Service areas are configured|bool|B|G-AREA',
                'confirmed_places' => 'Cities or ZIP codes confirmed|bool|D|G-AREA|owner',
                'missing_areas' => 'Relevant missing areas|flag|C|G-AREA',
            ]],
            'accuracy' => [20, 'Keep areas consistent with your website and real travel range.', [
                'accurate' => 'Coverage matches real territory|bool|A|G-AREA|owner',
                'website_consistency' => 'Website states the same area|state|C|G-AREA',
                'realistic' => 'No unrealistic coverage claim|bool|A|G-AREA|owner',
            ]],
            'guideline' => [10, 'Follow the service-area rules, including the 20-area limit.', ['compliant' => 'Within Google service-area rules|bool|A|G-AREA|owner']],
        ]),
        'hours' => $area('hours', 5, 'Opening and special hours', 'Customers know when you can serve them.', $watch('Regular and holiday hours', 'Public re-check of regular hours', 'Weekly and before holidays', 'Holiday hours proposal', 'Re-read the public listing'), [
            'regular' => [35, 'Publish your real weekly hours.', [
                'regular' => 'Regular hours are shown|bool|B|G-RANK',
                'all_days' => 'All days are stated|state|C|G-INFO',
                'valid_times' => 'Opening and closing times are consistent|bool|D|G-INFO',
                'split_shifts' => 'Split shifts|flag|D|G-INFO',
            ]],
            'accuracy' => [25, 'Confirm the hours and use the same ones on your website.', [
                'accurate' => 'Times are accurate|bool|A|G-GUIDE|owner',
                'website_match' => 'Website states the same hours|state|C|G-GUIDE',
                'temporary_closure' => 'Temporary closures are reflected|bool|A|G-INFO|owner',
            ]],
            'special' => [20, 'Add holiday and special hours.', [
                'holiday' => 'Holiday and special hours maintained|state|B|G-RANK,G-INFO|owner',
                'seasonal' => 'Seasonal hours maintained|state|B|G-INFO|owner',
            ]],
            'additional' => [10, 'Add delivery, pickup or other hours where they apply.', ['additional_hours' => 'Relevant additional hours|state|F|G-INFO|owner']],
            'confirmed' => [10, 'Confirm when you are really available, including emergencies.', [
                'availability' => 'Real availability confirmed|bool|D|G-GUIDE|owner',
                'emergency' => 'Emergency availability separated from general hours|bool|C|G-GUIDE|owner',
            ]],
        ]),
        'photos' => $area('photos', 7, 'Photos and videos', 'Real pictures help customers judge your work.', $watch('New and missing photo subjects', 'Public sample without dates', 'Monthly', 'Photo request list', 'Connected media read-back'), [
            'quantity' => [20, 'Add real photos of the things customers want to see.', [
                'quantity' => 'Photo count against the suggested number for this kind of business|ratio|C|G-BIZPHOTO',
                'total_count' => 'Total public photo count|flag|D|G-PHOTO',
                'customer_uploads' => 'Customer-uploaded photos|flag|D|G-PHOTO',
            ]],
            'recency' => [20, 'Add a recent photo of your work each month.', [
                'latest_business_upload' => 'Newest business-uploaded photo|recency:photos|C|API-MEDIA',
                'activity_30' => 'Business uploads in 30 days|flag|D|API-MEDIA',
                'activity_90' => 'Business uploads in 90 days|flag|D|API-MEDIA',
            ]],
            'coverage' => [20, 'Photograph the subjects customers want to see for your business.', [
                'category_coverage' => 'Relevant photo subjects are covered|state|F|G-BIZPHOTO|ai',
                'offering_photos' => 'Photos show actual offerings|state|C|G-BIZPHOTO|ai',
            ]],
            'quality' => [15, 'Use sharp, well-lit photos without repeats.', [
                'sharpness' => 'Sharp and well lit|state|E|G-PHOTO|ai',
                'no_duplicates' => 'No repeated images|state|E|G-PHOTO|ai',
                'videos' => 'Useful videos|flag|C|G-PHOTO',
            ]],
            'authenticity' => [15, 'Replace generic images with pictures of your own business.', [
                'real_business' => 'Images look like the real business|state|E|G-PHOTO|ai',
                'relevant' => 'No misleading or unrelated images|state|A|G-CONTENT|ai',
                'privacy' => 'No privacy or content concerns|state|A|G-CONTENT|ai',
            ]],
            'identity' => [10, 'Add your logo and a cover photo.', [
                'logo' => 'A recognizable logo|bool|B|G-PHOTO',
                'cover' => 'A relevant cover photo|bool|B|G-PHOTO',
            ]],
        ]),
        'posts' => $area('posts', 5, 'Google posts, offers and events', 'Customers get current information and another reason to choose you.', $watch('Latest post and expired offers', 'Public post sample', 'Weekly', 'Post drafts from confirmed facts', 'Re-read public posts'), [
            'recency' => [25, 'Publish a current update.', ['latest' => 'Newest live post|recency:posts|C|G-POST']],
            'activity' => [20, 'Publish about one useful post a month.', [
                'activity_90' => 'Posts in the last 90 days|ratio|C|G-POST',
                'activity_30' => 'Posts in the last 30 days|flag|D|G-POST',
                'activity_60' => 'Posts in the last 60 days|flag|D|G-POST',
                'post_types' => 'Post types used|flag|D|G-POST',
            ]],
            'consistency' => [15, 'Post steadily rather than all at once.', ['consistency' => 'Posts in each recent month|ratio|C|G-POST']],
            'relevance' => [20, 'Write about services and products you really offer.', [
                'relevance' => 'Relevant to confirmed offerings|state|E|G-POST|ai,owner',
                'important_offerings' => 'Important offerings covered|state|C|G-POST|ai,owner',
            ]],
            'quality' => [10, 'Keep posts accurate, useful and in date.', [
                'useful' => 'Useful text and pictures|state|E|G-POST|ai',
                'accurate' => 'Accurate content|state|A|G-CONTENT|ai,owner',
                'in_date' => 'No expired offer or event shown as current|bool|C|G-POST',
                'not_repetitive' => 'Not repetitive|state|C|G-POST|ai',
                'compliant' => 'Follows content rules|state|A|G-CONTENT|ai',
            ]],
            'actions' => [10, 'Add a suitable next step to each post.', [
                'action_share' => 'Posts offer a next step|ratio|C|G-POST',
                'link_destination' => 'Post links go to the right place|state|C|G-POST',
            ]],
        ]),
        'website' => $area('contact', 3, 'Website and landing pages', 'Interested visitors can turn into inquiries.', $watch('Important pages and inquiry links', 'Page loading only', 'Weekly', 'Page content suggestions', 'Re-load the page'), [
            'destination' => [30, 'Link a website or destination that belongs to this business and loads.', [
                'exists' => 'A website or destination is linked|bool|C|G-INFO',
                'owned' => 'The destination belongs to this business|bool|A|G-GUIDE',
                'loads' => 'It loads|bool|C|G-GUIDE',
                'no_broken_pages' => 'Important pages are not broken|bool|C|G-GUIDE',
            ]],
            'mobile' => [20, 'Make the site easy to use on a phone.', [
                'mobile_usable' => 'Usable on a phone|state|C|G-GUIDE',
                'readable' => 'Readable|state|C|G-GUIDE',
                'mobile_navigation' => 'Mobile navigation works|state|C|G-GUIDE',
            ]],
            'enquiry' => [25, 'Make calling, booking or asking obvious.', [
                'contact_visible' => 'Contact and location are visible|flag|C|G-GUIDE',
                'call_link' => 'Tap-to-call works|flag|C|G-GUIDE',
                'enquiry_path' => 'Clear inquiry path|state|E|G-GUIDE|ai',
                'booking_link' => 'Booking link destination works|bool|C|G-LINKS',
            ]],
            'information' => [15, 'Describe your services or products on the site.', ['offering_information' => 'Relevant service or product information|state|E|G-RANK|ai']],
            'technical' => [10, 'Keep the site secure and fast to load.', [
                'https' => 'Uses HTTPS|bool|C|G-GUIDE',
                'performance' => 'Acceptable public performance|state|C|G-GUIDE',
            ]],
        ]),
        'booking' => $area('actions', 1.5, 'Booking, ordering and messaging', 'Fewer steps between finding you and becoming a customer.', $watch('Action links', 'Page loading only', 'Weekly', 'Link suggestions', 'Re-load the link'), [
            'available' => [40, 'Offer the action customers expect: call, quote, booking or order.', [
                'action_available' => 'A relevant action is offered|bool|C|G-LINKS',
                'action_type' => 'The action type suits the business|state|F|G-LINKS',
                'preferred_link' => 'Preferred action link set|flag|D|API-ACTIONS',
                'messaging' => 'Supported messaging option|flag|D|G-MSG',
            ]],
            'destination' => [30, 'Point every action to the right business and location.', [
                'correct_business' => 'Right business|bool|A|G-LINKS',
                'correct_location' => 'Right location|bool|A|G-LINKS',
                'accessible' => 'Link loads|bool|C|G-LINKS',
            ]],
            'usefulness' => [20, 'Make the next step clear.', ['clear_journey' => 'The customer journey is clear|state|E|G-LINKS|ai']],
            'current' => [10, 'Remove expired links and confirm what is current.', [
                'not_expired' => 'No expired transaction link|bool|C|G-LINKS',
                'owner_suitability' => 'Owner confirms the action suits the business|bool|D|G-LINKS|owner',
            ]],
        ]),
        'attributes' => $area('actions', 1, 'Business attributes', 'Practical questions are answered before customers contact you.', $watch('Attributes', 'Owner or connected only', 'Quarterly', 'Questions to confirm', 'Connected profile read-back'), [
            'completion' => [40, 'Confirm the attributes that matter to your customers.', [
                'discovered' => 'Applicable attributes discovered|flag|D|G-ATTR',
                'relevant_populated' => 'Relevant attributes are filled in|ratio|B|G-ATTR,G-RANK|owner',
                'missing' => 'Attributes worth confirming|flag|C|G-ATTR',
            ]],
            'accuracy' => [40, 'Correct any attribute that is not true.', [
                'accurate' => 'Attributes are accurate (an accurate "No" counts)|bool|A|G-ATTR|owner',
                'consistent' => 'Website agrees|state|C|G-ATTR|owner',
            ]],
            'usefulness' => [20, 'Fill in accessibility, payment and service options customers look for.', ['customer_fit' => 'Useful for this kind of business|state|F|G-ATTR|owner']],
        ]),
        'social' => $area('actions', 0.5, 'Social media links', 'Customers find more genuine information about you.', $watch('Social links', 'Website links only', 'Quarterly', 'Link list', 'Re-load the link'), [
            'identity' => [40, 'Link only accounts that are yours.', [
                'correct_account' => 'Correct account|bool|B|G-SOCIAL|owner',
                'no_impostor' => 'No incorrect or impersonating page|bool|A|G-SOCIAL|owner',
            ]],
            'represented' => [30, 'Add the channels you actually use.', [
                'channels_identified' => 'Existing channels identified|flag|D|G-SOCIAL',
                'profile_links' => 'Used channels are linked on the profile|bool|B|G-SOCIAL|owner',
            ]],
            'current' => [30, 'Remove dead or outdated links.', [
                'accessible' => 'Links load|bool|C|G-SOCIAL',
                'consistent_identity' => 'Consistent public identity|bool|C|G-SOCIAL|owner',
            ]],
        ]),
        'integrity' => $area(null, 0, 'Verification and profile integrity', 'Problems that stop customers finding you are noticed.', $watch('Status, control and unexpected changes', 'Public claimed flag only', 'Weekly', 'Review notes', 'Connected status read-back'), [
            'flags' => [100, 'Review this item before changing anything.', [
                'identity_established' => 'Profile identity established|flag|D|G-GUIDE',
                'verification' => 'Verification status|flag|A|API-VOM',
                'merchant_control' => 'Merchant control|flag|D|API-VOM',
                'ownership_conflict' => 'Ownership conflicts|flag|D|API-VOM',
                'possible_duplicate' => 'Possible duplicate profiles|flag|D|G-GUIDE',
                'confirmed_duplicate' => 'Confirmed duplicate profiles|flag|D|G-GUIDE',
                'unexpected_changes' => 'Unexpected changes|flag|D|API-INFO',
                'configured_published' => 'Configured and published values differ|flag|D|API-INFO',
                'pending_edits' => 'Pending edits|flag|D|API-INFO',
                'rejected_edits' => 'Rejected changes|flag|D|API-INFO',
                'closure' => 'Closure or relocation information|flag|D|G-INFO',
                'guideline_concern' => 'Specific guideline concerns|flag|A|G-GUIDE',
            ]],
        ]),
        'category_features' => $area(null, 0, 'Category-specific features', 'The assessment fits your kind of business.', $watch('Which features apply', 'Category rules', 'On category change', 'Feature checklist', 'Re-read the public listing'), [
            'registry' => [100, 'Confirm the features that apply to your business.', [
                'vertical' => 'Business type determined|flag|F|G-CAT',
                'menu' => 'Menu availability (scored under booking and ordering)|flag|F|G-MENU',
                'features' => 'Applicable features (scored in their parent area)|flag|F|G-CAT',
            ]],
        ]),
    ],
    // Category-capability registry. Words are matched in the lower-case category; first match wins.
    // Specific services recognized on a business's own website (regular expressions, matched case-insensitively).
    'service_terms' => [
        'home_services' => [
            'TV mounting' => 'mounting (your |a )?tv|tv mount', 'Tiling' => '\\btil(e|ing)\\b', 'Carpentry' => 'carpentry', 'Plumbing repairs' => 'plumbing|leaks|pipes',
            'Electrical work' => 'electrical|rewiring', 'Heating and air conditioning' => 'hvac|air conditioning', 'Painting' => '\\bpaint(ing)?\\b', 'Drywall repair' => 'drywall',
            'Furniture assembly' => 'furniture assembly|assembl(e|ing) furniture', 'Property maintenance' => 'property maintenance|regular maintenance', 'Construction and renovation' => 'construction|renovation|remodel', 'Mechanical repairs' => 'mechanical repair', 'Installation' => '\\binstall(ation)?\\b', 'Project management' => 'project management', 'Apartment repair' => 'apartment repair',
        ],
        'dental_health' => [
            'Dental implants' => 'implants?\\b', 'Emergency dentistry' => 'emergency dent', 'Cosmetic dentistry' => 'cosmetic', 'Teeth whitening' => 'whitening',
            'Veneers' => 'veneer', 'Crowns' => '\\bcrowns?\\b', 'Root canal treatment' => 'root canal', 'Cleanings and checkups' => 'teeth cleaning|cleanings', 'Invisalign' => 'invisalign', 'Gum disease treatment' => 'gum disease|periodont', 'Oral surgery' => 'oral surgery', 'Extractions' => 'extraction',
        ],
        'retail' => [
            'Instrument repairs' => '\\brepairs?\\b', 'Buying and trade-ins' => 'sell(ing)?,? (and|&) trad(e|ing)|trade[- ]ins?|sell your (gear|guitar)', 'Shipping' => 'free shipping|\\bshipping\\b',
            'Gear advice by phone' => 'advice by phone',
        ],
        'restaurant' => ['Catering' => 'catering', 'Private events and group dining' => 'private (dining|events?)|large part(y|ies)', 'Online ordering' => 'order online|online ordering|orders? (are |is )?(taken )?online( only)?', 'Reservations' => 'reservations?'],
        'hotel' => ['Meetings and events' => 'meetings?|event space', 'Weddings' => 'wedding', 'Rooftop lounge' => 'rooftop', 'Restaurant and dining' => 'dining', 'Accessible rooms' => 'accessible', 'Spa' => '\\bspa\\b', 'Fitness center' => 'fitness (center|centre|room)|\\bgym\\b', 'Parking' => 'valet|parking', 'Pet-friendly stays' => 'pet[- ]friendly'],
        'veterinary' => [
            'Wellness exams' => 'wellness (care|exam|visit)|check[- ]?ups?', 'Vaccinations' => 'vaccin', 'Pet dental care' => 'dental|teeth', 'Surgery' => 'surger|spay|neuter',
            'Diagnostics' => 'diagnostic|x[- ]?ray|radiograph|laboratory|ultrasound', 'Parasite prevention' => 'parasite|heartworm|flea', 'Microchipping' => 'microchip',
            'Senior pet care' => 'senior (pet|dog|cat|care)', 'Nutrition counseling' => 'nutrition', 'Urgent care' => 'urgent care', 'Boarding' => '\\bboarding\\b', 'Grooming' => '\\bgrooming\\b',
        ],
    ],

    // Product categories recognized on a business's own website, chosen by its listed category. Suggestions only.
    'product_terms' => [
        'music|instrument|guitar' => ['Guitars' => '\\bguitars?\\b', 'Basses' => '\\bbasses\\b|bass guitar', 'Amplifiers' => '\\bamp(lifier)?s?\\b', 'Effects pedals' => '\\bpedals?\\b', 'Drums' => '\\bdrums?\\b', 'Keyboards' => '\\bkeyboards?\\b'],
        'florist|flower' => ['Bouquets' => 'bouquet', 'Flower arrangements' => 'arrangement', 'Plants' => '\\bplants?\\b', 'Sympathy flowers' => 'sympathy|funeral', 'Wedding flowers' => 'wedding', 'Gift baskets' => 'gift basket'],
        'veterinar|animal hospital' => ['Pet medications' => 'pharmacy|medications?', 'Pet food and diets' => 'pet food|prescription diet', 'Parasite preventives' => 'parasite prevent|heartworm|flea (and|&) tick'],
    ],

    'verticals' => [
        // Before dental_health, whose "clinic" and "hospital" would otherwise claim an animal practice.
        'veterinary' => ['words' => ['veterinar', 'animal hospital', 'vet clinic'], 'features' => ['Confirmed services', 'Appointment pathway', 'Animals seen', 'Urgent-care availability', 'Accessibility', 'Verified credentials']],
        'dental_health' => ['words' => ['dentist', 'dental', 'clinic', 'doctor', 'hospital', 'medical', 'therapist'], 'features' => ['Confirmed treatments', 'Appointment pathway', 'Accessibility', 'Verified credentials', 'Patient confidentiality', 'Regulated-content limits']],
        'hotel' => ['words' => ['hotel', 'motel', 'resort', 'inn'], 'features' => ['Amenities', 'Room and common-area photos', 'Booking destinations', 'Check-in and check-out', 'Offer posts are restricted for hotels']],
        'restaurant' => ['words' => ['restaurant', 'cafe', 'cafeteria', 'coffee', 'pizza', 'bakery', 'bar', 'diner'], 'features' => ['Menu', 'Dine-in, pickup and delivery', 'Ordering and reservations', 'Food photos', 'Dietary attributes', 'Service hours']],
        'automotive' => ['words' => ['auto', 'car ', 'tire', 'mechanic'], 'features' => ['Repair services', 'Appointments', 'Facilities', 'Work photos']],
        'beauty' => ['words' => ['salon', 'barber', 'spa', 'beauty', 'nail'], 'features' => ['Treatment list', 'Appointment booking', 'Portfolio photos', 'Accessibility']],
        'home_services' => ['words' => ['handyman', 'plumber', 'electrician', 'contractor', 'roofing', 'locksmith', 'cleaning', 'painter', 'mover', 'landscap', 'heating', 'hvac'], 'features' => ['Service areas', 'Emergency availability', 'Specific repair services', 'Estimates', 'Work photos', 'Call or inquiry options']],
        'retail' => ['words' => ['store', 'shop', 'boutique', 'dealer', 'florist', 'supermarket'], 'features' => ['Product inventory', 'Product photos', 'Pickup or delivery', 'Payment options', 'Local inventory data']],
        'professional' => ['words' => ['lawyer', 'attorney', 'accountant', 'consultant', 'agency', 'advisor'], 'features' => ['Specializations', 'Inquiry or appointment pathway', 'Credentials', 'Service territory']],
    ],
    // Areas that do not apply to a business type. Everything else stays applicable or unknown.
    'not_applicable' => [
        'service_areas' => ['hotel', 'retail', 'dental_health', 'veterinary', 'beauty', 'restaurant'],
    ],
];
