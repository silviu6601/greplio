<?php

namespace App\Services\Greplio;

use Carbon\Carbon;

class LocationSeoEventOpportunityDateParser
{
    /**
     * @return array{event_date: ?string, start_date: ?string, end_date: ?string, date_text_raw: ?string, date_parse_confidence: int}
     */
    public function parse(string $title, ?string $summary = null, ?string $metadataNote = null): array
    {
        $sources = array_filter([$title, $summary, $metadataNote], fn ($s) => filled($s));
        $combined = implode(' ', $sources);

        // Try ISO date first
        $iso = $this->tryIso($title) ?? $this->tryIso($summary ?? '') ?? $this->tryIso($metadataNote ?? '');
        if ($iso !== null) {
            return [
                'event_date' => $iso,
                'start_date' => null,
                'end_date' => null,
                'date_text_raw' => $iso,
                'date_parse_confidence' => 90,
            ];
        }

        // Try US date format MM/DD/YYYY
        $us = $this->tryUsDate($combined);
        if ($us !== null) {
            return [
                'event_date' => $us['date'],
                'start_date' => $us['start'],
                'end_date' => $us['end'],
                'date_text_raw' => $us['raw'],
                'date_parse_confidence' => 75,
            ];
        }

        // Try non-US date format DD/MM/YYYY
        $nonUs = $this->tryNonUsDate($combined);
        if ($nonUs !== null) {
            return [
                'event_date' => $nonUs['date'],
                'start_date' => $nonUs['start'],
                'end_date' => $nonUs['end'],
                'date_text_raw' => $nonUs['raw'],
                'date_parse_confidence' => 75,
            ];
        }

        // Try English month+day [+year] patterns
        $en = $this->tryEnglishMonthDay($combined);
        if ($en !== null) {
            return $en;
        }

        // Try Romanian month patterns
        $ro = $this->tryRomanianMonthDay($combined);
        if ($ro !== null) {
            return $ro;
        }

        // Try month+year only (lower confidence, not a specific day)
        $my = $this->tryMonthYear($combined);
        if ($my !== null) {
            return $my;
        }

        return [
            'event_date' => null,
            'start_date' => null,
            'end_date' => null,
            'date_text_raw' => null,
            'date_parse_confidence' => 0,
        ];
    }

