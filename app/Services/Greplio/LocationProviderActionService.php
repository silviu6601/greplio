<?php

namespace App\Services\Greplio;

use App\Constants\LocationConnectionState;
use App\Models\Location;

class LocationProviderActionService
{
    public function __construct(
        private readonly LocationConnectionHealthService $healthService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forLocation(Location $location): array
    {
        $health = $this->healthService->forLocation($location);

        return [
            'health' => $health,
            'actions' => $this->actions($health),
            'primary_action' => $this->primaryAction($health),
        ];
    }

    /**
     * @param  array<string, mixed>  $health
     * @return array<int, array<string, string>>
     */
    private function actions(array $health): array
    {
        return match ($health['state']) {
            LocationConnectionState::NEEDS_GOOGLE_CONNECTION, LocationConnectionState::READ_ONLY => [
                ['key' => 'connect_google', 'label' => 'Connect Google Business'],
            ],
            LocationConnectionState::NEEDS_RECONNECT => [
                ['key' => 'reconnect_google', 'label' => 'Reconnect Google'],
            ],
            LocationConnectionState::NEEDS_LOCATION_MAPPING => [
                ['key' => 'choose_profile', 'label' => 'Choose Business Profile'],
            ],
            LocationConnectionState::NEEDS_ATTENTION => [
                ['key' => 'review_setup', 'label' => 'Review setup problem'],
            ],
            default => [
                ['key' => 'change_profile', 'label' => 'Change Business Profile'],
            ],
        };
    }

    /**
     * @param  array<string, mixed>  $health
     * @return array<string, string>
     */
    private function primaryAction(array $health): array
    {
        return $this->actions($health)[0];
    }
}
