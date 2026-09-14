<?php

namespace App\Console\Commands;

use App\Constants\LocationStatus;
use App\Models\LocationUserAssignment;
use App\Models\StaffWorkingSchedule;
use App\Models\TeamReviewRoutine;
use App\Services\Greplio\GreplioAlertService;
use App\Services\Greplio\ReviewRequestReviewLinkResolver;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Step 24H.4 — lightweight team review routine.
 *
 * One short reminder per opted-in location per working day, delivered through
 * the canonical alert/notification pipeline (preferences, quiet hours and
 * working-hours gating already apply). Idempotent: the alert key is scoped to
 * location + working date, and alerts are created with firstOrCreate.
 *
 * No LMS, no new notification system, no new navigation destination.
 */
class GreplioTeamReviewRoutineCommand extends Command
{
    protected $signature = 'greplio:team-review-routine:dispatch {--tenant=} {--dry-run}';

    protected $description = 'Send the daily review-request reminder to staff working at opted-in locations.';

    public function handle(GreplioAlertService $alerts, ReviewRequestReviewLinkResolver $links): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $counts = ['locations' => 0, 'reminders' => 0, 'skipped' => 0];

        TeamReviewRoutine::query()
            ->where('is_enabled', true)
            ->when($this->option('tenant'), fn ($query, $tenant) => $query->where('tenant_id', (int) $tenant))
            ->with(['tenant', 'location'])
            ->orderBy('id')
            ->each(function (TeamReviewRoutine $routine) use ($alerts, $links, $dryRun, &$counts): void {
                $location = $routine->location;
                $tenant = $routine->tenant;

                if ($location === null || $tenant === null || $location->status !== LocationStatus::ACTIVE) {
                    $counts['skipped']++;

                    return;
                }

                $timezone = (string) ($location->timezone ?: config('app.timezone'));
                $today = CarbonImmutable::now($timezone);
                $dayColumn = strtolower($today->format('l')).'_enabled';

                $workingUserIds = StaffWorkingSchedule::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('enabled', true)
                    ->where($dayColumn, true)
                    ->pluck('user_id');

                if ($workingUserIds->isEmpty()) {
                    $counts['skipped']++;

                    return;
                }

                $hasRecipients = LocationUserAssignment::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('location_id', $location->id)
                    ->where('receives_alerts', true)
                    ->whereIn('user_id', $workingUserIds->all())
                    ->exists();

                if (! $hasRecipients) {
                    $counts['skipped']++;

                    return;
                }

                $counts['locations']++;

                if ($dryRun) {
                    $counts['reminders']++;

                    return;
                }

                $resolved = $links->resolveBestGoogleReviewUrl($location);
                $reviewUrl = $resolved['url'] ?? null;

                $message = $reviewUrl !== null
                    ? __('Ask a satisfied customer to leave an honest Google review today. No incentives, no pressure. :url', ['url' => $reviewUrl])
                    : __('Create a QR review sign in Get More Reviews, then ask a satisfied customer to leave an honest Google review. No incentives, no pressure.');

                $alert = $alerts->createCustomAlert(
                    $tenant,
                    $location,
                    'team_review_routine:'.$location->id.':'.$today->toDateString(),
                    __('Remember to ask satisfied customers for a Google review'),
                    $message,
                    [
                        'routine' => 'team_review',
                        'review_url' => $reviewUrl,
                        'location_timezone' => $timezone,
                        'working_date' => $today->toDateString(),
                    ],
                );

                if ($alert->wasRecentlyCreated) {
                    $counts['reminders']++;
                }
            });

        $this->info(sprintf(
            'Team review routine: %d opted-in location(s), %d reminder(s), %d skipped.',
            $counts['locations'],
            $counts['reminders'],
            $counts['skipped'],
        ));

        return self::SUCCESS;
    }
}
