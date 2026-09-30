<?php

namespace App\Console\Commands\Greplio\Marketing;

use App\Models\MarketingPost;
use App\Services\Greplio\Marketing\MarketingBundleSocialService;
use Illuminate\Console\Command;

class GreplioMarketingSyncSocialCommand extends Command
{
    protected $signature = 'greplio:marketing:sync-social';

    protected $description = 'Sync connected marketing social accounts and reconcile remote post state';

    public function handle(MarketingBundleSocialService $service): int
    {
        $accounts = $service->syncAccounts();

        if (! $accounts['ok']) {
            $this->error('Account sync failed: '.$accounts['error']);

            return self::FAILURE;
        }

        $this->info('Synced '.$accounts['synced'].' connected account(s).');

        $post = MarketingPost::query()
            ->whereNotNull('bundle_post_id')
            ->whereIn('status', ['scheduled', 'publishing', 'needs_attention', 'failed'])
            ->orderByDesc('id')
            ->first();

        if ($post !== null) {
            $reconcile = $service->reconcile($post);
            $this->line('Reconciled '.$post->uuid.' → '.$reconcile['status']);
        }

        return self::SUCCESS;
    }
}
