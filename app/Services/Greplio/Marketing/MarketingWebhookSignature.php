<?php

namespace App\Services\Greplio\Marketing;

/**
 * bundle.social webhook signature verification.
 *
 * Per the current documentation every delivery sends an `x-signature` header
 * containing an HMAC-SHA256 signature of the raw request body, keyed by the
 * webhook signing secret. Both the hex and base64 encodings are accepted
 * because the docs do not pin one, and comparison is constant-time.
 */
class MarketingWebhookSignature
{
    public function secret(): string
    {
        $secret = (string) (config('services.bundle_social.marketing_webhook_secret')
            ?: config('services.bundle_social.webhook_signing_secret'));

        return $secret;
    }

    public function isConfigured(): bool
    {
        return $this->secret() !== '';
    }

    public function verify(string $rawBody, ?string $signature): bool
    {
        $secret = $this->secret();

        if ($secret === '' || blank($signature)) {
            return false;
        }

        $signature = trim((string) $signature);
        $hex = hash_hmac('sha256', $rawBody, $secret);
        $base64 = base64_encode(hash_hmac('sha256', $rawBody, $secret, true));

        return hash_equals($hex, $signature) || hash_equals($base64, $signature);
    }
}
