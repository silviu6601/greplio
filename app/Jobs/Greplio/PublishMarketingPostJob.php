<?php

namespace App\Jobs\Greplio;

use App\Constants\MarketingPostStatus;
use App\Models\MarketingPost;
use App\Services\Greplio\Marketing\MarketingBundleSocialService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

class PublishMarketingPostJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $marketingPostId) {}

    public function handle(MarketingBundleSocialService $publisher): void
    {
        $post = MarketingPost::query()->find($this->marketingPostId);

        if ($post === null || in_array($post->status, [
            MarketingPostStatus::CANCELLED->value,
            MarketingPostStatus::PUBLISHED->value,
        ], true)) {
            return;
        }

        $lock = Cache::lock('marketing:publish:'.$post->referenceKey(), 120);

        if (! $lock->get()) {
            return;
        }

        try {
            $publisher->submit($post);
        } finally {
            $lock->release();
        }
    }
}
