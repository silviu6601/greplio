<?php

namespace App\Services\Greplio;

use App\Models\Location;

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

        $steps = [
            [
                'key' => 'review_sync',
                'label' => 'Review sync',
                'status' => $hasGoogle ? 'ready_to_queue' : 'skipped',
                'reason' => $hasGoogle ? 'DataForSEO review sync can be started.' : 'No Google identity.',
            ],
            [
                'key' => 'business_profile_sync',
                'label' => 'Business profile sync',
                'status' => $hasGoogle ? 'ready_to_queue' : 'skipped',
                'reason' => $hasGoogle ? 'DataForSEO profile snapshot can be started.' : 'No Google identity.',
            ],
            [
                'key' => 'business_updates_sync',
                'label' => 'Business updates sync',
                'status' => $hasGoogle ? 'ready_to_queue' : 'skipped',
                'reason' => $hasGoogle ? 'DataForSEO posts snapshot can be started.' : 'No Google identity.',
            ],
            [
                'key' => 'review_replies',
                'label' => 'AI review replies',
                'status' => $hasGoogle ? 'ready_after_sync' : 'skipped',
                'reason' => $hasGoogle ? 'Reply drafts can be generated after review sync completes.' : 'No Google identity.',
            ],
            [
                'key' => 'risk_alerts',
                'label' => 'Risk alerts',
                'status' => $hasGoogle ? 'ready_after_sync' : 'skipped',
                'reason' => $hasGoogle ? 'Risk alerts can be checked after review sync completes.' : 'No Google identity.',
            ],
            [
                'key' => 'qr_asset',
                'label' => 'QR review asset',
                'status' => filled($location->name) ? 'ready_to_queue' : 'skipped',
                'reason' => filled($location->name) ? 'QR assets can be generated.' : 'Location name is required.',
            ],
            [
                'key' => 'seo_suggestions',
                'label' => 'SEO suggestions',
                'status' => (filled($location->name) && (filled($location->city) || filled($location->state))) ? 'ready_to_queue' : 'skipped',
                'reason' => 'Local SEO suggestions can be generated.',
            ],
            [
                'key' => 'event_posts',
                'label' => 'Event posts',
                'status' => (filled($location->name) && (filled($location->city) || filled($location->state) || filled($location->country))) ? 'ready_to_queue' : 'skipped',
                'reason' => 'Event post draft generation can be started.',
            ],
        ];

        $queued = array_values(array_filter($steps, fn ($s) => $s['status'] === 'ready_to_queue'));
        $afterSync = array_values(array_filter($steps, fn ($s) => $s['status'] === 'ready_after_sync'));
        $skipped = array_values(array_filter($steps, fn ($s) => $s['status'] === 'skipped'));

        return [
            'location_name' => $location->name,
            'can_start' => true,
            'blocking_issues' => [],
            'steps' => $steps,
            'summary' => [
                'ready_to_queue' => count($queued),
                'ready_after_sync' => count($afterSync),
                'skipped' => count($skipped),
            ],
        ];
    }
}
