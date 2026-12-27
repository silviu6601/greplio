<?php

namespace App\Services\ProfileOptimization\Score\Assessment;

/**
 * The headline and up to three priorities, chosen from observed evidence only.
 * Deterministic: a score alone never selects a headline or invents a problem.
 */
class GrowthPriorities
{
    private const KINDS = ['handyman' => 'handymen', 'plumber' => 'plumbers', 'veterinar' => 'veterinary practices', 'dent' => 'dental practices', 'restaurant' => 'restaurants', 'hotel' => 'hotels', 'store' => 'stores'];

    /** How each kind of business names its customers and one extra piece of business. */
    private const TERMS = [
        'restaurant' => ['customers' => 'guests', 'unit' => 'order or booking', 'units' => 'orders or bookings'],
        'hotel' => ['customers' => 'guests', 'unit' => 'reservation', 'units' => 'reservations'],
        'retail' => ['customers' => 'shoppers', 'unit' => 'sale', 'units' => 'sales'],
        'dental_health' => ['customers' => 'patients', 'unit' => 'patient visit', 'units' => 'patient visits'],
        'veterinary' => ['customers' => 'pet owners', 'unit' => 'pet visit', 'units' => 'pet visits'],
        'default' => ['customers' => 'customers', 'unit' => 'job', 'units' => 'jobs'],
    ];

    /** [goal when nearby searches are missed, the matching first action] */
    private const DISCOVERY = [
        'hotel' => ['Turn more searches into reservations', 'Help travelers discover your hotel'],
        'restaurant' => ['Bring more guests through the door', 'Be found by more people choosing where to eat'],
        'retail' => ['Bring more shoppers to your store', 'Be found by more shoppers'],
        'dental_health' => ['Attract the right patients', 'Be found by patients looking for your treatments'],
        'veterinary' => ['Reach more pet owners', 'Be found by pet owners looking for care for their animals'],
        'default' => ['Find new customers', 'Be found by people who need the work you do'],
    ];

    /** @return array{customers: string, unit: string, units: string} */
    public function terms(?string $vertical): array
    {
        return self::TERMS[$vertical ?? 'default'] ?? self::TERMS['default'];
    }

