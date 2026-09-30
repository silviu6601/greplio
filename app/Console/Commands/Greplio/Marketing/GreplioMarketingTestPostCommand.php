<?php

namespace App\Console\Commands\Greplio\Marketing;

use App\Constants\MarketingPostStatus;
use App\Models\MarketingPost;
use App\Models\MarketingSetting;
use App\Services\Greplio\Marketing\MarketingBundleSocialService;
use Illuminate\Console\Command;

/**
 * Explicit, manual publishing smoke test.
 *
 * Defaults to a remote DRAFT — it never publishes publicly unless the operator
 * passes --publish and the external write gate is enabled.
 */
class GreplioMarketingTestPostCommand extends Command
{
    protected $signature = 'greplio:marketing:test-post
        {--draft : Create a remote bundle.social draft only (default)}
        {--publish : Explicitly allow the remote post to be scheduled/published}';

    protected $description = 'Create a controlled bundle.social test post for the marketing team';

    public function handle(MarketingBundleSocialService $publisher): int
    {
        if (! $publisher->isConfigured()) {
            $this->error('bundle.social is not configured (API key + team id required).');

            return self::FAILURE;
        }

        $settings = MarketingSetting::current();

        $post = MarketingPost::query()->create([
            'internal_title' => 'Greplio marketing connectivity test',
            'topic' => 'Connectivity test',
            'status' => MarketingPostStatus::READY->value,
            'source' => 'manual',
            'target_platforms' => $settings->enabledPlatforms(),
            'core_copy' => 'Greplio marketing connectivity test. This post verifies that the Greplio marketing team can reach bundle.social.',
            'cta_text' => $settings->primary_cta,
            'cta_url' => $settings->primary_cta_url,
        ]);

        if ($this->option('publish')) {
            $post->forceFill(['scheduled_at' => now()->addHour()])->save();
        }

        $result = $publisher->submit($post);

        if (! $result['ok']) {
            $this->error('Test post failed: '.$result['error']);

            return self::FAILURE;
        }

        $this->info('Test post created remotely: '.$result['remoteId'].' (status '.$result['status'].').');

        return self::SUCCESS;
    }
}
