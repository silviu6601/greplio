<?php

namespace App\Services\Greplio;

use App\Mail\Greplio\ReviewRequestMail;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestSendingSetting;
use Illuminate\Support\Facades\Mail;

class ReviewRequestEmailSender
{
    public function send(ReviewRequestCampaignRecipient $campaignRecipient, ReviewRequestSendingSetting $setting): void
    {
        $campaignRecipient->loadMissing('campaign.location.tenant');

        Mail::to($campaignRecipient->destination_email)->send(
            new ReviewRequestMail(
                campaignRecipient: $campaignRecipient,
                fromName: $setting->from_name,
                fromEmail: $setting->from_email,
                replyToEmail: $setting->reply_to_email,
            ),
        );
    }
}