    /**
     * @param  array<string, mixed>  $result  assessment result including rows
     * @param  array<string, mixed>  $context  name, category, rating, reviews, median_reviews, replies, visibility,
     *                                         offerings, booking_links, journey_notes, review_intelligence, operating, unclaimed, post_age_days
     * @return array{strategy: array{key: string, goal: string, plan: string}, headline: string, summary: string, priorities: array<int, array<string, mixed>>, searches: array<int, array<string, mixed>>}
     */
    public function build(array $result, array $context): array
    {
        $rows = array_column($result['rows'], null, 'key');
        $records = array_column($result['records'], null, 'check');
        $vertical = $result['business']['vertical'] ?? null;
        $terms = $this->terms($vertical);
        $offerings = $context['offerings'] ?? [$context['category'] ?? ''];
        $demand = array_column($context['demand'] ?? [], null, 'keyword');
        $searches = array_map(fn (array $s): array => [...$s, 'relevance' => (new SearchRelevance)->classify($s['keyword'], $offerings),
            'volume' => $demand[$s['keyword']]['volume'] ?? null, 'group' => $demand[$s['keyword']]['group'] ?? null], $context['visibility']);
        // Work the owner has not confirmed, and price research, are never counted as a visibility gap.
        $core = array_values(array_filter($searches, fn (array $s): bool => $s['relevance']['commercial'] && ! in_array($s['group'], ['confirm', 'price', 'excluded', 'research', 'brand'], true)));
        usort($core, fn (array $a, array $b): int => ($b['volume'] ?? -1) <=> ($a['volume'] ?? -1));
        // A search already answered by another listing at the same premises is not a gap.
        $weak = array_values(array_filter($core, fn (array $s): bool => $s['total'] > max($s['top3'], $s['related_top3'] ?? 0) * 2));
        $mostlyWeak = $core !== [] && count($weak) * 2 > count($core);
        $strong = array_values(array_filter($core, fn (array $s): bool => $s['total'] <= $s['top3'] * 2));
        $rating = $context['rating'] ?? null;
        $reviews = $context['reviews'] ?? null;
        $replies = $context['replies'] ?? ['seen' => 0, 'due' => 0, 'inspected' => 0];
        $intelligence = $context['review_intelligence'] ?? null;
        $recurring = $intelligence['recurring'] ?? [];
        $open = $context['operating'] ?? ['eligible' => true, 'note' => null, 'state' => 'not_in_question'];
        $few = $reviews !== null && ($reviews < 10 || (($context['median_reviews'] ?? null) && $reviews < $context['median_reviews'] / 2));
        $low = $rating !== null && $rating < 4.0;
        $unanswered = $replies['due'] >= 3 && $replies['due'] > $replies['seen'] * 2;
        $conflict = ($records['phone.website_match']['evidence_status'] ?? null) === 'conflict';
        $sells = ($rows['services']['status'] ?? null) !== 'not_applicable';
        $city = $context['city'] ?? null;
        $measured = fn (array $list): string => implode('; ', array_map(fn (array $s): string => "“{$s['keyword']}”".($s['volume'] === null || $city === null ? '' : ' (about '.number_format($s['volume'])." searches a month in {$city})").": in the first three at {$s['top3']} of {$s['total']} locations", $list));
        $candidates = [];
        $add = function (int $weight, string $key, string $type, string $title, string $found, string $why, string $helps, string $greplio, string $confirm) use (&$candidates): void {
            $candidates[$key] ??= compact('weight', 'key', 'type', 'title', 'found', 'why', 'helps', 'greplio', 'confirm');
        };
        $sort = function () use (&$candidates): array {
            uasort($candidates, fn (array $a, array $b): int => $b['weight'] <=> $a['weight']);

            return array_slice(array_values($candidates), 0, 3);
        };

        if ($context['unclaimed'] ?? false) {
            $add(96, 'claim', 'Needs confirmation', 'Take control of your Google profile', 'Public data shows this listing as unclaimed.',
                'Without control you cannot correct details or answer '.$terms['customers'].'.', 'Claiming the profile lets you keep information accurate and reply to reviews.',
                'Explains Google’s claiming steps and what to have ready.', 'Do you already manage this profile in a Google account?');
        }

        // Without the website there is nothing to call a claim wrong by: it is a question, not a fault.
        if (($records['description.compliant_content']['state'] ?? null) === 'FAIL' && ($context['website_read'] ?? true) === false) {
            $add(50, 'statement', 'Needs confirmation', 'Check the claims in your description',
                (new ProfileAssessmentPresentation)->backUp($records['description.compliant_content']['explanation']),
                ucfirst($terms['customers']).' may rely on them when they decide.', 'Claims you can show are easier to trust.',
                'Prepares wording without the claims you cannot support.', 'Is each claim true today, and can you show where it comes from?');
        } elseif (($records['description.compliant_content']['state'] ?? null) === 'FAIL') {
            $add(93, 'statement', 'Measured gap', 'Correct a statement in your description', (new ProfileAssessmentPresentation)->backUp($records['description.compliant_content']['explanation']),
                ucfirst($terms['customers']).' may rely on it when they decide.', 'A description that matches your website avoids a misunderstanding.',
                'Prepares corrected wording for you to approve.', 'Which statement is correct?');
        }
        if (($records['identity.no_keywords']['state'] ?? null) === 'FAIL' && filled($context['listing_name'] ?? null)) {
            $add(85, 'listing_name', 'Measured gap', 'Check your business name on Google', "Your listing name reads “{$context['listing_name']}”.",
                'Google’s guidelines ask for your real-world business name, and a listing that adds services to it can be edited or suspended.', 'Using your real name lowers that risk.',
                'Prepares the corrected name for you to approve.', 'What name do you use on your signs, invoices and website?');
        }

        // The website points to another listing with far more reviews: which one is current comes first.
        $other = $context['main_listing_question'] ?? null;
        if ($other !== null) {
            $add(101, 'which_listing', 'Needs confirmation', 'Confirm which Google listing is your main one', ($other['same_address'] ?? false ? 'Another listing at your address uses your website and has ' : "Your website gives {$other['street']}, where another listing uses your website and has ").number_format($other['reviews']).' reviews. This one has '.number_format((int) $reviews).'.',
                'Reviews and updates added to the wrong listing may not reach '.($vertical === 'veterinary' ? '' : 'your ').$terms['customers'].'.', 'Settling this first puts later work on the listing you actually use.',
                'Puts both listings side by side. It does not assume who owns them.', 'Do you manage both listings, and which one is current?');
        }

        // Until it is clear the business is open, no growth or outreach is suggested.
        if (! $open['eligible']) {
            $add(200, 'open', 'Needs confirmation', 'First, confirm your business is open and reachable', (string) $open['note'],
                'Someone who reads this may not call at all.', 'If you are open, correct details and a factual reply show it. If you have closed, the listing should say so.',
                'Prepares a status checklist. No review requests or promotion are suggested until you answer.', 'Is the business still open, and does the listed number work?');
            if ($strong !== []) {
                $add(30, 'protect', 'Maintenance', 'Your listing is still being found', $measured($strong).'.', 'People searching nearby can still reach this listing.',
                    'That makes accurate status and contact details more important.', 'Repeats the measurement after your status is confirmed.', 'Are these the services you still offer?');
            }

            return ['strategy' => ['key' => 'status', 'goal' => 'First confirm you are open', 'plan' => 'Nothing that brings in new customers is recommended until you confirm the business is operating and reachable.'],
                'headline' => $strong !== []
                    ? 'First confirm you are open for business. Some nearby searches still show your listing in the top three.'
                    : 'First confirm customers can still reach you.',
                'summary' => 'Public reviews raise a question about whether you are still open. It is not confirmed, and it comes before any growth work.',
                'priorities' => $sort(), 'searches' => $searches];
        }

        // A gap told as its own priority (group or event requests) is not told again as general visibility.
        $told = preg_grep('/cater|party|private.?(event|dining)|group|meeting|wedding|event/i', $context['booking_links'] ?? []) === [] ? []
            : array_column(array_filter($weak, fn (array $s): bool => preg_match('/cater|wedding|meeting|event/i', $s['keyword']) === 1), 'keyword');
        $elsewhere = array_values(array_filter($weak, fn (array $s): bool => ! in_array($s['keyword'], $told, true)));
        if ($elsewhere !== []) {
            $add($mostlyWeak ? 100 : 55, 'discovery', 'Measured gap', (self::DISCOVERY[$vertical ?? 'default'] ?? self::DISCOVERY['default'])[1],
                $measured($elsewhere).'.'.$this->elsewhere($elsewhere, $context['main_listing_question']['top3'] ?? []), ucfirst($terms['customers']).' usually compare the businesses shown first.', 'Accurate services and clear wording help them see that you offer what they need. Position is not guaranteed.',
                'Prepares wording for the searches that match your business and measures the same places again.', 'Which of these searches describe business you actually want?');
        }
        if ($conflict) {
            $add(90, 'contact', 'Needs confirmation', 'Make sure '.$terms['customers'].' have the right number', $records['phone.website_match']['explanation'],
                'Someone who sees different numbers may not know which to call.', 'One confirmed number per purpose makes it easier to call you.',
                'Puts both sources side by side and prepares the correction once you confirm.', 'Which number should callers use for this location?');
        }
        $theme = $recurring[0] ?? null;
        if ($few || $low || $unanswered || ($theme !== null && $theme['reviews'] >= 5)) {
            $facts = ($reviews === null ? '' : number_format($reviews).' public '.($reviews === 1 ? 'review' : 'reviews').($rating === null ? '' : ", {$rating} stars").'.')
                .match (true) {
                    $replies['inspected'] === 0 => '',
                    $replies['inspected'] === 1 => $replies['seen'] === 1 ? ' That review has an owner reply.' : ' That review has no owner reply.',
                    $replies['due'] > 0 => " {$replies['seen']} of {$replies['due']} inspected reviews that are more than a week old have a reply.",
                    default => " {$replies['seen']} of the {$replies['inspected']} reviews inspected have an owner reply.",
                }
            .($theme === null ? '' : " The most repeated point in lower-rated reviews inspected: {$theme['theme']} ({$theme['reviews']} reviews).");
            $title = match (true) {
                $theme !== null && $theme['reviews'] >= 5 => "Act on what reviews repeat: {$theme['theme']}",
                $unanswered => 'Answer customer feedback and build trust',
                default => 'Build trust with genuine reviews',
            };
            // A handful of reviews is a material weakness, ahead of wording corrections.
            $add($few && $reviews < 10 ? 96 : ($low ? 95 : ($few ? 92 : 75)), 'reputation', 'Measured gap', $title, trim($facts),
                ucfirst($terms['customers']).' read reviews and replies before they choose.', ($theme === null ? '' : 'Fixing a repeated problem, ').($theme === null ? 'Answering thoughtfully and collecting genuine reviews help' : 'answering thoughtfully and collecting genuine reviews help').' someone decide with confidence.',
                'Drafts replies to real reviews and a neutral request you send to every genuine customer.', 'Approve each reply, and send the same request to all customers, whatever their experience.');
        }
        $journey = array_values(array_filter(['website', 'booking'], fn (string $k): bool => ($rows[$k]['status'] ?? null) === 'scored' && ($rows[$k]['gaps'] ?? []) !== []));
        $notes = $context['journey_notes'] ?? [];
        $books = in_array($vertical, ['hotel', 'restaurant', 'dental_health', 'veterinary', 'beauty'], true);
        // Elsewhere only a concrete observed obstacle earns a place.
        if (($books && $journey !== []) || $notes !== []) {
            // An observed obstacle is named; unverified checks are not presented as one.
            $call = preg_grep('/tap-to-call/', $notes) !== [];
            $gaps = $notes !== [] ? $notes : array_merge(...array_map(fn (string $k): array => $rows[$k]['gaps'], $journey));
            $slow = preg_grep('/seconds to load|slow to load/', $gaps) !== [];
            $action = match (true) {
                $vertical === 'hotel' => 'book a stay', $vertical === 'restaurant' => 'order or book', in_array($vertical, ['dental_health', 'veterinary'], true) => 'ask for an appointment',
                default => 'contact you',
            };
            // One timed page load is a weaker signal than a broken call link or work the business is missing.
            $add($slow && ! $call ? 40 : 65, 'journey', 'Measured gap',
                match (true) {
                    $call => 'Fix the call link on your website so people can '.$action, $slow => 'Make your website load faster on phones', default => 'Make it clearer on your website how to '.$action
                },
                $notes !== [] ? implode(' ', $notes) : implode(' ', array_map(fn (string $k): string => implode(' ', $rows[$k]['gaps']), $journey)),
                match (true) {
                    $call => 'Someone who taps to call on a phone may not get through.', $slow => 'People on a phone may leave before the page appears.', default => 'Someone who cannot see the next step may choose somewhere else.'
                },
                match (true) {
                    $call => 'A working call link lets people reach you in one tap.', $slow => 'A faster page lets people see your offer before they give up.', default => 'A clear next step makes it easier to '.$action.'.'
                },
                $call ? 'Gives you the exact link correction and checks the page again.' : 'Lists what was seen and checks the page again.', 'Who maintains your website?');
        }
        if (($rows['posts']['status'] ?? null) === 'scored' && ($rows['posts']['display'] ?? 100) !== null && ($rows['posts']['display'] ?? 100) < 60) {
            // Updates more than a year old matter more than smaller website points.
            $add(($context['post_age_days'] ?? 0) > 365 ? 70 : 58, 'posts', 'Measured gap', 'Bring your Google updates up to date', $records['posts.latest']['explanation'],
                'Old updates say little about what you offer now.', 'Current posts give '.$terms['customers'].' a reason to choose you.',
                'Has a draft post ready below, built from your website, for you to check.', 'Is everything in the draft still true?');
        }
        // Shops are found by what they stock. Searches naming a product, not a place or a service.
        $products = $vertical === 'retail' ? array_slice(array_values(array_filter((array) ($context['demand'] ?? []), fn (array $r): bool => ($r['group'] ?? '') === 'customer'
            && (int) ($r['volume'] ?? 0) > 0 && preg_match('/\b(near me|store|shop|repair|service|delivery|shipping|open|in)\b|florist/i', (string) $r['keyword']) !== 1
            // A search naming the kind of business or its town is not a product.
            && array_intersect(preg_split('/\W+/', mb_strtolower((string) $r['keyword'])), preg_split('/\W+/', mb_strtolower(implode(' ', $offerings)), -1, PREG_SPLIT_NO_EMPTY)) === [])), 0, 3) : [];
        if ($products !== []) {
            $unmeasured = array_filter($products, fn (array $r): bool => empty($r['total']));
            $add(72, 'products', 'Opportunity to explore', 'Show shoppers what you stock',
                'People search for '.implode(', ', array_map(fn (array $r): string => "“{$r['keyword']}” (about ".number_format((int) $r['volume']).' a month)', $products)).'.'
                    .($unmeasured === [] ? '' : ' Your map position has not been checked for all of these.'),
                'A shopper who can see you carry what they want has a reason to visit.', 'A clear product list helps them decide before they travel.',
                'Prepares a short product line below from the items you confirm.', 'Which of these do you keep in stock?');
        }
        // A hotel with its own booking page has a reason to send guests there.
        if ($vertical === 'hotel' && ($context['booking_links'] ?? []) !== []) {
            $add(70, 'direct', 'Opportunity to explore', 'Make booking direct the easy choice', 'Your website has its own online booking link.',
                'Guests often compare your website with booking sites before they decide where to book.', 'A clear, honest reason to book with you helps them finish on your website.',
                'Drafts direct-booking wording below. It adds no benefit you have not confirmed.', 'What, if anything, does a guest get only by booking with you directly?');
        }
        $extra = preg_grep('/cater|party|private.?(event|dining)|group|meeting|wedding|event/i', $context['booking_links'] ?? []);
        if ($extra) {
            $events = array_values(array_filter($searches, fn (array $s): bool => preg_match('/cater|wedding|meeting|event/i', $s['keyword']) === 1));
            $leads = $events !== [] && array_filter($events, fn (array $s): bool => $s['total'] > $s['top3'] * 2) === [];
            $volume = array_sum(array_map(fn (array $s): int => (int) ($s['volume'] ?? 0), array_slice($events, 0, 1)));
            $demand = match (true) {
                $volume === 0 => ' We have no local demand figure for it.',
                $volume < 100 => ' Few people search for it (about '.number_format($volume).' a month), so treat it as a modest extra.',
                default => '',
            };
            // Where the business already shows, the gain is in the request itself, not in being found.
            // Searches taken out of general visibility bring its rank with them, so the gap is not lost.
            $add(max($events !== [] && ! $leads && $volume >= 100 ? 60 : 45, $told === [] ? 0 : ($mostlyWeak ? 100 : 55)), 'opportunity', 'Opportunity to explore', match (true) {
                $vertical === 'hotel' => $leads ? 'Make meeting and event inquiries easy to send' : 'Explore meeting and event inquiries',
                default => $leads ? 'Make catering and group requests easy to send' : 'Explore catering and group inquiries',
            },
                'Your website has a link for group, event or catering requests.'.($events === [] ? '' : ' '.$measured($events).'.'),
                'One group or event request can be worth much more than one everyday visit.', ($leads ? 'People already see you for this search. Check that your request page states the options, the notice needed and how to ask; I have not reviewed that page.'
                    : 'If you want more of this work, clearer wording about it could bring relevant inquiries.').$demand,
                $leads ? 'Drafts inquiry wording below for you to compare with your request page.' : 'Prepares wording for this offer and measures the same search again.', 'Do you want more of this business?');
        }
        // A business that already shows well keeps what works before anything is fixed.
        $thriving = $core !== [] && $weak === [];
        if ($thriving && ! $few && ! $low && ! $unanswered && $reviews !== null && $rating !== null && $rating >= 4.5) {
            $add(36, 'reputation_keep', 'Maintenance', 'Keep your reputation strong', number_format($reviews)." public reviews, {$rating} stars.",
                ucfirst($terms['customers']).' compare ratings and recent reviews before they choose.', 'A steady reply routine shows new '.$terms['customers'].' that feedback is read.',
                'Drafts replies for your approval once you connect. This is built but not yet proven on a live profile.', 'Who should approve replies?');
        }
        if ($sells && $weak === []) {
            $add(34, 'services', 'Needs confirmation', 'Confirm what you offer', $rows['services']['found'],
                ucfirst($terms['customers']).' look for the exact thing they need.', 'A confirmed list helps them see that you offer it.',
                'Prepares the list and descriptions from your answers.', 'Which of these do you currently offer?');
        }
        if ($core !== [] && ! $mostlyWeak && $strong !== []) {
            $add($thriving ? 40 : 30, 'protect', 'Maintenance', 'Protect the visibility you already have', $measured($strong).'.',
                'This visibility is worth protecting.', 'Watching the same places shows early if nearby competitors move ahead.',
                'Repeats the measurement when monitoring is available and compares like with like.', 'Are there other searches you want measured?');
        }
        $add(20, 'upkeep', 'Maintenance', 'Keep your information current', 'Holiday hours and profile settings cannot be seen publicly.',
            'Wrong details can stop someone at the last step.', 'Accurate information helps '.$terms['customers'].' reach you when you are available.',
            'Checks your profile once you connect it.', 'Are your hours and holiday hours up to date?');

        $strategy = match (true) {
            $mostlyWeak => ['key' => 'discovery', 'goal' => (self::DISCOVERY[$vertical ?? 'default'] ?? self::DISCOVERY['default'])[0], 'plan' => 'Most of your opportunity is in searches where nearby '.$terms['customers'].' see other businesses first.'],
            $unanswered || $low || $few => ['key' => 'trust', 'goal' => 'Turn visibility into trust and contact', 'plan' => 'You are already found. The gain is in giving '.$terms['customers'].' more reason to choose you and an easy way to reach you.'],
            $thriving => ['key' => 'grow', 'goal' => 'Protect your success and add new business', 'plan' => 'Your profile is working. Keep it that way and look for extra kinds of business.'],
            default => ['key' => 'mixed', 'goal' => 'Win more of the searches you are missing', 'plan' => 'You show well in some searches and not in others.'],
        };

        return ['strategy' => $strategy, 'headline' => $this->headline($context, $core, $weak, $mostlyWeak, $few, $low, $unanswered, $conflict, $terms['customers']),
            'summary' => $this->summary($result, $core, $weak, $mostlyWeak),
            'priorities' => $sort(), 'searches' => $searches];
    }

