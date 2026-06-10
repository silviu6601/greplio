<?php

namespace App\Services\Greplio\Notifications;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Mail\Greplio\GreplioNotificationMail;
use App\Models\AlertNotificationDelivery;
use App\Models\AlertNotificationPreference;
use App\Models\GreplioAlert;
use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\AlertNotificationPreferenceService;
use App\Services\Greplio\ReviewRequestEmailSender;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Throwable;

class GreplioNotificationDeliveryService
{
    public function __construct(
        private AlertNotificationPreferenceService $preferenceService,
        private ReviewRequestEmailSender $emailSender,
        private LocationAccessService $locationAccessService,
    ) {}

    /**
     * @param  Collection<int, User>  $users
     * @param  array<string, mixed>  $payload
     */
    public function deliverToRecipients(Tenant $tenant, Collection $users, string $eventType, array $payload): void
    {
        $alert = $payload['alert'] ?? null;

        if (! $alert instanceof GreplioAlert) {
            return;
        }

        $users
            ->unique('id')
            ->each(function (User $user) use ($tenant, $alert): void {
                $emailPreference = $this->preferenceService->effectivePreference($tenant, $user, AlertNotificationChannel::EMAIL, $alert->alert_type);
                $smsPreference = $this->preferenceService->effectivePreference($tenant, $user, AlertNotificationChannel::SMS, $alert->alert_type);
                $slackPreference = $this->preferenceService->effectivePreference($tenant, $user, AlertNotificationChannel::SLACK, $alert->alert_type);
                $teamsPreference = $this->preferenceService->effectivePreference($tenant, $user, AlertNotificationChannel::TEAMS, $alert->alert_type);

                $this->deliverEmail($tenant, $alert, $user, $emailPreference);
                $this->deliverSms($tenant, $alert, $user, $smsPreference);
                $this->deliverSlack($tenant, $alert, $user, $slackPreference);
                $this->deliverTeams($tenant, $alert, $user, $teamsPreference);
            });
    }

    public function retryFailedDelivery(Tenant $tenant, AlertNotificationDelivery $delivery): AlertNotificationDelivery
    {
        $delivery->loadMissing('alert', 'user');

        if ($delivery->tenant_id !== $tenant->id || $delivery->status !== AlertNotificationDeliveryStatus::FAILED || ! $delivery->alert instanceof GreplioAlert) {
            return $delivery;
        }

        if ($delivery->channel === AlertNotificationChannel::EMAIL) {
            return $this->deliverEmail(
                $tenant,
                $delivery->alert,
                $delivery->user,
                $this->preferenceService->effectivePreference($tenant, $delivery->user, AlertNotificationChannel::EMAIL, $delivery->alert->alert_type),
            );
        }

        if ($delivery->channel === AlertNotificationChannel::SMS) {
            return $this->deliverSms(
                $tenant,
                $delivery->alert,
                $delivery->user,
                $this->preferenceService->effectivePreference($tenant, $delivery->user, AlertNotificationChannel::SMS, $delivery->alert->alert_type),
            );
        }

        if ($delivery->channel === AlertNotificationChannel::SLACK) {
            return $this->deliverSlack(
                $tenant,
                $delivery->alert,
                $delivery->user,
                $this->preferenceService->effectivePreference($tenant, $delivery->user, AlertNotificationChannel::SLACK, $delivery->alert->alert_type),
            );
        }

        if ($delivery->channel === AlertNotificationChannel::TEAMS) {
            return $this->deliverTeams(
                $tenant,
                $delivery->alert,
                $delivery->user,
                $this->preferenceService->effectivePreference($tenant, $delivery->user, AlertNotificationChannel::TEAMS, $delivery->alert->alert_type),
            );
        }

        return $delivery;
    }

