<?php

namespace App\Services\Greplio;

use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Constants\ReviewRequestRecipientStatus;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;

class ReviewRequestSendingReadinessService
{
    /**
     * @return array{is_ready: bool, selected_eligible_leads_count: int, errors: array<int, string>, warnings: array<int, string>, info: array<int, string>, checklist: array<string, array{label: string, status: string, message: string}>}
     */
    public function checkEmail(Tenant $tenant): array
    {
        return $this->checkEmailSetting($tenant->reviewRequestSendingSetting);
    }

    /**
     * @return array{is_ready: bool, selected_eligible_leads_count: int, errors: array<int, string>, warnings: array<int, string>, info: array<int, string>, checklist: array<string, array{label: string, status: string, message: string}>}
     */
    public function checkSms(Tenant $tenant): array
    {
        return $this->checkSmsSetting($tenant->reviewRequestSendingSetting);
    }

    /**
     * @return array{is_ready: bool, selected_eligible_leads_count: int, errors: array<int, string>, warnings: array<int, string>, info: array<int, string>, checklist: array<string, array{label: string, status: string, message: string}>}
     */
    public function checkEmailSetting(?ReviewRequestSendingSetting $setting): array
    {
        $errors = [];
        $warnings = [];

        $this->checkEmailSettings($setting, $errors, $warnings);

        return $this->result($errors, $warnings);
    }

    /**
     * @return array{is_ready: bool, selected_eligible_leads_count: int, errors: array<int, string>, warnings: array<int, string>, info: array<int, string>, checklist: array<string, array{label: string, status: string, message: string}>}
     */
    public function checkSmsSetting(?ReviewRequestSendingSetting $setting): array
    {
        $errors = [];
        $warnings = [];

        $this->checkSmsSettings($setting, $errors, $warnings);

        return $this->result($errors, $warnings);
    }

    /**
     * @return array{is_ready: bool, selected_eligible_leads_count: int, errors: array<int, string>, warnings: array<int, string>, info: array<int, string>, checklist: array<string, array{label: string, status: string, message: string}>}
     */
    public function checkComplianceOnly(Tenant $tenant): array
    {
        $errors = [];

        $this->checkCompliance($tenant->reviewRequestSendingSetting, $errors);

        return $this->result($errors, []);
    }

