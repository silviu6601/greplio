<?php

/*
 * How far from a business the 10x10 map reaches, by what it does. The radius is the distance from
 * the business to each edge of the square, in meters. Starting values approved for validation; they
 * are not Google rules. The first type whose pattern matches wins, so narrower types come first.
 */
return [
    'types' => [
        'specialist_dentist' => ['pattern' => '/orthodont|periodont|endodont|prosthodont|oral surgeon|implants? (dentist|provider)/i', 'radius' => 5000, 'wider' => 10000, 'reason' => 'Patients travel further for a dental specialist.'],
        'dentist' => ['pattern' => '/dentist|dental/i', 'radius' => 3000, 'wider' => 5000, 'reason' => 'Patients usually choose a dentist within a short drive.'],
        'veterinary' => ['pattern' => '/veterinar|animal hospital|pet clinic/i', 'radius' => 3000, 'wider' => 5000, 'reason' => 'Pet owners usually choose a clinic within a short drive.'],
        'catering' => ['pattern' => '/cater/i', 'radius' => 5000, 'wider' => 10000, 'reason' => 'Catering is delivered, so customers come from further away.'],
        'bakery' => ['pattern' => '/bakery|bagel|pastry/i', 'radius' => 1500, 'wider' => 3000, 'reason' => 'A bakery visit is usually close to home or work.'],
        'coffee' => ['pattern' => '/coffee|cafe|café/i', 'radius' => 1000, 'wider' => 2000, 'reason' => 'Coffee is bought on foot or on the way.'],
        'restaurant' => ['pattern' => '/restaurant|steak house|diner|pizz|barbecue/i', 'radius' => 3000, 'wider' => 5000, 'reason' => 'Diners travel a few miles for a meal.'],
        'salon' => ['pattern' => '/salon|barber|spa\b|nail/i', 'radius' => 2000, 'wider' => 5000, 'reason' => 'Regular appointments are usually booked nearby.'],
        'auto' => ['pattern' => '/auto|car repair|transmission|brake|mechanic|tire/i', 'radius' => 5000, 'wider' => 10000, 'reason' => 'Drivers travel further for a repair they trust.'],
        'florist' => ['pattern' => '/florist|flower/i', 'radius' => 3000, 'wider' => 10000, 'reason' => 'Flowers are delivered well beyond the shop.'],
        'specialist_retail' => ['pattern' => '/music|instrument|guitar|camera|bicycle|comic|record store/i', 'radius' => 5000, 'wider' => 10000, 'reason' => 'Customers travel for a specialist shop.'],
        'retail' => ['pattern' => '/store|shop|boutique|market/i', 'radius' => 2000, 'wider' => 5000, 'reason' => 'General shopping stays fairly local.'],
        'hotel' => ['pattern' => '/hotel|motel|\binn\b|lodging/i', 'radius' => 3000, 'wider' => 5000, 'reason' => 'Travelers compare hotels across a district.'],
        'roofing' => ['pattern' => '/roof/i', 'radius' => 10000, 'wider' => 20000, 'reason' => 'Roofers serve a wide area.'],
        'hvac' => ['pattern' => '/hvac|heating|air conditioning/i', 'radius' => 5000, 'wider' => 15000, 'reason' => 'HVAC firms serve a wide area.'],
        'plumber' => ['pattern' => '/plumb/i', 'radius' => 5000, 'wider' => 10000, 'reason' => 'The plumber goes to the customer.'],
        'handyman' => ['pattern' => '/handy(man|woman|person)/i', 'radius' => 5000, 'wider' => 10000, 'reason' => 'The handyman goes to the customer.'],
    ],
    // Used when no pattern matches.
    'default' => ['radius' => 2000, 'wider' => 5000, 'reason' => 'A moderate local area, pending a better match for this category.'],
    // How many of the main searches are also measured over the wider area.
    'wider_searches' => 3,
];
