<?php

namespace App\Console\Commands;

use App\Constants\ReportScheduleCadence;
use App\Models\ReportSchedule;
use App\Models\ReportScheduleOccurrence;
use App\Services\Greplio\Reports\ReportScheduleService;
use App\Services\Greplio\ReputationReportService;
use App\Services\Greplio\WeeklyReportDeliveryService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Step 24H.4.1 — automatic report schedule runner.
 *
 * Decides when/what/scope/who and delegates generation to the canonical
 * ReputationReportService and delivery to the canonical
 * WeeklyReportDeliveryService. Idempotent per occurrence (database unique index
 * + occurrence status) and per recipient (persisted delivered_recipients), so
 * reruns, queue retries and racing workers never duplicate an email.
 */
class GreplioReportSchedulesDispatchCommand extends Command
{
    protected $signature = 'greplio:report-schedules:dispatch {--tenant=} {--now=} {--dry-run}';

    protected $description = 'Generate and deliver due customer-defined automatic reports.';

    public function handle(
        ReportScheduleService $schedules,
        ReputationReportService $reports,
        WeeklyReportDeliveryService $delivery,
    ): int {
        $now = filled($this->option('now'))
            ? CarbonImmutable::parse((string) $this->option('now'))
            : CarbonImmutable::now();
        $dryRun = (bool) $this->option('dry-run');
        $tenantId = filled($this->option('tenant')) ? (int) $this->option('tenant') : null;

        $counts = ['due' => 0, 'generated' => 0, 'delivered' => 0, 'failed' => 0, 'duplicate' => 0, 'skipped' => 0];

        foreach ($schedules->dueSchedules($now, $tenantId) as $schedule) {
            $counts['due']++;

            $occurrenceKey = $schedules->occurrenceKey($schedule, $now);
            $tenant = $schedule->tenant;

            if ($occurrenceKey === null || $tenant === null) {
                $counts['skipped']++;

                continue;
            }

            $occurrence = ReportScheduleOccurrence::query()->firstOrCreate(
                [
                    'report_schedule_id' => $schedule->id,
                    'occurrence_key' => $occurrenceKey,
                ],
                [
                    'tenant_id' => $tenant->getKey(),
                    'status' => ReportScheduleOccurrence::STATUS_PENDING,
                ],
            );

            if (in_array($occurrence->status, [
                ReportScheduleOccurrence::STATUS_DELIVERED,
                ReportScheduleOccurrence::STATUS_SKIPPED,
            ], true)) {
                $counts['duplicate']++;

                continue;
            }

            if ($dryRun) {
                $counts['generated']++;

                continue;
            }

            try {
                $this->runOccurrence($schedule, $occurrence, $now, $schedules, $reports, $delivery, $counts);
            } catch (Throwable $throwable) {
                $counts['failed']++;
                $occurrence->forceFill([
                    'status' => ReportScheduleOccurrence::STATUS_FAILED,
                    'error_message' => mb_substr($throwable->getMessage(), 0, 500),
                    'completed_at' => now(),
                ])->save();

                $this->error(sprintf('Schedule %d failed: %s', $schedule->id, $throwable->getMessage()));
            }
        }

        $this->info(sprintf(
            'Report schedules: %d due, %d generated, %d delivered, %d duplicate, %d skipped, %d failed.',
            $counts['due'],
            $counts['generated'],
            $counts['delivered'],
            $counts['duplicate'],
            $counts['skipped'],
            $counts['failed'],
        ));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function runOccurrence(
        ReportSchedule $schedule,
        ReportScheduleOccurrence $occurrence,
        CarbonImmutable $now,
        ReportScheduleService $schedules,
        ReputationReportService $reports,
        WeeklyReportDeliveryService $delivery,
        array &$counts,
    ): void {
        $tenant = $schedule->tenant;
        $localNow = $now->setTimezone($schedule->timezone ?: config('app.timezone'));

        $locationIds = $schedules->activeLocationIds($schedules->scopeLocationIds($schedule));

        if ($locationIds === []) {
            $occurrence->forceFill([
                'status' => ReportScheduleOccurrence::STATUS_SKIPPED,
                'error_message' => 'No active in-scope locations.',
                'completed_at' => now(),
            ])->save();
            $counts['skipped']++;

            return;
        }

        $report = $occurrence->report;

        if ($report === null) {
            $report = match ($schedule->cadence) {
                ReportScheduleCadence::DAILY => $reports->generateDailyReport($tenant, $localNow->startOfDay()->toMutable(), $locationIds),
                ReportScheduleCadence::MONTHLY => $reports->generateMonthlyReport($tenant, $localNow->startOfMonth()->toMutable(), $locationIds),
                default => $reports->generateWeeklyReport($tenant, $localNow->startOfWeek()->toMutable(), $locationIds),
            };

            $occurrence->forceFill([
                'weekly_report_id' => $report->id,
                'status' => ReportScheduleOccurrence::STATUS_GENERATED,
                'attempted_at' => now(),
            ])->save();
            $counts['generated']++;
        }

        $resolved = $schedules->resolveRecipients($schedule, $locationIds);
        $alreadyDelivered = collect($occurrence->delivered_recipients ?? [])
            ->map(fn ($email): string => (string) $email)
            ->all();
        $delivered = $alreadyDelivered;
        $failed = 0;

        foreach ($resolved['users'] as $user) {
            $normalized = $schedules->normalizeEmail((string) $user->email);

            if ($normalized === null || in_array($normalized, $delivered, true)) {
                continue;
            }

            $record = $delivery->deliverReportToUser($tenant, $report, $user);

            if ($record->status === 'sent') {
                $delivered[] = $normalized;
                $counts['delivered']++;
            } elseif ($record->status === 'failed') {
                $failed++;
            }
        }

        foreach ($resolved['emails'] as $normalized => $email) {
            if (in_array($normalized, $delivered, true)) {
                continue;
            }

            $result = $delivery->deliverReportToExternalEmail($tenant, $report, $email);

            if ($result['status'] === 'sent') {
                $delivered[] = $normalized;
                $counts['delivered']++;
            } elseif ($result['status'] === 'failed') {
                $failed++;
            }
        }

        $occurrence->forceFill([
            'delivered_recipients' => array_values(array_unique($delivered)),
            'status' => $failed === 0
                ? ReportScheduleOccurrence::STATUS_DELIVERED
                : ReportScheduleOccurrence::STATUS_PARTIAL,
            'error_message' => $failed === 0 ? null : $failed.' recipient(s) failed; retry will only resend those.',
            'completed_at' => now(),
        ])->save();
        $counts['failed'] += $failed;
    }
}
