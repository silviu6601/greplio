<?php

namespace App\Services\ProfileOptimization\Score\Assessment;

/**
 * Specific services a business's own website names. They are suggestions for the owner to confirm,
 * never a statement of what the business offers.
 */
class ServiceExtraction
{
    /**
     * @param  array<int, array{url?: string, text?: string}>  $pages
     * @return array<int, array{name: string, url: string, quote: string}>
     */
    public function fromWebsite(array $pages, ?string $vertical): array
    {
        $found = [];
        foreach (config("profile_assessment.service_terms.{$vertical}", []) as $name => $pattern) {
            foreach ($pages as $page) {
                if (preg_match('/'.$pattern.'/i', (string) ($page['text'] ?? ''), $m, PREG_OFFSET_CAPTURE) === 1) {
                    $found[] = ['name' => $name, 'url' => (string) ($page['url'] ?? ''), 'quote' => trim(mb_strcut($page['text'], max(0, $m[0][1] - 40), 100))];

                    break;
                }
            }
        }

        // Walk-in service with a bookable extra is not a reservations service.
        if (preg_match('/first come,? first served/i', implode(' ', array_column($pages, 'text'))) === 1) {
            $found = array_values(array_filter($found, fn (array $x): bool => $x['name'] !== 'Reservations'));
        }

        return $found;
    }
}
