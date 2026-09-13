<?php

namespace App\Services\Greplio;

use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\Operations\GreplioExternalWriteGate;
use Illuminate\Support\Facades\Http;

class ReviewRequestSmsSender
{
    public function send(ReviewRequestCampaignRecipient $campaignRecipient, ReviewRequestSendingSetting $setting): ?string
    {
        app(GreplioExternalWriteGate::class)
            ->assertOpen((int) $setting->tenant_id, GreplioExternalWriteGate::WORKFLOW_REVIEW_REQUEST, $campaignRecipient);

        return $this->sendMessage(
            setting: $setting,
            to: (string) $campaignRecipient->destination_phone,
            body: (string) $campaignRecipient->personalized_body,
        );
    }

    public function sendTest(ReviewRequestSendingSetting $setting, string $recipientPhone, string $message): ?string
    {
        app(GreplioExternalWriteGate::class)
            ->assertOpen((int) $setting->tenant_id, GreplioExternalWriteGate::WORKFLOW_REVIEW_REQUEST);

        return $this->sendMessage($setting, ReviewRequestRecipient::normalizePhone($recipientPhone) ?? $recipientPhone, $message);
    }

    private function sendMessage(ReviewRequestSendingSetting $setting, string $to, string $body): ?string
    {
        $sid = filled($setting->twilio_account_sid_encrypted)
            ? $setting->twilio_account_sid_encrypted
            : config('services.twilio.sid');
        $token = filled($setting->twilio_auth_token_encrypted)
            ? $setting->twilio_auth_token_encrypted
            : config('services.twilio.token');
        $from = $setting->twilio_from_number ?: ($setting->sms_from_number ?: config('services.twilio.from'));
        $payload = [
            'To' => $to,
            'Body' => $body,
        ];

        if (filled($setting->twilio_messaging_service_sid_encrypted)) {
            $payload['MessagingServiceSid'] = $setting->twilio_messaging_service_sid_encrypted;
        } else {
            $payload['From'] = $from;
        }

        $response = Http::asForm()
            ->withBasicAuth((string) $sid, (string) $token)
            ->timeout(10)
            ->connectTimeout(5)
            ->post("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json", $payload);

        $response->throw();

        return $response->json('sid');
    }
}