    /**
     * Where the other listing that shares the website already leads, which changes what the gap means.
     *
     * @param  array<int, array{keyword: string, total: int}>  $weak
     * @param  array<string, int>  $top3
     */
    private function elsewhere(array $weak, array $top3): string
    {
        $notes = [];
        foreach ($weak as $search) {
            if (($top3[$search['keyword']] ?? 0) * 2 >= $search['total']) {
                $notes[] = " The other listing that uses your website is in the first three at {$top3[$search['keyword']]} of {$search['total']} places for “{$search['keyword']}”.";
            }
        }

        return implode('', $notes);
    }

    /** The business name is shown above the headline, so it is not repeated here. */
    private function headline(array $context, array $core, array $weak, bool $mostlyWeak, bool $few, bool $low, bool $unanswered, bool $conflict, string $customers): string
    {
        $kind = 'businesses';
        foreach (self::KINDS as $needle => $plural) {
            if (str_contains(mb_strtolower($context['category'] ?? ''), $needle)) {
                $kind = $plural;
                break;
            }
        }
        $rated = ($context['rating'] ?? null) === null ? null : "{$context['rating']} stars";
        $count = count($core);
        // Only this listing's own results count as showing up.
        $own = count(array_filter($core, fn (array $s): bool => $s['total'] <= $s['top3'] * 2));
        $well = match (true) {
            $own === 0 => 'Another listing at your address already appears in the searches we measured.',
            $count === 1 => 'You show up well in the one relevant search we measured.',
            $own === $count => 'You show up well in '.($count === 2 ? 'both' : "all {$count}").' relevant searches we measured.',
            default => "You show up well in {$own} of {$count} relevant searches we measured.",
        };
        $seen = $count === 1 ? 'the search we measured' : 'many searches for what you offer';

        return match (true) {
            $mostlyWeak && $few => "Customers near you often see other {$kind} first. Here are three changes to help more {$customers} find and choose you.",
            $mostlyWeak && ! $low && $rated !== null => "Your {$customers} rate you {$this->praise($context)}. But {$seen} show other {$kind} first.",
            $mostlyWeak => "Nearby searches often show other {$kind} first. Here is where to start.",
            $count === 0 => 'Here is what to confirm and improve first.',
            $low => "{$well} Customer trust is the next thing to work on.",
            $unanswered => "{$well} Answering more reviews is a clear next step.",
            $conflict => "{$well} Make sure callers know which number to use.",
            default => "{$well} Here is what to protect and explore next.",
        };
    }

    /** "Highly" only for a rating that earns it; otherwise the number speaks. */
    private function praise(array $context): string
    {
        return $context['rating'] >= 4.5 ? 'highly' : "{$context['rating']} stars";
    }

    private function summary(array $result, array $searches, array $weak, bool $mostlyWeak): string
    {
        $score = $result['overall']['display'];
        if ($searches === [] || $score === null) {
            return 'The profile score and search visibility are measured separately.';
        }

        return match (true) {
            $weak !== [] && $score >= 80 => 'A strong profile score does not mean strong visibility. In '.count(array_filter($searches, fn (array $s): bool => $s['total'] > $s['top3'] * 2)).' of '.count($searches).' relevant searches you were in the first three at fewer than half of the locations.',
            $score < 80 && ! $mostlyWeak => 'The score shows profile details to improve. It does not mean you cannot be found: see the searches below.',
            default => 'The profile score and search visibility are measured separately. One does not prove the other.',
        };
    }
}
