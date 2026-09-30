<?php

namespace App\Jobs\Greplio;

use App\Constants\MarketingApprovalMode;
use App\Constants\MarketingContentType;
use App\Constants\MarketingPostStatus;
use App\Models\MarketingContentPillar;
use App\Models\MarketingPost;
use App\Models\MarketingSetting;
use App\Services\Greplio\Marketing\MarketingAutomationPlanner;
use App\Services\Greplio\Marketing\MarketingBundleSocialService;
use App\Services\Greplio\Marketing\MarketingImageGenerator;
use App\Services\Greplio\Marketing\MarketingSocialContentGenerator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One autonomous social post for a due slot.
 */
class GenerateMarketingSocialPostJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public string $approvalMode = 'draft_for_review') {}

    public function handle(
        MarketingSocialContentGenerator $generator,
        MarketingImageGenerator $imageGenerator,
        MarketingBundleSocialService $publisher,
        MarketingAutomationPlanner $planner,
    ): void {
        $settings = MarketingSetting::current();

        if ($settings->automation_paused || ! $settings->social_automation_enabled) {
            return;
        }

        $pillar = $this->nextPillar($settings);
        $approvalMode = MarketingApprovalMode::tryFrom($this->approvalMode) ?? $settings->approvalMode();

        $post = MarketingPost::query()->create([
            'internal_title' => 'Autonomous social post — '.now()->toDateString(),
            'topic' => $pillar?->name,
            'content_pillar_id' => $pillar?->getKey(),
            'content_type' => MarketingContentType::EDUCATIONAL->value,
            'status' => MarketingPostStatus::DRAFT->value,
            'source' => 'automation',
            'target_platforms' => $settings->enabledPlatforms(),
            'prompt_snapshot' => ['pillar' => $pillar?->key],
        ]);

        $result = $generator->generate($post, ['pillar_key' => $pillar?->key]);

        if (! $result['ok']) {
            Log::warning('greplio.marketing.autonomous_social_failed', [
                'marketing_post_uuid' => $post->uuid,
                'error' => $result['error'],
            ]);

            return;
        }

        $post->refresh();

        if ($settings->social_image_generation) {
            $image = $imageGenerator->generate(
                $post,
                $post->prompt_snapshot['image_concept'] ?? null,
                $post->prompt_snapshot['image_alt_text'] ?? null,
            );

            if (! $image['ok']) {
                $post->forceFill(['failure_reason' => 'image_generation_failed'])->save();
            } else {
                $post->forceFill(['failure_reason' => null])->save();
            }
        }

        if ($approvalMode !== MarketingApprovalMode::AUTO_PUBLISH) {
            return;
        }

        $post->refresh()->forceFill([
            'scheduled_at' => $this->nextPublishMoment($settings),
            'approved_at' => now(),
            'status' => MarketingPostStatus::SCHEDULED->value,
        ])->save();

        $publisher->submit($post->refresh());
    }

    private function nextPillar(MarketingSetting $settings): ?MarketingContentPillar
    {
        $pillars = MarketingContentPillar::query()->enabled()->orderBy('sort')->get();

        if ($pillars->isEmpty()) {
            return null;
        }

        if (! $settings->social_pillar_rotation) {
            return $pillars->sortByDesc('weight')->first();
        }

        $lastPillarId = MarketingPost::query()
            ->whereNotNull('content_pillar_id')
            ->orderByDesc('id')
            ->value('content_pillar_id');

        $index = $pillars->search(static fn (MarketingContentPillar $pillar): bool => $pillar->getKey() === $lastPillarId);

        return $pillars[($index === false ? -1 : $index) + 1] ?? $pillars->first();
    }

    /**
     * The next preferred local publish moment strictly in the future, in UTC.
     */
    private function nextPublishMoment(MarketingSetting $settings): Carbon
    {
        $timezone = $settings->resolvedTimezone();
        $local = Carbon::now($timezone);
        $preferred = $local->clone()->setTimeFromTimeString((string) ($settings->social_preferred_time ?: '10:00'));

        if ($preferred->lessThanOrEqualTo($local)) {
            $preferred = $preferred->addDay();
        }

        return $preferred->utc();
    }

    public function failed(Throwable $exception): void
    {
        Log::error('greplio.marketing.autonomous_social_job_failed', [
            'reason' => $exception->getMessage(),
        ]);
    }
}
