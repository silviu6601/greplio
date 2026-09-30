<?php

namespace App\Jobs\Greplio;

use App\Constants\MarketingApprovalMode;
use App\Models\MarketingContentPillar;
use App\Models\MarketingPost;
use App\Models\MarketingSetting;
use App\Services\Greplio\Marketing\MarketingBlogContentGenerator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class GenerateMarketingBlogPostJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public string $approvalMode = 'draft_for_review') {}

    public function handle(MarketingBlogContentGenerator $generator): void
    {
        $settings = MarketingSetting::current();

        if ($settings->automation_paused || ! $settings->blog_automation_enabled) {
            return;
        }

        $pillar = $this->nextPillar();
        $approvalMode = MarketingApprovalMode::tryFrom($this->approvalMode) ?? $settings->blogApprovalMode();

        $result = $generator->generate([
            'pillar_key' => $pillar?->key,
            'approval_mode' => $approvalMode->value,
            'generate_cover_image' => $settings->blog_cover_image,
        ]);

        if (! $result['ok']) {
            Log::warning('greplio.marketing.autonomous_blog_failed', [
                'error' => $result['error'],
            ]);
        }
    }

    private function nextPillar(): ?MarketingContentPillar
    {
        $lastBlogPostId = MarketingPost::query()
            ->where('source', 'blog_post')
            ->orderByDesc('id')
            ->value('content_pillar_id');

        $pillars = MarketingContentPillar::query()->enabled()->orderBy('sort')->get();

        if ($pillars->isEmpty()) {
            return null;
        }

        $index = $pillars->search(static fn (MarketingContentPillar $pillar): bool => $pillar->getKey() === $lastBlogPostId);

        return $pillars[($index === false ? -1 : $index) + 1] ?? $pillars->first();
    }

    public function failed(Throwable $exception): void
    {
        Log::error('greplio.marketing.autonomous_blog_job_failed', [
            'reason' => $exception->getMessage(),
        ]);
    }
}
