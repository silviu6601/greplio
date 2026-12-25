<?php

/*
 * Live classification of labelled entries, for the review evidence. Run with: php artisan tinker <this file>.
 * Uses the configured AI Brain model; results are cached, so a rerun costs nothing.
 */

use App\Services\ProfileOptimization\Score\Assessment\ServiceEntryCheck;

// category => [entries that are services, entries that must not be accepted => expected kind]
$cases = [
    'Handyman' => [['TV mounting', 'Estate sale management', 'Tag sale organization', 'Moving sale assistance', 'Furniture assembly', 'Gutter cleaning', 'Lead-free paint removal', 'Insurance claim estimate visits', '100% eco-friendly cleaning', 'Buy and get rid of old appliances', 'Snow clearance'],
        ['Free estimates visits for insurance claims' => 'promotion', 'Free estimates' => 'promotion', 'Buy one get one free' => 'promotion', 'Senior discount' => 'promotion', 'Summer sale' => 'promotion', 'Best handyman in NYC' => 'claim', 'No job too small' => 'slogan', 'Same day service' => 'invalid', 'Call Vlad today' => 'slogan', 'asdfgh qwerty' => 'invalid']],
    'Plumber' => [['Emergency plumbing', 'Water heater installation', 'Drain camera inspection', 'Sewer line replacement'],
        ['Best plumber in Chicago' => 'claim', 'Cash discount' => 'promotion', 'Licensed and insured' => 'claim', '50% off drain cleaning' => 'promotion']],
    'Dentist' => [['Dental implant consultation', 'Teeth whitening', 'Sedation dentistry', 'Nightguard fitting'],
        ['New patient special' => 'promotion', '50% off dental treatment' => 'promotion', 'First visit discount' => 'promotion', 'Exam special' => 'promotion', 'Smile with confidence' => 'slogan']],
    'Barbecue restaurant' => [['Special event catering', 'Private dining', 'Whole hog catering', 'Online ordering'],
        ['Lunch special' => 'promotion', 'Happy hour specials' => 'promotion', 'Early bird discount' => 'promotion', 'Student deals' => 'promotion', 'Award winning brisket' => 'claim']],
    'Musical instrument store' => [['Point of sale installation', 'Guitar setup and repair', 'Amplifier servicing', 'Instrument rental'],
        ['Fender Stratocaster' => 'product', 'Guitar strings' => 'product', 'Clearance sale' => 'promotion', 'We love music' => 'slogan']],
    'Hotel' => [['Meeting room hire', 'Wedding hosting', 'Commercial cleaning'],
        ['Airport shuttle' => 'amenity', 'Valet parking' => 'amenity', 'Book now and save' => 'promotion', 'Weekend deal' => 'promotion', 'Free parking' => 'amenity', 'Free airport shuttle' => 'amenity', 'Complimentary breakfast' => 'amenity', 'Free breakfast' => 'amenity', 'Free Wi-Fi' => 'amenity', '$10 parking' => 'pricing', 'Rooms from $99' => 'pricing', 'The finest stay in River North' => 'claim']],
];
$rows = [];
foreach ($cases as $category => [$services, $others]) {
    foreach ([...array_fill_keys($services, 'service'), ...$others] as $entry => $expected) {
        $got = app(ServiceEntryCheck::class)->classify($entry, ['category' => $category]);
        // A service or an amenity must be exactly that; anything else only has to stay out of both.
        $listed = ['service', 'amenity'];
        $passed = in_array($expected, $listed, true) ? $got === $expected : ! in_array($got, $listed, true);
        $rows[] = compact('category', 'entry', 'expected', 'got', 'passed');
        if (! $passed) {
            echo "WRONG {$category} | {$entry} | expected {$expected} | got {$got}\n";
        }
    }
}
file_put_contents(storage_path('app/private/profile-score/service-validation.json'), json_encode(['checked_at' => now()->toIso8601String(), 'rows' => $rows], JSON_PRETTY_PRINT));
echo count(array_filter($rows, fn (array $r): bool => $r['passed'])).' of '.count($rows)." correct\n";