    public function deliverEmail(Tenant $tenant, GreplioAlert $alert, ?User $user, AlertNotificationPreference $preference): AlertNotificationDelivery
    {
        if ($sentDelivery = $this->sentDelivery($alert, $user, AlertNotificationChannel::EMAIL)) {
            return $sentDelivery;
        }

        if (! $preference->enabled) {
            return $this->recordDelivery($alert, $user, AlertNotificationChannel::EMAIL, AlertNotificationDeliveryStatus::SKIPPED, $preference->destination, [
                'reason' => 'preference_disabled',
            ]);
        }

        if ($user !== null && $this->blockedOrOutsideTenant($tenant, $user)) {
            return $this->recordDelivery($alert, $user, AlertNotificationChannel::EMAIL, AlertNotificationDeliveryStatus::SKIPPED, null, [
                'reason' => 'blocked_user',
            ]);
        }

        $recipient = $preference->destination ?: $user?->email;

        if (! filled($recipient)) {
            return $this->recordDelivery($alert, $user, AlertNotificationChannel::EMAIL, AlertNotificationDeliveryStatus::SKIPPED, null, [
                'reason' => 'missing_email',
            ]);
        }

        try {
            $setting = $this->setting($tenant);
            $mailer = Mail::mailer($setting !== null ? $this->emailSender->configureTenantMailer($setting) : (string) config('mail.default'));

            $mailer->to((string) $recipient)->send(new GreplioNotificationMail(
                subjectLine: $this->subject($alert),
                messageBody: $this->message($alert),
                fromName: $setting?->from_name,
                fromEmail: $setting?->from_email,
                replyToEmail: $setting?->reply_to_email,
            ));

            return $this->recordDelivery($alert, $user, AlertNotificationChannel::EMAIL, AlertNotificationDeliveryStatus::SENT, (string) $recipient, [
                'driver' => 'mail',
            ], now());
        } catch (Throwable $exception) {
            return $this->recordDelivery($alert, $user, AlertNotificationChannel::EMAIL, AlertNotificationDeliveryStatus::FAILED, (string) $recipient, [
                'reason' => $this->safeError($exception->getMessage(), [
                    $setting?->smtp_password_encrypted,
                    $setting?->smtp_username,
                ]),
            ]);
        }
    }

    public function deliverSms(Tenant $tenant, GreplioAlert $alert, ?User $user, AlertNotificationPreference $preference): AlertNotificationDelivery
    {
        if ($sentDelivery = $this->sentDelivery($alert, $user, AlertNotificationChannel::SMS)) {
            return $sentDelivery;
        }

        if (! $preference->enabled) {
            return $this->recordDelivery($alert, $user, AlertNotificationChannel::SMS, AlertNotificationDeliveryStatus::SKIPPED, $preference->destination, [
                'reason' => 'preference_disabled',
            ]);
        }

        if ($user !== null && $this->blockedOrOutsideTenant($tenant, $user)) {
            return $this->recordDelivery($alert, $user, AlertNotificationChannel::SMS, AlertNotificationDeliveryStatus::SKIPPED, null, [
                'reason' => 'blocked_user',
            ]);
        }

        $recipient = $preference->destination ?: $user?->phone_number;

        if (! filled($recipient)) {
            return $this->recordDelivery($alert, $user, AlertNotificationChannel::SMS, AlertNotificationDeliveryStatus::SKIPPED, null, [
                'reason' => 'missing_phone',
            ]);
        }

        if (! $this->isE164((string) $recipient)) {
            return $this->recordDelivery($alert, $user, AlertNotificationChannel::SMS, AlertNotificationDeliveryStatus::SKIPPED, (string) $recipient, [
                'reason' => 'invalid_phone',
            ]);
        }

        $setting = $this->setting($tenant);
        $sid = $setting?->twilio_account_sid_encrypted ?: config('services.twilio.sid');
        $token = $setting?->twilio_auth_token_encrypted ?: config('services.twilio.token');
        $from = $setting?->twilio_from_number ?: ($setting?->sms_from_number ?: config('services.twilio.from'));
        $messagingServiceSid = $setting?->twilio_messaging_service_sid_encrypted;

        if (! $setting?->sms_enabled || ! filled($sid) || ! filled($token) || (! filled($from) && ! filled($messagingServiceSid))) {
            return $this->recordDelivery($alert, $user, AlertNotificationChannel::SMS, AlertNotificationDeliveryStatus::SKIPPED, (string) $recipient, [
                'reason' => 'sender_not_configured',
            ]);
        }

        try {
            $payload = [
                'To' => (string) $recipient,
                'Body' => $this->smsMessage($alert),
            ];

            if (filled($messagingServiceSid)) {
                $payload['MessagingServiceSid'] = $messagingServiceSid;
            } else {
                $payload['From'] = $from;
            }

            Http::asForm()
                ->withBasicAuth((string) $sid, (string) $token)
                ->timeout(10)
                ->connectTimeout(5)
                ->post("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json", $payload)
                ->throw();

            return $this->recordDelivery($alert, $user, AlertNotificationChannel::SMS, AlertNotificationDeliveryStatus::SENT, (string) $recipient, [
                'driver' => 'twilio',
            ], now());
        } catch (Throwable $exception) {
            return $this->recordDelivery($alert, $user, AlertNotificationChannel::SMS, AlertNotificationDeliveryStatus::FAILED, (string) $recipient, [
                'reason' => $this->safeError($exception->getMessage(), [
                    $sid,
                    $token,
                    $from,
                    $messagingServiceSid,
                ]),
            ]);
        }
    }

