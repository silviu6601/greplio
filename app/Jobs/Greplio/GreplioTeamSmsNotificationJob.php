<?php

namespace App\Jobs\Greplio;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioNotification;
use App\Dto\GreplioNotificationEvent;
use App\Models\AlertNotificationDelivery;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Notifications\GreplioNotificationCoreService;
use App\Services\Greplio\Notifications\GreplioTeamSmsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class GreplioTeamSmsNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly int $deliveryId) {}

    public function handle(GreplioNotificationCoreService $core, GreplioTeamSmsService $sms): void
    {
        $delivery = AlertNotificationDelivery::query()->find($this->deliveryId);
        $tenant = Tenant::query()->find($delivery?->tenant_id);
        $user = User::query()->find($delivery?->user_id);
        if ($delivery === null || $tenant === null || $user === null) {
            return;
        }
        $meta = $delivery->metadata ?? [];
        $event = new GreplioNotificationEvent(
            eventType: (string) ($meta['event_type'] ?? 'sms'),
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
        if (! $core->authorizedFor($tenant, $user, $event)
            || ! $core->smsAllowed($tenant, $user, $event->category)
            || blank($user->phone_e164)) {
            $delivery->update(['status' => AlertNotificationDeliveryStatus::SKIPPED]);

            return;
        }

        $result = $sms->send($tenant, $user, (string) $meta['message'], isset($meta['action_url']) ? (string) $meta['action_url'] : null);
        $delivery->update([
            'status' => $result['ok'] ? AlertNotificationDeliveryStatus::SENT : AlertNotificationDeliveryStatus::FAILED,
            'sent_at' => $result['ok'] ? now() : null,
            'error_message' => isset($result['failure']) ? 'SMS delivery failed ('.$result['failure'].').' : null,
            'metadata' => [...$meta, 'failure_category' => $result['failure'] ?? null, 'provider_message_id' => $result['sid'] ?? null, 'channel' => AlertNotificationChannel::SMS],
        ]);
    }
}
