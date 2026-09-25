<?php

namespace App\Services\Greplio\ReviewGrowth;

use App\Constants\GreplioNotification;
use App\Constants\LocationStatus;
use App\Dto\GreplioNotificationEvent;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\ReviewReminder;
use App\Models\ReviewReminderOccurrence;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewTraining;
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

    public const STATE_ACTIVE = 'ACTIVE';

    public const STATE_NEEDS_RECIPIENT = 'NEEDS_RECIPIENT';

    public const STATE_PAUSED = 'PAUSED';

    public const STATE_NOT_CONFIGURED = 'NOT_CONFIGURED';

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
     * Step 40A.1 — the deterministic customer-facing reminder state. A row (or a
     * default object) is never ACTIVE merely because it exists: ACTIVE requires
     * an enabled reminder, a valid recipient and a resolvable occurrence.
     *
     * @return array{state: string, label: string, effective_enabled: bool, recipients: Collection<int, User>, channels: array<int, string>, action: string}
     */
    public function stateFor(Location $location): array
    {
        $stored = ReviewReminder::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->first();

        if ($stored === null) {
            return [
                'state' => self::STATE_NOT_CONFIGURED,
                'label' => __('Not configured'),
                'effective_enabled' => false,
                'recipients' => collect(),
                'channels' => [],
                'action' => __('Set up'),
            ];
        }

        $recipients = User::query()
            ->whereIn('id', collect((array) $stored->recipient_user_ids)->map(fn ($id): int => (int) $id)->all())
            ->whereHas('tenants', fn ($query) => $query->where('tenants.id', $location->tenant_id))
            ->orderBy('id')
            ->get();

        if (! $stored->enabled) {
            return [
                'state' => self::STATE_PAUSED,
                'label' => __('Paused'),
                'effective_enabled' => false,
                'recipients' => $recipients,
                'channels' => $this->effectiveChannels($location, $recipients),
                'action' => __('Edit'),
            ];
        }

        if ($recipients->isEmpty()) {
            return [
                'state' => self::STATE_NEEDS_RECIPIENT,
                'label' => __('Needs recipient'),
                'effective_enabled' => false,
                'recipients' => collect(),
                'channels' => [],
                'action' => __('Assign recipient'),
            ];
        }

        $channels = $this->effectiveChannels($location, $recipients);

        return [
            'state' => $channels === [] ? self::STATE_NEEDS_RECIPIENT : self::STATE_ACTIVE,
            'label' => $channels === [] ? __('Needs recipient') : __('Active'),
            'effective_enabled' => $channels !== [],
            'recipients' => $recipients,
            'channels' => $channels,
            'action' => $channels === [] ? __('Assign recipient') : __('Edit'),
        ];
    }

    /**
     * Channels a real recipient can actually receive today.
     *
     * @param  Collection<int, User>  $recipients
     * @return array<int, string>
     */
    public function effectiveChannels(Location $location, Collection $recipients): array
    {
        $tenant = Tenant::query()->find($location->tenant_id);

        if ($tenant === null || $recipients->isEmpty()) {
            return [];
        }

        $channels = [];

        foreach ($recipients as $user) {
            $email = $this->notifications->emailAllowed($tenant, $user, GreplioNotification::CATEGORY_REVIEW_GROWTH);

            if ($email) {
                $channels['in_app'] = __('In-app');
                $channels['email'] = __('Email');
            }

            if ($this->notifications->pushAllowed($tenant, $user, GreplioNotification::CATEGORY_REVIEW_GROWTH)
                && $this->notifications->pushAvailable($user)) {
                $channels['mobile'] = __('Mobile');
            }
        }

        return array_values($channels);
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

        $payload = $this->payload(
            $reminder,
            $user,
            $location,
            CarbonImmutable::instance($candidate['scheduled_for'])->setTimezone($candidate['timezone']),
        );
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
     * Step 40A.2B §7-§9 — deterministic coaching for one occurrence.
     *
     * Uses the latest persisted compliant Review Training when available and
     * rotates its snippets with a stable hash(tenant/location/recipient/local
     * date). No AI call happens here. Falls back to approved localized copy.
     *
     * @return array{moment: string, script: string, tip: string|null, rule: string, source: string, training_url: string, qr_action: string, qr_url: string}
     */
    public function coaching(ReviewReminder $reminder, User $user, Location $location, ?CarbonImmutable $localDate = null): array
    {
        $date = $localDate ?? CarbonImmutable::now($reminder->timezone ?: config('app.timezone'));
        $training = ReviewTraining::query()
            ->where('tenant_id', $reminder->tenant_id)
            ->where('location_id', $location->id)
            ->where('compliance_status', 'compliant')
            ->first();

        $language = $training?->language ?? (str_starts_with((string) $location->country, 'RO') ? 'ro' : 'en');
        $rule = ReviewAskPolicyContract::nonSelectiveRule($language);
        $seed = crc32($reminder->tenant_id.':'.$location->id.':'.$user->id.':'.$date->toDateString());

        if ($training !== null && is_array($training->content) && $training->content !== []) {
            $content = (array) $training->content;
            $moments = array_values((array) ($content['best_moments'] ?? []));
            $scripts = array_values((array) ($content['scripts'] ?? []));
            $avoid = array_values((array) ($content['avoid'] ?? []));

            return [
                'moment' => (string) ($moments === [] ? '' : ($moments[$seed % count($moments)]['moment'] ?? '')),
                'script' => (string) ($scripts === [] ? '' : ($scripts[$seed % count($scripts)]['script'] ?? '')),
                'tip' => $avoid === [] ? null : (string) ($avoid[$seed % count($avoid)]['behavior'] ?? ''),
                'rule' => $rule,
                'source' => 'AI',
                'training_url' => ReviewTrainingService::trainingUrl($location),
                'qr_action' => $this->qrAction($location),
                'qr_url' => ReviewTrainingService::qrUrl($location),
            ];
        }

        return [
            'moment' => $language === 'ro'
                ? __('După ce interacțiunea cu clientul s-a încheiat în mod natural.')
                : __('After a genuine customer interaction is complete.'),
            'script' => $language === 'ro'
                ? 'Îți mulțumim că ai fost la noi. Dacă vrei să împărtășești experiența ta, poți lăsa o recenzie sinceră pe Google.'
                : 'Thanks for visiting us. If you would like to share your experience, you can leave an honest Google review.',
            'tip' => null,
            'rule' => $rule,
            'source' => 'SAFE_FALLBACK',
            'training_url' => ReviewTrainingService::trainingUrl($location),
            'qr_action' => $this->qrAction($location),
            'qr_url' => ReviewTrainingService::qrUrl($location),
        ];
    }

    public function qrAction(Location $location): string
    {
        return ReviewRequestAsset::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->exists() ? 'open' : 'create';
    }

    /**
     * @return array{message: string, channels: array<int, string>, training_url: string, qr_url: string}
     */
    public function payload(ReviewReminder $reminder, User $user, Location $location, ?CarbonImmutable $localDate = null): array
    {
        $channels = [];

        if ($this->notifications->emailAllowed(Tenant::query()->find($reminder->tenant_id), $user, GreplioNotification::CATEGORY_REVIEW_GROWTH)) {
            $channels[] = __('In-app');
            $channels[] = __('Email');
        }

        if ($this->notifications->pushAllowed(Tenant::query()->find($reminder->tenant_id), $user, GreplioNotification::CATEGORY_REVIEW_GROWTH)) {
            $channels[] = __('Mobile');
        }

        $coaching = $this->coaching($reminder, $user, $location, $localDate);

        return [
            'message' => trim(implode("\n", array_filter([
                $coaching['moment'],
                $coaching['script'] === '' ? null : __('Suggested phrase: :script', ['script' => '"'.$coaching['script'].'"']),
                __('Remember: :rule', ['rule' => $coaching['rule']]),
            ]))),
            'channels' => array_values(array_unique($channels)),
            'training_url' => $coaching['training_url'],
            'qr_url' => $coaching['qr_url'],
            'coaching' => $coaching,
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
