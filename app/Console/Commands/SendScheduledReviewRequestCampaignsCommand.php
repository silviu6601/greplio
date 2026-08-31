<?php

namespace App\Console\Commands;

use App\Constants\ReviewRequestCampaignStatus;
use App\Models\ReviewRequestCampaign;
use App\Services\Greplio\ReviewRequestCampaignService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

#[Signature('greplio:send-scheduled-review-request-campaigns')]
#[Description('Send due scheduled Greplio review request campaigns.')]
class SendScheduledReviewRequestCampaignsCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(ReviewRequestCampaignService $campaignService): int
    {
        $processed = 0;
        $failed = 0;
        $deferred = 0;

        if (! (bool) config('services.greplio.review_request_sending.enabled', false)) {
            $this->components->info('Review request sending is disabled. No scheduled campaigns were processed.');

            return self::SUCCESS;
        }

        $quietStart = (string) config('services.greplio.review_request_sending.quiet_hours_start', '09:00');
        $quietEnd = (string) config('services.greplio.review_request_sending.quiet_hours_end', '19:00');

        ReviewRequestCampaign::query()
            ->where('status', ReviewRequestCampaignStatus::SCHEDULED)
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', now('UTC'))
            ->orderBy('scheduled_at')
            ->with('tenant')
            ->chunkById(50, function ($campaigns) use ($campaignService, &$processed, &$failed, &$deferred, $quietStart, $quietEnd): void {
                foreach ($campaigns as $campaign) {
                    try {
                        $localScheduledAt = $campaign->scheduledAtInTimezone();

                        if ($localScheduledAt !== null && ! $this->insideQuietWindow($localScheduledAt, $quietStart, $quietEnd)) {
                            $campaign->update([
                                'scheduled_at' => $this->nextAllowedTime($localScheduledAt, $quietStart, $quietEnd, (string) ($campaign->scheduled_timezone ?: config('app.timezone'))),
                            ]);
                            $deferred++;

                            continue;
                        }

                        $campaignService->sendCampaign($campaign);
                        $processed++;
                    } catch (Throwable $throwable) {
                        $failed++;
                        $metadata = $campaign->metadata ?? [];
                        $metadata['scheduled_send_failure'] = str($throwable->getMessage())->limit(240)->toString();

                        $campaign->update([
                            'status' => ReviewRequestCampaignStatus::FAILED,
                            'metadata' => $metadata,
                        ]);
                    }
                }
            });

        $this->components->info("Scheduled review request campaigns processed: {$processed}; failed: {$failed}; deferred to next allowed time: {$deferred}.");

        return self::SUCCESS;
    }

    private function insideQuietWindow(Carbon $localTime, string $start, string $end): bool
    {
        $startTime = Carbon::parse($localTime->toDateString().' '.$start, $localTime->timezoneName);
        $endTime = Carbon::parse($localTime->toDateString().' '.$end, $localTime->timezoneName);

        return $localTime->gte($startTime) && $localTime->lt($endTime);
    }

    private function nextAllowedTime(Carbon $localTime, string $start, string $end, string $timezone): Carbon
    {
        $startTime = Carbon::parse($localTime->toDateString().' '.$start, $timezone);
        $endTime = Carbon::parse($localTime->toDateString().' '.$end, $timezone);

        $candidate = $localTime->lt($startTime)
            ? $startTime
            : $endTime->copy()->addDay()->setTimeFromTimeString($start);

        return $candidate->utc();
    }
}
