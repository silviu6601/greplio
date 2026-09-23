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
     * The actual hours the customer set, in plain language:
     * "09:00 – 17:00" when every working day matches, otherwise the per-day list.
     */
    public function workingHoursSummary(): string
    {
        $days = $this->enabledDayNames();

        if ($days === []) {
            return (string) __('Not configured');
        }

        $windows = [];

        foreach ($days as $day) {
            $start = $this->{"{$day}_start_time"};
            $end = $this->{"{$day}_end_time"};

            if ($start === null || $end === null) {
                $windows[__(ucfirst($day))] = (string) __('Not set');

                continue;
            }

            $windows[__(ucfirst($day))] = substr((string) $start, 0, 5).' – '.substr((string) $end, 0, 5);
        }

        if (count(array_unique($windows)) === 1) {
            return (string) reset($windows);
        }

        return collect($windows)
            ->map(fn (string $hours, string $day): string => $day.' '.$hours)
            ->implode(' · ');
    }

    public function isWithinWorkingHours(string|\DateTimeInterface $timestamp): bool
    {
        if (! $this->enabled || ! $this->isConfigured()) {
            return true; // No schedule = always available (existing behavior)
        }

        $tz = $this->resolvedTimezone();
        $carbon = Carbon::parse($timestamp)->tz($tz);
        $dayName = strtolower($carbon->format('l'));

        if (! $this->{"{$dayName}_enabled"}) {
            return false;
        }

        $start = $this->{"{$dayName}_start_time"};
        $end = $this->{"{$dayName}_end_time"};

        if ($start === null || $end === null) {
            return false;
        }

        $now = $carbon->format('H:i:s');

        return $now >= $start && $now <= $end;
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
                continue;
            }

            if ($end <= $start) {
                throw new InvalidArgumentException(__('End time must be after start time for :day.', ['day' => __($day)]));
            }
        }
    }
}
