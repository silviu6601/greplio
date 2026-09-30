<?php

namespace App\Jobs\Greplio;

use App\Services\Greplio\Marketing\MarketingBundleSocialService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SyncMarketingSocialAccountsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function handle(MarketingBundleSocialService $service): void
    {
        $service->syncAccounts();
    }
}
