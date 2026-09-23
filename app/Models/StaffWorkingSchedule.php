<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

class StaffWorkingSchedule extends Model
{
    protected $table = 'staff_working_schedules';

    protected $fillable = [
        'tenant_id',
        'user_id',
        'timezone',
        'monday_enabled', 'monday_start_time', 'monday_end_time',
        'tuesday_enabled', 'tuesday_start_time', 'tuesday_end_time',
        'wednesday_enabled', 'wednesday_start_time', 'wednesday_end_time',
        'thursday_enabled', 'thursday_start_time', 'thursday_end_time',
        'friday_enabled', 'friday_start_time', 'friday_end_time',
        'saturday_enabled', 'saturday_start_time', 'saturday_end_time',
        'sunday_enabled', 'sunday_start_time', 'sunday_end_time',
        'enabled',
        'notes',
    ];

    protected $attributes = [
        'enabled' => true,
        'monday_enabled' => false,
        'tuesday_enabled' => false,
        'wednesday_enabled' => false,
        'thursday_enabled' => false,
        'friday_enabled' => false,
        'saturday_enabled' => false,
        'sunday_enabled' => false,
    ];

    protected function casts(): array
    {
        return [
            'monday_enabled' => 'boolean',
            'tuesday_enabled' => 'boolean',
            'wednesday_enabled' => 'boolean',
            'thursday_enabled' => 'boolean',
            'friday_enabled' => 'boolean',
            'saturday_enabled' => 'boolean',
            'sunday_enabled' => 'boolean',
            'enabled' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $schedule): void {
            $schedule->validate();
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isConfigured(): bool
    {
        return $this->enabledDaysCount() > 0;
    }

    public function enabledDaysCount(): int
    {
        $days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
        $count = 0;

        foreach ($days as $day) {
            if ($this->{"{$day}_enabled"}) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return array<int, string>
     */
    public function enabledDayNames(): array
    {
        $days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
        $enabled = [];

        foreach ($days as $day) {
            if ($this->{"{$day}_enabled"}) {
                $enabled[] = $day;
            }
        }

        return $enabled;
    }

    /**
     * @return array<int, string>
     */
    public function enabledDayNamesLabel(): array
    {
        return array_map(
            fn (string $day): string => __(ucfirst($day)),
            $this->enabledDayNames(),
        );
    }

    /**
     * A working day is only usable when it has a real window. The product does
     * not support 24-hour shorthand, so equal times or a window shorter than a
     * minute are treated as invalid rather than guessed.
     */
    public const MINIMUM_WINDOW_SECONDS = 60;

    /**
     * @return array<int, string>
     */
    public function invalidDayNames(): array
    {
        return array_values(array_filter(
            $this->enabledDayNames(),
            fn (string $day): bool => ! $this->hasValidWindow($day),
        ));
    }

    /**
     * @return array<int, string>
     */
    public function invalidDayNamesLabel(): array
    {
        return array_map(fn (string $day): string => __(ucfirst($day)), $this->invalidDayNames());
    }

    public function hasIncompleteDays(): bool
    {
        return $this->enabledDayNames() !== [] && $this->invalidDayNames() !== [];
    }

    public function hasValidWindow(string $day): bool
    {
        $start = $this->{"{$day}_start_time"};
        $end = $this->{"{$day}_end_time"};

        if ($start === null || $end === null) {
            return false;
        }

        return $this->windowSeconds((string) $start, (string) $end) >= self::MINIMUM_WINDOW_SECONDS;
    }

    /**
     * The schedule can only be used to time notifications when every selected
     * day has a usable window. An incomplete schedule is not applied at all
     * (fail-open) so notifications are never silently dropped.
     */
    public function isUsableAsFilter(): bool
    {
        return $this->enabled && $this->isConfigured() && ! $this->hasIncompleteDays();
    }

    /**
     * Readable per-day hours: "Mon 09:00–17:00 · Wed 09:00–17:00". Invalid days
     * are shown as "not set" instead of being dressed up as working hours.
     */
    public function workingHoursSummary(): string
    {
        $days = $this->enabledDayNames();

        if ($days === []) {
            return (string) __('Not configured');
        }

        $parts = [];

        foreach ($days as $day) {
            $short = __(substr(ucfirst($day), 0, 3));

            if (! $this->hasValidWindow($day)) {
                $parts[] = $short.' '.__('not set');

                continue;
            }

            $parts[] = $short.' '.$this->windowLabel($day);
        }

        return implode(' · ', $parts);
    }

    public function windowLabel(string $day): string
    {
        return substr((string) $this->{"{$day}_start_time"}, 0, 5)
            .'–'
            .substr((string) $this->{"{$day}_end_time"}, 0, 5);
    }

    public function isWithinWorkingHours(string|\DateTimeInterface $timestamp): bool
    {
        if (! $this->enabled || ! $this->isConfigured()) {
            return true; // No schedule = always available (existing behavior)
        }

        /*
         * An incomplete schedule is never treated as a set of valid working
         * windows. It is not applied at all until the customer fixes it, so a
         * half-saved day can never silently swallow someone's alerts.
         */
        if ($this->hasIncompleteDays()) {
            return true;
        }

        $tz = $this->resolvedTimezone();
        $carbon = Carbon::parse($timestamp)->tz($tz);
        $dayName = strtolower($carbon->format('l'));

        if (! $this->{"{$dayName}_enabled"}) {
            return false;
        }

        $start = $this->{"{$dayName}_start_time"};
        $end = $this->{"{$dayName}_end_time"};

        if (! $this->hasValidWindow($dayName)) {
            return false;
        }

        $secondsIntoDay = ((int) $carbon->format('H')) * 3600 + ((int) $carbon->format('i')) * 60 + (int) $carbon->format('s');

        return $secondsIntoDay >= $this->secondsOfDay((string) $start)
            && $secondsIntoDay <= $this->secondsOfDay((string) $end);
    }

    public function resolvedTimezone(): string
    {
        if (filled($this->timezone) && in_array($this->timezone, \DateTimeZone::listIdentifiers(), true)) {
            return $this->timezone;
        }

        return config('app.timezone') ?: 'UTC';
    }

    private function validate(): void
    {
        if (filled($this->timezone) && ! in_array($this->timezone, \DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException(__('Invalid timezone.'));
        }

        $days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

        foreach ($days as $day) {
            if (! $this->{"{$day}_enabled"}) {
                continue;
            }

            $start = $this->{"{$day}_start_time"};
            $end = $this->{"{$day}_end_time"} ?? $this->getOriginal("{$day}_end_time");

            if ($start === null || $end === null) {
                throw new InvalidArgumentException(__('Set both a start and an end time for :day.', ['day' => __(ucfirst($day))]));
            }

            if ($this->windowSeconds((string) $start, (string) $end) < self::MINIMUM_WINDOW_SECONDS) {
                throw new InvalidArgumentException(__('The end time must be later than the start time for :day.', ['day' => __(ucfirst($day))]));
            }
        }
    }

    private function windowSeconds(string $start, string $end): int
    {
        return $this->secondsOfDay($end) - $this->secondsOfDay($start);
    }

    private function secondsOfDay(string $time): int
    {
        $parts = explode(':', $time);

        return ((int) ($parts[0] ?? 0)) * 3600 + ((int) ($parts[1] ?? 0)) * 60 + ((int) ($parts[2] ?? 0));
    }
}
