<?php

namespace App\Services\Greplio;

use App\Constants\ReviewRequestChannel;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;

class ReviewRequestSendingReadinessService
{
    /**
     * @return array{is_ready: bool, errors: array<int, string>, warnings: array<int, string>, info: array<int, string>}
     */
    public function check(Tenant $tenant, ?ReviewRequestCampaign $campaign = null): array
    {
        $errors = [];
        $warnings = [];
        $info = [];
        $setting = $tenant->reviewRequestSendingSetting;

        if ($setting === null) {
            $errors[] = 'Review request sending settings have not been configured.';
        }

        if ($setting !== null && $setting->compliance_acknowledged_at === null) {
            $errors[] = 'Compliance acknowledgement is required before sending review requests.';
        }

        if ($campaign !== null) {
            if (! filled($campaign->review_url)) {
                $errors[] = 'This location does not have a review link yet. Add a Google review link or create a QR review asset before sending requests.';
            }

            if ($campaign->channel === ReviewRequestChannel::EMAIL) {
                $this->checkEmail($setting, $errors, $warnings);
            }

            if ($campaign->channel === ReviewRequestChannel::SMS) {
                $this->checkSms($setting, $errors, $warnings);
            }

            if ($this->eligibleSelectedLeadCount($campaign) === 0) {
                $errors[] = 'Add at least one eligible selected lead before sending.';
            }
        }

        if ($errors === []) {
            $info[] = 'Review request sending is ready.';
        }

        return [
            'is_ready' => $errors === [],
            'errors' => array_values(array_unique($errors)),
            'warnings' => array_values(array_unique($warnings)),
            'info' => $info,
        ];
    }

    /**
     * @param  array<int, string>  $errors
     * @param  array<int, string>  $warnings
     */
    private function checkEmail(?ReviewRequestSendingSetting $setting, array &$errors, array &$warnings): void
    {
        if ($setting === null || ! $setting->email_enabled) {
            $errors[] = 'Email sending is not enabled for this tenant.';
        }

        if ($setting !== null && ! filled($setting->from_email)) {
            $errors[] = 'A from email is required before sending email review requests.';
        }

        if ($setting !== null && ! filled($setting->smtp_host)) {
            $errors[] = 'SMTP host is required before sending email review requests.';
        }

        if ($setting !== null && ! filled($setting->smtp_port)) {
            $errors[] = 'SMTP port is required before sending email review requests.';
        }

        if ($setting !== null && ! filled($setting->smtp_password_encrypted) && ! filled($setting->smtp_username)) {
            $errors[] = 'SMTP credentials are required before sending email review requests.';
        }

        if ($setting !== null && ! filled($setting->from_name)) {
            $warnings[] = 'A from name is recommended for email review requests.';
        }
    }

    /**
     * @param  array<int, string>  $errors
     * @param  array<int, string>  $warnings
     */
    private function checkSms(?ReviewRequestSendingSetting $setting, array &$errors, array &$warnings): void
    {
        if ($setting === null || ! $setting->sms_enabled) {
            $errors[] = 'SMS sending is not enabled for this tenant.';
        }

        $hasTenantCredentials = $setting !== null
            && filled($setting->twilio_account_sid_encrypted)
            && filled($setting->twilio_auth_token_encrypted);

        $hasGlobalCredentials = filled(config('services.twilio.sid')) && filled(config('services.twilio.token'));

        if (! $hasTenantCredentials && ! $hasGlobalCredentials) {
            $errors[] = 'Twilio credentials are not configured.';
        }

        if ($setting !== null && ! filled($setting->twilio_from_number) && ! filled($setting->sms_from_number) && ! filled(config('services.twilio.from'))) {
            $errors[] = 'A Twilio from number is required before sending SMS review requests.';
        }

        if ($setting !== null && ! $hasTenantCredentials && $hasGlobalCredentials) {
            $warnings[] = 'SMS sending uses global Twilio credentials.';
        }
    }

    private function eligibleSelectedLeadCount(ReviewRequestCampaign $campaign): int
    {
        return $campaign->campaignRecipients()
            ->where('status', 'pending')
            ->where('is_selected', true)
            ->whereHas('recipient', function ($query) use ($campaign): void {
                $query->whereNull('opted_out_at');

                if ($campaign->channel === ReviewRequestChannel::EMAIL) {
                    $query->whereNotNull('email')
                        ->where('email_consent', true);
                }

                if ($campaign->channel === ReviewRequestChannel::SMS) {
                    $query->whereNotNull('phone_normalized')
                        ->where('sms_consent', true);
                }
            })
            ->count();
    }
}
