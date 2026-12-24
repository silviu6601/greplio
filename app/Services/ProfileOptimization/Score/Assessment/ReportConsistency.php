<?php

namespace App\Services\ProfileOptimization\Score\Assessment;

/** Finds report wording that contradicts a fact the same report has established. */
class ReportConsistency
{
    /**
     * @param  array{replies_seen: bool, tel_link_seen: bool, https: bool, booking_seen: bool, products_unknown: bool, services_unknown: bool, weak_searches: int, relevant_searches?: int, eligible?: bool}  $facts
     * @param  array<string, string>  $sections  visible text by section
     * @return array<int, array{section: string, rule: string, text: string}>
     */
    public function violations(array $facts, array $sections): array
    {
        $rules = [
            'judges replies that do not exist' => [! $facts['replies_seen'], '/your replies (are|were|respond)|replies are (polite|generic)|quality of your replies/i'],
            'claims a missing tap-to-call link' => [$facts['tel_link_seen'], '/cannot be tapped|no tap-to-call|add a tap-to-call|make your (phone )?number tappable/i'],
            'asks for HTTPS already in use' => [$facts['https'], '/does not use a secure connection|switch to https|add https/i'],
            'claims booking is missing' => [$facts['booking_seen'], '/no (clear )?way to (contact or )?book|add a booking (link|option)/i'],
            'claims products are absent from unavailable data' => [$facts['products_unknown'], '/you (have|sell) no products|no products are (listed|published)/i'],
            'claims services are absent from unavailable data' => [$facts['services_unknown'], '/you (have|offer) no services|no service list is published/i'],
            'describes one search as several' => [($facts['relevant_searches'] ?? 2) === 1, '/\b(most|several|all)( of the)? (relevant )?searches\b/i'],
            'suggests outreach before operating status is known' => [! ($facts['eligible'] ?? true), '/send (it|this) to every genuine customer|Review-request message|ask every recent customer/i'],
            'claims every search performs well' => [$facts['weak_searches'] > 0, '/(all|every)( of the)?( relevant)? search(es)?( we measured)?( performs?| shows?)? (you )?well|up well in (all|every)/i'],
        ];
        $found = [];
        foreach ($rules as $rule => [$applies, $pattern]) {
            foreach ($sections as $section => $text) {
                if ($applies && preg_match($pattern, $text, $match)) {
                    $found[] = ['section' => $section, 'rule' => $rule, 'text' => $match[0]];
                }
            }
        }

        return $found;
    }
}
