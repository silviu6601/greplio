<?php

namespace App\Console\Commands;

use App\Jobs\RunWeeklyManagerCycle;
use App\Models\Location;
use App\Models\ProviderPurchase;
use App\Services\ContinuousIntelligence\QaLocations;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\ManagedLocationEntitlementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Free recovery of paid tasks the provider has since completed. Reading a finished task costs
 * nothing; only submissions are billed, and the purchase ledger already recorded them.
 */
class RecoverDataForSeoTasks extends Command
{
    protected $signature = 'dataforseo:recover-tasks {--limit=200}';

    protected $description = 'Fetch completed results for queued provider tasks and progress their collection cycles. Buys nothing.';

    public function handle(DataForSeoClient $client): int
    {
        if (! $client->isConfigured()) {
            $this->warn('Provider credentials are missing.');

            return self::SUCCESS;
        }

        $rows = ProviderPurchase::query()
            ->whereIn('status', ['submitted', 'failed', 'abandoned'])
            ->whereNotNull('task_id')
            ->where('endpoint', 'like', '%task_post')
            ->orderBy('id')
            ->limit(max(1, min(1000, (int) $this->option('limit'))))
            ->get();

        $completed = 0;
        $failed = 0;
        $pending = 0;
        $locations = [];

        foreach ($rows as $row) {
            $result = $client->recoverTask($row);
            match ($result['state']) {
                'completed' => $completed++,
                'failed' => $failed++,
                default => $pending++,
            };

            if ($result['state'] === 'completed' && filled($row->business)) {
                foreach ($this->locationsForBusiness((string) $row->business) as $locationId) {
                    $locations[$locationId] = true;
                }
            }
        }

        foreach (array_keys($locations) as $locationId) {
            $location = Location::query()->find((int) $locationId);
            if (! $location instanceof Location) {
                continue;
            }
            // Only entitled or QA locations progress automatically; recovered results stay in the
            // ledger for the next authorized or scheduled cycle of any other connected business.
            if (! app(QaLocations::class)->includes((int) $locationId) && ! app(ManagedLocationEntitlementService::class)->isEntitled($location)) {
                continue;
            }
            RunWeeklyManagerCycle::dispatch((int) $locationId, 'scheduled')->onQueue('default');
        }

        $this->info(sprintf('Recovered %d completed, %d failed, %d still pending; queued %d location cycle(s).', $completed, $failed, $pending, count($locations)));
        Log::info('DataForSEO task recovery finished.', compact('completed', 'failed', 'pending'));

        return self::SUCCESS;
    }

    /** @return array<int, int> */
    private function locationsForBusiness(string $placeId): array
    {
        return Location::query()
            ->whereHas('profileSnapshots', fn ($query) => $query->where('normalized->metadata->placeId', $placeId))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }
}
