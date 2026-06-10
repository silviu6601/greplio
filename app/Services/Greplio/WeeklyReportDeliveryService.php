<?php

namespace App\Services\Greplio;

use App\Constants\AlertNotificationChannel;
use App\Constants\GreplioAlertType;
use App\Mail\Greplio\HqReportMail;
use App\Models\AlertNotificationPreference;
use App\Models\LocationUserAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Models\WeeklyReportDelivery;
use App\Services\Greplio\Access\LocationAccessService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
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
    public function sendScheduledWeeklyReports(?int $tenantId = null, bool $dryRun = false, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $periodStart = $now->subWeek()->startOfWeek()->startOfDay();
        $periodEnd = $now->subWeek()->endOfWeek()->endOfDay();
        $counts = ['tenants' => 0, 'reports' => 0, 'sent' => 0, 'skipped' => 0, 'failed' => 0];

        Tenant::query()
            ->when($tenantId !== null, fn ($query) => $query->whereKey($tenantId))
            ->with('users')
            ->orderBy('id')
            ->each(function (Tenant $tenant) use ($periodStart, $periodEnd, $dryRun, &$counts): void {
                $counts['tenants']++;

                if (! $tenant->locations()->exists()) {
                    $counts['skipped']++;

                    return;
                }

                $report = $this->weeklyReportService->generateForTenant($tenant, $periodStart, $periodEnd);
                $counts['reports']++;

                $this->eligibleRecipients($tenant)->each(function (User $user) use ($tenant, $report, $dryRun, &$counts): void {
                    $delivery = $this->deliverReport($tenant, $report, $user, $dryRun);
                    $counts[$delivery->status] = ($counts[$delivery->status] ?? 0) + 1;
                });
            });

        return $counts;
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
        if ($this->explicitEmailPreferenceDisabled($tenant, $user)) {
            return false;
        }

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

    private function explicitEmailPreferenceDisabled(Tenant $tenant, User $user): bool
    {
        return AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->where('channel', AlertNotificationChannel::EMAIL)
            ->where('alert_type', GreplioAlertType::WEEKLY_REPORT)
            ->where('enabled', false)
            ->where(function ($query) use ($user): void {
                $query->whereNull('user_id')
                    ->orWhere('user_id', $user->id);
            })
            ->exists();
    }

    private function deliverReport(Tenant $tenant, WeeklyReport $report, User $user, bool $dryRun): WeeklyReportDelivery
    {
        $delivery = WeeklyReportDelivery::query()->firstOrNew([
            'weekly_report_id' => $report->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::EMAIL,
        ]);

        if ($delivery->exists && $delivery->status === 'sent') {
            return $delivery;
        }

        $scopedReport = $this->scopeService->reportForViewer($report->loadMissing('tenant'), $user, $tenant);
        $locationIds = collect($scopedReport->metrics['location_ids'] ?? [])->map(fn ($id): int => (int) $id)->values();

        if ($locationIds->isEmpty()) {
            return $this->recordDelivery($delivery, $tenant, $report, $user, 'skipped', [
                'reason' => 'no_accessible_locations',
                'location_ids' => [],
            ]);
        }

        if (! filled($user->email)) {
            return $this->recordDelivery($delivery, $tenant, $report, $user, 'skipped', [
                'reason' => 'missing_email',
                'location_ids' => $locationIds->all(),
            ]);
        }

        if ($dryRun) {
            return $this->recordDelivery($delivery, $tenant, $report, $user, 'skipped', [
                'reason' => 'dry_run',
                'location_ids' => $locationIds->all(),
            ]);
        }

        try {
            Mail::to($user->email)->send(new HqReportMail(
                $scopedReport,
                $this->pdfBytes($scopedReport),
                $this->pdfFilename($scopedReport),
            ));

            return $this->recordDelivery($delivery, $tenant, $report, $user, 'sent', [
                'location_ids' => $locationIds->all(),
            ], now());
        } catch (Throwable $throwable) {
            return $this->recordDelivery($delivery, $tenant, $report, $user, 'failed', [
                'reason' => $this->safeError($throwable->getMessage(), [$user->email]),
                'location_ids' => $locationIds->all(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function recordDelivery(WeeklyReportDelivery $delivery, Tenant $tenant, WeeklyReport $report, User $user, string $status, array $metadata, mixed $sentAt = null): WeeklyReportDelivery
    {
        $delivery->fill([
            'tenant_id' => $tenant->id,
            'weekly_report_id' => $report->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::EMAIL,
            'status' => $status,
            'destination_snapshot' => Str::of($user->email)->limit(8, '...[redacted]')->toString(),
            'error_message' => $status === 'failed' ? (string) ($metadata['reason'] ?? 'Report delivery failed.') : null,
            'metadata' => $metadata,
            'sent_at' => $sentAt,
        ])->save();

        return $delivery->refresh();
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

        return Str::of($message)->limit(180)->toString();
    }
}
