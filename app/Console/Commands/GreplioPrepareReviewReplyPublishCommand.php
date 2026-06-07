<?php

namespace App\Console\Commands;

use App\Constants\ReviewReplyDraftStatus;
use App\Models\ReviewReplyDraft;
use App\Models\Tenant;
use App\Services\Greplio\ReviewReplyPublishPreparationService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:prepare-review-reply-publish {--tenant-id=} {--location-id=} {--draft-id=} {--review-id=} {--force} {--dry-run}')]
#[Description('Safely mark approved review reply drafts ready for future publishing without posting externally.')]
class GreplioPrepareReviewReplyPublishCommand extends Command
{
    public function handle(ReviewReplyPublishPreparationService $publishPreparationService): int
    {
        if (! filled($this->option('tenant-id'))) {
            $this->error('The --tenant-id option is required.');

            return self::INVALID;
        }

        $tenant = Tenant::query()->whereKey((int) $this->option('tenant-id'))->first();

        if ($tenant === null) {
            $this->error('No tenant was found for the provided tenant id.');

            return self::FAILURE;
        }

        $query = ReviewReplyDraft::query()
            ->with(['review', 'tenant', 'approvedByUser'])
            ->where('tenant_id', $tenant->id)
            ->where('status', ReviewReplyDraftStatus::APPROVED);

        if (filled($this->option('location-id'))) {
            $query->where('location_id', (int) $this->option('location-id'));
        }

        if (filled($this->option('draft-id'))) {
            $query->whereKey((int) $this->option('draft-id'));
        }

        if (filled($this->option('review-id'))) {
            $query->where('review_id', (int) $this->option('review-id'));
        }

        $checked = 0;
        $ready = 0;
        $blocked = 0;
        $skipped = 0;
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');

        $query->orderBy('id')->chunkById(100, function ($drafts) use ($publishPreparationService, $force, $dryRun, &$checked, &$ready, &$blocked, &$skipped): void {
            foreach ($drafts as $draft) {
                $checked++;
                $evaluation = $publishPreparationService->evaluate($draft, $force);

                if ($dryRun) {
                    $evaluation['can_mark_ready'] ? $ready++ : $blocked++;

                    continue;
                }

                if (! $evaluation['can_mark_ready']) {
                    $publishPreparationService->blockPublish($draft, (string) $evaluation['reason']);
                    $blocked++;

                    continue;
                }

                if ($draft->approvedByUser === null) {
                    $publishPreparationService->blockPublish($draft, 'missing_approving_user');
                    $blocked++;

                    continue;
                }

                $publishPreparationService->markReadyToPublish($draft, $draft->approvedByUser, $force);
                $ready++;
            }
        });

        $this->line('checked: '.$checked);
        $this->line('ready: '.$ready);
        $this->line('blocked: '.$blocked);
        $this->line('skipped: '.$skipped);
        $this->line('external_publish_attempted: no');

        return self::SUCCESS;
    }
}
