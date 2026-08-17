<?php

namespace App\Services\Greplio\BundleSocial;

use App\Constants\LocationConnectionState;
use App\Constants\LocationStatus;
use App\Models\Tenant;
use App\Services\Greplio\LocationConnectionHealthService;

class SocialCoverageService
{
    public function __construct(
        private readonly LocationConnectionHealthService $healthService,
    ) {}

    /**
     * @return array{locations: int, counts: array<string, int>, rows: array<int, array<string, mixed>>}
     */
    public function forTenant(Tenant $tenant): array
    {
        $locations = $tenant->locations()
            ->where('status', LocationStatus::ACTIVE)
            ->orderBy('name')
            ->get();

        $healthRows = $this->healthService->forLocations($locations);

        $counts = [
            'locations' => $locations->count(),
            'connected' => 0,
            'read_only' => 0,
            'needs_attention' => 0,
            'needs_google_connection' => 0,
            'needs_location_mapping' => 0,
            'needs_reconnect' => 0,
        ];

        $rows = [];

        foreach ($healthRows as $health) {
            $state = $health['state'];
            $rows[] = [
                'location' => $health['location'],
                'state' => $state,
                'reviews' => $health['read_state'],
                'google' => $health['google_state'],
                'posting' => $health['posting_state'],
                'replies' => $health['replies_state'],
                'platforms' => [
                    'GOOGLE_BUSINESS' => $state,
                ],
            ];

            if ($state === LocationConnectionState::CONNECTED) {
                $counts['connected']++;
            }

            if ($state === LocationConnectionState::READ_ONLY) {
                $counts['read_only']++;
            }

            if (in_array($state, [
                LocationConnectionState::NEEDS_ATTENTION,
                LocationConnectionState::NEEDS_RECONNECT,
            ], true)) {
                $counts['needs_attention']++;
            }

            if ($state === LocationConnectionState::NEEDS_GOOGLE_CONNECTION) {
                $counts['needs_google_connection']++;
            }

            if ($state === LocationConnectionState::NEEDS_LOCATION_MAPPING) {
                $counts['needs_location_mapping']++;
            }

            if ($state === LocationConnectionState::NEEDS_RECONNECT) {
                $counts['needs_reconnect']++;
            }
        }

        return [
            'locations' => $counts['locations'],
            'counts' => $counts,
            'rows' => $rows,
        ];
    }
}
