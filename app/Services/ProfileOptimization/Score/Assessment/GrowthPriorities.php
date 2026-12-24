<?php

namespace App\Services\ProfileOptimization\Score\Assessment;

/**
 * The headline and up to three priorities, chosen from observed evidence only.
 * Deterministic: a score alone never selects a headline or invents a problem.
 */
class GrowthPriorities
{
    private const KINDS = ['handyman' => 'handymen', 'plumber' => 'plumbers', 'dent' => 'dental practices', 'restaurant' => 'restaurants', 'hotel' => 'hotels', 'store' => 'stores'];

    /**
     * @param  array<string, mixed>  $result  assessment result including rows
     * @param  array{name: string, category?: string, rating?: float|null, reviews?: int|null, median_reviews?: float|null, replies?: array{seen: int, due: int, inspected: int}, visibility: array<int, array{keyword: string, found: int, top3: int, total: int}>, booking_links?: array<int, string>}  $context
     * @return array{headline: string, summary: string, priorities: array<int, array<string, mixed>>}
     */
    public function build(array $result, array $context): array
    {
        $rows = array_column($result['rows'], null, 'key');
        $records = array_column($result['records'], null, 'check');
        $searches = $context['visibility'];
        // A search that never names the trade or a place nearby may not be one customers use to find this business.
        $core = array_values(array_filter($searches, fn (array $s): bool => $this->core($s['keyword'], $context['category'] ?? '')));
        $weak = array_values(array_filter($core, fn (array $s): bool => $s['total'] > $s['top3'] * 2));
        $mostlyWeak = $core !== [] && count($weak) * 2 > count($core);
        $rating = $context['rating'] ?? null;
        $reviews = $context['reviews'] ?? null;
        $replies = $context['replies'] ?? ['seen' => 0, 'due' => 0, 'inspected' => 0];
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

        if ($context['closure'] ?? null) {
            $add(200, 'open', 'Needs confirmation', 'First, confirm your business is open and reachable', $context['closure'],
                'Customers who read this may not call at all.', 'If you are open, a correct profile and a reply to those reviews tell customers so. If you have closed, the listing should say it.',
                'Checks the number, hours and listing status with you before suggesting anything else.', 'Is the business still trading, and does the listed number work?');
        }
        if ($context['unclaimed'] ?? false) {
            $add(96, 'claim', 'Needs confirmation', 'Take control of your Google profile', 'Public data shows this listing as unclaimed.',
                'Without control you cannot correct details or answer customers.', 'Claiming the profile lets you keep information accurate and reply to reviews.',
                'Guides you through claiming it with Google.', 'Do you already manage this profile in a Google account?');
        }
        if ($weak !== []) {
            $add($mostlyWeak ? 100 : 55, 'discovery', 'Measured gap', $sells ? 'Be found for more of the services customers search for' : 'Be found for more of the searches that matter',
                $measured($weak).'.', 'Customers usually compare the businesses shown first.', 'Accurate services and clear wording help customers see that you offer what they need. Position is not guaranteed.',
                'Prepares service wording for the searches that match your work and measures the same places again.', 'Which of these searches describe work you actually want?');
        }
        if ($conflict) {
            $add(90, 'contact', 'Needs confirmation', 'Make sure customers have the right number', $records['phone.website_match']['explanation'],
                'A customer who sees different numbers may not know which to call.', 'One confirmed number per purpose makes it easier to call you.',
                'Puts both sources side by side and prepares the correction once you confirm.', 'Which number should customers use for this location?');
        }
        if ($few || $low || $unanswered) {
            $facts = ($reviews === null ? '' : number_format($reviews).' public '.($reviews === 1 ? 'review' : 'reviews').($rating === null ? '' : ", {$rating} stars").'.')
                .match (true) {
                    $replies['inspected'] === 0 => '',
                    $replies['inspected'] === 1 => $replies['seen'] === 1 ? ' That review has an owner reply.' : ' That review has no owner reply.',
                    $replies['due'] > 0 => " {$replies['seen']} of {$replies['due']} inspected reviews that are more than a week old have a reply.",
                    default => " {$replies['seen']} of the {$replies['inspected']} reviews inspected have an owner reply.",
                };
            $add($low ? 95 : ($few ? 92 : 75), 'reputation', 'Measured gap', $unanswered ? 'Answer customer feedback and build trust' : 'Build trust with genuine reviews', trim($facts),
                'People read reviews and replies before they choose.', 'Thoughtful replies and a steady flow of genuine reviews help a customer decide with confidence.',
                'Drafts replies to real reviews and a neutral request you send to every genuine customer.', 'Approve each reply, and send the same request to all customers, whatever their experience.');
        }
        $journey = array_values(array_filter(['website', 'booking'], fn (string $k): bool => ($rows[$k]['status'] ?? null) === 'scored' && ($rows[$k]['gaps'] ?? []) !== []));
        $books = in_array($result['business']['vertical'] ?? null, ['hotel', 'restaurant', 'dental_health', 'beauty'], true);
        if ($books && $journey !== []) {
            $add(65, 'journey', 'Measured gap', 'Smooth the path from Google to booking', implode(' ', array_map(fn (string $k): string => implode(' ', $rows[$k]['gaps']), $journey)),
                'A visitor who cannot act quickly may choose somewhere else.', 'A clear, fast next step turns more interested visitors into enquiries or bookings.',
                'Lists the website issues to fix and checks them again.', 'Which booking or enquiry step matters most to you?');
        }
        if (($rows['posts']['status'] ?? null) === 'scored' && ($rows['posts']['display'] ?? 100) !== null && ($rows['posts']['display'] ?? 100) < 60) {
            // Updates more than a year old matter more than smaller website points.
            $add(($context['post_age_days'] ?? 0) > 365 ? 70 : 58, 'posts', 'Measured gap', 'Bring your Google updates up to date', $records['posts.latest']['explanation'],
                'Old updates tell a customer little about what you offer now.', 'Current posts give customers reasons to visit, book or call.',
                'Drafts posts from facts you confirm.', 'What is current that customers should know about?');
        }
        $extra = preg_grep('/cater|party|private.?(event|dining)|group|meeting|wedding|event/i', $context['booking_links'] ?? []);
        if ($extra) {
            $add(45, 'opportunity', 'Opportunity to explore', 'Explore group, event and catering enquiries', 'Your website has a link for group, event or catering requests.',
                'These customers often search differently from everyday visitors.', 'If you want more of this work, making it visible on Google could bring relevant enquiries. Demand was not measured.',
                'Checks how you appear for those searches before preparing wording.', 'Do you want more of this business?');
        }
        if ($sells && $weak === []) {
            $add(34, 'services', 'Needs confirmation', 'Confirm what you offer', $rows['services']['found'],
                'Customers look for the exact thing they need.', 'A confirmed list helps customers see that you offer it.',
                'Prepares the list and descriptions from your answers.', 'Which of these do you currently offer?');
        }
        if ($core !== [] && ! $mostlyWeak) {
            $strong = array_values(array_filter($core, fn (array $s): bool => $s['total'] <= $s['top3'] * 2));
            $add(30, 'protect', 'Maintenance', 'Keep your position in the searches you do well in', $measured($strong).'.',
                'This visibility is worth protecting.', 'Watching the same places shows early if nearby competitors move ahead.',
                'Repeats the measurement when monitoring is available and compares like with like.', 'Are there other searches you want measured?');
        }
        $add(20, 'upkeep', 'Maintenance', 'Keep your information current', 'Holiday hours and profile settings cannot be seen publicly.',
            'Wrong details can stop a customer at the last step.', 'Accurate information helps customers reach you when you are available.',
            'Checks your profile once you connect it.', 'Are your hours and holiday hours up to date?');

        uasort($candidates, fn (array $a, array $b): int => $b['weight'] <=> $a['weight']);

        return ['headline' => ($context['closure'] ?? null)
                ? "{$context['name']}: first confirm customers can still reach you. Public reviews report that the business has closed."
                : $this->headline([...$context, 'visibility' => $core], $mostlyWeak, $few, $low, $unanswered, $conflict),
            'summary' => $this->summary($result, $core, $weak, $mostlyWeak),
            'priorities' => array_slice(array_values($candidates), 0, 3)];
    }

