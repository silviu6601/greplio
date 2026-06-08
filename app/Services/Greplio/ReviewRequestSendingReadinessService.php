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
    public function checkEmail(Tenant $tenant): array
    {
        return $this->checkEmailSetting($tenant->reviewRequestSendingSetting);
    }

    /**
     * @return array{is_ready: bool, errors: array<int, string>, warnings: array<int, string>, info: array<int, string>}
     */
    public function checkSms(Tenant $tenant): array
    {
        return $this->checkSmsSetting($tenant->reviewRequestSendingSetting);
    }

    /**
     * @return array{is_ready: bool, errors: array<int, string>, warnings: array<int, string>, info: array<int, string>}
     */
    public function checkEmailSetting(?ReviewRequestSendingSetting $setting): array
    {
        $errors = [];
        $warnings = [];

        $this->checkCompliance($setting, $errors);
        $this->checkEmailSettings($setting, $errors, $warnings);

        return $this->result($errors, $warnings);
    }

    /**
     * @return array{is_ready: bool, errors: array<int, string>, warnings: array<int, string>, info: array<int, string>}
     */
    public function checkSmsSetting(?ReviewRequestSendingSetting $setting): array
    {
        $errors = [];
        $warnings = [];

        $this->checkCompliance($setting, $errors);
        $this->checkSmsSettings($setting, $errors, $warnings);

        return $this->result($errors, $warnings);
    }

    /**
     * @return array{is_ready: bool, errors: array<int, string>, warnings: array<int, string>, info: array<int, string>}
     */
    public function checkComplianceOnly(Tenant $tenant): array
    {
        $errors = [];

        $this->checkCompliance($tenant->reviewRequestSendingSetting, $errors);

        return $this->result($errors, []);
    }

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

        $this->checkCompliance($setting, $errors);

        if ($campaign !== null) {
            if (! filled($campaign->review_url)) {
                $errors[] = 'This location does not have a review link yet. Add a Google review link or create a QR review asset before sending requests.';
            }

            if ($campaign->channel === ReviewRequestChannel::EMAIL) {
                $this->checkEmailSettings($setting, $errors, $warnings);
            }

            if ($campaign->channel === ReviewRequestChannel::SMS) {
                $this->checkSmsSettings($setting, $errors, $warnings);
            }

            if ($this->eligibleSelectedLeadCount($campaign) === 0) {
                $errors[] = 'Add at least one eligible selected lead before sending.';
            }
        }

        return $this->result($errors, $warnings, $info);
    }

    /**
     * @param  array<int, string>  $errors
     */
    private function checkCompliance(?ReviewRequestSendingSetting $setting, array &$errors): void
    {
        if ($setting === null || $setting->compliance_acknowledged_at === null) {
            $errors[] = 'Compliance acknowledgement is required before sending review requests.';
        }
    }

    /**
     * @param  array<int, string>  $errors
     * @param  array<int, string>  $warnings
     */
    private function checkEmailSettings(?ReviewRequestSendingSetting $setting, array &$errors, array &$warnings): void
    {
        if ($setting === null || ! $setting->email_enabled) {
            $errors[] = 'Email sending is not enabled for this tenant.';
        }

        if ($setting === null) {
            return;
        }

        if (! filled($setting->from_name)) {
            $errors[] = 'A from name is required before sending email review requests.';
        }

        if ($setting !== null && ! filled($setting->from_email)) {
            $errors[] = 'A from email is required before sending email review requests.';
        }

        if (filled($setting->from_email) && filter_var($setting->from_email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'A valid from email is required before sending email review requests.';
        }

        if (! filled($setting->smtp_host)) {
            $errors[] = 'SMTP host is required before sending email review requests.';
        }

        if (! filled($setting->smtp_port)) {
            $errors[] = 'SMTP port is required before sending email review requests.';
        }

        if (! in_array($setting->smtp_encryption, ['none', 'tls', 'ssl'], true)) {
            $errors[] = 'SMTP encryption must be none, TLS, or SSL.';
        }

        if (! filled($setting->smtp_password_encrypted)) {
            $errors[] = 'SMTP password is required before sending email review requests.';
        }
    }

    /**
     * @param  array<int, string>  $errors
     * @param  array<int, string>  $warnings
     */
    private function checkSmsSettings(?ReviewRequestSendingSetting $setting, array &$errors, array &$warnings): void
    {
        if ($setting === null || ! $setting->sms_enabled) {
            $errors[] = 'SMS sending is not enabled for this tenant.';
        }

        if ($setting === null) {
            return;
        }

        $hasTenantCredentials = $setting !== null
            && filled($setting->twilio_account_sid_encrypted)
            && filled($setting->twilio_auth_token_encrypted);

        if (! $hasTenantCredentials) {
            $errors[] = 'Twilio credentials are not configured.';
        }

        if (! filled($setting->twilio_messaging_service_sid_encrypted) && ! filled($setting->twilio_from_number) && ! filled($setting->sms_from_number)) {
            $errors[] = 'A Twilio from number or messaging service SID is required before sending SMS review requests.';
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
                        ->where('email_consent', true)
                        ->whereNull('email_opted_out_at');
                }

                if ($campaign->channel === ReviewRequestChannel::SMS) {
                    $query->whereNotNull('phone_normalized')
                        ->where('sms_consent', true)
                        ->whereNull('sms_opted_out_at');
                }
            })
            ->count();
    }

    /**
     * @param  array<int, string>  $errors
     * @param  array<int, string>  $warnings
     * @param  array<int, string>  $info
     * @return array{is_ready: bool, errors: array<int, string>, warnings: array<int, string>, info: array<int, string>}
     */
    private function result(array $errors, array $warnings, array $info = []): array
    {
        if ($errors === [] && $info === []) {
            $info[] = 'Review request sending is ready.';
        }

        return [
            'is_ready' => $errors === [],
            'errors' => array_values(array_unique($errors)),
            'warnings' => array_values(array_unique($warnings)),
            'info' => $info,
        ];
    }
}
