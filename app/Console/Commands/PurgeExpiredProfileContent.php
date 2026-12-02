<?php

namespace App\Console\Commands;

use App\Services\ProfileOptimization\ProfileRetentionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('profile-optimization:purge-expired')]
#[Description('Purge expired provider profile content and stale optimization proposals.')]
class PurgeExpiredProfileContent extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(ProfileRetentionService $retention): int
    {
        $result = $retention->purgeExpired();
        $this->line("Purged {$result['snapshots']} snapshot(s), {$result['audits']} audit(s), {$result['facts']} provider fact(s) and expired {$result['actions']} proposal(s).");

        return self::SUCCESS;
    }
}