    private function core(string $keyword, string $category): bool
    {
        $words = array_filter(preg_split('/\W+/', mb_strtolower($category)), fn (string $w): bool => mb_strlen($w) >= 4 && ! in_array($w, ['store', 'shop', 'clinic'], true));
        $keyword = mb_strtolower($keyword);
        foreach ($words as $word) {
            if (str_contains($keyword, mb_substr($word, 0, 4))) {
                return true;
            }
        }

        return str_contains($keyword, 'near me') || str_contains($keyword, 'store');
    }

    private function headline(array $context, bool $mostlyWeak, bool $few, bool $low, bool $unanswered, bool $conflict): string
    {
        $name = $context['name'];
        $kind = 'businesses';
        foreach (self::KINDS as $needle => $plural) {
            if (str_contains(mb_strtolower($context['category'] ?? ''), $needle)) {
                $kind = $plural;
                break;
            }
        }
        $rated = ($context['rating'] ?? null) === null ? null : "{$context['rating']} stars";

        return match (true) {
            $mostlyWeak && $few => "Customers near you often see other {$kind} first. Here are three changes to help more customers find and choose you.",
            $mostlyWeak && ! $low && $rated !== null => "{$name}: customers rate you {$rated}. The next opportunity is being seen in more of the searches that matter.",
            $mostlyWeak => "{$name}: nearby searches often show others first. Here is where to start.",
            $context['visibility'] === [] => "{$name}: here is what to confirm and improve first.",
            $low => "{$name} shows up well in the searches we measured. Customer trust is the next thing to work on.",
            $unanswered => "{$name} shows up well in most searches we measured. Answering more customer reviews is a clear next step.",
            $conflict => "{$name} shows up well in most searches we measured. Make sure customers know which number to call.",
            default => "{$name} shows up well in most searches we measured. Here is what to protect and explore next.",
        };
    }

    private function summary(array $result, array $searches, array $weak, bool $mostlyWeak): string
    {
        $score = $result['overall']['display'];
        if ($searches === [] || $score === null) {
            return 'The profile score and search visibility are measured separately.';
        }
        $count = count($weak).' of '.count($searches);

        return match (true) {
            $score >= 80 && $weak !== [] => "Your profile has established strengths ({$score}%), yet in {$count} searches measured you were in the first three at fewer than half of the locations. There is still local discovery to win.",
            $score < 80 && ! $mostlyWeak => 'The score shows profile details to improve. It does not mean customers cannot find you: you were often in the first three in the searches measured.',
            default => 'The profile score and search visibility are measured separately. One does not prove the other.',
        };
    }
}
