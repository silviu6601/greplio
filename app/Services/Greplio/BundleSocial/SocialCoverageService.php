<?php

namespace App\Services\Greplio\BundleSocial;

use App\Constants\SocialPlatform;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\Tenant;

class SocialCoverageService
{
    /**
     * @return array{locations: int, counts: array<string, int>, rows: array<int, array<string, mixed>>}
     */
    public function forTenant(Tenant $tenant): array
    {
        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->orderBy('name')
            ->get();

        $bindings = LocationSocialDestination::query()
            ->with('connection')
            ->where('tenant_id', $tenant->id)
            ->get()
            ->groupBy(fn (LocationSocialDestination $binding): string => $binding->location_id.'|'.$binding->provider);

        $counts = [
            'locations' => $locations->count(),
            SocialPlatform::GOOGLE_BUSINESS => 0,
            SocialPlatform::FACEBOOK => 0,
            'needs_attention' => 0,
        ];

        $rows = [];

        foreach ($locations as $location) {
            $row = [
                'location' => $location,
                'platforms' => [],
            ];

            foreach (SocialPlatform::supported() as $platform) {
                $binding = $bindings->get($location->id.'|'.$platform)?->first();

                $state = $this->customerState($binding);
                $row['platforms'][$platform] = $state;

                if ($state === 'connected') {
                    $counts[$platform]++;
                }

                if (in_array($state, ['needs_attention', 'reconnect_required'], true)) {
                    $counts['needs_attention']++;
                }
            }

            $rows[] = $row;
        }

        return [
            'locations' => $counts['locations'],
            'counts' => $counts,
            'rows' => $rows,
        ];
    }

    private function customerState(?object $binding): string
    {
        if ($binding === null) {
            return 'needs_setup';
        }

        $connection = $binding->connection;

        return match (true) {
            $connection?->status === 'disconnected' => 'reconnect_required',
            $connection?->status === 'needs_attention' => 'needs_attention',
            $binding->status === 'verified' => 'connected',
            $binding->status === 'candidate' || $binding->status === 'mapped' => 'choose_location',
            default => 'needs_setup',
        };
    }
}
