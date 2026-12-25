<?php

namespace App\Services\ProfileOptimization\Score\Assessment;

/**
 * Which of a website's phone numbers belong to the audited location. A multi-location site
 * prints other branches' numbers; those are not inconsistencies for this listing.
 */
class WebsiteIdentity
{
    private const PHONE = '/\(?\b\d{3}\)?[-. ]?\d{3}[-. ]?\d{4}\b/';

    /**
     * @param  array<int, array{url?: string, text?: string}>  $pages
     * @return array{own: array<int, string>, other_branch: array<string, string>} ten-digit numbers
     */
    public function numbers(array $pages, string $businessName): array
    {
        $branch = preg_match('/\s[-–|]\s([^-–|]+)$/u', $businessName, $m) === 1 ? mb_strtolower(trim($m[1])) : '';
        $own = $other = [];
        if ($branch === '') {
            return ['own' => [], 'other_branch' => []];
        }
        foreach ($pages as $page) {
            $text = (string) ($page['text'] ?? '');
            preg_match_all(self::PHONE, $text, $matches, PREG_OFFSET_CAPTURE);
            $labels = [];
            $previousEnd = 0;
            foreach ($matches[0] as [$number, $at]) {
                // The words between the previous number and this one name the branch, if any do.
                $before = trim(substr($text, max($previousEnd, $at - 30), $at - max($previousEnd, $at - 30)), " \t:|·-");
                $labels[] = [substr(preg_replace('/\D/', '', $number), -10), $before];
                $previousEnd = $at + strlen($number);
            }
            // Only a page that labels this branch beside a number can tell branches apart.
            $labelled = array_filter($labels, fn (array $l): bool => str_ends_with(mb_strtolower($l[1]), $branch));
            if ($labelled === []) {
                continue;
            }
            foreach ($labels as [$digits, $before]) {
                if (str_ends_with(mb_strtolower($before), $branch)) {
                    $own[$digits] = $digits;
                } elseif (preg_match('/^(?!(Phone|Call|Tel|Fax|Text)\b)([A-Z][A-Za-z]+( [A-Z][A-Za-z]+){0,2})$/', $before, $label) === 1) {
                    $other[$digits] = $label[2];
                }
            }
        }

        return ['own' => array_values($own), 'other_branch' => array_diff_key($other, $own)];
    }

    /**
     * Concrete obstacles seen on the visit, each worded as what was observed.
     *
     * @param  array<string, mixed>  $web
     * @return array<int, string>
     */
    public function journeyIssues(array $web): array
    {
        $issues = [];
        if (($bad = $this->badTelLink($web)) !== null) {
            $issues[] = $bad;
        }
        if (($web['load_ms'] ?? 0) > 5000) {
            $issues[] = 'In one test on a phone-sized screen the page took '.number_format($web['load_ms'] / 1000, 1).' seconds to load.';
        }

        return $issues;
    }

    /**
     * The trading name inside a listing name padded with services, when the business's own website
     * uses it. The exact listing name stays in the evidence.
     *
     * @param  array<int, array{title?: string, text?: string}>  $pages
     */
    public function friendlyName(string $listed, array $pages): string
    {
        $key = fn (string $text): string => trim((string) preg_replace('/[^\pL\pN]+/u', ' ', mb_strtolower($text)));
        $segments = array_values(array_filter(array_map(trim(...), explode('|', $listed))));
        if (count($segments) < 2) {
            return $listed;
        }
        $site = ' '.$key(implode(' ', [...array_column($pages, 'title'), ...array_column($pages, 'text')])).' ';
        foreach (array_reverse($segments) as $segment) {
            if (str_contains($site, ' '.$key($segment).' ')) {
                return $segment;
            }
        }

        return $listed;
    }

    /** @param  array<string, mixed>  $web */
    public function badTelLink(array $web): ?string
    {
        foreach ((array) ($web['tel_links'] ?? []) as $link) {
            $value = trim(rawurldecode($link), " \t\u{00A0}");
            // "+312-649-2000" is read as country code 31, not the US area code 312.
            if (str_starts_with($value, '+') && strlen(preg_replace('/\D/', '', $value)) === 10) {
                return "A tap-to-call link on your website is written as {$value}, without the US code +1, so a phone may dial it as an international number.";
            }
        }

        return null;
    }

    /**
     * Amenities and cuisines a listing description claims that the website never mentions.
     *
     * @param  array<int, array{text?: string}>  $pages
     * @return array<int, string>
     */
    public function descriptionConflicts(string $description, array $pages): array
    {
        $text = implode(' ', array_column($pages, 'text'));
        if ($pages === [] || $description === '') {
            return [];
        }
        $claims = ['a spa' => '\bspa\b', 'a pool' => '\bpool\b', 'Italian food' => '\bitalian\b', 'French food' => '\bfrench\b', 'Mexican food' => '\bmexican\b', 'free parking' => 'free parking'];

        return array_keys(array_filter($claims, fn (string $p): bool => preg_match("/{$p}/i", $description) === 1 && preg_match("/{$p}/i", $text) !== 1));
    }

    /**
     * "25 E Washington St Ste 1921" is the same address as "25 East Washington Street #1921": compare
     * the street number and name, not the spelling of directions, street types or suites.
     *
     * @param  array<int, array{text?: string}>  $pages
     */
    public function showsStreet(string $address, array $pages): bool
    {
        $street = explode(',', $address)[0];
        if (preg_match('/^\s*(\d+)\s+(?:(?:N|S|E|W|North|South|East|West)\.?\s+)?([A-Za-z0-9]+)/i', $street, $m) !== 1) {
            return false;
        }

        return preg_match('/\b'.$m[1].'\b[^,\n]{0,12}?\b'.preg_quote($m[2], '/').'\b/i', implode(' ', array_column($pages, 'text'))) === 1;
    }

    /**
     * A street address printed on the website when the listing's own street is not.
     *
     * @param  array<int, array{text?: string}>  $pages
     */
    public function otherStreet(string $address, array $pages): ?string
    {
        if ($this->showsStreet($address, $pages)) {
            return null;
        }
        $pattern = '/\b\d{1,5} (?:(?:North|South|East|West|[NSEW])\.? )?[A-Z0-9][A-Za-z0-9]*(?: [A-Z][a-z]+)? (?:Street|Avenue|Road|Boulevard|St|Ave|Rd|Blvd)\b/';

        return preg_match($pattern, implode(' ', array_column($pages, 'text')), $m) === 1 ? $m[0] : null;
    }
}
