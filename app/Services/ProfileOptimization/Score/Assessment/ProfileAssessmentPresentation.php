<?php

namespace App\Services\ProfileOptimization\Score\Assessment;

/**
 * The five customer columns for all nineteen areas, in the permanent order,
 * composed from check results for any business. Verified findings come first;
 * what is not verified is said plainly. No area is grouped or hidden.
 */
class ProfileAssessmentPresentation
{
    /** Plain sentences for checks whose own note is not customer wording: [not met, met]. */
    private const SAY = [
        'identity.no_keywords' => ['Your listing name includes a list of services. Check it against your real business name.', 'Your listing name has no added service terms.'],
        'identity.public_consistency' => ['Your website and listing do not use exactly the same name.', 'Your website uses the same name as your listing.'],
        'categories.primary_accurate' => ['Your primary category does not clearly match your main work.', 'Your primary category matches your main work.'],
        'keywords.natural' => ['Your website page titles read like lists of keywords.', 'Your website wording reads naturally.'],
        'keywords.geographic' => ['Your website does not clearly name the area you serve.', 'Your website names the area you serve.'],
        'keywords.website_content' => ['Your website covers only part of what customers search for.', 'Your website explains the work customers search for.'],
        'description.exists' => ['Your profile has no description.', 'Your profile has a description.'],
        'description.offering_clear' => ['Your description does not plainly say which jobs you do.', 'Your description says what you do.'],
        'description.useful_information' => ['Your description gives little practical information, such as how to get in touch or what to expect.', null],
        'description.compliant_content' => ['Your description includes a claim you should be able to back up.', null],
        'reviews.reply_quality' => ['The replies we read are polite but do not respond to what the customer said.', 'The replies we read respond to what customers said.'],
        'services.exists' => ['No service list is published.', 'A public service list is visible.'],
        'photos.real_business' => ['The photos we could view do not clearly show your own business or work.', 'The photos we could view appear to show your own business.'],
        'photos.category_coverage' => ['The photos we could view cover only some of the things customers want to see.', 'The photos we could view cover the main things customers want to see.'],
        'photos.sharpness' => ['Some photos are unclear.', null],
        'website.loads' => ['Your website did not load.', 'Your website loads.'],
        'website.mobile_usable' => ['Parts of your website do not fit a phone screen.', 'Your website fits a phone screen.'],
        'website.readable' => ['Some website text is small on a phone.', null],
        'website.https' => ['Your website does not use a secure connection.', 'Your website uses a secure connection.'],
        'website.no_broken_pages' => ['Some links on your website lead to pages that do not load.', 'The pages we opened load.'],
        'website.performance' => ['Your website was slow to load in our test.', null],
        'website.enquiry_path' => ['It is not obvious how to send an inquiry.', 'Visitors can see how to inquire.'],
        'booking.action_available' => ['No clear way to contact or book was found.', 'Customers can contact you.'],
        'booking.clear_journey' => ['The next step on your website could be clearer.', 'The next step is clear.'],
        'phone.click_to_call' => ['No tap-to-call link was found on the website pages we opened.', 'Visitors can tap a phone number on your website to call.'],
        'hours.regular' => ['No opening hours are shown.', 'Your listing shows opening hours.'],
        'address.complete' => ['The listed address looks incomplete.', 'Your listed address is complete.'],
        'address.website_match' => ['Your website shows a different address.', 'Your website shows the same street address.'],
        'service_areas.website_consistency' => ['Your website and listing describe different areas.', 'Your website and listing name the same broad area. No explicit list of areas or radius was seen.'],
        'social.accessible' => ['Some social links on your website did not open.', 'The social links on your website open.'],
    ];

    /** Notes from these checks are measured facts and are shown as they are. */
    private const NOTED = ['services.no_duplicates', 'hours.regular', 'services.exists', 'posts.latest', 'phone.website_match', 'reviews.count', 'reviews.rating', 'reviews.new_90', 'reviews.reply_coverage', 'photos.quantity', 'posts.activity_90', 'posts.action_share'];

