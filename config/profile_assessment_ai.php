<?php

/*
 * The twenty AI tasks of assessment standard 1.4. Each runs through the Admin AI Brain as its own
 * versioned draft prompt. AI proposes findings and drafts; it never sees weights or computes a score.
 * [title, checks it may propose a state for, evidence groups it receives, instruction]
 */
$task = fn (string $title, array $checks, array $evidence, string $instruction): array => compact('title', 'checks', 'evidence', 'instruction');

return [
    'version' => '2',
    'tasks' => [
        'identity' => $task('Business identity', ['identity.identity_agreement'], ['listing', 'website'], 'Does the listing name agree with how the business identifies itself? Point out inserted services or places.'),
        'categories' => $task('Categories', ['categories.primary_accurate', 'categories.specificity', 'categories.offering_consistency'], ['listing', 'website'], 'Judge whether the category names the core business. Never suggest a category for work the evidence does not show.'),
        'service_opportunities' => $task('Service opportunities', [], ['listing', 'website', 'search'], 'List services the evidence suggests the business may provide, each with the customer search it answers, a plain name, a one-sentence description and the question the owner must confirm.'),
        'products' => $task('Products', ['products.names', 'products.grouping'], ['listing', 'website'], 'Assess only product entries present in the evidence. Invent no product, price or stock.'),
        'search_intent' => $task('Commercial search intent', ['keywords.intent_alignment', 'keywords.intent_distinction', 'keywords.customer_terms', 'keywords.website_content'], ['listing', 'website', 'search'], 'Compare advertised work with what customers search for, judging only the searches listed in the evidence. A website is not expected to contain the words near me.'),
        'description' => $task('Business description', ['description.offering_clear', 'description.confirmed_offerings', 'description.useful_information', 'description.location_context', 'description.differentiators', 'description.readable', 'description.compliant_content'], ['listing', 'website'], 'Assess the published description, then draft an improved one from facts in the evidence only, marked as needing owner confirmation. Write the draft as finished business copy in the first person plural, with no research wording such as claims, states, suggests or is described as, and no instructions to confirm anything inside it. Accepting an insurance plan and being a preferred provider of it are different things; report a contradiction only when both statements cannot be true at once.'),
        'reviews' => $task('Review intelligence', ['reviews.reply_quality', 'reviews.praise_themes', 'reviews.complaint_themes'], ['listing', 'reviews'], 'Summarise recurring praise and complaints and judge existing replies. Draft replies only for unanswered reviews.'),
        'contact' => $task('Contact conflicts', [], ['listing', 'website'], 'Describe any contact details that differ between sources and what the owner must confirm. Do not decide which is correct.'),
        'location' => $task('Location and service area', ['service_areas.website_consistency'], ['listing', 'website'], 'State what the evidence says about where the business serves customers and what needs confirmation.'),
        'hours' => $task('Opening-hours consistency', [], ['listing', 'website'], 'Compare listed hours with website statements, including emergency claims.'),
        'photos' => $task('Visual and photo plan', [], ['listing', 'website'], 'Give a practical photo list for this business: what to photograph, why it helps customers, how, and privacy precautions.'),
        'posts' => $task('Post content', ['posts.relevance', 'posts.useful', 'posts.not_repetitive', 'posts.compliant'], ['listing', 'website', 'posts'], 'Assess only supplied posts. Draft up to three posts from facts in the evidence; invent no offer, price or event.'),
        'website' => $task('Website conversion', ['website.enquiry_path', 'website.offering_information'], ['listing', 'website'], 'Judge how easily an interested visitor can inquire, from the page text only. Do not claim a form or booking works.'),
        'actions' => $task('Booking and actions', ['booking.action_type', 'booking.clear_journey'], ['listing', 'website'], 'Judge whether the offered actions suit this kind of business.'),
        'attributes' => $task('Attribute relevance', [], ['listing', 'website'], 'List attributes worth asking the owner about. Never infer anything about the owner’s identity characteristics.'),
        'social' => $task('Social identity', [], ['listing', 'website'], 'List social accounts that appear in the evidence and what needs confirmation. Invent no account.'),
        'integrity' => $task('Profile integrity explanation', [], ['listing', 'website', 'flags'], 'Explain each supplied integrity flag in plain words and the safe next step. Do not claim suspension, ownership or duplication is established.'),
        'industry' => $task('Industry-specific evaluation', ['attributes.customer_fit'], ['listing', 'website', 'features'], 'Say which of the listed category features matter for this business and what evidence exists for each.'),
        'growth' => $task('Prioritized opportunities', [], ['listing', 'search', 'flags', 'findings'], 'Choose up to three actions most useful to customers from the supplied findings. Promise no results.'),
        'deliverables' => $task('Ready-to-use drafts', [], ['listing', 'website', 'target'], 'Write one Google post of 40 to 80 words about one or two offerings the website evidence states, with a title starting "Post:" and a plain next step. If evidence target.review is supplied, also write one owner reply to that review, with a title starting "Reply:": thank them and respond to what they said without agreeing that any allegation is true. For 4 or 5 stars: a warm, short thank-you that picks up what they praised (a staff member they praised may be named by first name) and invites them back, with no request to get in touch about a problem. For 1 to 3 stars: say you are sorry to hear it, name in neutral words the one or two subjects the reviewer raised (for example noise, a particular dish, waiting time) without agreeing that anything happened and without repeating accusations, say you would like to look into it, and ask them to contact us directly. Write as the business, using we and us. Write in the business voice. Never mention Google in the post. No customer names, prices, offers, discounts, dates, opening claims or promises, and never confirm that the reviewer is a patient or guest.'),
        'headline' => $task('Customer headline', [], ['listing', 'search', 'findings'], 'Write one honest headline and one supporting sentence from the supplied findings. A strong business gets no invented problem.'),
    ],
];
