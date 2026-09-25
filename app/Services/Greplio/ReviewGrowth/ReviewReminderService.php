<?php

namespace App\Services\Greplio\ReviewGrowth;

use App\Constants\GreplioNotification;
use App\Constants\LocationStatus;
use App\Dto\GreplioNotificationEvent;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\ReviewReminder;
use App\Models\ReviewReminderOccurrence;
use App\Models\StaffWorkingSchedule;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Notifications\GreplioNotificationCoreService;
use App\Services\Greplio\Notifications\GreplioNotificationPolicyService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Step 40A — Review Reminders: INTERNAL staff reminders to ask genuine customers
 * for an honest review.
 *
 * One canonical notification path (GreplioNotificationCoreService), no customer
 * review-request sending, no new delivery stack. Idempotent per
 * (reminder, user, location, local date), timezone-correct and working-hours
 * aware.
 */
class ReviewReminderService
{
    public const EVENT_TYPE = 'review_reminder';

    public const SEVERITY = 'informational';

    public function __construct(
        private readonly GreplioNotificationCoreService $notifications,
        private readonly GreplioNotificationPolicyService $policy,
    ) {}

    /**
     * Responsible person(s) for a location: explicit location managers first
     * (alert receivers preferred), never arbitrary tenant members.
     *
     * @return Collection<int, User>
     */
    public function responsibleUsers(Location $location): Collection
    {
        $assignments = LocationUserAssignment::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('assignment_role', [
                LocationUserAssignment::ROLE_LOCATION_MANAGER,
                LocationUserAssignment::ROLE_REGIONAL_MANAGER,
            ])
            ->get();

        if ($assignments->isEmpty()) {
            return collect();
        }

        $ordered = $assignments->sortByDesc(fn (LocationUserAssignment $a): int => (int) ($a->receives_alerts ?? 0));

        return User::query()
            ->whereIn('id', $ordered->pluck('user_id')->unique()->all())
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  array<int, int>  $responsibleUserIds
     */
    public function settingsFor(Location $location, array $responsibleUserIds = []): ReviewReminder
    {
        return ReviewReminder::query()->firstOrNew(
            ['tenant_id' => (int) $location->getAttribute('tenant_id'), 'location_id' => (int) $location->getKey()],
            [
                'recipient_user_ids' => $responsibleUserIds,
                'weekdays' => ReviewReminder::DEFAULT_WEEKDAYS,
                'remind_at' => '16:30',
                'timezone' => $this->policy->timezone(Tenant::query()->findOrFail($location->tenant_id), null),
                'use_working_hours' => true,
                'enabled' => true,
            ],
        );
    }

    /**
     * Everything the scheduler needs for one reminder at one local moment.
     *
     * @return array<int, array<string, mixed>>
     */
    public function dueCandidates(ReviewReminder $reminder, CarbonImmutable $now): array
    {
        if (! $reminder->enabled) {
            return [];
        }

        $timezone = $reminder->timezone ?: config('app.timezone');
        $localNow = $now->setTimezone($timezone);
        $weekdays = array_map('intval', (array) $reminder->weekdays);

        if (! in_array((int) $localNow->isoWeekday(), $weekdays, true)) {
            return [];
        }

        [$hour, $minute] = array_pad(explode(':', (string) $reminder->remind_at), 2, '00');

        if ((int) $localNow->format('H') !== (int) $hour) {
            return [];
        }

        $scheduledFor = $localNow->setTime((int) $hour, (int) $minute);

        if ($localNow->lt($scheduledFor)) {
            return [];
        }

        $location = Location::query()->find($reminder->location_id);

        if ($location === null || $location->status === LocationStatus::ARCHIVED) {
            return [];
        }

        $recipientIds = collect((array) $reminder->recipient_user_ids)->map(fn ($id): int => (int) $id);

        if ($recipientIds->isEmpty()) {
            $recipientIds = $this->responsibleUsers($location)->pluck('id')->map(fn ($id): int => (int) $id);
        }

        $candidates = [];

        foreach (User::query()->whereIn('id', $recipientIds->unique()->all())->orderBy('id')->get() as $user) {
            $decision = $this->scheduleDecision($reminder, $user, $localNow, $scheduledFor);

            $candidates[] = [
                'user' => $user,
                'location' => $location,
                'timezone' => $timezone,
                'scheduled_for' => $decision['scheduled_for'],
                'allowed' => $decision['allowed'],
                'skip_reason' => $decision['reason'],
                'occurrence_key' => $this->occurrenceKey($reminder, $user, $decision['scheduled_for']),
            ];
        }

        return $candidates;
    }

    /**
     * @return array{allowed: bool, reason: ?string, scheduled_for: CarbonImmutable}
     */
    public function scheduleDecision(ReviewReminder $reminder, User $user, CarbonImmutable $localNow, CarbonImmutable $scheduledFor): array
    {
        if (! $reminder->use_working_hours) {
            return ['allowed' => true, 'reason' => null, 'scheduled_for' => $scheduledFor];
        }

        $schedule = StaffWorkingSchedule::query()
            ->where('tenant_id', $reminder->tenant_id)
            ->where('user_id', $user->id)
            ->first();

        if ($schedule === null || ! $schedule->isConfigured()) {
            return ['allowed' => true, 'reason' => null, 'scheduled_for' => $scheduledFor];
        }

        $day = strtolower($localNow->format('l'));
        $enabled = (bool) ($schedule->{$day.'_enabled'} ?? false);
        $start = $schedule->{$day.'_start_time'} ?? null;
        $end = $schedule->{$day.'_end_time'} ?? null;

        if (! $enabled || $start === null || $end === null) {
            return ['allowed' => false, 'reason' => 'outside_working_hours', 'scheduled_for' => $scheduledFor];
        }

        $mins = (int) $localNow->format('H') * 60 + (int) $localNow->format('i');
        $startMins = $this->toMinutes((string) $start);
        $endMins = $this->toMinutes((string) $end);

        if ($mins >= $startMins && $mins <= $endMins) {
            return ['allowed' => true, 'reason' => null, 'scheduled_for' => $scheduledFor];
        }

        // Never silently notify outside the configured day: move to the next
        // window start on the same day only when the reminder is earlier than it.
        if ($mins < $startMins) {
            return ['allowed' => true, 'reason' => null, 'scheduled_for' => $localNow->setTime($startMins === 0 ? 0 : intdiv($startMins, 60), $startMins % 60)];
        }

        return ['allowed' => false, 'reason' => 'outside_working_hours', 'scheduled_for' => $scheduledFor];
    }

    /**
     * Dispatch every due occurrence through the canonical notification path.
     *
     * @return array<int, array<string, mixed>>
     */
    public function dispatchDue(?CarbonImmutable $now = null, bool $dryRun = false): array
    {
        $now = $now ?? CarbonImmutable::now();
        $results = [];

        foreach (ReviewReminder::query()->where('enabled', true)->orderBy('id')->get() as $reminder) {
            foreach ($this->dueCandidates($reminder, $now) as $candidate) {
                $results[] = $this->resolveOccurrence($reminder, $candidate, $dryRun);
            }
        }

        return $results;
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array<string, mixed>
     */
    public function resolveOccurrence(ReviewReminder $reminder, array $candidate, bool $dryRun = false): array
    {
        $user = $candidate['user'];
        $location = $candidate['location'];
        $key = (string) $candidate['occurrence_key'];
        $existing = ReviewReminderOccurrence::query()->where('occurrence_key', $key)->first();

        $payload = $this->payload($reminder, $user, $location);
        $preview = [
            'location' => $location->name,
            'recipient' => $user->name,
            'when' => CarbonImmutable::instance($candidate['scheduled_for'])->setTimezone($candidate['timezone'])->format('D j M Y H:i T'),
            'allowed' => (bool) $candidate['allowed'],
            'skip_reason' => $candidate['skip_reason'],
            'channels' => $payload['channels'],
            'message_preview' => $payload['message'],
            'training_url' => $payload['training_url'],
            'qr_url' => $payload['qr_url'],
            'already_dispatched' => $existing?->dispatched_at !== null,
        ];

        if ($dryRun) {
            return $preview + ['dry_run' => true];
        }

        if ($existing?->dispatched_at !== null) {
            return $preview + ['dry_run' => false, 'deduplicated' => true];
        }

        $occurrence = $existing ?? new ReviewReminderOccurrence([
            'tenant_id' => $reminder->tenant_id,
            'location_id' => $location->id,
            'review_reminder_id' => $reminder->id,
            'user_id' => $user->id,
            'scheduled_for' => $candidate['scheduled_for'],
            'occurrence_key' => $key,
        ]);

        if (! $candidate['allowed']) {
            $occurrence->forceFill(['skipped_reason' => $candidate['skip_reason']])->save();

            return $preview + ['dry_run' => false, 'skipped' => true];
        }

        $delivery = $this->notifications->dispatchToUser(
            Tenant::query()->findOrFail($reminder->tenant_id),
            new GreplioNotificationEvent(
                eventType: self::EVENT_TYPE,
                category: GreplioNotification::CATEGORY_REVIEW_GROWTH,
                severity: self::SEVERITY,
                tenantId: (int) $reminder->tenant_id,
                locationId: (int) $location->id,
                title: __('Review reminder · :location', ['location' => $location->name]),
                message: $payload['message'],
                actionUrl: $payload['training_url'],
                dedupeKey: $key,
                occurredAt: CarbonImmutable::instance($candidate['scheduled_for']),
                metadata: [
                    'training_url' => $payload['training_url'],
                    'qr_url' => $payload['qr_url'],
                ],
            ),
            $user,
        );

        $occurrence->forceFill([
            'dispatched_at' => now(),
            'channel_summary' => $delivery,
            'notification_dedupe_key' => $key,
        ])->save();

        return $preview + ['dry_run' => false, 'delivery' => $delivery];
    }

    public function acknowledge(ReviewReminderOccurrence $occurrence, User $user): ReviewReminderOccurrence
    {
        if ((int) $occurrence->user_id !== (int) $user->id) {
            return $occurrence;
        }

        $occurrence->forceFill(['acknowledged_at' => now()])->save();

        return $occurrence;
    }

    /**
     * @return array{message: string, channels: array<int, string>, training_url: string, qr_url: string}
     */
    public function payload(ReviewReminder $reminder, User $user, Location $location): array
    {
        $channels = [];

        if ($this->notifications->emailAllowed(Tenant::query()->find($reminder->tenant_id), $user, GreplioNotification::CATEGORY_REVIEW_GROWTH)) {
            $channels[] = __('In-app');
            $channels[] = __('Email');
        }

        if ($this->notifications->pushAllowed(Tenant::query()->find($reminder->tenant_id), $user, GreplioNotification::CATEGORY_REVIEW_GROWTH)) {
            $channels[] = __('Mobile');
        }

        return [
            'message' => __('When a genuine customer interaction finishes naturally, remember to invite them to leave an honest Google review. Ask consistently — no incentives and no rating requests.'),
            'channels' => array_values(array_unique($channels)),
            'training_url' => ReviewTrainingService::trainingUrl($location),
            'qr_url' => ReviewTrainingService::qrUrl($location),
        ];
    }

    public function occurrenceKey(ReviewReminder $reminder, User $user, CarbonImmutable $scheduledFor): string
    {
        return sprintf('review-reminder:%d:%d:%d:%s', $reminder->id, $user->id, $reminder->location_id, $scheduledFor->toDateString());
    }

    private function toMinutes(string $time): int
    {
        [$hour, $minute] = array_pad(explode(':', $time), 2, '00');

        return (int) $hour * 60 + (int) $minute;
    }
}
