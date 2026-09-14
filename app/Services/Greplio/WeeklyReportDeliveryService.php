<?php

namespace App\Services\Greplio;

use App\Constants\AlertNotificationChannel;
use App\Constants\GreplioAlertType;
use App\Constants\ReportScheduleCadence;
use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use App\Mail\Greplio\HqReportMail;
use App\Models\AlertNotificationPreference;
use App\Models\LocationUserAssignment;
use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Models\WeeklyReportDelivery;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\Demo\GreplioDemoGuardService;
use App\Services\Greplio\Reports\ReportScheduleService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

class WeeklyReportDeliveryService
{
    public function __construct(
        private WeeklyReportService $weeklyReportService,
        private HqReportLocationScopeService $scopeService,
        private LocationAccessService $locationAccessService,
    ) {}

    /**
     * @return array{tenants:int, reports:int, sent:int, skipped:int, failed:int}
     */
    public function sendScheduledWeeklyReports(?int $tenantId = null, bool $dryRun = false, ?CarbonImmutable $now = null, string|array|null $channels = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $channels = $this->channels($channels);
        $periodStart = $now->subWeek()->startOfWeek()->startOfDay();
        $periodEnd = $now->subWeek()->endOfWeek()->endOfDay();
        $counts = ['tenants' => 0, 'reports' => 0, 'sent' => 0, 'skipped' => 0, 'failed' => 0];

        Tenant::query()
            ->when($tenantId !== null, fn ($query) => $query->whereKey($tenantId))
            ->with('users')
            ->orderBy('id')
            ->each(function (Tenant $tenant) use ($periodStart, $periodEnd, $dryRun, $channels, &$counts): void {
                $counts['tenants']++;

                // Step 24H.4.1 — a customer-defined weekly (or selected-weekday)
                // schedule is authoritative for automatic weekly delivery, so the
                // legacy weekly email must not also go out.
                if (app(ReportScheduleService::class)
                    ->hasEnabledOverlappingSchedule($tenant, ReportScheduleCadence::WEEKLY)) {
                    $counts['skipped']++;

                    return;
                }

                if (! $tenant->locations()->exists()) {
                    $counts['skipped']++;

                    return;
                }

                $report = $this->weeklyReportService->generateForTenant($tenant, $periodStart, $periodEnd);
                $counts['reports']++;

                $this->eligibleRecipients($tenant)->each(function (User $user) use ($tenant, $report, $dryRun, $channels, &$counts): void {
                    foreach ($channels as $channel) {
                        $delivery = $this->deliverReport($tenant, $report, $user, $channel, $dryRun);
                        $counts[$delivery->status] = ($counts[$delivery->status] ?? 0) + 1;
                    }
                });
            });

        return $counts;
    }

    /**
     * @return array<int, string>
     */
    private function channels(string|array|null $channels): array
    {
        if ($channels === null || $channels === '') {
            return [AlertNotificationChannel::EMAIL];
        }

        $channels = is_array($channels) ? $channels : explode(',', $channels);

        return collect($channels)
            ->map(fn (string $channel): string => trim($channel))
            ->filter(fn (string $channel): bool => in_array($channel, [
                AlertNotificationChannel::EMAIL,
                AlertNotificationChannel::SMS,
                AlertNotificationChannel::SLACK,
                AlertNotificationChannel::TEAMS,
            ], true))
            ->unique()
            ->values()
            ->all() ?: [AlertNotificationChannel::EMAIL];
    }

    /**
     * @return Collection<int, User>
     */
    private function eligibleRecipients(Tenant $tenant): Collection
    {
        return $tenant->users
            ->filter(fn (User $user): bool => ! $user->is_blocked)
            ->filter(fn (User $user): bool => $this->canReceiveWeeklyReport($tenant, $user))
            ->unique('id')
            ->values();
    }

    private function canReceiveWeeklyReport(Tenant $tenant, User $user): bool
    {
        if ($this->locationAccessService->canViewAllLocations($user, $tenant)) {
            return true;
        }

        return LocationUserAssignment::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->where('receives_reports', true)
            ->exists()
            && $this->locationAccessService->accessibleLocationIds($user, $tenant)->isNotEmpty();
    }

    private function explicitPreferenceDisabled(Tenant $tenant, User $user, string $channel): bool
    {
        return AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->where('channel', $channel)
            ->where('alert_type', GreplioAlertType::WEEKLY_REPORT)
            ->where('enabled', false)
            ->where(function ($query) use ($user): void {
                $query->whereNull('user_id')
                    ->orWhere('user_id', $user->id);
            })
            ->exists();
    }

