<?php

namespace App\Services\ProfileOptimization\Score\Assessment;

use Carbon\CarbonImmutable;

/**
 * Opening hours as observed on a public listing. A closed day is stated information; only a day the
 * source does not return is unknown. Hours read in a holiday week may be temporary.
 */
class HoursSchedule
{
    private const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    /**
     * @param  mixed  $timetable  day => list of {open:{hour,minute}, close:{hour,minute}} periods, or null when closed
     * @return array{known: bool, stated: int, open_days: int, holiday: ?string, days: array<string, array{state: string, text: string}>, summary: string}
     */
    public function read(mixed $timetable, ?string $observedAt = null): array
    {
        $timetable = is_array($timetable) ? array_change_key_case($timetable) : [];
        // A plain seven-item list is Monday to Sunday.
        if (count($timetable) === 7 && array_is_list($timetable)) {
            $timetable = array_combine(self::DAYS, $timetable);
        }
        $days = [];
        foreach (self::DAYS as $day) {
            $days[$day] = array_key_exists($day, $timetable) ? $this->day($timetable[$day]) : ['state' => 'unknown', 'text' => 'Not shown'];
        }
        $known = array_filter($days, fn (array $d): bool => $d['state'] !== 'unknown');
        $open = array_filter($known, fn (array $d): bool => $d['state'] !== 'closed');

        return ['known' => $known !== [], 'stated' => count($known), 'open_days' => count($open),
            'holiday' => $this->holidayWithinWeek($observedAt), 'days' => $days, 'summary' => $known === [] ? '' : $this->summary($days)];
    }

    /** The regular hours as the business's own website words them, quoted rather than interpreted. */
    public function websiteStatement(string $text): ?string
    {
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        $pattern = '/(?:Store Hours|Open (?:7|seven) days a week)[^.]{0,160}?(?:Sun\w*:?\s*\d{1,2}(?::\d\d)?\s*[ap]m\s*[-–]\s*\d{1,2}(?::\d\d)?\s*[ap]m|closed only [^.]*?\d{1,2}\b)/iu';

        return preg_match($pattern, $text, $m) === 1 ? trim($m[0]) : null;
    }

    /** @return array{state: string, text: string} */
    private function day(mixed $periods): array
    {
        if (! is_array($periods) || $periods === []) {
            return ['state' => 'closed', 'text' => 'Closed'];
        }
        $minutes = fn (array $t): int => (int) ($t['hour'] ?? 0) * 60 + (int) ($t['minute'] ?? 0);
        $texts = [];
        $overnight = false;
        foreach ($periods as $period) {
            if (! isset($period['open'], $period['close'])) {
                return ['state' => 'unknown', 'text' => 'Not shown'];
            }
            $from = $minutes($period['open']);
            $to = $minutes($period['close']);
            if ($from === 0 && ($to === 1440 || $to === 0)) {
                return ['state' => 'open_24', 'text' => 'Open 24 hours'];
            }
            // Closing at or before opening means the period runs past midnight.
            $overnight = $overnight || ($to <= $from && $to !== 0);
            $texts[] = $this->clock($from).'–'.$this->clock($to);
        }

        return ['state' => $overnight ? 'overnight' : (count($texts) > 1 ? 'split' : 'open'), 'text' => implode(' and ', $texts)];
    }

    private function clock(int $minutes): string
    {
        $minutes %= 1440;
        if ($minutes === 0) {
            return 'midnight';
        }
        $hour = intdiv($minutes, 60);
        $twelve = $hour % 12 === 0 ? 12 : $hour % 12;

        return $twelve.($minutes % 60 ? ':'.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT) : '').' '.($hour < 12 ? 'AM' : 'PM');
    }

    /** @param  array<string, array{state: string, text: string}>  $days */
    private function summary(array $days): string
    {
        $runs = [];
        foreach ($days as $day => $value) {
            $last = array_key_last($runs);
            if ($last !== null && $runs[$last]['text'] === $value['text']) {
                $runs[$last]['to'] = $day;
            } else {
                $runs[] = ['from' => $day, 'to' => $day, 'text' => $value['text']];
            }
        }
        $short = fn (string $day): string => ucfirst(substr($day, 0, 3));

        return implode('; ', array_map(fn (array $r): string => $short($r['from']).($r['from'] === $r['to'] ? '' : '–'.$short($r['to'])).' '.lcfirst($r['text']), $runs));
    }

    /** The major US holiday that falls within the seven days starting at the observation, if any. */
    private function holidayWithinWeek(?string $observedAt): ?string
    {
        if ($observedAt === null || strtotime($observedAt) === false) {
            return null;
        }
        $start = CarbonImmutable::parse($observedAt)->startOfDay();
        for ($i = 0; $i < 7; $i++) {
            $date = $start->addDays($i);
            $holiday = match (true) {
                $date->format('m-d') === '01-01' => 'New Year’s Day',
                $date->format('m-d') === '07-04' => 'Independence Day',
                $date->format('m-d') === '12-24' => 'Christmas Eve',
                $date->format('m-d') === '12-25' => 'Christmas Day',
                $date->month === 5 && $date->isMonday() && $date->addWeek()->month === 6 => 'Memorial Day',
                $date->month === 9 && $date->isMonday() && $date->day <= 7 => 'Labor Day',
                $date->month === 11 && $date->isThursday() && $date->day >= 22 && $date->day <= 28 => 'Thanksgiving',
                default => null,
            };
            if ($holiday !== null) {
                return $holiday;
            }
        }

        return null;
    }
}
