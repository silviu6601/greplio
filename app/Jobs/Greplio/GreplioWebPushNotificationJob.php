<?php

namespace App\Jobs\Greplio;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioNotification;
use App\Dto\GreplioNotificationEvent;
use App\Models\AlertNotificationDelivery;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserPushSubscription;
use App\Services\Greplio\Notifications\GreplioNotificationCoreService;
use App\Services\Greplio\Notifications\GreplioWebPushService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class GreplioWebPushNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(
        public readonly int $deliveryId,
    ) {}

    public function handle(GreplioWebPushService $push): void
    {
        $delivery = AlertNotificationDelivery::query()->find($this->deliveryId);
        if ($delivery === null || ! $push->vapidReady()) {
            if ($delivery !== null) {
                $delivery->update(['status' => AlertNotificationDeliveryStatus::FAILED, 'error_message' => 'Web push configuration incomplete.']);
            }

            return;
        }
        $user = User::query()->find($delivery->user_id);
        if ($user === null) {
            $delivery->update(['status' => AlertNotificationDeliveryStatus::SKIPPED]);

            return;
        }

        $meta = $delivery->metadata ?? [];
        $tenant = Tenant::query()->find($delivery->tenant_id);
        if ($tenant !== null) {
            $event = new GreplioNotificationEvent(
                eventType: (string) ($meta['event_type'] ?? 'push'),
                category: (string) ($meta['category'] ?? GreplioNotification::CATEGORY_SYSTEM_ACCOUNT),
                severity: (string) ($meta['severity'] ?? GreplioNotification::SEVERITY_NORMAL),
                tenantId: (int) $tenant->id,
                locationId: isset($meta['location_id']) ? (int) $meta['location_id'] : null,
                title: (string) ($meta['title'] ?? 'Greplio'),
                message: (string) ($meta['message'] ?? ''),
                actionUrl: isset($meta['action_url']) ? (string) $meta['action_url'] : null,
                dedupeKey: (string) ($meta['dedupe_key'] ?? ''),
                occurredAt: now(),
            );
            if (! app(GreplioNotificationCoreService::class)->authorizedFor($tenant, $user, $event)) {
                $delivery->update(['status' => AlertNotificationDeliveryStatus::SKIPPED, 'error_message' => 'Recipient no longer authorized.']);

                return;
            }
        }

        $subscriptions = UserPushSubscription::query()
            ->where('user_id', $user->id)
            ->whereNull('revoked_at')
            ->get();
        if ($subscriptions->isEmpty()) {
            $delivery->update(['status' => AlertNotificationDeliveryStatus::SKIPPED, 'error_message' => 'No active push subscription.']);

            return;
        }

        $result = $push->send($subscriptions->map(fn (UserPushSubscription $s): array => [
            'subscription' => $s,
            'body' => [
                'title' => (string) ($meta['title'] ?? 'Greplio'),
                'body' => (string) ($meta['message'] ?? ''),
                'action_url' => (string) ($meta['action_url'] ?? ''),
                'delivery_id' => $delivery->id,
            ],
        ])->all());

        $delivery->update([
            'status' => $result['accepted'] > 0 ? AlertNotificationDeliveryStatus::SENT : AlertNotificationDeliveryStatus::FAILED,
            'sent_at' => $result['accepted'] > 0 ? now() : $delivery->sent_at,
            'metadata' => [...$meta, 'push_result' => $result, 'channel' => AlertNotificationChannel::WEB_PUSH],
        ]);
    }
}