    private function channelPreferenceEnabled(Tenant $tenant, User $user, string $channel): bool
    {
        if ($channel === AlertNotificationChannel::EMAIL) {
            return ! $this->explicitPreferenceDisabled($tenant, $user, $channel);
        }

        return AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->where('channel', $channel)
            ->where('alert_type', GreplioAlertType::WEEKLY_REPORT)
            ->where('enabled', true)
            ->exists()
            && ! $this->explicitPreferenceDisabled($tenant, $user, $channel);
    }

    /**
     * Step 24H.4.1 — deliver one canonical report artifact to an internal
     * recipient. Reuses the canonical email channel and its unique delivery
     * row, so the same report is never emailed twice to the same person.
     */
    public function deliverReportToUser(Tenant $tenant, WeeklyReport $report, User $user, string $channel = AlertNotificationChannel::EMAIL): WeeklyReportDelivery
    {
        return $this->deliverReport($tenant, $report, $user, $channel, false);
    }

    /**
     * Step 24H.4.1 — deliver a report to an external, report-only email address.
     *
     * Never creates a user, membership or access. Uses the canonical report
     * rendering (same mailable and PDF as internal delivery), so external
     * recipients get no authenticated links and no unrelated tenant data.
     *
     * @return array{status: string, email: string, reason?: string}
     */
    public function deliverReportToExternalEmail(Tenant $tenant, WeeklyReport $report, string $email): array
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['status' => 'skipped', 'email' => $email, 'reason' => 'invalid_email'];
        }

        try {
            app(GreplioDemoGuardService::class)->assertNotDemo($tenant, 'report email');

            Mail::to($email)->send(new HqReportMail(
                $report,
                $this->pdfBytes($report),
                $this->pdfFilename($report),
            ));

            return ['status' => 'sent', 'email' => $email];
        } catch (Throwable $throwable) {
            return [
                'status' => 'failed',
                'email' => $email,
                'reason' => $this->safeError($throwable->getMessage(), [$email]),
            ];
        }
    }

    private function deliverReport(Tenant $tenant, WeeklyReport $report, User $user, string $channel, bool $dryRun): WeeklyReportDelivery
    {
        $delivery = WeeklyReportDelivery::query()->firstOrNew([
            'weekly_report_id' => $report->id,
            'user_id' => $user->id,
            'channel' => $channel,
        ]);

        if ($delivery->exists && $delivery->status === 'sent') {
            return $delivery;
        }

        $scopedReport = $this->scopeService->reportForViewer($report->loadMissing('tenant'), $user, $tenant);
        $locationIds = collect($scopedReport->metrics['location_ids'] ?? [])->map(fn ($id): int => (int) $id)->values();

        if (! $this->channelPreferenceEnabled($tenant, $user, $channel)) {
            return $this->recordDelivery($delivery, $tenant, $report, $user, $channel, 'skipped', null, [
                'reason' => 'preference_disabled',
            ]);
        }

        if ($locationIds->isEmpty()) {
            return $this->recordDelivery($delivery, $tenant, $report, $user, $channel, 'skipped', null, [
                'reason' => 'no_accessible_locations',
                'location_ids' => [],
            ]);
        }

        if ($dryRun) {
            return $this->recordDelivery($delivery, $tenant, $report, $user, $channel, 'skipped', $this->destination($user, $channel), [
                'reason' => 'dry_run',
                'location_ids' => $locationIds->all(),
            ]);
        }

        return match ($channel) {
            AlertNotificationChannel::SMS => $this->deliverSmsNotice($delivery, $tenant, $report, $scopedReport, $user, $locationIds),
            AlertNotificationChannel::SLACK => $this->deliverWebhookNotice($delivery, $tenant, $report, $scopedReport, $user, $locationIds, AlertNotificationChannel::SLACK),
            AlertNotificationChannel::TEAMS => $this->deliverWebhookNotice($delivery, $tenant, $report, $scopedReport, $user, $locationIds, AlertNotificationChannel::TEAMS),
            default => $this->deliverEmailReport($delivery, $tenant, $report, $scopedReport, $user, $locationIds),
        };
    }

    private function deliverEmailReport(WeeklyReportDelivery $delivery, Tenant $tenant, WeeklyReport $report, WeeklyReport $scopedReport, User $user, Collection $locationIds): WeeklyReportDelivery
    {
        if (! filled($user->email)) {
            return $this->recordDelivery($delivery, $tenant, $report, $user, AlertNotificationChannel::EMAIL, 'skipped', null, [
                'reason' => 'missing_email',
                'location_ids' => $locationIds->all(),
            ]);
        }

        try {
            Mail::to($user->email)->send(new HqReportMail(
                $scopedReport,
                $this->pdfBytes($scopedReport),
                $this->pdfFilename($scopedReport),
            ));

            return $this->recordDelivery($delivery, $tenant, $report, $user, AlertNotificationChannel::EMAIL, 'sent', $user->email, [
                'location_ids' => $locationIds->all(),
            ], now());
        } catch (Throwable $throwable) {
            return $this->recordDelivery($delivery, $tenant, $report, $user, AlertNotificationChannel::EMAIL, 'failed', $user->email, [
                'reason' => $this->safeError($throwable->getMessage(), [$user->email]),
                'location_ids' => $locationIds->all(),
            ]);
        }
    }

    private function deliverSmsNotice(WeeklyReportDelivery $delivery, Tenant $tenant, WeeklyReport $report, WeeklyReport $scopedReport, User $user, Collection $locationIds): WeeklyReportDelivery
    {
        $recipient = $user->phone_number;

        if (! filled($recipient) || ! $this->isE164((string) $recipient)) {
            return $this->recordDelivery($delivery, $tenant, $report, $user, AlertNotificationChannel::SMS, 'skipped', $recipient, [
                'reason' => 'missing_or_invalid_phone',
                'location_ids' => $locationIds->all(),
            ]);
        }

        $setting = $this->setting($tenant);
        $sid = $setting?->twilio_account_sid_encrypted ?: config('services.twilio.sid');
        $token = $setting?->twilio_auth_token_encrypted ?: config('services.twilio.token');
        $from = $setting?->twilio_from_number ?: ($setting?->sms_from_number ?: config('services.twilio.from'));
        $messagingServiceSid = $setting?->twilio_messaging_service_sid_encrypted;

        if (! $setting?->sms_enabled || ! filled($sid) || ! filled($token) || (! filled($from) && ! filled($messagingServiceSid))) {
            return $this->recordDelivery($delivery, $tenant, $report, $user, AlertNotificationChannel::SMS, 'skipped', (string) $recipient, [
                'reason' => 'sender_not_configured',
                'location_ids' => $locationIds->all(),
            ]);
        }

        try {
            $payload = [
                'To' => (string) $recipient,
                'Body' => $this->smsNotice($tenant, $report, $scopedReport, $locationIds),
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

            return $this->recordDelivery($delivery, $tenant, $report, $user, AlertNotificationChannel::SMS, 'sent', (string) $recipient, [
                'location_ids' => $locationIds->all(),
            ], now());
        } catch (Throwable $throwable) {
            return $this->recordDelivery($delivery, $tenant, $report, $user, AlertNotificationChannel::SMS, 'failed', (string) $recipient, [
                'reason' => $this->safeError($throwable->getMessage(), [$sid, $token, $from, $messagingServiceSid, $recipient]),
                'location_ids' => $locationIds->all(),
            ]);
        }
    }

    private function deliverWebhookNotice(WeeklyReportDelivery $delivery, Tenant $tenant, WeeklyReport $report, WeeklyReport $scopedReport, User $user, Collection $locationIds, string $channel): WeeklyReportDelivery
    {
        $setting = $this->setting($tenant);
        $enabledField = $channel === AlertNotificationChannel::SLACK ? 'slack_enabled' : 'teams_enabled';
        $webhookField = $channel === AlertNotificationChannel::SLACK ? 'slack_webhook_url_encrypted' : 'teams_webhook_url_encrypted';
        $webhookUrl = $setting?->{$webhookField};

        if (! $setting?->{$enabledField}) {
            return $this->recordDelivery($delivery, $tenant, $report, $user, $channel, 'skipped', null, [
                'reason' => 'sender_disabled',
                'location_ids' => $locationIds->all(),
            ]);
        }

        if (! filled($webhookUrl)) {
            return $this->recordDelivery($delivery, $tenant, $report, $user, $channel, 'skipped', null, [
                'reason' => $channel.'_not_configured',
                'location_ids' => $locationIds->all(),
            ]);
        }

        try {
            Http::acceptJson()
                ->timeout(10)
                ->connectTimeout(5)
                ->post((string) $webhookUrl, $channel === AlertNotificationChannel::SLACK
                    ? $this->slackNotice($tenant, $report, $scopedReport, $locationIds)
                    : $this->teamsNotice($tenant, $report, $scopedReport, $locationIds))
                ->throw();

            return $this->recordDelivery($delivery, $tenant, $report, $user, $channel, 'sent', null, [
                'location_ids' => $locationIds->all(),
            ], now());
        } catch (Throwable $throwable) {
            return $this->recordDelivery($delivery, $tenant, $report, $user, $channel, 'failed', null, [
                'reason' => $this->safeError($throwable->getMessage(), [$webhookUrl]),
                'location_ids' => $locationIds->all(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function recordDelivery(WeeklyReportDelivery $delivery, Tenant $tenant, WeeklyReport $report, User $user, string $channel, string $status, ?string $destination, array $metadata, mixed $sentAt = null): WeeklyReportDelivery
    {
        $delivery->fill([
            'tenant_id' => $tenant->id,
            'weekly_report_id' => $report->id,
            'user_id' => $user->id,
            'channel' => $channel,
            'status' => $status,
            'destination_snapshot' => $this->redactDestination($destination),
            'error_message' => $status === 'failed' ? (string) ($metadata['reason'] ?? 'Report delivery failed.') : null,
            'metadata' => $metadata,
            'sent_at' => $sentAt,
        ])->save();

        return $delivery->refresh();
    }

    private function setting(Tenant $tenant): ?ReviewRequestSendingSetting
    {
        return ReviewRequestSendingSetting::query()
            ->where('tenant_id', $tenant->id)
            ->first();
    }

    private function destination(User $user, string $channel): ?string
    {
        return $channel === AlertNotificationChannel::SMS ? $user->phone_number : $user->email;
    }

    private function reportUrl(Tenant $tenant, WeeklyReport $report): string
    {
        return WeeklyReportResource::getUrl('view', ['record' => $report], true, 'dashboard', tenant: $tenant);
    }

    private function smsNotice(Tenant $tenant, WeeklyReport $report, WeeklyReport $scopedReport, Collection $locationIds): string
    {
        return Str::of(sprintf(
            'Greplio weekly report %s to %s: %s locations, %s new reviews. %s',
            $report->period_start?->toDateString(),
            $report->period_end?->toDateString(),
            $locationIds->count(),
            (int) ($scopedReport->metrics['total_new_reviews'] ?? 0),
            $this->reportUrl($tenant, $report),
        ))->limit(300, '...')->toString();
    }

    /**
     * @return array<string, mixed>
     */
    private function slackNotice(Tenant $tenant, WeeklyReport $report, WeeklyReport $scopedReport, Collection $locationIds): array
    {
        $summary = $this->noticeSummary($scopedReport, $locationIds);

        return [
            'text' => $summary['title'],
            'blocks' => [
                [
                    'type' => 'section',
                    'text' => [
                        'type' => 'mrkdwn',
                        'text' => "*{$summary['title']}*\n{$summary['body']}",
                    ],
                ],
                [
                    'type' => 'context',
                    'elements' => [
                        ['type' => 'mrkdwn', 'text' => 'Report: '.$this->reportUrl($tenant, $report)],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function teamsNotice(Tenant $tenant, WeeklyReport $report, WeeklyReport $scopedReport, Collection $locationIds): array
    {
        $summary = $this->noticeSummary($scopedReport, $locationIds);

        return [
            '@type' => 'MessageCard',
            '@context' => 'https://schema.org/extensions',
            'summary' => $summary['title'],
            'themeColor' => '2563EB',
            'title' => $summary['title'],
            'text' => $summary['body'],
            'potentialAction' => [
                [
                    '@type' => 'OpenUri',
                    'name' => 'Open report',
                    'targets' => [['os' => 'default', 'uri' => $this->reportUrl($tenant, $report)]],
                ],
            ],
        ];
    }

    /**
     * @return array{title:string, body:string}
     */
    private function noticeSummary(WeeklyReport $report, Collection $locationIds): array
    {
        return [
            'title' => sprintf('Greplio weekly report: %s to %s', $report->period_start?->toDateString(), $report->period_end?->toDateString()),
            'body' => sprintf(
                '%d accessible location(s), %d new review(s), %d unanswered review(s), %d open risk alert(s).',
                $locationIds->count(),
                (int) ($report->metrics['total_new_reviews'] ?? 0),
                (int) ($report->metrics['unanswered_reviews'] ?? 0),
                (int) ($report->metrics['open_risk_alerts'] ?? 0),
            ),
        ];
    }

    private function isE164(string $phone): bool
    {
        return preg_match('/^\+[1-9]\d{7,14}$/', $phone) === 1;
    }

    private function redactDestination(?string $destination): ?string
    {
        if (! filled($destination)) {
            return null;
        }

        return Str::of($destination)->limit(8, '...[redacted]')->toString();
    }

    private function pdfBytes(WeeklyReport $report): string
    {
        return Pdf::loadView('greplio.hq-reports.pdf', [
            'report' => $report,
        ])->output();
    }

    private function pdfFilename(WeeklyReport $report): string
    {
        return Str::slug('greplio-hq-report-'.$report->period_start?->toDateString().'-'.$report->period_end?->toDateString()).'.pdf';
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

        $message = str_ireplace(['secret', 'token', 'password', 'webhook'], '[redacted]', $message);

        return Str::of($message)->limit(180)->toString();
    }
}
