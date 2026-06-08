<?php

namespace App\Console\Commands;

use App\Constants\ReviewReplyPublishStatus;
use App\Models\ReviewReplyDraft;
use App\Models\Tenant;
use App\Services\Greplio\ReviewOriginalUrlService;
use App\Services\Greplio\ReviewReplyManualPublishService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

#[Signature('greplio:mark-review-reply-manually-published {--tenant-id=} {--draft-id=} {--review-id=} {--force} {--dry-run}')]
#[Description('Mark a tenant-scoped review reply draft as manually published without calling Google.')]
class GreplioMarkReviewReplyManuallyPublishedCommand extends Command
{
    public function handle(ReviewReplyManualPublishService $manualPublishService, ReviewOriginalUrlService $originalUrlService): int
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
            ->with(['review', 'approvedByUser'])
            ->where('tenant_id', $tenant->id);

        if (filled($this->option('draft-id'))) {
            $query->whereKey((int) $this->option('draft-id'));
        }

        if (filled($this->option('review-id'))) {
            $query->where('review_id', (int) $this->option('review-id'));
        }

        $draft = $query->latest('id')->first();

        if ($draft === null) {
            $this->error('No matching review reply draft was found.');

            return self::FAILURE;
        }

        $hasOriginalReviewUrl = $draft->review !== null && $originalUrlService->hasSafeUrl($draft->review);

        if ((bool) $this->option('dry-run')) {
            $this->printSummary($draft, $hasOriginalReviewUrl, 'dry_run');

            return self::SUCCESS;
        }

        if ($draft->approvedByUser === null) {
            $this->error('The draft does not have an approving user.');

            return self::FAILURE;
        }

        try {
            $draft = $manualPublishService->markManuallyPublished($draft, $draft->approvedByUser, [
                'force' => (bool) $this->option('force'),
            ]);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->printSummary($draft, $hasOriginalReviewUrl, 'marked');
        $this->line('external_publish_attempted: no');

        return self::SUCCESS;
    }

    private function printSummary(ReviewReplyDraft $draft, bool $hasOriginalReviewUrl, string $status): void
    {
        $this->line('draft_id: '.$draft->id);
        $this->line('review_id: '.$draft->review_id);
        $this->line('status: '.$status);
        $this->line('draft_status: '.$draft->status);
        $this->line('publish_status: '.($draft->publish_status ?: ReviewReplyPublishStatus::NOT_READY));
        $this->line('original_review_url_present: '.($hasOriginalReviewUrl ? 'yes' : 'no'));
    }
}