    /**
     * @return array{is_ready: bool, selected_eligible_leads_count: int, errors: array<int, string>, warnings: array<int, string>, info: array<int, string>, checklist: array<string, array{label: string, status: string, message: string}>}
     */
    public function check(Tenant $tenant, ?ReviewRequestCampaign $campaign = null): array
    {
        $errors = [];
        $warnings = [];
        $info = [];
        $checklist = [];
        $selectedEligibleLeadsCount = 0;
        $setting = $tenant->reviewRequestSendingSetting;

        if (! (bool) config('services.greplio.review_request_sending.enabled', false)) {
            $errors[] = 'Review request sending is currently disabled for this workspace.';
        }

        if ($setting === null) {
            $errors[] = 'Review request sending settings have not been configured.';
        }

        $this->checkCompliance($setting, $errors);

        if ($campaign !== null) {
            $campaign = $campaign->fresh(['tenant.reviewRequestSendingSetting']) ?? $campaign;
            $setting = $campaign->tenant->reviewRequestSendingSetting;

            $senderErrors = [];
            $senderWarnings = [];
            if ($campaign->channel === ReviewRequestChannel::EMAIL) {
                $this->checkEmailSettings($setting, $senderErrors, $senderWarnings);
            }

            if ($campaign->channel === ReviewRequestChannel::SMS) {
                $this->checkSmsSettings($setting, $senderErrors, $senderWarnings);
            }

            $errors = [...$errors, ...$senderErrors];
            $warnings = [...$warnings, ...$senderWarnings];
            $checklist['sender_configured'] = $this->checklistItem(
                'Sender configured',
                $senderErrors === [],
                $senderErrors[0] ?? 'Ready',
            );

            $reviewLinkReady = filled($campaign->review_url);
            if (! $reviewLinkReady) {
                $errors[] = 'This location does not have a review link yet. Add a Google review link or create a QR review asset before sending requests.';
            }
            $checklist['review_link_available'] = $this->checklistItem(
                'Review link available',
                $reviewLinkReady,
                $reviewLinkReady ? 'Ready' : 'Missing review link',
            );

            $messageResult = app(ReviewRequestComplianceValidator::class)
                ->validateTemplate((string) $campaign->message_body, $campaign->subject, null, $campaign->channel);
            if (! $messageResult['valid']) {
                $errors[] = $messageResult['errors'][0] ?? 'Unsafe wording found.';
            }
            $checklist['message_compliant'] = $this->checklistItem(
                'Message compliant',
                $messageResult['valid'],
                $messageResult['valid'] ? 'Ready' : ($messageResult['errors'][0] ?? 'Unsafe wording found'),
            );

            $complianceReady = $setting !== null && $setting->compliance_acknowledged_at !== null;
            $checklist['compliance_acknowledged'] = $this->checklistItem(
                'Compliance acknowledged',
                $complianceReady,
                $complianceReady ? 'Ready' : 'Needs acknowledgement',
            );

            $selectedEligibleLeadsCount = $this->eligibleSelectedLeadCount($campaign);
            if ($selectedEligibleLeadsCount === 0) {
                $errors[] = $this->selectedLeadError($campaign);
            }
            $checklist['selected_eligible_leads'] = $this->checklistItem(
                'Selected eligible leads',
                $selectedEligibleLeadsCount > 0,
                $selectedEligibleLeadsCount > 0 ? (string) $selectedEligibleLeadsCount : $this->selectedLeadError($campaign),
            );

            if (! in_array($campaign->status, [ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaignStatus::READY, ReviewRequestCampaignStatus::SCHEDULED, ReviewRequestCampaignStatus::FAILED], true)) {
                $errors[] = 'Campaign status does not allow sending.';
            }

            $checklist['scheduled_time'] = $this->checklistItem(
                'Scheduled time',
                true,
                $campaign->scheduledAtInTimezone()?->toDayDateTimeString() ?? 'Not scheduled',
            );
        }

        return $this->result($errors, $warnings, $info, $selectedEligibleLeadsCount, $checklist);
    }