    /** [why it matters, what is still unverified, what to do when nothing failed] */
    private const AREA = [
        'identity' => ['A clear, recognizable name helps customers know they found the right business.', 'Your real business name still needs your confirmation.', 'Confirm your business name.'],
        'categories' => ['The right category helps Google show you to people searching for your kind of work.', 'Additional categories and Google’s full category list were not checked.', 'Confirm which additional categories describe work you really do.'],
        'keywords' => ['Clear wording connects you with people searching for the work you actually do.', 'Matching your wording to customer searches needs your confirmed services.', 'Confirm your services, then describe each one in plain words.'],
        'services' => ['Customers can see whether you do the exact job they need.', 'The public data does not show your full service list.', 'Confirm which services you offer so a list can be prepared.'],
        'description' => ['A clear description helps a customer decide quickly whether to contact you.', 'Some details need your confirmation.', 'Confirm the facts a new description should include.'],
        'reviews' => ['Recent, genuine reviews give customers more reason to trust and choose you.', 'Your review-request process is not confirmed.', 'Ask every recent customer for an honest review.'],
        'phone' => ['One correct number means interested customers can actually reach you.', 'Your preferred contact method is not confirmed.', 'Confirm the number customers should use.'],
        'address' => ['A correct location stops customers going to the wrong place or giving up.', 'Map position and visit arrangements are not verified.', 'Confirm your address and whether customers visit you.'],
        'service_areas' => ['Customers can tell whether you work where they are.', 'The service areas set on your profile cannot be seen publicly.', 'Confirm the towns or neighborhoods you serve.'],
        'hours' => ['Customers know when they can reach you before they try.', 'Holiday hours and real availability are not verified.', 'Confirm your hours, including holidays.'],
        'website' => ['An easy website turns interested visitors into inquiries.', 'Parts of the visitor journey are not verified.', 'Keep contact and service information easy to find on a phone.'],
        'photos' => ['Real photographs help customers judge your work before they contact you.', 'Photo subjects and quality were not assessed.', 'Add recent photos of your own work, premises or team.'],
        'posts' => ['Current updates show customers what you offer now.', 'No posts were returned. That does not prove you have never posted.', 'Confirm whether you post. If not, start with one update about a service you offer.'],
        'products' => ['Customers can see what they can buy before they visit or ask.', 'Your product list cannot be seen publicly.', 'Confirm your main products so a list can be prepared.'],
        'booking' => ['Fewer steps between finding you and contacting you means fewer people give up.', 'Booking and messaging options are not fully verified.', 'Confirm the one action you most want customers to take.'],
        'attributes' => ['Practical details answer questions customers have before they call or visit.', 'Profile attributes are not fully verified.', 'Confirm the practical details that are true for your business.'],
        'social' => ['Genuine social accounts let customers check you out further.', 'Whether these accounts are yours is not confirmed.', 'Tell us which social accounts are yours, if any.'],
        'category_features' => ['Customers of your kind of business look for particular details before choosing.', 'These are assessed in the rows above where public evidence allows.', 'Confirm which of these apply to you.'],
        'integrity' => ['An accurate profile that you control protects how customers find and reach you.', 'Verification and account control cannot be seen publicly.', 'Confirm you control this listing and that no other listing is yours.'],
    ];

    /** What a customer of each kind of business wants to see. */
    private const PHOTOS = [
        'home_services' => 'your completed work, tools, projects and team', 'veterinary' => 'your reception, exam rooms and team', 'dental_health' => 'your reception, practice, clinicians and facilities',
        'restaurant' => 'your food, dining area, exterior and atmosphere', 'retail' => 'your products, showroom and storefront',
        'hotel' => 'your rooms, facilities, entrance and amenities',
    ];

    /** An area improvement can cover several checks; these name only the one that fell short. */
    private const SPECIFIC = [
        'website.https' => 'Use a secure connection (HTTPS).', 'website.performance' => 'Make your website load faster on a phone.',
        'description.compliant_content' => 'Check that you can back up each claim in your description.', 'reviews.rating' => 'Read your lower-rated reviews and fix what repeats.', 'phone.click_to_call' => 'Make your number tappable on your website.',
    ];

