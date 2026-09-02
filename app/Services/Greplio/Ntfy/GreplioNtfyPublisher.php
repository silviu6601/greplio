<?php

namespace App\Services\Greplio\Ntfy;

use App\Models\GreplioNtfySubscription;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Step 20B — ntfy HTTP publisher.
 *
 * One dedicated server-side publishing identity (write-only ACL on the
 * greplio-* namespace) is used for every Greplio user topic. Its token is
 * read from environment configuration and never stored in the database,
 * queue payloads, logs or the browser.
 */
class GreplioNtfyPublisher
{
    public function configured(): bool
    {
        return (bool) config('services.greplio.ntfy.enabled', false)
            && filled((string) config('services.greplio.ntfy.base_url', ''))
            && filled((string) config('services.greplio.ntfy.publisher_token', ''));
    }

    /**
     * @param  array{title:string, message:string, action_url:?string, priority?:int, is_test?:bool}  $payload
     * @return array{ok: bool, accepted: bool, failure: ?string}
     */
    public function publish(GreplioNtfySubscription $subscription, User $user, array $payload): array
    {
        if (! $this->configured()) {
            return ['ok' => false, 'accepted' => false, 'failure' => 'ntfy_not_configured'];
        }

        $baseUrl = rtrim((string) config('services.greplio.ntfy.base_url', ''), '/');
        $token = (string) config('services.greplio.ntfy.publisher_token', '');
        $body = [
            'topic' => $subscription->topic,
            'title' => $this->safeTitle($payload['title'] ?? 'Greplio'),
            'message' => $this->safeMessage($payload['message'] ?? ''),
            'priority' => (int) ($payload['priority'] ?? 3),
        ];

        $click = $this->safeActionUrl($payload['action_url'] ?? null);
        if ($click !== null) {
            $body['click'] = $click;
        }

        try {
            $response = Http::withToken($token)
                ->asJson()
                ->acceptJson()
                ->timeout((float) config('services.greplio.ntfy.http_timeout_seconds', 10))
                ->connectTimeout((float) config('services.greplio.ntfy.http_connect_timeout_seconds', 5))
                ->post($baseUrl, $body);
        } catch (Throwable) {
            return ['ok' => false, 'accepted' => false, 'failure' => 'ntfy_unavailable'];
        }

        if ($response->successful()) {
            return ['ok' => true, 'accepted' => true, 'failure' => null];
        }

        return match (true) {
            $response->status() === 401, $response->status() === 403 => ['ok' => false, 'accepted' => false, 'failure' => 'ntfy_auth_failure'],
            $response->status() === 404, $response->status() === 410 => ['ok' => false, 'accepted' => false, 'failure' => 'ntfy_topic_access_error'],
            $response->status() >= 500 => ['ok' => false, 'accepted' => false, 'failure' => 'ntfy_unavailable'],
            default => ['ok' => false, 'accepted' => false, 'failure' => 'permanent_failure'],
        };
    }

    private function safeTitle(string $title): string
    {
        $cleaned = preg_replace('/\s+/u', ' ', $title) ?? $title;

        return str($cleaned)->trim()->limit(120, '…')->toString();
    }

    private function safeMessage(string $message): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $message) ?? $message;

        return str($cleaned)->trim()->limit(240, '…')->toString();
    }

    private function safeActionUrl(?string $actionUrl): ?string
    {
        if (blank($actionUrl)) {
            return null;
        }

        $appUrl = rtrim((string) config('app.url', ''), '/');
        $resolved = str_starts_with($actionUrl, '/') ? $appUrl.$actionUrl : $actionUrl;

        try {
            $parsed = parse_url($resolved);
            $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
            $host = strtolower((string) ($parsed['host'] ?? ''));
            $appHost = strtolower((string) parse_url($appUrl, PHP_URL_HOST));

            if ($scheme !== 'https' || $host !== $appHost || str_starts_with($host, ':')) {
                return null;
            }
        } catch (Throwable) {
            return null;
        }

        return str($resolved)->limit(1000)->toString();
    }
}
