<?php

namespace App\Dto;

use Illuminate\Support\Carbon;

/**
 * Step 20A.1 — canonical notification event value object.
 *
 * Domain managers describe what happened; the notification core resolves
 * recipients, preferences, channels and delivery.
 */
class GreplioNotificationEvent
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public readonly string $eventType,
        public readonly string $category,
        public readonly string $severity,
        public readonly int $tenantId,
        public readonly ?int $locationId,
        public readonly string $title,
        public readonly string $message,
        public readonly ?string $actionUrl,
        public readonly string $dedupeKey,
        public readonly Carbon $occurredAt,
        public readonly array $metadata = [],
        public readonly ?int $recipientUserId = null,
    ) {}
}
