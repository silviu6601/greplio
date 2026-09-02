<?php

namespace App\Services\Greplio\Notifications;

use Minishlink\WebPush\WebPush;

/**
 * Step 20A.2 — standards-based native Web Push transport (server side).
 *
 * VAPID keys come from platform configuration only. Each subscription is
 * sent independently; permanent endpoint failures revoke that device only.
 */
class GreplioWebPushService
{
    public function vapidReady(): bool
    {
        return config('services.greplio.web_push.public_key') !== ''
            && config('services.greplio.web_push.private_key') !== '';
    }

    /**
     * @param  array<int, mixed>  $payloads
     * @return array{accepted:int, failed:int, revoked:int}
     */
    public function send(array $payloads): array
    {
        if (! $this->vapidReady()) {
            return ['accepted' => 0, 'failed' => 0, 'revoked' => 0];
        }

        $webPush = new WebPush([
            'VAPID' => [
                'subject' => config('services.greplio.web_push.subject'),
                'publicKey' => config('services.greplio.web_push.public_key'),
                'privateKey' => config('services.greplio.web_push.private_key'),
            ],
        ]);
        $accepted = 0;
        $failed = 0;
        $revoked = 0;
        foreach ($payloads as $payload) {
            $subscription = $payload['subscription'];
            $sent = $webPush->sendNotification(
                $subscription->endpoint,
                json_encode($payload['body'], JSON_UNESCAPED_SLASHES),
                $subscription->p256dh,
                $subscription->auth_secret,
                true,
                null,
                $subscription->content_encoding ?: 'aes128gcm',
            );
            if ($sent === false && $webPush->getLastRequestStatusCode() >= 410) {
                $subscription->update(['revoked_at' => now(), 'failure_reason' => 'endpoint_expired']);
                $revoked++;
            } elseif ($sent) {
                $subscription->update(['last_success_at' => now()]);
                $accepted++;
            } else {
                $failed++;
            }
        }

        return ['accepted' => $accepted, 'failed' => $failed, 'revoked' => $revoked];
    }
}
