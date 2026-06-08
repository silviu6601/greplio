<?php

namespace App\Services\Greplio;

use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestSendingSetting;
use Illuminate\Support\Facades\Http;

class ReviewRequestSmsSender
{
    public function send(ReviewRequestCampaignRecipient $campaignRecipient, ReviewRequestSendingSetting $setting): ?string
    {
        $sid = $setting->use_tenant_twilio_credentials && filled($setting->twilio_account_sid_encrypted)
            ? $setting->twilio_account_sid_encrypted
            : config('services.twilio.sid');
        $token = $setting->use_tenant_twilio_credentials && filled($setting->twilio_auth_token_encrypted)
            ? $setting->twilio_auth_token_encrypted
            : config('services.twilio.token');
        $from = $setting->sms_from_number ?: config('services.twilio.from');

        $response = Http::asForm()
            ->withBasicAuth((string) $sid, (string) $token)
            ->timeout(10)
            ->connectTimeout(5)
            ->post("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json", [
                'To' => $campaignRecipient->destination_phone,
                'From' => $from,
                'Body' => $campaignRecipient->personalized_body,
            ]);

        $response->throw();

        return $response->json('sid');
    }
}
