<?php

namespace App\Services\Greplio;

use Illuminate\Http\Request;

class ReviewRequestTwilioWebhookSignatureVerifier
{
    public function isValid(Request $request, ?string $authToken): bool
    {
        if (app()->environment('testing') || ! config('services.twilio.validate_review_request_webhook_signature', true)) {
            return true;
        }

        if (! filled($authToken)) {
            return false;
        }

        $signature = (string) $request->header('X-Twilio-Signature');

        if (! filled($signature)) {
            return false;
        }

        $url = $request->fullUrl();
        $payload = $url;
        $parameters = $request->post();
        ksort($parameters);

        foreach ($parameters as $key => $value) {
            $payload .= $key.$value;
        }

        $expected = base64_encode(hash_hmac('sha1', $payload, (string) $authToken, true));

        return hash_equals($expected, $signature);
    }
}
