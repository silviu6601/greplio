<?php

/*
 * Greplio Profile Optimization Score, standard 1.2 (PROPOSED - awaiting owner approval).
 * 1.2: audit-generated keyword check removed; unconfirmed facts are UNKNOWN; 50% coverage threshold;
 * incomplete high scores are never "Excellent".
 * 1.1: no overall coverage minimum (owner instruction, 24 December 2026); applicability and prepared drafts added.
 * Greplio's own product standard. Not Google's ranking weights.
 * Change the version whenever a weight, check, criterion or threshold changes.
 * Source keys: docs/ai-gbp-manager/PROFILE-OPTIMIZATION-SCORE.md
 * basis: google_requirement | google_recommendation | conversion_practice | competitor_benchmark | greplio_standard | ai_assessment
 */
$check = fn (int|float $weight, string $basis, array $sources, string $pass, ?string $partial, string $fail, bool $ai = false): array => compact('weight', 'basis', 'sources', 'pass', 'partial', 'fail', 'ai');

return [
    'version' => '1.2',
    'status' => 'proposed',
    'points' => ['PASS' => 1.0, 'PARTIAL' => 0.5, 'FAIL' => 0.0],
    'category_coverage_minimum' => 50.0,
    // Below this the overall score is still shown, marked preliminary.
    'overall_coverage_minimum' => 50.0,
    // A high score with unverified checks uses this band instead of Good or Excellent.
    'incomplete_band' => ['from' => 80, 'key' => 'good_so_far', 'label' => 'Good so far', 'color' => '#65A30D', 'text' => '#3F6212'],
    // These checks stay UNKNOWN until the owner has confirmed the offerings they depend on.
    'requires_confirmed_offerings' => ['keywords.intent_mapping', 'keywords.website_relevance', 'description.offerings'],
    // Checks scored as a continuous ratio instead of PASS / PARTIAL / FAIL points.
    'continuous_checks' => ['reviews.count', 'reviews.rating', 'reviews.response_coverage', 'services.core_coverage', 'services.commercial_coverage'],
    // Weight given to a commercially important gap that is not yet verified, when ordering opportunities.
    'unverified_gap_share' => 0.25,
    'applicability' => [
        'booking_categories' => ['Dentist', 'Dental clinic', 'Restaurant', 'Hotel', 'Hair salon', 'Barber shop', 'Beauty salon'],
        'no_regular_hours_categories' => ['Park', 'Cemetery'],
        'service_area_hidden_address' => 'A service-area business with a hidden address meets address suitability.',
        'no_listed_offerings' => 'Services checks do not apply when the business has no services or products to list.',
    ],
    // Standard drafts, not AI output. Nothing is sent or published without owner approval.
    'prepared' => [
        'review_request' => 'Hi [customer name], thank you for choosing :business. If you have a moment, I would appreciate an honest review of your experience on Google: [your Google review link]',
        'photo_checklists' => [
            'Restaurant' => ['Real dishes as served', 'The entrance and exterior', 'Seating and atmosphere', 'Your team at work, with their permission'],
            'Dentist' => ['Reception', 'A treatment room without patients', 'Your team, with their permission', 'Equipment patients will see'],
            'default' => ['Completed jobs, with no customer details visible', 'Work in progress', 'Your tools and equipment', 'You or your team, and your vehicle if you use one'],
        ],
    ],
    // Lower bound of each band, applied to the displayed (half-up rounded) integer.
    'bands' => [
        ['min' => 90, 'key' => 'excellent', 'label' => 'Excellent', 'color' => '#15803D', 'text' => '#14532D'],
        ['min' => 80, 'key' => 'good', 'label' => 'Good', 'color' => '#65A30D', 'text' => '#3F6212'],
        ['min' => 70, 'key' => 'fair', 'label' => 'Fair', 'color' => '#EAB308', 'text' => '#854D0E'],
        ['min' => 60, 'key' => 'needs_improvement', 'label' => 'Needs improvement', 'color' => '#F97316', 'text' => '#9A3412'],
        ['min' => 0, 'key' => 'attention', 'label' => 'Requires attention', 'color' => '#DC2626', 'text' => '#991B1B'],
    ],
    'unknown_band' => ['key' => 'unknown', 'label' => 'Not assessed', 'color' => '#9CA3AF', 'text' => '#4B5563'],
    'formulas' => [
        'review_count_min_competitors' => 5,
        'competitor_max_distance_km' => 10.0,
        'competitor_min_relevance' => 0.6,
        'rating_prior_mean' => 4.0,
        'rating_prior_weight' => 10,
        'rating_floor' => 3.0,
        'recency_pass_days' => 90,
        'recency_partial_days' => 180,
        'themes_min_reviews' => 5,
    ],
    // Greplio judgement, 1 (low) to 3 (high). Orders recommendations only; never changes a score.
    'priority' => [
        'categories' => ['customer_value' => 2, 'effort' => 1, 'needs' => 'owner confirmation'],
        'services' => ['customer_value' => 3, 'effort' => 2, 'needs' => 'owner confirmation'],
        'keywords' => ['customer_value' => 2, 'effort' => 3, 'needs' => 'website change'],
        'description' => ['customer_value' => 2, 'effort' => 1, 'needs' => 'owner approval'],
        'contact' => ['customer_value' => 3, 'effort' => 1, 'needs' => 'owner confirmation'],
        'hours' => ['customer_value' => 2, 'effort' => 1, 'needs' => 'owner confirmation'],
        'reviews' => ['customer_value' => 3, 'effort' => 3, 'needs' => 'ongoing customer requests'],
        'photos' => ['customer_value' => 2, 'effort' => 2, 'needs' => 'owner photos'],
        'posts' => ['customer_value' => 1, 'effort' => 2, 'needs' => 'owner approval'],
        'actions' => ['customer_value' => 1, 'effort' => 1, 'needs' => 'owner confirmation'],
    ],
    'categories' => [
        'categories' => ['label' => 'Business categories', 'weight' => 15, 'why' => 'Helps Google understand what you do, so the right customers can find you.', 'checks' => [
            'primary_exists' => $check(10, 'google_requirement', ['G-CAT', 'G-GUIDE'], 'A primary category is set.', null, 'No primary category.'),
            'primary_accurate' => $check(35, 'ai_assessment', ['G-CAT', 'G-GUIDE'], 'The primary category names the core business shown by the listing and website.', 'It names one real part of the business but not its main activity.', 'It does not match the business.', true),
            'specificity' => $check(15, 'ai_assessment', ['G-CAT'], 'No clearly more specific category fits the core business.', 'A somewhat more specific category plausibly fits.', 'A generic category is used although a specific one clearly fits.', true),
            'secondary_coverage' => $check(20, 'google_recommendation', ['G-CAT'], 'Relevant additional categories cover confirmed offerings, or none are applicable.', 'Some confirmed offerings with a fitting category are not covered.', 'Confirmed offerings with fitting categories are all missing.'),
            'no_irrelevant' => $check(10, 'google_requirement', ['G-GUIDE', 'G-INFO'], 'No additional category is irrelevant or used as a keyword.', 'One additional category is doubtful.', 'Several additional categories are irrelevant.'),
            'consistency' => $check(10, 'ai_assessment', ['GR'], 'Category agrees with the website and advertised services.', 'Category agrees with only part of the website evidence.', 'Category contradicts the website evidence.', true),
        ]],
        'services' => ['label' => 'Services and products', 'weight' => 15, 'why' => 'Customers can see whether you do the exact job they need.', 'checks' => [
            'exists' => $check(15, 'google_recommendation', ['G-SERV'], 'Service or product information is listed.', null, 'Verified empty list.'),
            'core_coverage' => $check(35, 'greplio_standard', ['G-SERV', 'GR'], 'Listed share of confirmed core offerings (continuous).', 'Continuous.', 'None listed.'),
            'commercial_coverage' => $check(20, 'greplio_standard', ['GR'], 'Listed share of confirmed commercially relevant offerings (continuous).', 'Continuous.', 'None listed.'),
            'clarity' => $check(15, 'conversion_practice', ['G-SERV'], 'Listed services have clear descriptions.', 'Some listed services have descriptions.', 'No listed service is described.'),
            'accuracy' => $check(10, 'google_requirement', ['G-GUIDE'], 'Listed services agree with verified business facts.', 'One unverified or unclear entry.', 'Several entries conflict with verified facts.'),
            'policy' => $check(5, 'google_requirement', ['G-SERV'], 'No prices, phone numbers or prohibited text in service names.', null, 'A service name breaks content rules.'),
        ]],
        'keywords' => ['label' => 'Keyword and search relevance', 'weight' => 10, 'why' => 'Connects you with nearby customers searching for work you actually do.', 'checks' => [
            'intent_mapping' => $check(31.25, 'ai_assessment', ['G-RANK', 'GR'], 'Priority searches map to offerings the owner confirmed.', 'Only some map to owner-confirmed offerings.', 'None map to a confirmed offering.', true),
            'website_relevance' => $check(37.5, 'ai_assessment', ['G-RANK', 'GR'], 'Each priority service has substantive website content (its own section of several sentences or a page).', 'Priority services are only mentioned briefly.', 'Priority services are absent from the website.', true),
            'local_relevance' => $check(18.75, 'greplio_standard', ['G-RANK'], 'The website names the city or service area served.', 'Location is only implied.', 'No location context.', true),
            'natural_language' => $check(12.5, 'google_requirement', ['G-GUIDE', 'GR'], 'Page titles and text read naturally.', 'Occasional repetition or a keyword list.', 'Keyword lists or repetition dominate titles or the business name.', true),
        ]],
        'description' => ['label' => 'Business description', 'weight' => 10, 'why' => 'Helps a customer decide quickly whether you are the right choice.', 'checks' => [
            'exists' => $check(10, 'google_recommendation', ['G-STRENGTH', 'G-INFO'], 'A description exists.', null, 'No description.'),
            'core_business' => $check(25, 'ai_assessment', ['G-GUIDE', 'G-INFO'], 'States plainly what kind of business this is and what it does.', 'Only hints at the business activity.', 'Does not say what the business does.', true),
            'offerings' => $check(25, 'ai_assessment', ['G-INFO'], 'Names the main offerings.', 'Names one offering or only generic work.', 'Names no offering or type of job.', true),
            'local_context' => $check(10, 'conversion_practice', ['GR'], 'Names the city or service area.', 'Location is vague.', 'No location context.', true),
            'customer_language' => $check(15, 'ai_assessment', ['GR'], 'Clear, plain and focused on what the customer needs.', 'Understandable but mostly self-praise or filler.', 'Confusing, gimmicky or unreadable.', true),
            'accuracy_compliance' => $check(15, 'ai_assessment', ['G-GUIDE', 'G-INFO'], 'No links, prices, promotions or unsupported claims.', 'Contains superlatives or claims that the evidence cannot support.', 'Contains links, prices, promotions or false statements.', true),
        ]],
        'contact' => ['label' => 'Contact and location information', 'weight' => 15, 'why' => 'Makes it easy to reach the right business without doubt.', 'checks' => [
            'primary_contact' => $check(20, 'google_recommendation', ['G-STRENGTH', 'G-GUIDE'], 'A phone number or website is shown.', 'Only an indirect contact route.', 'No contact method.'),
            'consistency' => $check(25, 'greplio_standard', ['G-RANK', 'GR'], 'Listing and website contact details match.', 'Listing number appears on the website among other numbers.', 'They differ.'),
            'address_suitability' => $check(20, 'google_requirement', ['G-GUIDE'], 'Address or service area suits how the business serves customers.', 'Suitable but incomplete.', 'Address use breaks guidelines.'),
            'destination' => $check(15, 'conversion_practice', ['G-GUIDE'], 'A website or customer destination for this business is linked.', 'The destination is not specific to this business.', 'No destination.'),
            'identity' => $check(15, 'greplio_standard', ['G-GUIDE', 'GR'], 'Listing identified by stable ID with no unresolved related listing.', null, 'The audited listing cannot be identified.'),
            'functional' => $check(5, 'conversion_practice', ['GR'], 'The website loaded when checked.', 'Loads with errors.', 'Does not load.'),
        ]],
        'hours' => ['label' => 'Opening hours', 'weight' => 5, 'why' => 'Customers know when you can serve them before they contact you.', 'checks' => [
            'regular' => $check(30, 'google_recommendation', ['G-RANK', 'G-STRENGTH'], 'Regular hours are shown.', null, 'No hours for a business that keeps them.'),
            'complete' => $check(20, 'greplio_standard', ['GR'], 'All seven days are stated consistently.', 'Some days are missing.', 'Contradictory entries.'),
            'consistency' => $check(25, 'greplio_standard', ['GR'], 'Website or owner states the same weekly hours.', 'Website or owner confirms some days only.', 'Website or owner contradicts the listing.'),
            'special_hours' => $check(15, 'google_recommendation', ['G-RANK', 'G-INFO'], 'Holiday hours are maintained.', 'Partly maintained.', 'Verified not maintained.'),
            'availability' => $check(10, 'greplio_standard', ['GR'], 'Owner confirmed appointment or emergency availability.', 'Partly confirmed.', 'Stated availability is wrong.'),
        ]],
        'reviews' => ['label' => 'Reviews and reputation', 'weight' => 15, 'why' => 'Gives customers more reason to trust and choose you.', 'checks' => [
            'count' => $check(25, 'competitor_benchmark', ['G-RANK', 'BL-AUDIT'], 'min(1, reviews / valid competitor median) (continuous).', 'Continuous.', 'No reviews.'),
            'rating' => $check(20, 'greplio_standard', ['G-RANK', 'GR'], 'Sample-size adjusted rating (continuous).', 'Continuous.', 'Adjusted rating at or below the floor.'),
            'recency' => $check(20, 'greplio_standard', ['BL-SCORE', 'GR'], 'Newest public review is at most 90 days old.', 'Newest review is 91-180 days old.', 'Newest review is older than 180 days.'),
            'response_coverage' => $check(20, 'google_recommendation', ['G-REV', 'G-RANK'], 'Share of assessable reviews with an owner reply (continuous).', 'Continuous.', 'No replies.'),
            'reply_quality' => $check(10, 'ai_assessment', ['G-REV'], 'Replies are polite, personal and relevant to the review.', 'Polite but generic.', 'Unprofessional, promotional or exposes private details.', true),
            'themes' => $check(5, 'ai_assessment', ['GR'], 'Enough reviews to assess recurring feedback and none is unaddressed.', 'A recurring concern is partly addressed.', 'A recurring concern is unaddressed.'),
        ]],
        'photos' => ['label' => 'Photos and videos', 'weight' => 7, 'why' => 'Shows customers real work before they decide to call.', 'checks' => [
            'exists' => $check(15, 'google_recommendation', ['G-PHOTO', 'G-STRENGTH'], 'Photos are published.', null, 'Verified no photos.'),
            'coverage' => $check(25, 'google_recommendation', ['G-BIZPHOTO'], 'Photo types that suit this business are covered.', 'Some types covered.', 'None of the suitable types.'),
            'authenticity' => $check(25, 'google_requirement', ['G-PHOTO', 'G-BIZPHOTO'], 'Reviewed images represent the real business.', 'Some images are unclear.', 'Images are misleading.'),
            'quality' => $check(15, 'google_recommendation', ['G-PHOTO'], 'Images are in focus and well lit.', 'Mixed quality.', 'Unusable.'),
            'recent' => $check(10, 'greplio_standard', ['GR'], 'A photo was added recently.', 'Older activity.', 'No activity for a long period.'),
            'identity' => $check(10, 'google_recommendation', ['G-PHOTO'], 'Recognizable logo and cover photo.', 'One of the two.', 'Neither.'),
        ]],
        'posts' => ['label' => 'Google posts and updates', 'weight' => 5, 'why' => 'Gives customers current information and another reason to choose you.', 'checks' => [
            'exists' => $check(15, 'google_recommendation', ['G-POST', 'G-STRENGTH'], 'Published updates exist.', null, 'Verified none.'),
            'current' => $check(20, 'greplio_standard', ['G-POST'], 'Content reflects current information.', 'Partly dated.', 'Outdated.'),
            'relevance' => $check(25, 'conversion_practice', ['GR'], 'Updates relate to real offerings and customer needs.', 'Partly relevant.', 'Irrelevant.'),
            'action' => $check(15, 'conversion_practice', ['G-POST'], 'Updates offer a suitable next step.', 'Some do.', 'None do.'),
            'compliance' => $check(15, 'google_requirement', ['G-POST', 'G-GUIDE'], 'Accurate and policy compliant.', 'Doubtful item.', 'Non-compliant.'),
            'activity' => $check(10, 'greplio_standard', ['GR'], 'Publishing is appropriate for the business.', 'Irregular.', 'Stopped.'),
        ]],
        'actions' => ['label' => 'Customer actions and attributes', 'weight' => 3, 'why' => 'Makes the next step, such as calling you, straightforward.', 'checks' => [
            'action_available' => $check(40, 'conversion_practice', ['G-INFO', 'GR'], 'A suitable way to act (call, quote, book, order) is offered.', 'Only an indirect route.', 'No way to act.'),
            'links_work' => $check(30, 'conversion_practice', ['GR'], 'Applicable public destinations load.', 'Some fail.', 'All fail.'),
            'attributes' => $check(30, 'google_recommendation', ['G-RANK'], 'Relevant attributes are accurate.', 'Some missing.', 'Inaccurate attributes.'),
        ]],
    ],
];
