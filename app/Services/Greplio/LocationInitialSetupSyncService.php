<?php

namespace App\Services\Greplio;

use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Jobs\Greplio\BootstrapLocationMonitoringJob;
use App\Jobs\Greplio\DiscoverLocationSeoEventsJob;
use App\Jobs\Greplio\GenerateLocationSeoSuggestionsJob;
use App\Jobs\Greplio\SyncLocationSeoDataJob;
use App\Models\Location;
use App\Models\LocationInitialSetupSyncRun;
use Illuminate\Support\Facades\Cache;

class LocationInitialSetupSyncService
{
    public function plan(Location $location): array
    {
        $readiness = app(LocationSetupReadinessService::class)->check($location);

        if ($readiness['overall'] === 'needs_setup') {
            return [
                'location_name' => $location->name,
                'can_start' => false,
                'blocking_issues' => array_values(array_filter($readiness['checks'], fn ($c) => $c['blocking'])),
                'steps' => [],
            ];
        }

        $hasGoogle = $location->externalLocationIdentities()->where('provider_slug', 'google')->exists();
        $identityId = $location->externalLocationIdentities()->where('provider_slug', 'google')->value('id');

        $steps = [
            $this->step('review_sync', 'Review sync', $hasGoogle, 'DataForSEO review sync can be started.', 'No Google identity.'),
            $this->step('business_profile_sync', 'Business profile sync', $hasGoogle, 'DataForSEO profile snapshot can be started.', 'No Google identity.'),
            $this->step('business_updates_sync', 'Business updates sync', $hasGoogle, 'DataForSEO posts snapshot can be started.', 'No Google identity.'),
            $this->step('review_replies', 'AI review replies', false, 'Skipped — reply generation runs after reviews are synced.', ''),
            $this->step('risk_alerts', 'Risk alerts', false, 'Skipped — risk alerts run after reviews are synced.', ''),
            $this->step('qr_asset', 'QR review asset', filled($location->name), 'QR assets can be generated.', 'Location name is required.'),
            $this->step('seo_suggestions', 'SEO suggestions', filled($location->name) && (filled($location->city) || filled($location->state)), 'Local SEO suggestions can be generated.', 'Requires city or state context.'),
            $this->step('event_posts', 'Event posts', filled($location->name) && (filled($location->city) || filled($location->state) || filled($location->country)), 'Event post drafts can be generated.', 'Requires city or region context.'),
        ];

        $queued = array_values(array_filter($steps, fn ($s) => $s['status'] === 'ready_to_queue'));

        return [
            'location_name' => $location->name,
            'can_start' => true,
            'blocking_issues' => [],
            'steps' => $steps,
            'summary' => [
                'ready_to_queue' => count($queued),
            ],
            '_google' => $hasGoogle,
            '_identity_id' => $identityId,
        ];
    }

    public function dispatch(Location $location, string $triggerSource = 'manual'): array
    {
        $plan = $this->plan($location);

        if (! $plan['can_start']) {
            $this->recordRun($location, 'blocked', $triggerSource, 0, 0, 0, $plan['blocking_issues']);

            return [
                'started' => false,
                'dispatched' => 0,
                'skipped' => 0,
                'duplicate_skipped' => 0,
                'blocking_issues' => $plan['blocking_issues'],
            ];
        }

        $hasGoogle = $plan['_google'];
        $identityId = $plan['_identity_id'];
        $dispatched = 0;
        $dupSkipped = 0;

        // Duplicate protection: prevent re-dispatching within 15 minutes
        $reviewKey = "initial_setup_review_sync_{$location->id}";
        $profileKey = "initial_setup_profile_sync_{$location->id}";

        if ($hasGoogle) {
            if (! Cache::has($reviewKey)) {
                DataForSeoReviewSyncJob::dispatch($location->id, $identityId);
                Cache::put($reviewKey, true, now()->addMinutes(15));
                $dispatched++;
            } else {
                $dupSkipped++;
            }

            if (! Cache::has($profileKey)) {
                DataForSeoBusinessProfileSyncJob::dispatch($location->id, $identityId);
                Cache::put($profileKey, true, now()->addMinutes(15));
                $dispatched++;
            } else {
                $dupSkipped++;
            }
        }

        // Additional safe setup jobs
        $extraKeys = [
            'seo_data' => "initial_setup_seo_data_{$location->id}",
            'seo_suggestions' => "initial_setup_seo_suggestions_{$location->id}",
            'seo_events' => "initial_setup_seo_events_{$location->id}",
            'monitoring' => "initial_setup_monitoring_{$location->id}",
        ];

        if (! Cache::has($extraKeys['seo_data'])) {
            SyncLocationSeoDataJob::dispatch($location->tenant_id, $location->id);
            Cache::put($extraKeys['seo_data'], true, now()->addMinutes(15));
            $dispatched++;
        } else {
            $dupSkipped++;
        }
        if (! Cache::has($extraKeys['seo_suggestions'])) {
            GenerateLocationSeoSuggestionsJob::dispatch($location->tenant_id, $location->id);
            Cache::put($extraKeys['seo_suggestions'], true, now()->addMinutes(15));
            $dispatched++;
        } else {
            $dupSkipped++;
        }
        if (! Cache::has($extraKeys['seo_events'])) {
            DiscoverLocationSeoEventsJob::dispatch($location->tenant_id, $location->id);
            Cache::put($extraKeys['seo_events'], true, now()->addMinutes(15));
            $dispatched++;
        } else {
            $dupSkipped++;
        }
        if (! Cache::has($extraKeys['monitoring'])) {
            BootstrapLocationMonitoringJob::dispatch($location->tenant_id, $location->id);
            Cache::put($extraKeys['monitoring'], true, now()->addMinutes(15));
            $dispatched++;
        } else {
            $dupSkipped++;
        }
        $this->recordRun($location, 'dispatched', $triggerSource, $dispatched, 6, $dupSkipped);

        return [
            'started' => true,
            'dispatched' => $dispatched,
            'skipped' => 2,
            'duplicate_skipped' => $dupSkipped,
            'blocking_issues' => [],
            'note' => $hasGoogle
                ? 'Review sync and business profile sync jobs dispatched. Other steps run automatically after sync completes.'
                : 'No Google identity — review and profile sync skipped.',
        ];
    }

    private function recordRun(Location $location, string $status, string $triggerSource, int $dispatched, int $skipped, int $dupSkipped, array $blockingIssues = [], ?string $warning = null): void
    {
        try {
            LocationInitialSetupSyncRun::create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'trigger_source' => $triggerSource,
                'status' => $status,
                'dry_run' => false,
                'dispatched_count' => $dispatched,
                'skipped_count' => $skipped,
                'duplicate_skipped_count' => $dupSkipped,
                'blocking_issues' => $blockingIssues,
                'warnings' => $warning ? [$warning] : null,
            ]);
        } catch (\Throwable) {
            // Logging failure must not break location creation
        }
    }

    private function step(string $key, string $label, bool $ready, string $readyReason, string $skipReason): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'status' => $ready ? 'ready_to_queue' : 'skipped',
            'reason' => $ready ? $readyReason : $skipReason,
        ];
    }
}
