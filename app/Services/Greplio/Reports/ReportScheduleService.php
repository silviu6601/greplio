<?php

namespace App\Services\Greplio\Reports;

use App\Constants\LocationStatus;
use App\Constants\ReportScheduleCadence;
use App\Constants\ReportScopeType;
use App\Models\Location;
use App\Models\LocationGroup;
use App\Models\LocationUserAssignment;
use App\Models\ReportSchedule;
use App\Models\ReportScheduleRecipient;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TenantPermissionService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Step 24H.4.1 — decides WHEN, WHAT, SCOPE and WHO for automatic reports.
 *
 * It never generates or renders a report itself: generation reuses
 * ReputationReportService and delivery reuses WeeklyReportDeliveryService.
 */
class ReportScheduleService
{
    public function __construct(
        private readonly LocationAccessService $access,
        private readonly TenantPermissionService $permissions,
    ) {}

    /**
     * @return Collection<int, ReportSchedule>
     */
    public function forTenant(Tenant $tenant): Collection
    {
        return ReportSchedule::query()
            ->where('tenant_id', $tenant->id)
            ->with(['recipients', 'location', 'locationGroup'])
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(Tenant $tenant, ?User $actor, array $data): ReportSchedule
    {
        $schedule = ReportSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'created_by_user_id' => $actor?->id,
            'cadence' => (string) $data['cadence'],
            'weekdays' => $data['weekdays'] ?? null,
            'day_of_week' => $data['day_of_week'] ?? null,
            'day_of_month' => $data['day_of_month'] ?? null,
            'send_time' => (string) ($data['send_time'] ?? '08:00'),
            'timezone' => (string) ($data['timezone'] ?? config('app.timezone')),
            'scope_type' => (string) ($data['scope_type'] ?? ReportScopeType::ALL),
            'location_group_id' => $data['location_group_id'] ?? null,
            'location_id' => $data['location_id'] ?? null,
            'include_responsible_people' => (bool) ($data['include_responsible_people'] ?? true),
            'is_enabled' => (bool) ($data['is_enabled'] ?? true),
        ]);

        $this->syncRecipients($schedule, $data);

        return $schedule->refresh();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(ReportSchedule $schedule, array $data): ReportSchedule
    {
        $schedule->fill([
            'cadence' => (string) ($data['cadence'] ?? $schedule->cadence),
            'weekdays' => $data['weekdays'] ?? $schedule->weekdays,
            'day_of_week' => $data['day_of_week'] ?? $schedule->day_of_week,
            'day_of_month' => $data['day_of_month'] ?? $schedule->day_of_month,
            'send_time' => (string) ($data['send_time'] ?? $schedule->send_time),
            'timezone' => (string) ($data['timezone'] ?? $schedule->timezone),
            'scope_type' => (string) ($data['scope_type'] ?? $schedule->scope_type),
            'location_group_id' => $data['location_group_id'] ?? null,
            'location_id' => $data['location_id'] ?? null,
            'include_responsible_people' => (bool) ($data['include_responsible_people'] ?? $schedule->include_responsible_people),
            'is_enabled' => (bool) ($data['is_enabled'] ?? $schedule->is_enabled),
        ])->save();

        $this->syncRecipients($schedule, $data);

        return $schedule->refresh();
    }

    public function setEnabled(ReportSchedule $schedule, bool $enabled): ReportSchedule
    {
        $schedule->forceFill(['is_enabled' => $enabled])->save();

        return $schedule;
    }

    public function delete(ReportSchedule $schedule): void
    {
        $schedule->delete();
    }

    /**
     * Legacy duplicate guard: does this tenant have an enabled customer-defined
     * schedule that overlaps the given canonical cadence?
     */
    public function hasEnabledOverlappingSchedule(Tenant $tenant, string $canonicalCadence): bool
    {
        $cadences = match ($canonicalCadence) {
            ReportScheduleCadence::WEEKLY => [ReportScheduleCadence::WEEKLY, ReportScheduleCadence::CUSTOM],
            ReportScheduleCadence::MONTHLY => [ReportScheduleCadence::MONTHLY],
            default => [$canonicalCadence],
        };

        return ReportSchedule::query()
            ->where('tenant_id', $tenant->id)
            ->where('is_enabled', true)
            ->whereIn('cadence', $cadences)
            ->exists();
    }

    /**
     * Enabled schedules that are due right now (occurrence day reached and
     * local send time passed).
     *
     * @return Collection<int, ReportSchedule>
     */
    public function dueSchedules(CarbonImmutable $now, ?int $tenantId = null): Collection
    {
        return ReportSchedule::query()
            ->where('is_enabled', true)
            ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
            ->with(['recipients', 'tenant', 'location', 'locationGroup'])
            ->orderBy('id')
            ->get()
            ->filter(fn (ReportSchedule $schedule): bool => $this->occurrenceKey($schedule, $now) !== null);
    }

