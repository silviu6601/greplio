<?php

namespace App\Services\ProfileOptimization\Score\Assessment;

/**
 * What the inspected reviews actually support: counts, reply behavior and themes, each scoped to the
 * sample. A theme is recurring only when several separate reviews raise it, and a sensitive
 * allegation is passed to a person, never stated as fact.
 */
class ReviewIntelligence
{
    private const RECURRING = 3;

    private const COMPLAINTS = [
        'noise' => '/\b(nois[ey]\w*|loud|thin walls|couldn.t sleep|pounding)\b/i',
        'room or premises condition' => '/\b(dirty|dingy|dusty|filthy|run[- ]down|broken|damaged|stains?|unkept|outdated|not clean)\b/i',
        'staff attitude' => '/\b(rude|dismissive|arrogant|disrespectful|unprofessional|condescending|bad attitude|(poor|bad|terrible|worst|lack of|no) (customer )?service|treated (me|us) poorly)\b/i',
        'waiting and delays' => '/\b(wait(ed|ing)?|on hold|delay(ed|s)?|hours? late|slow)\b/i',
        'charges and billing' => '/\b(charged?|billing|refund|overpriced|out of pocket|hidden fee|deposit)\b/i',
        // A problem with a booking, not merely the word appointment.
        'booking and scheduling' => '/\b(cancel+ed|reschedul\w+|no record of|(appointment|reservation|booking)s?\b[^.!?]{0,60}\b(lost|wrong|missing|mistake|not in)|(scheduled|booked)\b[^.!?]{0,120}\b(without|not in|wrong|only to)|call(ed)? (them )?(more than )?\d+ times)\b/i',
    ];

    private const SENSITIVE = [
        'pests' => '/\b(bed ?bugs?|roach(es)?|cockroach\w*|mice|rats?|infest\w*)\b/i',
        'health or injury' => '/\b(food poisoning|sick after|injur\w+|infection|mold)\b/i',
        'theft, safety or discrimination' => '/\b(stole|stolen|theft|unsafe|assault\w*|harass\w*|racis\w+|discriminat\w+)\b/i',
    ];

    private const PRAISE = [
        'friendly, helpful staff' => '/\b(friendly|helpful|kind|welcoming|courteous|attentive)\b/i',
        'knowledge and expertise' => '/\b(knowledgeable|expert\w*|professional|explained)\b/i',
        'quality' => '/\b(delicious|best|excellent|amazing|quality|fantastic|great food|great work)\b/i',
        'location' => '/\b(location|walking distance|close to|convenient)\b/i',
        'clean, comfortable space' => '/\b(clean|comfortable|cozy|spacious|beautiful)\b/i',
        'selection' => '/\b(selection|inventory|variety|options)\b/i',
    ];

    /**
     * @param  array<int, array<string, mixed>>  $reviews  newest first
     * @return array<string, mixed>
     */
    public function analyze(array $reviews, ?string $observedAt, int $graceDays = 7): array
    {
        $now = strtotime((string) $observedAt) ?: time();
        $time = fn (array $row): int => (int) strtotime((string) ($row['timestamp'] ?? ''));
        $stars = fn (array $row): float => (float) data_get($row, 'rating.value', 0);
        $low = array_values(array_filter($reviews, fn (array $row): bool => $stars($row) > 0 && $stars($row) <= 3));
        $high = array_values(array_filter($reviews, fn (array $row): bool => $stars($row) >= 4));
        $replied = array_values(array_filter($reviews, fn (array $row): bool => filled($row['owner_answer'] ?? null)));
        $waiting = array_values(array_filter($reviews, fn (array $row): bool => blank($row['owner_answer'] ?? null) && $time($row) > $now - $graceDays * 86400));
        $openings = array_count_values(array_map(fn (array $row): string => mb_substr(mb_strtolower(preg_replace('/\W+/', ' ', strip_tags((string) $row['owner_answer']))), 0, 30), $replied));
        $times = array_filter(array_map($time, $reviews));

        $match = function (array $themes, array $set) use ($time): array {
            $found = [];
            foreach ($themes as $label => $pattern) {
                $hits = array_filter($set, fn (array $row): bool => preg_match($pattern, (string) ($row['review_text'] ?? '')) === 1);
                if ($hits !== []) {
                    $found[] = ['theme' => $label, 'reviews' => count($hits), 'latest' => date('F j, Y', max(array_map($time, $hits)))];
                }
            }
            usort($found, fn (array $a, array $b): int => $b['reviews'] <=> $a['reviews']);

            return $found;
        };
        $complaints = $match(self::COMPLAINTS, $low);

        return [
            'inspected' => count($reviews),
            'from' => $times === [] ? null : date('F j, Y', min($times)),
            'to' => $times === [] ? null : date('F j, Y', max($times)),
            'low' => count($low),
            'high' => count($high),
            'replied' => count($replied),
            'low_replied' => count(array_filter($low, fn (array $row): bool => filled($row['owner_answer'] ?? null))),
            // Unanswered but newer than the grace period: not overdue.
            'recent_waiting' => count($waiting),
            'overdue' => count($reviews) - count($replied) - count($waiting),
            'repeated_wording' => $replied !== [] && count($replied) >= 5 && max($openings) / count($replied) >= 0.6,
            'praise' => array_slice($match(self::PRAISE, $high), 0, 3),
            'recurring' => array_values(array_filter($complaints, fn (array $t): bool => $t['reviews'] >= self::RECURRING)),
            'isolated' => array_values(array_filter($complaints, fn (array $t): bool => $t['reviews'] < self::RECURRING)),
            'sensitive' => $match(self::SENSITIVE, $reviews),
        ];
    }

    /**
     * What a small or short sample cannot show, so that no finding is not read as no problem.
     *
     * @param  array<string, mixed>  $summary  from analyze()
     */
    public function sampleLimit(array $summary): ?string
    {
        if (($summary['inspected'] ?? 0) === 0) {
            return null;
        }
        $days = (int) round((strtotime((string) $summary['to']) - strtotime((string) $summary['from'])) / 86400);

        return match (true) {
            $summary['inspected'] < 10 => "Only {$summary['inspected']} ".($summary['inspected'] === 1 ? 'review was' : 'reviews were').' available, too few to show whether any problem repeats.',
            $days < 30 => "The reviews read cover only {$days} ".($days === 1 ? 'day' : 'days').', too short a period to judge reply habits or repeated problems.',
            default => null,
        };
    }

    /**
     * The newest unanswered review that can safely have a drafted reply: it has text and raises no
     * sensitive allegation or closure report.
     *
     * @param  array<int, array<string, mixed>>  $reviews
     * @return array<string, mixed>|null
     */
    public function replyCandidate(array $reviews): ?array
    {
        $safe = array_values(array_filter($reviews, function (array $row): bool {
            $text = (string) ($row['review_text'] ?? '');

            return blank($row['owner_answer'] ?? null) && mb_strlen($text) >= 60
                && ! (new OperatingStatus)->reportsClosure($text)
                && preg_match('/\b(?:the one|location|branch)\b[^.!?]{0,25}\bin [A-Z][a-z]+/', $text) !== 1
                && array_filter(self::SENSITIVE, fn (string $pattern): bool => preg_match($pattern, $text) === 1) === [];
        }));
        // A critical review shows the most useful example when one is waiting.
        $low = array_filter($safe, fn (array $row): bool => (float) data_get($row, 'rating.value', 5) <= 3);

        return array_values($low)[0] ?? $safe[0] ?? null;
    }
}