    private const ALERT = [
        'integrity.possible_duplicate' => 'Another address or listing appears with your business name. Who controls it is not confirmed.',
        'integrity.verification' => 'Public data shows this listing as unclaimed. Please confirm.',
        'integrity.closure' => 'There is closure or relocation information to check.',
    ];

    /** An assessment note about a description claim, without references to what was supplied for checking. */
    public function backUp(string $note): string
    {
        // Only the wording quoted from the description is shown, never the reasoning around it.
        preg_match_all('/(?<!\p{L})["“\']([^"“”]{3,90}?)["”\'](?!\p{L})/u', $note, $quoted);
        $claims = array_slice(array_unique($quoted[1]), 0, 2);

        if ($claims === [] && preg_match('/superlative|ranking claim/i', $note) === 1) {
            return 'Your description calls the business the best or highly ranked. Keep that only if you can show where it comes from.';
        }

        return $claims === [] ? 'Your description includes a claim you should be able to back up.'
            : 'Check that you can back up “'.implode('” and “', $claims).'” in your description.';
    }

    public function claim(string $note): string
    {
        return ucfirst((string) preg_replace(
            ['/^No prohibited[^,]*, but /i', '/\b(the )?supplied (website )?(evidence|snippet)\b/i', '/\b(the )?supplied website/i', '/,? though [^.]*(?=\.)/i', '/ (that|which) what we could see does not support/i'],
            ['', 'what we could see', 'your website', '', ' that we could not verify'],
            trim($note)));
    }

