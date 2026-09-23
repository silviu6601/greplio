<?php

namespace App\Services\Greplio\Notifications;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\CustomerNotificationCategory;
use App\Constants\GreplioNotification;
use App\Constants\TenancyPermissionConstants;
use App\Dto\GreplioNotificationEvent;
use App\Jobs\Greplio\GreplioEmailNotificationJob;
use App\Jobs\Greplio\GreplioNtfyNotificationJob;
use App\Jobs\Greplio\GreplioTeamSmsNotificationJob;
use App\Jobs\Greplio\GreplioWebPushNotificationJob;
use App\Models\AlertNotificationDelivery;
use App\Models\AlertNotificationPreference;
use App\Models\GreplioNtfySubscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserPushSubscription;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TenantPermissionService;

/**
 * Step 20A.1 — canonical staff notification core.
 *
 * Domain event -> recipient resolution -> preference -> dedupe -> queued
 * email -> delivery record. No business severity decisions here.
 */
class GreplioNotificationCoreService
{
    public function __construct(
        private LocationAccessService $locationAccess,
        private TenantPermissionService $tenantPermissions,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function dispatch(GreplioNotificationEvent $event): array
    {
        $tenant = Tenant::query()->find($event->tenantId);
        if ($tenant === null) {
            return [];
        }

        $results = [];
        foreach ($this->recipients($tenant, $event) as $recipient) {
            $results[] = $this->dispatchToUser($tenant, $event, $recipient);
        }

        return $results;
    }

    /**
     * @return array<int, User>
     */
    public function recipients(Tenant $tenant, GreplioNotificationEvent $event): array
    {
        $kind = $event->metadata['recipient_kind'] ?? GreplioNotification::RECIPIENT_EXPLICIT;
        $users = [];
        if ($kind === GreplioNotification::RECIPIENT_EXPLICIT && $event->recipientUserId !== null) {
            $user = User::query()->find($event->recipientUserId);
            if ($user !== null) {
                $users[] = $user;
            }
        } elseif ($kind === GreplioNotification::RECIPIENT_OPERATIONS_OWNER) {
            $ownerId = $tenant->operations_default_owner_user_id;
            if ($ownerId !== null) {
                $owner = User::query()->find($ownerId);
                if ($owner !== null) {
                    $users[] = $owner;
                }
            }
        } elseif ($kind === GreplioNotification::RECIPIENT_TENANT_ADMIN) {
            foreach ($tenant->users()->get() as $member) {
                if ($this->tenantPermissions->tenantUserHasPermissionTo($tenant, $member, TenancyPermissionConstants::PERMISSION_UPDATE_TENANT_SETTINGS)) {
                    $users[] = $member;
                    break;
                }
            }
        }

        $seen = [];

        return collect($users)
            ->filter(fn (User $user): bool => $this->authorizedFor($tenant, $user, $event))
            ->filter(function (User $user) use (&$seen): bool {
                if (isset($seen[$user->id])) {
                    return false;
                }
                $seen[$user->id] = true;

                return true;
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function dispatchToUser(Tenant $tenant, GreplioNotificationEvent $event, User $user): array
    {
        if (! $this->authorizedFor($tenant, $user, $event)) {
            return $this->skipped($tenant, $event, $user, GreplioNotification::FAILURE_RECIPIENT_NOT_AUTHORIZED);
        }

        if (! $this->emailAllowed($tenant, $user, $event->category)) {
            return $this->skipped($tenant, $event, $user, GreplioNotification::FAILURE_CHANNEL_DISABLED);
        }

        if (blank($user->email)) {
            return $this->skipped($tenant, $event, $user, GreplioNotification::FAILURE_NO_DESTINATION);
        }

        if ($this->alreadyDelivered($tenant, $event, $user)) {
            return $this->suppressed($tenant, $event, $user);
        }

        $delivery = AlertNotificationDelivery::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::EMAIL,
            'status' => AlertNotificationDeliveryStatus::PENDING,
            'destination_snapshot' => $user->email,
            'metadata' => [
                'event_type' => $event->eventType,
                'category' => $event->category,
                'severity' => $event->severity,
                'title' => $event->title,
                'message' => $event->message,
                'location_id' => $event->locationId,
                'dedupe_key' => $event->dedupeKey,
                'action_url' => $event->actionUrl,
                'failure_category' => null,
                'retry_count' => 0,
            ],
        ]);

        GreplioEmailNotificationJob::dispatch($tenant->id, $user->id, (int) $delivery->id)
            ->onQueue('default');

        $emailResult = [
            'delivery_id' => (int) $delivery->id,
            'user_id' => (int) $user->id,
            'channel' => AlertNotificationChannel::EMAIL,
            'status' => AlertNotificationDeliveryStatus::PENDING,
            'deduped' => false,
        ];

        if ($this->pushAllowed($tenant, $user, $event->category)
            && $this->pushAvailable($user)
            && ! $this->alreadyDeliveredChannel($tenant, $event, $user, AlertNotificationChannel::WEB_PUSH)) {
            $pushDelivery = AlertNotificationDelivery::query()->create([
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'channel' => AlertNotificationChannel::WEB_PUSH,
                'status' => AlertNotificationDeliveryStatus::PENDING,
                'metadata' => [
                    'event_type' => $event->eventType,
                    'category' => $event->category,
                    'severity' => $event->severity,
                    'title' => $event->title,
                    'message' => $event->message,
                    'location_id' => $event->locationId,
                    'dedupe_key' => $event->dedupeKey,
                    'action_url' => $event->actionUrl,
                    'failure_category' => null,
                    'retry_count' => 0,
                ],
            ]);
            GreplioWebPushNotificationJob::dispatch((int) $pushDelivery->id)->onQueue('default');
            $emailResult['web_push_delivery_id'] = (int) $pushDelivery->id;
        }

        if ($this->smsEligible($tenant, $user, $event)
            && ! $this->alreadyDeliveredChannel($tenant, $event, $user, AlertNotificationChannel::SMS)
            && $this->smsCapAvailable($tenant)) {
            $smsDelivery = AlertNotificationDelivery::query()->create([
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'channel' => AlertNotificationChannel::SMS,
                'status' => AlertNotificationDeliveryStatus::PENDING,
                'destination_snapshot' => $user->phone_e164,
                'metadata' => [
                    'event_type' => $event->eventType,
                    'category' => $event->category,
                    'severity' => $event->severity,
                    'title' => $event->title,
                    'message' => $event->message,
                    'location_id' => $event->locationId,
                    'dedupe_key' => $event->dedupeKey,
                    'action_url' => $event->actionUrl,
                    'failure_category' => null,
                    'retry_count' => 0,
                ],
            ]);
            GreplioTeamSmsNotificationJob::dispatch((int) $smsDelivery->id)->onQueue('default');
            $emailResult['sms_delivery_id'] = (int) $smsDelivery->id;
        }

        if ($this->ntfyConfigured()
            && $this->ntfyAllowed($tenant, $user, $event->category)
            && $this->ntfyAvailable($user)
            && $this->ntfyTimingAllowed($tenant, $user, $event)
            && ! $this->alreadyDeliveredChannel($tenant, $event, $user, AlertNotificationChannel::NTFY)) {
            $ntfyDelivery = AlertNotificationDelivery::query()->create([
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'channel' => AlertNotificationChannel::NTFY,
                'status' => AlertNotificationDeliveryStatus::PENDING,
                'metadata' => [
                    'event_type' => $event->eventType,
                    'category' => $event->category,
                    'severity' => $event->severity,
                    'title' => $event->title,
                    'message' => $event->message,
                    'location_id' => $event->locationId,
                    'dedupe_key' => $event->dedupeKey,
                    'action_url' => $event->actionUrl,
                    'failure_category' => null,
                    'retry_count' => 0,
                ],
            ]);
            GreplioNtfyNotificationJob::dispatch((int) $ntfyDelivery->id)->onQueue('default');
            $emailResult['ntfy_delivery_id'] = (int) $ntfyDelivery->id;
        }

        return $emailResult;
    }

    public function authorizedFor(Tenant $tenant, User $user, GreplioNotificationEvent $event): bool
    {
        if (! $tenant->users()->where('users.id', $user->id)->exists()) {
            return false;
        }
        if ($event->locationId === null) {
            return true;
        }
        if ($this->locationAccess->canViewAllLocations($user, $tenant)) {
            return true;
        }

        return $this->locationAccess->accessibleLocationIds($user, $tenant)->contains($event->locationId);
    }

    public function emailAllowed(Tenant $tenant, User $user, string $category): bool
    {
        $userRow = AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->where('channel', AlertNotificationChannel::EMAIL)
            ->where('alert_type', $category)
            ->first();
        if ($userRow !== null) {
            return (bool) $userRow->enabled;
        }
        $tenantRow = AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->whereNull('user_id')
            ->where('channel', AlertNotificationChannel::EMAIL)
            ->where('alert_type', $category)
            ->first();

        return $tenantRow === null ? true : (bool) $tenantRow->enabled;
    }

    public function alreadyDelivered(Tenant $tenant, GreplioNotificationEvent $event, User $user): bool
    {
        return AlertNotificationDelivery::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->where('channel', AlertNotificationChannel::EMAIL)
            ->where('metadata->dedupe_key', $event->dedupeKey)
            ->whereIn('status', [
                AlertNotificationDeliveryStatus::PENDING,
                AlertNotificationDeliveryStatus::SENT,
                AlertNotificationDeliveryStatus::SKIPPED,
            ])
            ->exists();
    }

    public function pushAllowed(Tenant $tenant, User $user, string $category): bool
    {
        $userRow = AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->where('channel', AlertNotificationChannel::WEB_PUSH)
            ->where('alert_type', $category)
            ->first();
        if ($userRow !== null) {
            return (bool) $userRow->enabled;
        }
        $tenantRow = AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->whereNull('user_id')
            ->where('channel', AlertNotificationChannel::WEB_PUSH)
            ->where('alert_type', $category)
            ->first();

        return $tenantRow === null ? false : (bool) $tenantRow->enabled;
    }

    public function pushAvailable(User $user): bool
    {
        return UserPushSubscription::query()
            ->where('user_id', $user->id)
            ->whereNull('revoked_at')
            ->exists();
    }

    public function ntfyAllowed(Tenant $tenant, User $user, string $category): bool
    {
        /*
         * Step 37C — mobile toggles are stored under the canonical customer
         * category. Legacy rows written with the engine's internal category name
         * are still honoured as a fallback so existing preferences keep working.
         */
        $customerCategory = CustomerNotificationCategory::forNotificationCategory($category);
        $keys = array_values(array_unique(array_filter([$customerCategory, $category])));

        $userRow = AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->where('channel', AlertNotificationChannel::NTFY)
            ->whereIn('alert_type', $keys)
            ->orderByRaw('alert_type = ? desc', [$customerCategory ?? $category])
            ->first();
        if ($userRow !== null) {
            return (bool) $userRow->enabled;
        }
        $tenantRow = AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->whereNull('user_id')
            ->where('channel', AlertNotificationChannel::NTFY)
            ->whereIn('alert_type', $keys)
            ->orderByRaw('alert_type = ? desc', [$customerCategory ?? $category])
            ->first();

        return $tenantRow === null ? false : (bool) $tenantRow->enabled;
    }

    public function ntfyConfigured(): bool
    {
        return (bool) config('services.greplio.ntfy.enabled', false)
            && filled((string) config('services.greplio.ntfy.base_url', ''));
    }

    public function ntfyAvailable(User $user): bool
    {
        return GreplioNtfySubscription::query()
            ->where('user_id', $user->id)
            ->active()
            ->exists();
    }

    public function ntfyTimingAllowed(Tenant $tenant, User $user, GreplioNotificationEvent $event): bool
    {
        $policy = app(GreplioNotificationPolicyService::class);

        return (bool) $policy->quietHours($tenant, $user, $event->severity, now())['allowed'];
    }

    public function smsAllowed(Tenant $tenant, User $user, string $category): bool
    {
        $userRow = AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->where('channel', AlertNotificationChannel::SMS)
            ->where('alert_type', $category)
            ->first();
        if ($userRow !== null) {
            return (bool) $userRow->enabled;
        }
        $tenantRow = AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->whereNull('user_id')
            ->where('channel', AlertNotificationChannel::SMS)
            ->where('alert_type', $category)
            ->first();

        return $tenantRow === null ? false : (bool) $tenantRow->enabled;
    }

    public function smsEligible(Tenant $tenant, User $user, GreplioNotificationEvent $event): bool
    {
        $connection = app(ClientTwilioConnectionService::class)->resolveForTenant($tenant);
        $quiet = app(GreplioNotificationPolicyService::class)->quietHours($tenant, $user, $event->severity, now());

        return $connection['available']
            && filled($user->phone_e164)
            && $this->smsAllowed($tenant, $user, $event->category)
            && $quiet['allowed'];
    }

    public function smsCapAvailable(Tenant $tenant): bool
    {
        $max = max(1, (int) config('services.greplio.sms.max_team_sms_per_hour', 20));
        $sent = AlertNotificationDelivery::query()
            ->where('tenant_id', $tenant->id)
            ->where('channel', AlertNotificationChannel::SMS)
            ->where('created_at', '>=', now()->subHour())
            ->count();

        return $sent < $max;
    }

    public function alreadyDeliveredChannel(Tenant $tenant, GreplioNotificationEvent $event, User $user, string $channel): bool
    {
        return AlertNotificationDelivery::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->where('channel', $channel)
            ->where('metadata->dedupe_key', $event->dedupeKey)
            ->whereIn('status', [
                AlertNotificationDeliveryStatus::PENDING,
                AlertNotificationDeliveryStatus::SENT,
                AlertNotificationDeliveryStatus::SKIPPED,
            ])
            ->exists();
    }

    /**
     * @return array<string, mixed>
     */
    private function skipped(Tenant $tenant, GreplioNotificationEvent $event, User $user, string $reason): array
    {
        $this->record($tenant, $event, $user, AlertNotificationDeliveryStatus::SKIPPED, $reason);

        return ['user_id' => (int) $user->id, 'channel' => AlertNotificationChannel::EMAIL, 'status' => AlertNotificationDeliveryStatus::SKIPPED, 'failure_category' => $reason];
    }

    /**
     * @return array<string, mixed>
     */
    private function suppressed(Tenant $tenant, GreplioNotificationEvent $event, User $user): array
    {
        return ['user_id' => (int) $user->id, 'channel' => AlertNotificationChannel::EMAIL, 'status' => 'suppressed', 'deduped' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private function record(Tenant $tenant, GreplioNotificationEvent $event, User $user, string $status, ?string $failureCategory): array
    {
        return AlertNotificationDelivery::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::EMAIL,
            'status' => $status,
            'destination_snapshot' => $user->email,
            'metadata' => [
                'event_type' => $event->eventType,
                'category' => $event->category,
                'severity' => $event->severity,
                'title' => $event->title,
                'message' => $event->message,
                'location_id' => $event->locationId,
                'dedupe_key' => $event->dedupeKey,
                'action_url' => $event->actionUrl,
                'failure_category' => $failureCategory,
                'retry_count' => 0,
            ],
        ])->toArray();
    }
}
