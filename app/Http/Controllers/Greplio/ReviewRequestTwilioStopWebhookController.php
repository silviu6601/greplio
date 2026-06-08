<?php

namespace App\Http\Controllers\Greplio;

use App\Http\Controllers\Controller;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\ReviewRequestOptOutService;
use App\Services\Greplio\ReviewRequestTwilioWebhookSignatureVerifier;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;

class ReviewRequestTwilioStopWebhookController extends Controller
{
    private const STOP_KEYWORDS = [
        'STOP',
        'STOPALL',
        'UNSUBSCRIBE',
        'CANCEL',
        'END',
        'QUIT',
    ];

    public function __invoke(
        Request $request,
        ReviewRequestOptOutService $optOutService,
        ReviewRequestTwilioWebhookSignatureVerifier $signatureVerifier,
    ): Response {
        $settings = $this->settingsForInboundNumber((string) $request->input('To'));
        $setting = $settings->count() === 1 ? $settings->first() : null;
        $authToken = $setting?->twilio_auth_token_encrypted ?: config('services.twilio.token');

        if (! $signatureVerifier->isValid($request, $authToken)) {
            return response('Invalid signature.', 403);
        }

        $body = mb_strtoupper(trim((string) $request->input('Body')));

        if (! in_array($body, self::STOP_KEYWORDS, true)) {
            return $this->twiml('');
        }

        $optOutService->processSmsStop((string) $request->input('From'), $setting?->tenant_id);

        return $this->twiml('You have been unsubscribed from future review requests.');
    }

    private function settingsForInboundNumber(string $to): Collection
    {
        $normalizedTo = $this->digits($to);

        if ($normalizedTo === null) {
            return collect();
        }

        return ReviewRequestSendingSetting::query()
            ->where(function ($query): void {
                $query->whereNotNull('twilio_from_number')
                    ->orWhereNotNull('sms_from_number');
            })
            ->get()
            ->filter(fn (ReviewRequestSendingSetting $setting): bool => in_array($normalizedTo, [
                $this->digits((string) $setting->twilio_from_number),
                $this->digits((string) $setting->sms_from_number),
            ], true))
            ->values();
    }

    private function digits(string $value): ?string
    {
        $digits = preg_replace('/\D+/', '', $value) ?: '';

        return $digits === '' ? null : $digits;
    }

    private function twiml(string $message): Response
    {
        $body = $message === ''
            ? '<Response></Response>'
            : '<Response><Message>'.e($message).'</Message></Response>';

        return response($body, 200, ['Content-Type' => 'text/xml']);
    }
}
