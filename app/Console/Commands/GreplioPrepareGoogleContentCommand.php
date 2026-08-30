<?php

namespace App\Console\Commands;

use App\Jobs\Greplio\PrepareGoogleContentForLocationJob;
use App\Models\Location;
use App\Services\Greplio\GoogleContentManagerService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class GreplioPrepareGoogleContentCommand extends Command
{
    protected $signature = 'greplio:prepare-google-content
        {--tenant-id= : Tenant id}
        {--location-id= : Location id}
        {--all-tenants : Process all tenants}
        {--dry-run : Evaluate and report without preparing}
        {--no-ai : Create drafts without AI copy/image generation}';

    protected $description = 'Greplio Content Manager: prepare grounded Google post drafts for locations that need fresh content.';

    public function handle(GoogleContentManagerService $service): int
    {
        if (! ((bool) $this->option('all-tenants') || filled($this->option('tenant-id')))) {
            $this->error('Provide --tenant-id or --all-tenants.');

            return self::FAILURE;
        }

        $allowAi = ! (bool) $this->option('no-ai');
        $dryRun = (bool) $this->option('dry-run');

        $counts = [
            'locations_checked' => 0,
            'eligible' => 0,
            'prepared' => 0,
            'blocked' => [],
            'skipped' => [],
            'post_ids' => [],
            'text_ai_calls' => 0,
            'image_ai_calls' => 0,
        ];

        $this->locations()->chunkById(50, function ($locations) use (&$counts, $service, $allowAi, $dryRun): void {
            foreach ($locations as $location) {
                $counts['locations_checked']++;
                $decision = $service->needsContent($location);

                if (! $decision['needed']) {
                    $counts['skipped'][(string) $location->id] = $decision['reason'];

                    continue;
                }

                $counts['eligible']++;

                if ($dryRun) {
                    $candidate = $service->bestCandidate($location);
                    $counts['blocked'][(string) $location->id] = $candidate === null ? 'no_safe_content_candidate' : 'dry_run_candidate:'.$candidate->id;

                    continue;
                }

                PrepareGoogleContentForLocationJob::dispatch(
                    (int) $location->tenant_id,
                    (int) $location->id,
                    $allowAi,
                );

                $counts['prepared']++;
            }
        });

        $this->line(json_encode($counts, JSON_PRETTY_PRINT));
        $this->line(sprintf(
            'locations_checked=%d eligible=%d prepared=%d text_ai_calls=%d image_ai_calls=%d',
            $counts['locations_checked'],
            $counts['eligible'],
            $counts['prepared'],
            $counts['text_ai_calls'],
            $counts['image_ai_calls'],
        ));

        return self::SUCCESS;
    }

    private function locations(): Builder
    {
        return Location::query()
            ->when(! $this->option('all-tenants'), fn (Builder $query): Builder => $query->where('tenant_id', (int) $this->option('tenant-id')))
            ->when(filled($this->option('location-id')), fn (Builder $query): Builder => $query->where('id', (int) $this->option('location-id')));
    }
}