    /**
     * Approval readiness: message, review link, compliance, and an eligible
     * audience. Intentionally excludes the send gate and sender credentials,
     * because approving a campaign must remain possible while the rollout
     * gate is still off.
     *
     * @return array{is_ready: bool, selected_eligible_leads_count: int, errors: array<int, string>, warnings: array<int, string>, info: array<int, string>, checklist: array<string, array{label: string, status: string, message: string}>}
     */
    public function checkForApproval(Tenant $tenant, ReviewRequestCampaign $campaign): array
    {
        $errors = [];
        $warnings = [];
        $info = [];
        $checklist = [];
        $selectedEligibleLeadsCount = 0;

        $campaign = $campaign->fresh(['tenant.reviewRequestSendingSetting']) ?? $campaign;

        $reviewLinkReady = filled($campaign->review_url);
        if (! $reviewLinkReady) {
            $errors[] = 'This location does not have a review link yet.';
        }

        $messageResult = app(ReviewRequestComplianceValidator::class)
            ->validateTemplate((string) $campaign->message_body, $campaign->subject, null, $campaign->channel);
        if (! $messageResult['valid']) {
            $errors[] = $messageResult['errors'][0] ?? 'Unsafe wording found.';
        }

        $selectedEligibleLeadsCount = $this->eligibleSelectedLeadCount($campaign);
        if ($selectedEligibleLeadsCount === 0) {
            $errors[] = 'No selected eligible leads';
        }

        return $this->result($errors, $warnings, $info, $selectedEligibleLeadsCount, $checklist);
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

        $missing = [];

        foreach ([
            'SMTP host' => $setting->smtp_host,
            'SMTP port' => $setting->smtp_port,
            'SMTP encryption' => $setting->smtp_encryption,
            'SMTP username' => $setting->smtp_username,
            'SMTP password' => $setting->smtp_password_encrypted,
            'From name' => $setting->from_name,
            'From email' => $setting->from_email,
        ] as $label => $value) {
            if (! filled($value)) {
                $missing[] = $label;
            }
        }

        if ($missing !== []) {
            $errors[] = 'Missing required email fields: '.implode(', ', $missing).'.';
        }

        if (! in_array($setting->smtp_encryption, ['none', 'tls', 'ssl'], true)) {
            $errors[] = 'SMTP encryption must be none, TLS, or SSL.';
        }

        if (filled($setting->from_email) && filter_var($setting->from_email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'A valid from email is required before sending email review requests.';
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

        $missing = [];

        if (! filled($setting->twilio_account_sid_encrypted)) {
            $missing[] = 'Twilio Account SID';
        }

        if (! filled($setting->twilio_auth_token_encrypted)) {
            $missing[] = 'Twilio Auth Token';
        }

        if (! filled($setting->twilio_messaging_service_sid_encrypted) && ! filled($setting->twilio_from_number) && ! filled($setting->sms_from_number)) {
            $missing[] = 'Twilio From Number or Messaging Service SID';
        }

        if ($missing !== []) {
            $errors[] = 'Missing required SMS fields: '.implode(', ', $missing).'.';
        }

        if (filled($setting->twilio_from_number) && ! ReviewRequestRecipient::isE164Phone($setting->twilio_from_number)) {
            $errors[] = 'Twilio phone numbers must be in E.164 format, for example +40712345678.';
        }
    }

    private function eligibleSelectedLeadCount(ReviewRequestCampaign $campaign): int
    {
        return $campaign->campaignRecipients()
            ->where('status', ReviewRequestRecipientStatus::PENDING)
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
                        ->where('phone_normalized', 'like', '+%')
                        ->where('phone_normalized', 'not like', '+0%')
                        ->whereRaw('length(phone_normalized) between 9 and 16')
                        ->where('sms_consent', true)
                        ->whereNull('sms_opted_out_at');
                }
            })
            ->count();
    }

    private function selectedLeadError(ReviewRequestCampaign $campaign): string
    {
        $selectedCount = $campaign->campaignRecipients()
            ->where('is_selected', true)
            ->count();

        if ($selectedCount === 0) {
            return 'No selected eligible leads';
        }

        $selectedPendingCount = $campaign->campaignRecipients()
            ->where('is_selected', true)
            ->where('status', ReviewRequestRecipientStatus::PENDING)
            ->count();

        if ($selectedPendingCount === 0) {
            return 'All selected leads were already sent.';
        }

        return 'No selected eligible leads';
    }

    /**
     * @param  array<int, string>  $errors
     * @param  array<int, string>  $warnings
     * @param  array<int, string>  $info
     * @param  array<string, array{label: string, status: string, message: string}>  $checklist
     * @return array{is_ready: bool, selected_eligible_leads_count: int, errors: array<int, string>, warnings: array<int, string>, info: array<int, string>, checklist: array<string, array{label: string, status: string, message: string}>}
     */
    private function result(array $errors, array $warnings, array $info = [], int $selectedEligibleLeadsCount = 0, array $checklist = []): array
    {
        if ($errors === [] && $info === []) {
            $info[] = 'Review request sending is ready.';
        }

        return [
            'is_ready' => $errors === [],
            'selected_eligible_leads_count' => $selectedEligibleLeadsCount,
            'errors' => array_values(array_unique($errors)),
            'warnings' => array_values(array_unique($warnings)),
            'info' => $info,
            'checklist' => $checklist,
        ];
    }

    /**
     * @return array{label: string, status: string, message: string}
     */
    private function checklistItem(string $label, bool $ready, string $message): array
    {
        return [
            'label' => $label,
            'status' => $ready ? 'ready' : 'blocked',
            'message' => $message,
        ];
    }
}
