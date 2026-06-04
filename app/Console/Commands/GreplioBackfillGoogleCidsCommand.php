<?php

namespace App\Console\Commands;

use App\Services\Greplio\GoogleMapsCidService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;

#[Signature('greplio:backfill-google-cids {--tenant-id= : Restrict repair to one tenant id}')]
#[Description('Backfill missing Google numeric CIDs from stored Google Maps URLs.')]
class GreplioBackfillGoogleCidsCommand extends Command implements Isolatable
{
    public function handle(GoogleMapsCidService $googleMapsCidService): int
    {
        $tenantId = filled($this->option('tenant-id')) ? (int) $this->option('tenant-id') : null;
        $counts = $googleMapsCidService->backfillMissingIdentityCids($tenantId);

        $this->info(sprintf(
            'Checked %d locations and updated %d Google profile IDs.',
            $counts['locations_checked'],
            $counts['identities_updated'],
        ));

        return self::SUCCESS;
    }
}
