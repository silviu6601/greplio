<?php

namespace App\Services\Greplio;

use App\Constants\LocationOnboardingStage;
use App\Models\Location;
use App\Models\Tenant;

class LocationOnboardingProgressService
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
        $completed = $this->completedStages($health);

        return [
            'location_id' => $location->id,
            'stages' => $this->stages($completed),
            'completed' => count($completed),
            'total' => count(LocationOnboardingStage::ORDERED),
            'percent' => (int) round((count($completed) / count(LocationOnboardingStage::ORDERED)) * 100),
            'next_stage' => $this->nextStage($completed),
            'next_action' => $this->nextAction($completed),
            'health' => $health,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function forTenant(Tenant $tenant): array
    {
        $health = $this->healthService->forTenant($tenant);
        $rows = collect($health['rows'])->map(function (array $row): array {
            $completed = $this->completedStages($row);

            return [
                'location_id' => $row['location_id'],
                'completed' => count($completed),
                'total' => count(LocationOnboardingStage::ORDERED),
                'next_stage' => $this->nextStage($completed),
                'next_action' => $this->nextAction($completed),
                'health' => $row,
            ];
        });

        return [
            'locations' => $health['locations'],
            'rows' => $rows->values()->all(),
            'connected' => $health['connected'],
            'read_only' => $health['read_only'],
            'needs_attention' => $health['needs_attention'],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function stages(array $completed): array
    {
        return collect(LocationOnboardingStage::ORDERED)
            ->map(fn (string $stage): array => [
                'key' => $stage,
                'label' => $this->stageLabel($stage),
                'completed' => in_array($stage, $completed, true),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function completedStages(array $health): array
    {
        $completed = [LocationOnboardingStage::LOCATION_CREATED];

        if ($health['read_ready']) {
            $completed[] = LocationOnboardingStage::READ_PROFILE_DISCOVERED;
        }

        if ($health['read_ready'] || $health['initial_sync_running']) {
            $completed[] = LocationOnboardingStage::READ_SYNC_STARTED;
        }

        if ($health['google_connected']) {
            $completed[] = LocationOnboardingStage::GOOGLE_CONNECTION_REQUIRED;
            $completed[] = LocationOnboardingStage::GOOGLE_CONNECTED;
        }

        if ($health['destination_mapped'] || $health['destination_verified']) {
            $completed[] = LocationOnboardingStage::GBP_DESTINATION_MAPPING_REQUIRED;
        }

        if ($health['destination_verified']) {
            $completed[] = LocationOnboardingStage::GBP_DESTINATION_VERIFIED;
        }

        if ($health['initial_sync_running'] || $health['read_ready']) {
            $completed[] = LocationOnboardingStage::INITIAL_SYNC_RUNNING;
        }

        if ($health['state'] === 'connected') {
            $completed[] = LocationOnboardingStage::READY;
        }

        return $completed;
    }

    /**
     * @param  array<int, string>  $completed
     */
    private function nextStage(array $completed): string
    {
        return collect(LocationOnboardingStage::ORDERED)
            ->first(fn (string $stage): bool => ! in_array($stage, $completed, true))
            ?? LocationOnboardingStage::READY;
    }

    /**
     * @param  array<int, string>  $completed
     * @return array{key: string, label: string}
     */
    private function nextAction(array $completed): array
    {
        $stage = $this->nextStage($completed);

        return [
            'key' => $stage,
            'label' => $this->stageLabel($stage),
        ];
    }

    private function stageLabel(string $stage): string
    {
        return match ($stage) {
            LocationOnboardingStage::LOCATION_CREATED => 'Location created',
            LocationOnboardingStage::READ_PROFILE_DISCOVERED => 'Business profile discovered',
            LocationOnboardingStage::READ_SYNC_STARTED => 'Reviews and profile sync started',
            LocationOnboardingStage::GOOGLE_CONNECTION_REQUIRED => 'Connect Google Business',
            LocationOnboardingStage::GOOGLE_CONNECTED => 'Google connected',
            LocationOnboardingStage::GBP_DESTINATION_MAPPING_REQUIRED => 'Choose Business Profile',
            LocationOnboardingStage::GBP_DESTINATION_VERIFIED => 'Business Profile verified',
            LocationOnboardingStage::INITIAL_SYNC_RUNNING => 'Initial sync running',
            LocationOnboardingStage::READY => 'Ready',
            default => 'Setup',
        };
    }
}
