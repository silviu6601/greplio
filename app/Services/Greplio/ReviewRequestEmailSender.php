<?php

namespace App\Services\Greplio;

use App\Mail\Greplio\ReviewRequestMail;
use App\Mail\Greplio\ReviewRequestTestMail;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\Operations\GreplioExternalWriteGate;
use Illuminate\Support\Facades\Mail;

class ReviewRequestEmailSender
{
    public function send(ReviewRequestCampaignRecipient $campaignRecipient, ReviewRequestSendingSetting $setting): void
    {
        app(GreplioExternalWriteGate::class)
            ->assertOpen((int) $setting->tenant_id, GreplioExternalWriteGate::WORKFLOW_REVIEW_REQUEST, $campaignRecipient);

        $campaignRecipient->loadMissing('campaign.location.tenant', 'recipient');

        $mailer = Mail::mailer($this->configureTenantMailer($setting));

        $mailer->to($campaignRecipient->destination_email)->send(
            new ReviewRequestMail(
                campaignRecipient: $campaignRecipient,
                fromName: $setting->from_name,
                fromEmail: $setting->from_email,
                replyToEmail: $setting->reply_to_email,
            ),
        );
    }

    public function sendTest(ReviewRequestSendingSetting $setting, string $recipientEmail, string $subject, string $message): void
    {
        app(GreplioExternalWriteGate::class)
            ->assertOpen((int) $setting->tenant_id, GreplioExternalWriteGate::WORKFLOW_REVIEW_REQUEST);

        $mailer = Mail::mailer($this->configureTenantMailer($setting));

        $mailer->to($recipientEmail)->send(
            new ReviewRequestTestMail(
                messageBody: $message,
                subjectLine: $subject,
                fromName: $setting->from_name,
                fromEmail: $setting->from_email,
                replyToEmail: $setting->reply_to_email,
            ),
        );
    }

    public function configureTenantMailer(ReviewRequestSendingSetting $setting): string
    {
        if (! filled($setting->smtp_host)) {
            return (string) config('mail.default');
        }

        $mailerName = 'review_request_tenant_smtp_'.$setting->tenant_id;

        config()->set("mail.mailers.{$mailerName}", [
            'transport' => 'smtp',
            'host' => $setting->smtp_host,
            'port' => $setting->smtp_port ?: 587,
            'encryption' => $setting->smtp_encryption === 'none' ? null : $setting->smtp_encryption,
            'username' => $setting->smtp_username,
            'password' => $setting->smtp_password_encrypted,
            'timeout' => 10,
            'local_domain' => config('mail.mailers.smtp.local_domain'),
        ]);

        return $mailerName;
    }
}
