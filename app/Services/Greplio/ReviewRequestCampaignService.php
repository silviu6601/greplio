<?php

namespace App\Services\Greplio;

use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Constants\ReviewRequestChannelPreference;
use App\Constants\ReviewRequestRecipientSource;
use App\Constants\ReviewRequestRecipientStatus;
use App\Models\Location;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class ReviewRequestCampaignService
{
    public function __construct(
        private ReviewRequestReviewLinkResolver $linkResolver,
        private ReviewRequestComplianceValidator $complianceValidator,
        private ReviewRequestTemplateRenderer $renderer,
        private ReviewRequestSendingReadinessService $readinessService,
        private ReviewRequestEmailSender $emailSender,
        private ReviewRequestSmsSender $smsSender,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function createCampaign(Tenant $tenant, User $user, array $data): ReviewRequestCampaign
    {
        $location = Location::query()->where('tenant_id', $tenant->id)->findOrFail($data['location_id']);
        $asset = $this->asset($tenant, $location, $data['review_request_asset_id'] ?? null);
        $resolved = $this->linkResolver->resolveForLocation($location, $asset, $data['manual_review_url_override'] ?? null);

        if ($resolved['error'] !== null) {
            throw new \InvalidArgumentException($resolved['error']);
        }

        $channel = (string) ($data['channel'] ?? ReviewRequestChannel::EMAIL);
        $body = (string) ($data['message_body'] ?? $data['body'] ?? '');
        $subject = $channel === ReviewRequestChannel::EMAIL ? (string) ($data['subject'] ?? 'How was your visit?') : null;
        $this->validateMessage($body, $subject, $channel);

        return ReviewRequestCampaign::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_request_template_id' => $data['review_request_template_id'] ?? null,
            'review_request_asset_id' => $asset?->id,
            'name' => (string) $data['name'],
            'channel' => $channel,
            'status' => $data['status'] ?? ReviewRequestCampaignStatus::DRAFT,
            'subject' => $subject,
            'message_body' => $body,
            'review_url' => $resolved['url'],
            'review_url_source' => $resolved['source'],
            'created_by_user_id' => $user->id,
            'metadata' => [
                'created_from' => 'review_request_campaign_service',
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function addRecipient(ReviewRequestCampaign $campaign, array $data, string $source = ReviewRequestRecipientSource::MANUAL): ReviewRequestRecipient
    {
        $campaign->loadMissing('tenant', 'location');
        $normalized = $this->validateRecipient($campaign, $data, $source);

        return DB::transaction(function () use ($campaign, $normalized, $source): ReviewRequestRecipient {
            $recipient = $this->findExistingRecipient($campaign, $normalized);

            if ($recipient === null) {
                $recipient = ReviewRequestRecipient::query()->create([
                    ...$normalized,
                    'tenant_id' => $campaign->tenant_id,
                    'location_id' => $campaign->location_id,
                    'source' => $source,
                ]);
            }

            if ($recipient->wasRecentlyCreated === false) {
                $recipient->fill($this->mergeableRecipientData($recipient, $normalized));
                $recipient->save();
            }

            $this->attachRecipient($campaign, $recipient);

            return $recipient;
        });
    }

    public function attachRecipient(ReviewRequestCampaign $campaign, ReviewRequestRecipient $recipient): ReviewRequestCampaignRecipient
    {
        if ($campaign->tenant_id !== $recipient->tenant_id || $campaign->location_id !== $recipient->location_id) {
            throw new AuthorizationException('Recipient is not available for this campaign.');
        }

        $campaignRecipient = ReviewRequestCampaignRecipient::query()->firstOrNew([
            'campaign_id' => $campaign->id,
            'recipient_id' => $recipient->id,
        ]);

        $campaignRecipient->fill([
            'tenant_id' => $campaign->tenant_id,
            'location_id' => $campaign->location_id,
            'channel' => $campaign->channel,
            'is_selected' => true,
            'excluded_at' => null,
            'excluded_reason' => null,
            'consent_snapshot' => $this->consentSnapshot($recipient),
        ]);

        if (! $campaignRecipient->exists || in_array($campaignRecipient->status, [ReviewRequestRecipientStatus::PENDING, ReviewRequestRecipientStatus::SKIPPED], true)) {
            $campaignRecipient->status = ReviewRequestRecipientStatus::PENDING;
            $campaignRecipient->skip_reason = null;
            $campaignRecipient->failure_reason = null;
        }

        $campaignRecipient->save();

        $this->refreshCounts($campaign);

        return $campaignRecipient;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateRecipientForCampaign(ReviewRequestCampaign $campaign, ReviewRequestCampaignRecipient $campaignRecipient, array $data): ReviewRequestRecipient
    {
        $campaign->loadMissing('tenant', 'location');
        $campaignRecipient->loadMissing('recipient');

        if ($campaignRecipient->campaign_id !== $campaign->id || $campaignRecipient->tenant_id !== $campaign->tenant_id || $campaignRecipient->location_id !== $campaign->location_id) {
            throw new AuthorizationException('Lead is not available for this campaign.');
        }

        $recipient = $campaignRecipient->recipient;
        $normalized = $this->normalizeEditableRecipientData($data);

        if ($campaign->channel === ReviewRequestChannel::SMS && ! ReviewRequestRecipient::isE164Phone($normalized['phone_normalized'] ?? null)) {
            throw ValidationException::withMessages([
                'phone' => __('Phone must be in E.164 format, for example +40712345678'),
            ]);
        }

        $this->validateEditableRecipientIdentity($recipient, $normalized);

        $recipient->fill($this->editableRecipientData($recipient, $normalized));
        $recipient->save();

        $campaignRecipient->update([
            'consent_snapshot' => $this->consentSnapshot($recipient->refresh()),
        ]);

        $this->refreshCounts($campaign->refresh());

        return $recipient;
    }

    /**
     * @return array{total_rows: int, imported_rows: int, skipped_rows: int, invalid_rows: int, duplicate_rows: int, recipient_ids: array<int, int>, row_errors: array<int, array<string, mixed>>}
     */
    public function importRecipients(ReviewRequestCampaign $campaign, string $csvContent): array
    {
        $campaign->loadMissing('tenant', 'location');

        $summary = app(ReviewRequestRecipientImportService::class)->import($campaign->tenant, $campaign->location, $csvContent);

        ReviewRequestRecipient::query()
            ->where('tenant_id', $campaign->tenant_id)
            ->where('location_id', $campaign->location_id)
            ->whereIn('id', $summary['recipient_ids'])
            ->get()
            ->each(fn (ReviewRequestRecipient $recipient) => $this->attachRecipient($campaign, $recipient));

        $this->refreshCounts($campaign->refresh());

        return $summary;
    }

    /**
     * @return array<int, array{recipient_id: int, destination: ?string, subject: ?string, body: string}>
     */
    public function preview(ReviewRequestCampaign $campaign, int $limit = 5): array
    {
        $setting = $campaign->tenant->reviewRequestSendingSetting;

        return $campaign->campaignRecipients()
            ->with('recipient')
            ->where('is_selected', true)
            ->limit($limit)
            ->get()
            ->map(function (ReviewRequestCampaignRecipient $campaignRecipient) use ($setting): array {
                $snapshot = $this->renderer->snapshotCampaignRecipient($campaignRecipient, $setting);

                return [
                    'recipient_id' => $campaignRecipient->recipient_id,
                    'destination' => $campaignRecipient->campaign->channel === ReviewRequestChannel::EMAIL
                        ? $snapshot->destination_email
                        : $snapshot->destination_phone,
                    'subject' => $snapshot->personalized_subject,
                    'body' => (string) $snapshot->personalized_body,
                ];
            })
            ->all();
    }

    public function validateReadiness(ReviewRequestCampaign $campaign): array
    {
        $campaign->loadMissing('tenant');

        return $this->readinessService->check($campaign->tenant, $campaign);
    }

    public function sendCampaign(ReviewRequestCampaign $campaign, ?User $sentBy = null): ReviewRequestCampaign
    {
        $campaign->loadMissing('tenant.reviewRequestSendingSetting');
        $setting = $campaign->tenant->reviewRequestSendingSetting;

        if (! $setting instanceof ReviewRequestSendingSetting) {
            throw new \RuntimeException('Review request sending settings have not been configured.');
        }

        if (! in_array($campaign->status, [ReviewRequestCampaignStatus::READY, ReviewRequestCampaignStatus::SCHEDULED, ReviewRequestCampaignStatus::FAILED], true)) {
            throw new \RuntimeException('Only ready campaigns can be sent.');
        }

        $this->validateMessage($campaign->message_body, $campaign->subject, $campaign->channel);
        $readiness = $this->validateReadiness($campaign);

        if (! $readiness['is_ready']) {
            throw new \RuntimeException(implode(' ', $readiness['errors']));
        }

        $campaign->update([
            'status' => ReviewRequestCampaignStatus::SENDING,
            'sent_by_user_id' => $sentBy?->id,
        ]);

        $campaign->campaignRecipients()
            ->with('recipient')
            ->where('status', ReviewRequestRecipientStatus::PENDING)
            ->where('is_selected', true)
            ->get()
            ->each(function (ReviewRequestCampaignRecipient $campaignRecipient) use ($setting): void {
                $this->sendCampaignRecipient($campaignRecipient, $setting);
            });

        $campaign->campaignRecipients()
            ->with('recipient')
            ->where('status', ReviewRequestRecipientStatus::PENDING)
            ->where('is_selected', true)
            ->get()
            ->each(function (ReviewRequestCampaignRecipient $campaignRecipient): void {
                $skipReason = $this->skipReason($campaignRecipient);

                if ($skipReason !== null) {
                    $campaignRecipient->update([
                        'status' => $skipReason === 'Recipient has opted out.' ? ReviewRequestRecipientStatus::OPTED_OUT : ReviewRequestRecipientStatus::SKIPPED,
                        'skip_reason' => $skipReason,
                    ]);
                }
            });

        $this->refreshCounts($campaign);

        $campaign->update([
            'status' => $campaign->failed_count > 0 && $campaign->sent_count === 0
                ? ReviewRequestCampaignStatus::FAILED
                : ReviewRequestCampaignStatus::COMPLETED,
            'last_sent_at' => now(),
        ]);

        return $campaign->refresh();
    }

    private function sendCampaignRecipient(ReviewRequestCampaignRecipient $campaignRecipient, ReviewRequestSendingSetting $setting): void
    {
        $campaignRecipient->loadMissing('campaign', 'recipient');
        $skipReason = $this->skipReason($campaignRecipient);

        if ($skipReason !== null) {
            $campaignRecipient->update([
                'status' => $skipReason === 'Recipient has opted out.' ? ReviewRequestRecipientStatus::OPTED_OUT : ReviewRequestRecipientStatus::SKIPPED,
                'skip_reason' => $skipReason,
            ]);

            return;
        }

        $this->renderer->snapshotCampaignRecipient($campaignRecipient, $setting);

        if ($this->renderer->hasUnresolvedRequiredTokens((string) $campaignRecipient->personalized_body)) {
            $campaignRecipient->update([
                'status' => ReviewRequestRecipientStatus::FAILED,
                'failure_reason' => 'Rendered message contains unresolved required tokens.',
            ]);

            return;
        }

        try {
            if ($campaignRecipient->campaign->channel === ReviewRequestChannel::EMAIL) {
                $this->emailSender->send($campaignRecipient, $setting);
                $metadata = $campaignRecipient->metadata ?? [];
            } else {
                $providerMessageId = $this->smsSender->send($campaignRecipient, $setting);
                $metadata = [
                    ...($campaignRecipient->metadata ?? []),
                    'provider_message_id' => $providerMessageId,
                ];
            }

            $campaignRecipient->update([
                'status' => ReviewRequestRecipientStatus::SENT,
                'sent_at' => now(),
                'metadata' => $metadata,
            ]);
            $campaignRecipient->recipient->update([
                'last_sent_at' => now(),
            ]);
        } catch (Throwable $throwable) {
            $campaignRecipient->update([
                'status' => ReviewRequestRecipientStatus::FAILED,
                'failure_reason' => str($throwable->getMessage())->limit(240)->toString(),
            ]);
        }
    }

    private function skipReason(ReviewRequestCampaignRecipient $campaignRecipient): ?string
    {
        $recipient = $campaignRecipient->recipient;
        $channel = $campaignRecipient->campaign->channel;

        if (! $campaignRecipient->is_selected) {
            return 'Lead is not selected for this campaign.';
        }

        if ($recipient->opted_out_at !== null) {
            return 'Recipient has opted out.';
        }

        if ($channel === ReviewRequestChannel::EMAIL) {
            if ($recipient->email_opted_out_at !== null) {
                return 'Recipient has opted out of email review requests.';
            }

            if (! filled($recipient->email)) {
                return 'Recipient does not have an email address.';
            }

            if (! $recipient->email_consent) {
                return 'Recipient does not have email consent.';
            }
        }

        if ($channel === ReviewRequestChannel::SMS) {
            if ($recipient->sms_opted_out_at !== null) {
                return 'Recipient has opted out of SMS review requests.';
            }

            if (! filled($recipient->phone_normalized)) {
                return 'Recipient does not have a valid SMS phone number.';
            }

            if (! ReviewRequestRecipient::isE164Phone($recipient->phone_normalized)) {
                return 'Phone must be in E.164 format, for example +40712345678';
            }

            if (! $recipient->sms_consent) {
                return 'Recipient does not have SMS consent.';
            }
        }

        return null;
    }

    public function refreshCounts(ReviewRequestCampaign $campaign): void
    {
        $counts = $campaign->campaignRecipients()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $campaign->updateQuietly([
            'total_recipients' => (int) $counts->sum(),
            'eligible_recipients_count' => $this->validateReadiness($campaign)['selected_eligible_leads_count'],
            'sent_count' => (int) ($counts[ReviewRequestRecipientStatus::SENT] ?? 0),
            'skipped_count' => (int) ($counts[ReviewRequestRecipientStatus::SKIPPED] ?? 0) + (int) ($counts[ReviewRequestRecipientStatus::OPTED_OUT] ?? 0),
            'failed_count' => (int) ($counts[ReviewRequestRecipientStatus::FAILED] ?? 0),
        ]);
    }

    private function asset(Tenant $tenant, Location $location, mixed $assetId): ?ReviewRequestAsset
    {
        if (! filled($assetId)) {
            return null;
        }

        $asset = ReviewRequestAsset::query()->findOrFail($assetId);

        if ($asset->tenant_id !== $tenant->id || $asset->location_id !== $location->id) {
            throw new AuthorizationException('The selected review request asset is not available for this location.');
        }

        return $asset;
    }

    private function validateMessage(string $body, ?string $subject, string $channel): void
    {
        $result = $this->complianceValidator->validateTemplate($body, $subject, null, $channel);

        if (! $result['valid']) {
            throw new \InvalidArgumentException(implode(' ', $result['errors']));
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function validateRecipient(ReviewRequestCampaign $campaign, array $data, string $source): array
    {
        $normalized = [
            'first_name' => filled($data['first_name'] ?? null) ? trim((string) $data['first_name']) : null,
            'last_name' => filled($data['last_name'] ?? null) ? trim((string) $data['last_name']) : null,
            'email' => filled($data['email'] ?? null) ? mb_strtolower(trim((string) $data['email'])) : null,
            'phone' => filled($data['phone'] ?? null) ? trim((string) $data['phone']) : null,
            'phone_normalized' => filled($data['phone'] ?? null) ? ReviewRequestRecipient::normalizePhone((string) $data['phone']) : null,
            'channel_preference' => $data['channel_preference'] ?? ReviewRequestChannelPreference::BOTH,
            'email_consent' => (bool) ($data['email_consent'] ?? false),
            'sms_consent' => (bool) ($data['sms_consent'] ?? false),
            'consent_source' => filled($data['consent_source'] ?? null) ? trim((string) $data['consent_source']) : $source ?? ReviewRequestRecipientSource::MANUAL,
            'consented_at' => filled($data['consented_at'] ?? null) ? $data['consented_at'] : null,
            'consent_note' => filled($data['consent_note'] ?? null) ? trim((string) $data['consent_note']) : null,
        ];

        $validator = Validator::make($normalized, [
            'email' => ['nullable', 'email'],
            'phone' => ['nullable', 'string', 'max:40'],
            'channel_preference' => ['nullable', Rule::in(array_keys(ReviewRequestChannelPreference::options()))],
            'consent_source' => ['nullable', 'string', 'max:255'],
            'consented_at' => ['nullable', 'date'],
            'consent_note' => ['nullable', 'string'],
        ]);
        $validator->after(function ($validator) use ($normalized, $campaign): void {
            if (! filled($normalized['email']) && ! filled($normalized['phone'])) {
                $validator->errors()->add('contact', 'At least one contact method is required.');
            }

            if ($campaign->channel === ReviewRequestChannel::EMAIL && ! $normalized['email_consent']) {
                $validator->errors()->add('email_consent', 'Email consent is required for email campaigns.');
            }

            if ($campaign->channel === ReviewRequestChannel::SMS && ! $normalized['sms_consent']) {
                $validator->errors()->add('sms_consent', 'SMS consent is required for SMS campaigns.');
            }

            if ($this->requiresE164Phone($campaign, $normalized) && ! ReviewRequestRecipient::isE164Phone($normalized['phone_normalized'] ?? null)) {
                $validator->errors()->add('phone', 'Phone must be in E.164 format, for example +40712345678');
            }
        });
        $validator->validate();

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $normalized
     */
    private function findExistingRecipient(ReviewRequestCampaign $campaign, array $normalized): ?ReviewRequestRecipient
    {
        $existingByEmail = null;
        $existingByPhone = null;

        if (filled($normalized['email'])) {
            $existingByEmail = ReviewRequestRecipient::query()
                ->where('tenant_id', $campaign->tenant_id)
                ->where('location_id', $campaign->location_id)
                ->where('email', $normalized['email'])
                ->first();
        }

        if (filled($normalized['phone_normalized'])) {
            $existingByPhone = ReviewRequestRecipient::query()
                ->where('tenant_id', $campaign->tenant_id)
                ->where('location_id', $campaign->location_id)
                ->where('phone_normalized', $normalized['phone_normalized'])
                ->first();
        }

        if ($existingByEmail !== null && $existingByPhone !== null && $existingByEmail->isNot($existingByPhone)) {
            throw ValidationException::withMessages([
                'contact' => __('This email and phone number belong to different existing leads. Please choose one existing lead or use a different email/phone.'),
            ]);
        }

        return $existingByEmail ?? $existingByPhone;
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @return array<string, mixed>
     */
    private function mergeableRecipientData(ReviewRequestRecipient $recipient, array $normalized): array
    {
        $data = [];

        if (! filled($recipient->email) && filled($normalized['email'] ?? null) && ! $this->emailBelongsToAnotherRecipient($recipient, (string) $normalized['email'])) {
            $data['email'] = $normalized['email'];
        }

        if (
            ! filled($recipient->phone_normalized)
            && filled($normalized['phone_normalized'] ?? null)
            && ! $this->phoneBelongsToAnotherRecipient($recipient, (string) $normalized['phone_normalized'])
        ) {
            $data['phone'] = $normalized['phone'];
            $data['phone_normalized'] = $normalized['phone_normalized'];
        }

        foreach (['first_name', 'last_name', 'channel_preference', 'consent_source', 'consented_at', 'consent_note'] as $field) {
            if (! filled($recipient->{$field}) && filled($normalized[$field] ?? null)) {
                $data[$field] = $normalized[$field];
            }
        }

        if (! $recipient->email_consent && ($normalized['email_consent'] ?? false)) {
            $data['email_consent'] = true;
        }

        if (! $recipient->sms_consent && ($normalized['sms_consent'] ?? false)) {
            $data['sms_consent'] = true;
        }

        return $data;
    }

    private function emailBelongsToAnotherRecipient(ReviewRequestRecipient $recipient, string $email): bool
    {
        return ReviewRequestRecipient::query()
            ->where('tenant_id', $recipient->tenant_id)
            ->where('location_id', $recipient->location_id)
            ->whereKeyNot($recipient->id)
            ->where('email', $email)
            ->exists();
    }

    private function phoneBelongsToAnotherRecipient(ReviewRequestRecipient $recipient, string $phoneNormalized): bool
    {
        return ReviewRequestRecipient::query()
            ->where('tenant_id', $recipient->tenant_id)
            ->where('location_id', $recipient->location_id)
            ->whereKeyNot($recipient->id)
            ->where('phone_normalized', $phoneNormalized)
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeEditableRecipientData(array $data): array
    {
        $normalized = [
            'first_name' => filled($data['first_name'] ?? null) ? trim((string) $data['first_name']) : null,
            'last_name' => filled($data['last_name'] ?? null) ? trim((string) $data['last_name']) : null,
            'email' => filled($data['email'] ?? null) ? mb_strtolower(trim((string) $data['email'])) : null,
            'phone' => filled($data['phone'] ?? null) ? trim((string) $data['phone']) : null,
            'phone_normalized' => filled($data['phone'] ?? null) ? ReviewRequestRecipient::normalizePhone((string) $data['phone']) : null,
            'channel_preference' => $data['channel_preference'] ?? ReviewRequestChannelPreference::BOTH,
            'email_consent' => (bool) ($data['email_consent'] ?? false),
            'sms_consent' => (bool) ($data['sms_consent'] ?? false),
            'consent_source' => filled($data['consent_source'] ?? null) ? trim((string) $data['consent_source']) : null,
            'consented_at' => filled($data['consented_at'] ?? null) ? $data['consented_at'] : null,
            'consent_note' => filled($data['consent_note'] ?? null) ? trim((string) $data['consent_note']) : null,
        ];

        Validator::make($normalized, [
            'email' => ['nullable', 'email'],
            'phone' => ['nullable', 'string', 'max:40'],
            'channel_preference' => ['nullable', Rule::in(array_keys(ReviewRequestChannelPreference::options()))],
            'consent_source' => ['nullable', 'string', 'max:255'],
            'consented_at' => ['nullable', 'date'],
            'consent_note' => ['nullable', 'string'],
        ])->after(function ($validator) use ($normalized): void {
            if ($this->editableDataRequiresE164Phone($normalized) && ! ReviewRequestRecipient::isE164Phone($normalized['phone_normalized'] ?? null)) {
                $validator->errors()->add('phone', 'Phone must be in E.164 format, for example +40712345678');
            }
        })->validate();

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $normalized
     */
    private function requiresE164Phone(ReviewRequestCampaign $campaign, array $normalized): bool
    {
        return $campaign->channel === ReviewRequestChannel::SMS
            || ($normalized['sms_consent'] ?? false)
            || in_array($normalized['channel_preference'] ?? null, [ReviewRequestChannelPreference::SMS, ReviewRequestChannelPreference::BOTH], true);
    }

    /**
     * @param  array<string, mixed>  $normalized
     */
    private function editableDataRequiresE164Phone(array $normalized): bool
    {
        return ($normalized['sms_consent'] ?? false)
            || in_array($normalized['channel_preference'] ?? null, [ReviewRequestChannelPreference::SMS, ReviewRequestChannelPreference::BOTH], true);
    }

    /**
     * @param  array<string, mixed>  $normalized
     */
    private function validateEditableRecipientIdentity(ReviewRequestRecipient $recipient, array $normalized): void
    {
        $emailOwner = null;
        $phoneOwner = null;

        if (filled($normalized['email'] ?? null)) {
            $emailOwner = ReviewRequestRecipient::query()
                ->where('tenant_id', $recipient->tenant_id)
                ->where('location_id', $recipient->location_id)
                ->where('email', $normalized['email'])
                ->first();
        }

        if (filled($normalized['phone_normalized'] ?? null)) {
            $phoneOwner = ReviewRequestRecipient::query()
                ->where('tenant_id', $recipient->tenant_id)
                ->where('location_id', $recipient->location_id)
                ->where('phone_normalized', $normalized['phone_normalized'])
                ->first();
        }

        if ($emailOwner !== null && $emailOwner->isNot($recipient) && $phoneOwner !== null && $phoneOwner->isNot($recipient) && $emailOwner->is($phoneOwner)) {
            throw ValidationException::withMessages([
                'contact' => __('This email and phone number belong to another existing lead. Edit that lead instead or use different contact details.'),
            ]);
        }

        if ($emailOwner !== null && $emailOwner->isNot($recipient)) {
            throw ValidationException::withMessages([
                'email' => __('This email belongs to another existing lead. Use a different email or edit that lead instead.'),
            ]);
        }

        if ($phoneOwner !== null && $phoneOwner->isNot($recipient)) {
            throw ValidationException::withMessages([
                'phone' => __('This phone number belongs to another existing lead. Use a different phone number or edit that lead instead.'),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @return array<string, mixed>
     */
    private function editableRecipientData(ReviewRequestRecipient $recipient, array $normalized): array
    {
        $data = [
            'first_name' => $normalized['first_name'],
            'last_name' => $normalized['last_name'],
            'email' => $normalized['email'],
            'phone' => $normalized['phone'],
            'phone_normalized' => $normalized['phone_normalized'],
            'channel_preference' => $normalized['channel_preference'],
        ];

        foreach (['consent_source', 'consented_at', 'consent_note'] as $field) {
            if (filled($normalized[$field] ?? null)) {
                $data[$field] = $normalized[$field];
            }
        }

        if (! $recipient->email_consent && ($normalized['email_consent'] ?? false)) {
            $data['email_consent'] = true;
        }

        if (! $recipient->sms_consent && ($normalized['sms_consent'] ?? false)) {
            $data['sms_consent'] = true;
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function consentSnapshot(ReviewRequestRecipient $recipient): array
    {
        return [
            'email_consent' => $recipient->email_consent,
            'sms_consent' => $recipient->sms_consent,
            'consent_source' => $recipient->consent_source,
            'consented_at' => $recipient->consented_at?->toISOString(),
            'consent_note' => $recipient->consent_note,
        ];
    }
}