    private function tryIso(string $text): ?string
    {
        if (preg_match('/\b(\d{4})-(\d{2})-(\d{2})\b/', $text, $m)) {
            try {
                $d = Carbon::createFromDate((int) $m[1], (int) $m[2], (int) $m[3]);

                return $d->toDateString();
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * @return array{date: string, start: ?string, end: ?string, raw: string}|null
     */
    private function tryUsDate(string $text): ?array
    {
        // MM/DD/YYYY or M/D/YYYY
        if (preg_match('#\b(\d{1,2})/(\d{1,2})/(\d{4})\b#', $text, $m)) {
            $month = (int) $m[1];
            $day = (int) $m[2];
            $year = (int) $m[3];

            if ($month > 12 || $day > 31) {
                return null;
            }

            try {
                $d = Carbon::createFromDate($year, $month, $day);

                return ['date' => $d->toDateString(), 'start' => null, 'end' => null, 'raw' => $m[0]];
            } catch (\Throwable) {
                return null;
            }
        }

        // MM/DD- MM/DD/YYYY range
        if (preg_match('#\b(\d{1,2})/(\d{1,2})\s*[-–]\s*(\d{1,2})/(\d{1,2})/(\d{4})\b#', $text, $m)) {
            $startMonth = (int) $m[1];
            $startDay = (int) $m[2];
            $endMonth = (int) $m[3];
            $endDay = (int) $m[4];
            $year = (int) $m[5];

            try {
                $s = Carbon::createFromDate($year, $startMonth, $startDay);
                $e = Carbon::createFromDate($year, $endMonth, $endDay);

                return ['date' => $s->toDateString(), 'start' => $s->toDateString(), 'end' => $e->toDateString(), 'raw' => $m[0]];
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * @return array{date: string, start: ?string, end: ?string, raw: string}|null
     */
    private function tryNonUsDate(string $text): ?array
    {
        // DD/MM/YYYY or D/M/YYYY
        if (preg_match('#\b(\d{1,2})/(\d{1,2})/(\d{4})\b#', $text, $m)) {
            $day = (int) $m[1];
            $month = (int) $m[2];
            $year = (int) $m[3];

            // Only treat as non-US if month part > 12 (forces DD/MM interpretation)
            if ($month <= 12 && $day <= 12) {
                return null; // ambiguous, skip
            }

            try {
                $d = Carbon::createFromDate($year, $month, $day);

                return ['date' => $d->toDateString(), 'start' => null, 'end' => null, 'raw' => $m[0]];
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * @return array{event_date: ?string, start_date: ?string, end_date: ?string, date_text_raw: ?string, date_parse_confidence: int}|null
     */
    private function tryEnglishMonthDay(string $text): ?array
    {
        $months = [
            'january' => 1, 'february' => 2, 'march' => 3, 'april' => 4,
            'may' => 5, 'june' => 6, 'july' => 7, 'august' => 8,
            'september' => 9, 'october' => 10, 'november' => 11, 'december' => 12,
        ];

        foreach ($months as $name => $num) {
            $short = substr($name, 0, 3);

            // "July 4, 2026" or "Jul 4 2026"
            if (preg_match('/\b(?:'.$name.'|'.$short.')\s+(\d{1,2})(?:,\s*|\s+)(\d{4})\b/i', $text, $m)) {
                try {
                    $d = Carbon::createFromDate((int) $m[2], $num, (int) $m[1]);

                    return [
                        'event_date' => $d->toDateString(),
                        'start_date' => null,
                        'end_date' => null,
                        'date_text_raw' => $m[0],
                        'date_parse_confidence' => 85,
                    ];
                } catch (\Throwable) {
                    return null;
                }
            }

            // "July 4–6, 2026" or "Jul 4-6 2026"
            if (preg_match('/\b(?:'.$name.'|'.$short.')\s+(\d{1,2})\s*[-–]\s*(\d{1,2})(?:,\s*|\s+)(\d{4})\b/i', $text, $m)) {
                try {
                    $s = Carbon::createFromDate((int) $m[3], $num, (int) $m[1]);
                    $e = Carbon::createFromDate((int) $m[3], $num, (int) $m[2]);

                    return [
                        'event_date' => $s->toDateString(),
                        'start_date' => $s->toDateString(),
                        'end_date' => $e->toDateString(),
                        'date_text_raw' => $m[0],
                        'date_parse_confidence' => 80,
                    ];
                } catch (\Throwable) {
                    return null;
                }
            }

            // "4 July 2026"
            if (preg_match('/\b(\d{1,2})\s+(?:'.$name.'|'.$short.')\s+(\d{4})\b/i', $text, $m)) {
                try {
                    $d = Carbon::createFromDate((int) $m[2], $num, (int) $m[1]);

                    return [
                        'event_date' => $d->toDateString(),
                        'start_date' => null,
                        'end_date' => null,
                        'date_text_raw' => $m[0],
                        'date_parse_confidence' => 85,
                    ];
                } catch (\Throwable) {
                    return null;
                }
            }

            // "4–6 July 2026"
            if (preg_match('/\b(\d{1,2})\s*[-–]\s*(\d{1,2})\s+(?:'.$name.'|'.$short.')\s+(\d{4})\b/i', $text, $m)) {
                try {
                    $s = Carbon::createFromDate((int) $m[3], $num, (int) $m[1]);
                    $e = Carbon::createFromDate((int) $m[3], $num, (int) $m[2]);

                    return [
                        'event_date' => $s->toDateString(),
                        'start_date' => $s->toDateString(),
                        'end_date' => $e->toDateString(),
                        'date_text_raw' => $m[0],
                        'date_parse_confidence' => 80,
                    ];
                } catch (\Throwable) {
                    return null;
                }
            }
        }

        return null;
    }

    /**
     * @return array{event_date: ?string, start_date: ?string, end_date: ?string, date_text_raw: ?string, date_parse_confidence: int}|null
     */
    private function tryRomanianMonthDay(string $text): ?array
    {
        $months = [
            'ianuarie' => 1, 'februarie' => 2, 'martie' => 3, 'aprilie' => 4,
            'mai' => 5, 'iunie' => 6, 'iulie' => 7, 'august' => 8,
            'septembrie' => 9, 'octombrie' => 10, 'noiembrie' => 11, 'decembrie' => 12,
        ];

        foreach ($months as $name => $num) {
            $short = substr($name, 0, 3);

            // Range first: "4–6 iulie 2026"
            if (preg_match('/\b(\d{1,2})\s*[-–]\s*(\d{1,2})\s+(?:'.$name.'|'.$short.')\s+(\d{4})\b/i', $text, $m)) {
                try {
                    $s = Carbon::createFromDate((int) $m[3], $num, (int) $m[1]);
                    $e = Carbon::createFromDate((int) $m[3], $num, (int) $m[2]);

                    return [
                        'event_date' => $s->toDateString(),
                        'start_date' => $s->toDateString(),
                        'end_date' => $e->toDateString(),
                        'date_text_raw' => $m[0],
                        'date_parse_confidence' => 80,
                    ];
                } catch (\Throwable) {
                    return null;
                }
            }

            // Single date: "4 iulie 2026"
            if (preg_match('/\b(\d{1,2})\s+(?:'.$name.'|'.$short.')\s+(\d{4})\b/i', $text, $m)) {
                try {
                    $d = Carbon::createFromDate((int) $m[2], $num, (int) $m[1]);

                    return [
                        'event_date' => $d->toDateString(),
                        'start_date' => null,
                        'end_date' => null,
                        'date_text_raw' => $m[0],
                        'date_parse_confidence' => 85,
                    ];
                } catch (\Throwable) {
                    return null;
                }
            }
        }

        return null;
    }

    /**
     * @return array{event_date: ?string, start_date: ?string, end_date: ?string, date_text_raw: ?string, date_parse_confidence: int}|null
     */
    private function tryMonthYear(string $text): ?array
    {
        $months = [
            'january' => 1, 'february' => 2, 'march' => 3, 'april' => 4,
            'may' => 5, 'june' => 6, 'july' => 7, 'august' => 8,
            'september' => 9, 'october' => 10, 'november' => 11, 'december' => 12,
            'ianuarie' => 1, 'februarie' => 2, 'martie' => 3, 'aprilie' => 4,
            'mai' => 5, 'iunie' => 6, 'iulie' => 7, 'august' => 8,
            'septembrie' => 9, 'octombrie' => 10, 'noiembrie' => 11, 'decembrie' => 12,
            'ian' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'iun' => 6,
            'iul' => 7, 'aug' => 8, 'sept' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
        ];

        foreach ($months as $name => $num) {
            if (preg_match('/\b(?:'.$name.')\s+(\d{4})\b/i', $text, $m)) {
                try {
                    $d = Carbon::createFromDate((int) $m[1], $num, 1);

                    return [
                        'event_date' => null, // no specific day
                        'start_date' => $d->toDateString(),
                        'end_date' => $d->copy()->endOfMonth()->toDateString(),
                        'date_text_raw' => $m[0],
                        'date_parse_confidence' => 35, // month-only is low confidence
                    ];
                } catch (\Throwable) {
                    return null;
                }
            }
        }

        return null;
    }
}
