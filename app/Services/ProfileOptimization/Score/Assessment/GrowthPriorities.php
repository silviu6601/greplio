<?php

namespace App\Services\ProfileOptimization\Score\Assessment;

/**
 * The headline and up to three priorities, chosen from observed evidence only.
 * Deterministic: a score alone never selects a headline or invents a problem.
 */
class GrowthPriorities
{
    private const KINDS = ['handyman' => 'handymen', 'plumber' => 'plumbers', 'dent' => 'dental practices', 'restaurant' => 'restaurants', 'hotel' => 'hotels', 'store' => 'stores'];

    /** How each kind of business names its customers and one extra piece of business. */
    private const TERMS = [
        'restaurant' => ['customers' => 'guests', 'unit' => 'order or booking', 'units' => 'orders or bookings'],
        'hotel' => ['customers' => 'guests', 'unit' => 'reservation', 'units' => 'reservations'],
        'retail' => ['customers' => 'shoppers', 'unit' => 'sale', 'units' => 'sales'],
        'dental_health' => ['customers' => 'patients', 'unit' => 'patient visit', 'units' => 'patient visits'],
        'default' => ['customers' => 'customers', 'unit' => 'job', 'units' => 'jobs'],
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
     * @return array{headline: string, summary: string, priorities: array<int, array<string, mixed>>, searches: array<int, array<string, mixed>>}
     */
    public function build(array $result, array $context): array
    {
        $rows = array_column($result['rows'], null, 'key');
        $records = array_column($result['records'], null, 'check');
        $vertical = $result['business']['vertical'] ?? null;
        $terms = $this->terms($vertical);
        $offerings = $context['offerings'] ?? [$context['category'] ?? ''];
        $searches = array_map(fn (array $s): array => [...$s, 'relevance' => (new SearchRelevance)->classify($s['keyword'], $offerings)], $context['visibility']);
        $core = array_values(array_filter($searches, fn (array $s): bool => $s['relevance']['commercial']));
        $weak = array_values(array_filter($core, fn (array $s): bool => $s['total'] > $s['top3'] * 2));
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
        $measured = fn (array $list): string => implode('; ', array_map(fn (array $s): string => "“{$s['keyword']}”: in the first three at {$s['top3']} of {$s['total']} locations", $list));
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

        // Until it is clear the business is trading, no growth or outreach is suggested.
        if (! $open['eligible']) {
            $add(200, 'open', 'Needs confirmation', 'First, confirm your business is open and reachable', (string) $open['note'],
                'Someone who reads this may not call at all.', 'If you are open, correct details and a factual reply show it. If you have closed, the listing should say so.',
                'Prepares a status checklist. No review requests or promotion are suggested until you answer.', 'Is the business still trading, and does the listed number work?');
            if ($strong !== []) {
                $add(30, 'protect', 'Maintenance', 'Your listing is still being found', $measured($strong).'.', 'People searching nearby can still reach this listing.',
                    'That makes accurate status and contact details more important.', 'Repeats the measurement after your status is confirmed.', 'Are these the services you still offer?');
            }

            return ['headline' => $strong !== []
                    ? 'First confirm you are trading. Your listing still appears in the top three for searches people nearby can make.'
                    : 'First confirm customers can still reach you.',
                'summary' => 'Public reviews raise a question about whether you are trading. It is not confirmed, and it comes before any growth work.',
                'priorities' => $sort(), 'searches' => $searches];
        }

        if ($weak !== []) {
            $add($mostlyWeak ? 100 : 55, 'discovery', 'Measured gap', $sells ? 'Be found for more of the services you offer' : 'Be found for more of the searches that matter',
                $measured($weak).'.', ucfirst($terms['customers']).' usually compare the businesses shown first.', 'Accurate services and clear wording help them see that you offer what they need. Position is not guaranteed.',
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
            $add($low ? 95 : ($few ? 92 : 75), 'reputation', 'Measured gap', $title, trim($facts),
                ucfirst($terms['customers']).' read reviews and replies before they choose.', 'Fixing a repeated problem, answering thoughtfully and collecting genuine reviews help someone decide with confidence.',
                'Drafts replies to real reviews and a neutral request you send to every genuine customer.', 'Approve each reply, and send the same request to all customers, whatever their experience.');
        }
        $journey = array_values(array_filter(['website', 'booking'], fn (string $k): bool => ($rows[$k]['status'] ?? null) === 'scored' && ($rows[$k]['gaps'] ?? []) !== []));
        $notes = $context['journey_notes'] ?? [];
        $books = in_array($vertical, ['hotel', 'restaurant', 'dental_health', 'beauty'], true);
        // Elsewhere only a concrete observed obstacle earns a place.
        if (($books && $journey !== []) || $notes !== []) {
            $working = ($context['booking_links'] ?? []) !== [] ? 'Your website already has booking or ordering links. ' : '';
            $add(65, 'journey', 'Measured gap', $books ? 'Fix the specific friction between Google and booking' : 'Fix what can stop someone reaching you',
                trim($working.implode(' ', $notes).' '.implode(' ', array_map(fn (string $k): string => implode(' ', $rows[$k]['gaps']), $journey))),
                'Someone who cannot act quickly may choose somewhere else.', 'Removing a concrete obstacle makes the next step easier.',
                'Lists each issue with where it was seen and checks it again.', 'Who maintains your website?');
        }
        if (($rows['posts']['status'] ?? null) === 'scored' && ($rows['posts']['display'] ?? 100) !== null && ($rows['posts']['display'] ?? 100) < 60) {
            // Updates more than a year old matter more than smaller website points.
            $add(($context['post_age_days'] ?? 0) > 365 ? 70 : 58, 'posts', 'Measured gap', 'Bring your Google updates up to date', $records['posts.latest']['explanation'],
                'Old updates say little about what you offer now.', 'Current posts give '.$terms['customers'].' a reason to choose you.',
                'Has a draft post ready below, built from your website, for you to check.', 'Is everything in the draft still true?');
        }
        $extra = preg_grep('/cater|party|private.?(event|dining)|group|meeting|wedding|event/i', $context['booking_links'] ?? []);
        if ($extra) {
            $events = array_values(array_filter($searches, fn (array $s): bool => preg_match('/cater|wedding|meeting|event/i', $s['keyword']) === 1));
            $leads = $events !== [] && array_filter($events, fn (array $s): bool => $s['total'] > $s['top3'] * 2) === [];
            $add(45, 'opportunity', 'Opportunity to explore', $vertical === 'hotel' ? 'Explore meeting and event enquiries' : 'Explore catering and group enquiries',
                'Your website has a link for group, event or catering requests.'.($events === [] ? '' : ' '.$measured($events).'.'),
                'These customers often search differently from everyday visitors.', ($leads ? 'You are in the first three at most sampled locations for this search, so the next step is making the offer easy to understand and request.'
                    : 'If you want more of this work, clearer wording about it could bring relevant enquiries.').' Search demand was not measured.',
                'Prepares wording for this offer and measures the same search again.', 'Do you want more of this business?');
        }
        if ($sells && $weak === []) {
            $add(34, 'services', 'Needs confirmation', 'Confirm what you offer', $rows['services']['found'],
                ucfirst($terms['customers']).' look for the exact thing they need.', 'A confirmed list helps them see that you offer it.',
                'Prepares the list and descriptions from your answers.', 'Which of these do you currently offer?');
        }
        if ($core !== [] && ! $mostlyWeak && $strong !== []) {
            $add(30, 'protect', 'Maintenance', 'Protect the visibility you already have', $measured($strong).'.',
                'This visibility is worth protecting.', 'Watching the same places shows early if nearby competitors move ahead.',
                'Repeats the measurement when monitoring is available and compares like with like.', 'Are there other searches you want measured?');
        }
        $add(20, 'upkeep', 'Maintenance', 'Keep your information current', 'Holiday hours and profile settings cannot be seen publicly.',
            'Wrong details can stop someone at the last step.', 'Accurate information helps '.$terms['customers'].' reach you when you are available.',
            'Checks your profile once you connect it.', 'Are your hours and holiday hours up to date?');

        return ['headline' => $this->headline($context, $core, $weak, $mostlyWeak, $few, $low, $unanswered, $conflict, $terms['customers']),
            'summary' => $this->summary($result, $core, $weak, $mostlyWeak),
            'priorities' => $sort(), 'searches' => $searches];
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
        $well = match (true) {
            $count === 1 => 'You show up well in the one relevant search we measured.',
            $weak === [] => 'You show up well in '.($count === 2 ? 'both' : "all {$count}").' relevant searches we measured.',
            default => 'You show up well in '.($count - count($weak))." of {$count} relevant searches we measured.",
        };
        $seen = $count === 1 ? 'the search we measured' : 'more of the searches that matter';

        return match (true) {
            $mostlyWeak && $few => "Customers near you often see other {$kind} first. Here are three changes to help more {$customers} find and choose you.",
            $mostlyWeak && ! $low && $rated !== null => ucfirst($customers)." rate you {$rated}. The next opportunity is being seen in {$seen}.",
            $mostlyWeak => "Nearby searches often show other {$kind} first. Here is where to start.",
            $count === 0 => 'Here is what to confirm and improve first.',
            $low => "{$well} Customer trust is the next thing to work on.",
            $unanswered => "{$well} Answering more reviews is a clear next step.",
            $conflict => "{$well} Make sure callers know which number to use.",
            default => "{$well} Here is what to protect and explore next.",
        };
    }

    private function summary(array $result, array $searches, array $weak, bool $mostlyWeak): string
    {
        $score = $result['overall']['display'];
        if ($searches === [] || $score === null) {
            return 'The profile score and search visibility are measured separately.';
        }

        return match (true) {
            $weak !== [] && $score >= 80 => 'A strong profile score does not mean strong visibility. In '.count($weak).' of '.count($searches).' relevant searches you were in the first three at fewer than half of the locations.',
            $score < 80 && ! $mostlyWeak => 'The score shows profile details to improve. It does not mean you cannot be found: see the searches below.',
            default => 'The profile score and search visibility are measured separately. One does not prove the other.',
        };
    }
}