    /**
     * Stable occurrence key for the schedule's current local period, or null
     * when the schedule is not due yet.
     */
    public function occurrenceKey(ReportSchedule $schedule, CarbonImmutable $now): ?string
    {
        $local = $now->setTimezone($schedule->timezone ?: config('app.timezone'));
        [$hour, $minute] = array_pad(explode(':', (string) $schedule->send_time), 2, '00');
        $dueAt = $local->setTime((int) $hour, (int) $minute);

        if ($local->lt($dueAt)) {
            return null;
        }

        return match ($schedule->cadence) {
            ReportScheduleCadence::DAILY => 'D'.$local->toDateString(),
            ReportScheduleCadence::WEEKLY => $local->isoWeekday() === (int) $schedule->day_of_week
                ? 'W'.$local->format('o-\WW')
                : null,
            ReportScheduleCadence::MONTHLY => $local->day === min((int) ($schedule->day_of_month ?: 1), $local->daysInMonth)
                ? 'M'.$local->format('Y-m')
                : null,
            ReportScheduleCadence::CUSTOM => in_array($local->isoWeekday(), array_map('intval', (array) $schedule->weekdays), true)
                ? 'D'.$local->toDateString()
                : null,
            default => null,
        };
    }

    /**
     * Human-readable schedule summary for the UI.
     */
    public function describe(ReportSchedule $schedule): string
    {
        $time = (string) $schedule->send_time;

        $when = match ($schedule->cadence) {
            ReportScheduleCadence::DAILY => __('Every day at :time', ['time' => $time]),
            ReportScheduleCadence::WEEKLY => __('Every :day at :time', ['day' => $this->weekdayName((int) $schedule->day_of_week), 'time' => $time]),
            ReportScheduleCadence::MONTHLY => __('Day :day of each month at :time', ['day' => (int) ($schedule->day_of_month ?: 1), 'time' => $time]),
            ReportScheduleCadence::CUSTOM => __('Every :days at :time', [
                'days' => collect((array) $schedule->weekdays)->map(fn ($day): string => $this->weekdayName((int) $day))->implode(', '),
                'time' => $time,
            ]),
            default => $time,
        };

        return $when.' '.$schedule->timezone;
    }