    /**
     * @param  array<string, mixed>  $result  from ProfileAssessment::assess()
     * @return array<int, array<string, mixed>>
     */
    public function rows(array $result): array
    {
        $rows = [];
        foreach (config('profile_assessment.order') as $number => $key) {
            $area = $result['areas'][$key];
            $records = array_values(array_filter($result['records'], fn (array $r): bool => $r['area'] === $key));
            [$why, $unverified, $confirm] = self::AREA[$key];
            $lost = array_values(array_filter($records, fn (array $r): bool => in_array($r['state'], ['FAIL', 'PARTIAL'], true) && $r['weight'] > 0));
            usort($lost, fn (array $a, array $b): int => $this->lost($b) <=> $this->lost($a));

            $found = [];
            foreach ([...$lost, ...array_filter($records, fn (array $r): bool => $r['state'] === 'PASS' && $r['in_scope'])] as $record) {
                // A faulty link is not a missing link: say what was seen.
                $faulty = $record['check'] === 'phone.click_to_call' && $record['state'] === 'PARTIAL';
                $said = $faulty || (in_array($record['check'], self::NOTED, true) && ! ($record['check'] === 'services.no_duplicates' && $record['state'] === 'PASS'))
                    ? preg_replace(['/^1 public reviews/', '/; adjusted for sample size: \d+\.\d+/', '/stars from 1(?=[;.]|$)/'], ['1 public review', '', 'stars from 1 review'],
                        preg_replace_callback('/\b\d{4,}(?= public reviews|\.\z| comparable)|(?<=stars from )\d{4,}|(?<=listings is )\d{4,}/', fn (array $m): string => number_format((int) $m[0]), $record['explanation']))
                    : (self::SAY[$record['check']][$record['state'] === 'PASS' ? 1 : 0] ?? null);
                // A problem the owner cannot identify cannot be fixed: quote the name or the claim.
                if ($record['state'] !== 'PASS' && $record['check'] === 'description.compliant_content') {
                    $said = $this->backUp($record['explanation']);
                }
                // What is wrong with the replies differs, so it is not told as one fixed fault.
                if ($record['state'] !== 'PASS' && $record['check'] === 'reviews.reply_quality') {
                    $said = preg_match('/confrontational|argu|defensive|private|payment|disclos/i', $record['explanation']) === 1
                        ? 'At least one reply we read argues with the customer or shares private details. Check your replies.'
                        : 'Some replies we read could answer what the customer said more directly.';
                }
                if ($record['state'] !== 'PASS' && $record['check'] === 'identity.no_keywords' && filled($result['listing_name'] ?? null)) {
                    $said = "Your listing name on Google reads “{$result['listing_name']}”, which includes a list of services. Check it against your real business name.";
                }
                if ($said !== null && count($found) < 3) {
                    $found[$said] = $said;
                }
            }
            // The review total is stated once, with its comparison when there is one.
            if ($key === 'reviews' && preg_grep('/public reviews; median of/', $found)) {
                $found = array_combine($same = preg_replace('/^([\d.]+ stars) from [\d,]+ reviews?\.$/', '$1.', array_values($found)), $same);
            }
            // Observations worth telling the owner even though they cannot settle a check.
            $conflicts = [];
            $about = 'Your listing description mentions';
            if ($key === 'description') {
                foreach ($result['records'] as $record) {
                    if ($record['state'] === 'UNKNOWN' && str_starts_with($record['explanation'], $about)) {
                        $found = [$record['explanation'] => $record['explanation']] + $found;
                    }
                }
            }
            foreach ($records as $record) {
                if (str_starts_with($record['explanation'], $about)) {
                    continue;
                }
                if ($record['state'] === 'UNKNOWN' && in_array($record['evidence_status'], ['conflict', 'unavailable'], true) && preg_match('/^(Your|No owner|No website|None of) /', $record['explanation'])) {
                    $found = $record['evidence_status'] === 'conflict' ? [$record['explanation'] => $record['explanation']] + $found : $found + [$record['explanation'] => $record['explanation']];
                    if ($record['evidence_status'] === 'conflict' && $record['in_scope']) {
                        $conflicts[] = $record['check'];
                    }
                }
            }
            // The reply count already says that nobody replied.
            if (preg_grep('/^(0 of \d+ inspected|None of the \d+ newest)/', $found)) {
                $found = array_filter($found, fn (string $text): bool => ! str_starts_with($text, 'No owner replies'));
            }
            $gaps = array_values(array_filter(array_map(fn (array $r): ?string => self::SAY[$r['check']][0] ?? null, $lost)));
            $open = array_filter($records, fn (array $r): bool => $r['in_scope'] && $r['state'] === 'UNKNOWN' && ($r['weight'] > 0 || $r['access'] !== 'PUBLIC_OBSERVABLE'));
            $actions = array_slice(array_values(array_unique(array_map(fn (array $r): string => ($r['check'] === 'phone.click_to_call' && $r['state'] === 'PARTIAL' ? 'Write every tap-to-call link with +1 and the ten-digit number.' : (self::SPECIFIC[$r['check']] ?? $r['improvement'])), $lost))), 0, 2);
            $action = $actions !== [] ? implode(' ', $actions) : $confirm;
            // Posts that were returned must never be described as "no posts returned".
            if ($key === 'posts' && array_filter($records, fn (array $r): bool => in_array($r['state'], ['PASS', 'PARTIAL', 'FAIL'], true)) !== []) {
                [$unverified, $confirm] = ['Public data shows only a sample of posts, without their publication status.', 'Keep posting current updates.'];
            }
            if ($key === 'photos' && ($subjects = self::PHOTOS[$result['business']['vertical'] ?? ''] ?? null) !== null) {
                $confirm = "Check that your gallery shows {$subjects}, and add recent real photos where it does not.";
                $action = $actions === [] ? $confirm : $action;
            }
            if ($key === 'website' && ($result['business']['website'] ?? null) === '') {
                [$unverified, $action] = ['', 'Tell us whether you have a website. If not, consider adding one or a booking page.'];
            }
            $coverage = $area['coverage'];
            $reviews = $result['review_intelligence'] ?? null;
            if ($key === 'reviews' && $reviews !== null && $reviews['inspected'] > 0) {
                $say = fn (array $t): string => "{$t['theme']} ({$t['reviews']} reviews)";
                if ($reviews['recurring'] !== []) {
                    $found['themes'] = "Raised more than once in the {$reviews['low']} lower-rated of {$reviews['inspected']} reviews inspected: ".implode(', ', array_map($say, array_slice($reviews['recurring'], 0, 3))).'.';
                    $action = 'Look into '.$reviews['recurring'][0]['theme'].' first, then tell customers what changed where it is true.';
                } elseif (preg_grep('/Read your lower-rated reviews/', [$action])) {
                    $action = 'No complaint theme repeated in the sample.';
                }
                // Replies already given are never recommended again.
                if ($reviews['overdue'] === 0 && $reviews['recent_waiting'] === 0) {
                    $action = ($reviews['recurring'] === [] ? '' : $action.' ').'Every review inspected has a reply. Keep that routine.';
                }
                if ($reviews['recurring'] === [] && ($limit = (new ReviewIntelligence)->sampleLimit($reviews)) !== null) {
                    $found['sample'] = $limit;
                }
                if ($reviews['sensitive'] !== []) {
                    $action .= ' Have a person check the '.implode(' and ', array_column($reviews['sensitive'], 'theme')).' mention; it is an allegation, not a confirmed fact.';
                }
                if ($reviews['replied'] === 0 && $reviews['overdue'] === 0 && $reviews['recent_waiting'] > 0) {
                    $action = 'Reply to the recent reviews in your normal routine. None is overdue yet.';
                }
            }

            $row = [
                'number' => $number + 1, 'key' => $key, 'label' => $area['title'], 'status' => $area['status'], 'why' => $why,
                'score' => $area['score'], 'display' => $area['display'], 'band' => $area['band'], 'coverage' => $coverage,
                'value' => $area['display'] === null ? 'Needs verification' : $area['display'].'%',
                'note' => $coverage === null ? '' : ($coverage + 1e-9 >= 100 ? 'All public checks for this area verified' : (int) floor($coverage + 0.5).'% of this area verified'),
            ];

            if ($key === 'phone' && $actions === [] && in_array('phone.website_match', array_column(array_filter($records, fn (array $r): bool => $r['state'] === 'PASS'), 'check'), true)) {
                $action = 'No change needed. Check now and then that the number still reaches you.';
            }
            if ($key === 'hours' && $actions === [] && preg_grep('/may be holiday hours/', $found)) {
                $action = 'After the holidays, check that your listing shows the regular hours your website states.';
            }
            if ($key === 'services' && preg_grep('/^Your listing shows \d+ service/', $found)) {
                $action = 'Check these services are current and add any that are missing.';
            }

            // An area judged only on a narrower public question is never shown as "Excellent".
            $assessed = array_filter($records, fn (array $r): bool => $r['weight'] > 0 && in_array($r['state'], ['PASS', 'PARTIAL', 'FAIL'], true));
            if ($area['status'] === 'scored' && $area['display'] >= config('profile_score.incomplete_band.from')
                && $assessed !== [] && array_filter($assessed, fn (array $r): bool => $r['access'] !== 'PUBLIC_PARTIALLY_OBSERVABLE') === []) {
                $row = [...$row, 'value' => 'Good so far', 'display' => null, 'band' => config('profile_score.incomplete_band'), 'note' => 'Only a narrower public question could be checked'];
            }

            if ($area['status'] === 'not_applicable') {
                $row = [...$row, 'value' => 'Not applicable', 'note' => 'Not included in the score'];
                $found = ['This is not expected for your kind of business.'];
                $action = 'No action needed.';
            } elseif ($area['status'] === 'needs_connection') {
                $row['note'] = 'Cannot be seen publicly; needs your Google connection';
                $found[] = $unverified;
            } elseif ($key === 'integrity') {
                $severity = $result['alerts'][0]['severity'] ?? null;
                $duplicate = in_array('integrity.possible_duplicate', array_column($result['alerts'], 'check'), true);
                $row = [...$row, 'value' => match (true) {
                    in_array('integrity.closure', array_column($result['alerts'], 'check'), true), $severity === 'critical' => 'Action required',
                    $duplicate => 'Potential conflict',
                    $severity !== null => 'Needs confirmation',
                    default => 'Not verified',
                }, 'note' => 'A status, not a score'];
                $notes = array_column($result['records'], 'explanation', 'check');
                $found = array_map(fn (array $a): string => $a['check'] === 'integrity.closure' ? $notes[$a['check']] : (self::ALERT[$a['check']] ?? $a['label'].': please confirm.'), $result['alerts']);
                $found[] = $unverified;
            } elseif ($key === 'category_features') {
                // Internal handling rules are not things a customer looks for.
                $features = array_values(array_diff(config('profile_assessment.verticals.'.($result['business']['vertical'] ?? '').'.features', []),
                    ['Patient confidentiality', 'Regulated-content limits', 'Offer posts are restricted for hotels', 'Local inventory data']));
                $row = [...$row, 'value' => $features === [] ? 'Needs verification' : 'Checklist', 'note' => 'Counted within other rows, not twice'];
                $found = [$features === [] ? 'No specific checklist matches your business type yet.' : 'For your kind of business, customers look for: '.implode(', ', array_map(fn (string $f): string => str_replace('_', ' ', $f), $features)).'.', $unverified];
            } elseif ($open !== [] && $found === []) {
                $found[] = $unverified;
            }

            if ($key === 'social' && ($result['business']['website'] ?? null) === '') {
                $found = ['No website was listed, so social accounts could not be checked.'];
            }

            $passed = array_column(array_filter($records, fn (array $r): bool => $r['state'] === 'PASS'), 'check');
            if ($actions === [] && $key === 'identity' && array_diff(['identity.no_keywords', 'identity.public_consistency'], $passed) === []) {
                $action = 'No change needed, if this is the name on your signs.';
            }
            if ($actions === [] && $key === 'address' && in_array('address.website_match', $passed, true)) {
                $action = 'No change needed. Update both places if you move.';
            }
            if ($actions === [] && $key === 'social' && preg_grep('/^Your website links to (?!no )/', $found)) {
                $action = 'Check now and then that the linked accounts are current.';
            }
            if ($key === 'categories' && ($extra = array_values(array_filter((array) ($result['additional_categories'] ?? [])))) !== []) {
                $found = array_filter($found, fn (string $text): bool => ! str_starts_with($text, 'Additional categories'));
                $found[] = 'Your listing also shows '.count($extra).' additional '.(count($extra) === 1 ? 'category' : 'categories').', including '.implode(', ', array_slice($extra, 0, 3)).'.';
                $action = $actions === [] ? 'Check that each additional category describes work you really do.' : $action;
            }

            if ($area['status'] === 'scored') {
                if (in_array('phone.website_match', $conflicts, true)) {
                    [$row['value'], $row['display'], $action] = ['Needs confirmation', null, 'Confirm which number is current, then make the information consistent.'];
                } elseif ($area['display'] === 100 && $coverage + 1e-9 < 100) {
                    // A partly verified area is never shown as completely optimized.
                    [$row['value'], $row['display']] = ['Good so far', null];
                    $row['note'] = 'All verified checks passed; '.(int) floor($coverage + 0.5).'% of this area verified';
                }
            }

            // Nothing about reaching the business can read as verified while its operating status is in doubt.
            if (! ($result['operating']['eligible'] ?? true)) {
                $hold = [
                    'phone' => 'Confirm you are open for business and this number is answered.', 'hours' => preg_grep('/showed no opening hours/', $found) ? 'Once you confirm you are open, add your opening hours.' : 'Confirm you are open for business and that these hours apply.',
                    'booking' => 'Confirm you are open for business before adding ways to contact or book.', 'reviews' => 'Do not ask for new reviews until you have confirmed you are open for business.',
                    'services' => 'Wait until you have confirmed you are open for business.', 'attributes' => 'Wait until you have confirmed you are open for business.',
                    'posts' => 'Wait until you have confirmed you are open for business.', 'photos' => 'Wait until you have confirmed you are open for business.',
                ];
                if (isset($hold[$key])) {
                    $action = $hold[$key];
                    if (in_array($key, ['phone', 'hours', 'booking'], true)) {
                        $row = [...$row, 'value' => 'Needs confirmation', 'display' => null, 'note' => 'On hold until operating status is confirmed'];
                    }
                }
            }

            $rows[] = [...$row, 'gaps' => array_slice($gaps, 0, 2), 'found' => implode(' ', $found) ?: 'Nothing could be verified from public data.', 'action' => $action];
        }

        return $rows;
    }

    private function lost(array $record): float
    {
        return $record['weight'] * (1 - ($record['ratio'] ?? config("profile_score.points.{$record['state']}")));
    }
}