    public function deliverSlack(Tenant $tenant, GreplioAlert $alert, ?User $user, AlertNotificationPreference $preference): AlertNotificationDelivery
    {
        return $this->deliverWebhook(
            tenant: $tenant,
            alert: $alert,
            user: $user,
            preference: $preference,
            channel: AlertNotificationChannel::SLACK,
            enabledField: 'slack_enabled',
            webhookField: 'slack_webhook_url_encrypted',
            notConfiguredReason: 'slack_not_configured',
            driver: 'slack_webhook',
            payload: fn () => $this->slackPayload($tenant, $alert, $user),
        );
    }

    public function deliverTeams(Tenant $tenant, GreplioAlert $alert, ?User $user, AlertNotificationPreference $preference): AlertNotificationDelivery
    {
        return $this->deliverWebhook(
            tenant: $tenant,
            alert: $alert,
            user: $user,
            preference: $preference,
            channel: AlertNotificationChannel::TEAMS,
            enabledField: 'teams_enabled',
            webhookField: 'teams_webhook_url_encrypted',
            notConfiguredReason: 'teams_not_configured',
            driver: 'teams_webhook',
            payload: fn () => $this->teamsPayload($tenant, $alert, $user),
        );
    }

    /**
     * @param  callable(): array<string, mixed>  $payload
     */
    private function deliverWebhook(Tenant $tenant, GreplioAlert $alert, ?User $user, AlertNotificationPreference $preference, string $channel, string $enabledField, string $webhookField, string $notConfiguredReason, string $driver, callable $payload): AlertNotificationDelivery
    {
        if ($sentDelivery = $this->sentDelivery($alert, $user, $channel)) {
            return $sentDelivery;
        }

        if (! $preference->enabled) {
            return $this->recordDelivery($alert, $user, $channel, AlertNotificationDeliveryStatus::SKIPPED, null, [
                'reason' => 'preference_disabled',
            ]);
        }

        if ($user !== null && $this->blockedOrOutsideTenant($tenant, $user)) {
            return $this->recordDelivery($alert, $user, $channel, AlertNotificationDeliveryStatus::SKIPPED, null, [
                'reason' => 'blocked_user',
            ]);
        }

        $setting = $this->setting($tenant);

        if (! $setting?->{$enabledField}) {
            return $this->recordDelivery($alert, $user, $channel, AlertNotificationDeliveryStatus::SKIPPED, null, [
                'reason' => 'sender_disabled',
            ]);
        }

        $webhookUrl = $setting->{$webhookField};

        if (! filled($webhookUrl)) {
            return $this->recordDelivery($alert, $user, $channel, AlertNotificationDeliveryStatus::SKIPPED, null, [
                'reason' => $notConfiguredReason,
            ]);
        }

        try {
            Http::acceptJson()
                ->timeout(10)
                ->connectTimeout(5)
                ->post((string) $webhookUrl, $payload())
                ->throw();

            return $this->recordDelivery($alert, $user, $channel, AlertNotificationDeliveryStatus::SENT, (string) $webhookUrl, [
                'driver' => $driver,
            ], now());
        } catch (Throwable $exception) {
            return $this->recordDelivery($alert, $user, $channel, AlertNotificationDeliveryStatus::FAILED, (string) $webhookUrl, [
                'reason' => $this->safeError($exception->getMessage(), [
                    $webhookUrl,
                ]),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function recordDelivery(GreplioAlert $alert, ?User $user, string $channel, string $status, ?string $destination, array $metadata = [], mixed $sentAt = null): AlertNotificationDelivery
    {
        return AlertNotificationDelivery::query()->create([
            'tenant_id' => $alert->tenant_id,
            'user_id' => $user?->id,
            'greplio_alert_id' => $alert->id,
            'channel' => $channel,
            'status' => $status,
            'destination_snapshot' => $this->preferenceService->redactDestination($destination),
            'error_message' => isset($metadata['reason']) && $status === AlertNotificationDeliveryStatus::FAILED ? (string) $metadata['reason'] : null,
            'metadata' => $this->preferenceService->redactMetadata(array_merge($this->alertMetadata($alert), $metadata)),
            'sent_at' => $sentAt,
        ]);
    }

    private function setting(Tenant $tenant): ?ReviewRequestSendingSetting
    {
        return ReviewRequestSendingSetting::query()
            ->where('tenant_id', $tenant->id)
            ->first();
    }

    private function sentDelivery(GreplioAlert $alert, ?User $user, string $channel): ?AlertNotificationDelivery
    {
        return AlertNotificationDelivery::query()
            ->where('tenant_id', $alert->tenant_id)
            ->where('greplio_alert_id', $alert->id)
            ->where('user_id', $user?->id)
            ->where('channel', $channel)
            ->where('status', AlertNotificationDeliveryStatus::SENT)
            ->latest('id')
            ->first();
    }

    private function blockedOrOutsideTenant(Tenant $tenant, User $user): bool
    {
        return $user->is_blocked || ! $user->tenants()->where('tenant_id', $tenant->id)->exists();
    }

    private function isE164(string $phone): bool
    {
        return preg_match('/^\+[1-9]\d{7,14}$/', $phone) === 1;
    }

    private function subject(GreplioAlert $alert): string
    {
        return 'Greplio: '.$alert->title;
    }

    private function message(GreplioAlert $alert): string
    {
        $alert->loadMissing('tenant', 'location');

        return trim(sprintf(
            "%s\n\nWorkspace: %s\nLocation: %s\n\n%s",
            $alert->title,
            $alert->tenant?->name ?? 'Greplio workspace',
            $alert->location?->name ?? 'Workspace',
            $alert->message ?: 'Open Greplio to review this notification.',
        ));
    }

    private function smsMessage(GreplioAlert $alert): string
    {
        $location = $alert->location?->name ? ' at '.$alert->location->name : '';

        return str($alert->title.$location.'. Open Greplio to review.')->limit(150, '...')->toString();
    }

    /**
     * @return array<string, mixed>
     */
    private function slackPayload(Tenant $tenant, GreplioAlert $alert, ?User $user): array
    {
        $details = $this->safeWebhookDetails($tenant, $alert, $user);

        return [
            'text' => $details['title'],
            'blocks' => [
                [
                    'type' => 'section',
                    'text' => [
                        'type' => 'mrkdwn',
                        'text' => "*{$details['title']}*\n{$details['summary']}",
                    ],
                ],
                [
                    'type' => 'context',
                    'elements' => array_map(fn (string $text): array => [
                        'type' => 'mrkdwn',
                        'text' => $text,
                    ], $details['context']),
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function teamsPayload(Tenant $tenant, GreplioAlert $alert, ?User $user): array
    {
        $details = $this->safeWebhookDetails($tenant, $alert, $user);

        return [
            '@type' => 'MessageCard',
            '@context' => 'https://schema.org/extensions',
            'summary' => $details['title'],
            'themeColor' => '2563EB',
            'title' => $details['title'],
            'text' => $details['summary'],
            'sections' => [
                [
                    'facts' => collect($details['context'])
                        ->map(fn (string $text): array => [
                            'name' => str($text)->before(':')->toString(),
                            'value' => str($text)->after(':')->trim()->toString(),
                        ])
                        ->all(),
                ],
            ],
        ];
    }

    /**
     * @return array{title: string, summary: string, context: array<int, string>}
     */
    private function safeWebhookDetails(Tenant $tenant, GreplioAlert $alert, ?User $user): array
    {
        $alert->loadMissing('tenant', 'location');
        $context = [
            'Event: '.str($alert->alert_type)->headline()->toString(),
        ];

        if ($alert->location !== null
            && (int) $alert->location->tenant_id === (int) $tenant->id
            && ($user === null || $this->locationAccessService->canAccessLocation($user, $tenant, $alert->location))) {
            $context[] = 'Location: '.$alert->location->name;
        }

        $context[] = 'Link: '.route('filament.dashboard.resources.alert-notification-deliveries.index', ['tenant' => $tenant]);

        return [
            'title' => str('Greplio: '.$alert->title)->limit(120)->toString(),
            'summary' => $this->safeWebhookSummary($alert),
            'context' => $context,
        ];
    }

    private function safeWebhookSummary(GreplioAlert $alert): string
    {
        return match ($alert->alert_type) {
            default => 'Open Greplio to review this notification.',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function alertMetadata(GreplioAlert $alert): array
    {
        return [
            'alert_type' => $alert->alert_type,
            'alert_title' => $alert->title,
            'location_id' => $alert->location_id,
            'review_id' => $alert->review_id,
        ];
    }

    /**
     * @param  array<int, mixed>  $extraSecrets
     */
    private function safeError(string $message, array $extraSecrets = []): string
    {
        foreach ($extraSecrets as $secret) {
            if (is_string($secret) && filled($secret)) {
                $message = str_replace($secret, '[redacted]', $message);
            }
        }

        foreach (config('services', []) as $serviceConfig) {
            if (! is_array($serviceConfig)) {
                continue;
            }

            foreach ($serviceConfig as $key => $value) {
                if (is_string($value) && filled($value) && str((string) $key)->contains(['key', 'secret', 'token', 'password', 'sid'])) {
                    $message = str_replace($value, '[redacted]', $message);
                }
            }
        }

        return str($message)->limit(180)->toString();
    }
}