    /**
     * Next local delivery moment for the schedule (bounded lookahead).
     */
    public function nextDueAt(ReportSchedule $schedule, ?CarbonImmutable $now = null): ?CarbonImmutable
    {
        if (! $schedule->is_enabled) {
            return null;
        }

        $now = $now ?? CarbonImmutable::now();
        $timezone = $schedule->timezone ?: config('app.timezone');
        [$hour, $minute] = array_pad(explode(':', (string) $schedule->send_time), 2, '00');

        for ($offset = 0; $offset <= 31; $offset++) {
            $candidate = $now->setTimezone($timezone)->addDays($offset)->setTime((int) $hour, (int) $minute);

            if ($candidate->lessThanOrEqualTo($now->setTimezone($timezone))) {
                continue;
            }

            if ($this->occursOn($schedule, $candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function occursOn(ReportSchedule $schedule, CarbonImmutable $local): bool
    {
        return match ($schedule->cadence) {
            ReportScheduleCadence::DAILY => true,
            ReportScheduleCadence::WEEKLY => $local->isoWeekday() === (int) $schedule->day_of_week,
            ReportScheduleCadence::MONTHLY => $local->day === min((int) ($schedule->day_of_month ?: 1), $local->daysInMonth),
            ReportScheduleCadence::CUSTOM => in_array($local->isoWeekday(), array_map('intval', (array) $schedule->weekdays), true),
            default => false,
        };
    }

    private function weekdayName(int $isoWeekday): string
    {
        return [
            1 => __('Monday'), 2 => __('Tuesday'), 3 => __('Wednesday'), 4 => __('Thursday'),
            5 => __('Friday'), 6 => __('Saturday'), 7 => __('Sunday'),
        ][$isoWeekday] ?? __('Monday');
    }

    /**
     * Locations covered by the schedule, intersected with what the tenant (and
     * optionally the acting user) may access. Never leaks cross-tenant data.
     *
     * @return array<int, int>
     */
    public function scopeLocationIds(ReportSchedule $schedule, ?User $user = null): array
    {
        $tenant = $schedule->tenant;

        if (! $tenant instanceof Tenant) {
            return [];
        }

        $allowed = $user instanceof User
            ? $this->access->accessibleLocationIds($user, $tenant)
            : Location::query()->where('tenant_id', $tenant->id)->pluck('id');

        $allowed = collect($allowed)->map(fn ($id): int => (int) $id);

        $scoped = match ($schedule->scope_type) {
            ReportScopeType::LOCATION => $schedule->location_id === null ? collect() : collect([(int) $schedule->location_id]),
            ReportScopeType::GROUP => $schedule->locationGroup instanceof LocationGroup
                ? $schedule->locationGroup->locations()->pluck('locations.id')->map(fn ($id): int => (int) $id)
                : collect(),
            default => Location::query()->where('tenant_id', $tenant->id)->pluck('id')->map(fn ($id): int => (int) $id),
        };

        return $allowed->intersect($scoped)->values()->all();
    }

    /**
     * Resolve and deduplicate recipients for an occurrence.
     *
     * @param  array<int, int>  $locationIds
     * @return array{users: Collection<int, User>, emails: array<string, string>}
     */
    public function resolveRecipients(ReportSchedule $schedule, array $locationIds): array
    {
        $tenant = $schedule->tenant;

        if (! $tenant instanceof Tenant || $locationIds === []) {
            return ['users' => collect(), 'emails' => []];
        }

        $users = collect();

        if ($schedule->include_responsible_people) {
            $responsibleUserIds = LocationUserAssignment::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->where('receives_reports', true)
                ->pluck('user_id');

            $users = $users->merge(
                User::query()->whereIn('id', $responsibleUserIds)->where('is_blocked', false)->get(),
            );
        }

        foreach ($schedule->recipients as $recipient) {
            if (! $recipient instanceof ReportScheduleRecipient) {
                continue;
            }

            if ($recipient->recipient_type !== ReportScheduleRecipient::TYPE_USER || $recipient->user_id === null) {
                continue;
            }

            $member = User::query()->whereKey($recipient->user_id)->where('is_blocked', false)->first();

            if ($member === null || ! $member->canAccessTenant($tenant)) {
                continue;
            }

            // A selected member only receives reports for locations they can see.
            $memberScoped = $this->access->accessibleLocationIds($member, $tenant)->map(fn ($id): int => (int) $id);
            if ($memberScoped->intersect($locationIds)->isEmpty()) {
                continue;
            }

            $users->push($member);
        }

        // One copy per normalized email address, whatever the source.
        $emails = [];
        foreach ($users as $user) {
            $normalized = $this->normalizeEmail((string) $user->email);

            if ($normalized !== null) {
                $emails[$normalized] = (string) $user->email;
            }
        }

        $users = $users
            ->unique(fn (User $user): string => (string) $user->id)
            ->filter(fn (User $user): bool => $this->normalizeEmail((string) $user->email) !== null)
            ->values();

        foreach ($schedule->recipients as $recipient) {
            if (! $recipient instanceof ReportScheduleRecipient) {
                continue;
            }

            if ($recipient->recipient_type !== ReportScheduleRecipient::TYPE_EMAIL) {
                continue;
            }

            $normalized = $this->normalizeEmail((string) $recipient->email);

            if ($normalized === null || array_key_exists($normalized, $emails)) {
                continue;
            }

            $emails[$normalized] = (string) $recipient->email;
        }

        return ['users' => $users, 'emails' => $emails];
    }

    public function normalizeEmail(string $email): ?string
    {
        $email = strtolower(trim($email));

        return filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null : $email;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function syncRecipients(ReportSchedule $schedule, array $data): void
    {
        if (! array_key_exists('member_ids', $data) && ! array_key_exists('external_emails', $data)) {
            return;
        }

        $tenant = $schedule->tenant;

        $schedule->recipients()->delete();

        if ($tenant instanceof Tenant) {
            foreach (array_unique(array_map('intval', (array) ($data['member_ids'] ?? []))) as $memberId) {
                if ($memberId <= 0) {
                    continue;
                }

                $member = User::query()
                    ->whereKey($memberId)
                    ->whereHas('tenants', fn ($query) => $query->where('tenant_id', $tenant->id))
                    ->first();

                if ($member === null) {
                    continue;
                }

                ReportScheduleRecipient::query()->create([
                    'report_schedule_id' => $schedule->id,
                    'recipient_type' => ReportScheduleRecipient::TYPE_USER,
                    'user_id' => $member->id,
                    'recipient_key' => 'user:'.$member->id,
                ]);
            }
        }

        foreach ((array) ($data['external_emails'] ?? []) as $email) {
            $normalized = $this->normalizeEmail((string) $email);

            if ($normalized === null) {
                continue;
            }

            ReportScheduleRecipient::query()->firstOrCreate(
                [
                    'report_schedule_id' => $schedule->id,
                    'recipient_key' => 'email:'.$normalized,
                ],
                [
                    'recipient_type' => ReportScheduleRecipient::TYPE_EMAIL,
                    'email' => $normalized,
                ],
            );
        }
    }

    /**
     * Active locations only: inactive/deleted targets produce an understandable
     * skipped state instead of a cross-tenant fallback.
     *
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    public function activeLocationIds(array $locationIds): array
    {
        if ($locationIds === []) {
            return [];
        }

        return Location::query()
            ->whereIn('id', $locationIds)
            ->where('status', LocationStatus::ACTIVE)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }
}
