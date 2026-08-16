<?php

namespace App\Services\Greplio\BundleSocial;

use App\Models\Location;
use App\Models\SocialConnection;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Throwable;

class SocialWorkspaceResetService
{
    public function __construct(
        private readonly BundleSocialClientInterface $client,
        private readonly SocialAuditLogger $auditLogger,
    ) {}

    /**
     * @return array{location_id: int, disconnected: int, deleted_workspaces: int, errors: array<int, string>}
     */
    public function resetLocation(Location $location): array
    {
        return DB::transaction(function () use ($location): array {
            $workspaces = SocialWorkspace::query()
                ->where('location_id', $location->id)
                ->get();

            $disconnected = 0;
            $errors = [];

            foreach ($workspaces as $workspace) {
                $connections = SocialConnection::query()
                    ->where('social_workspace_id', $workspace->id)
                    ->get();

                foreach ($connections as $connection) {
                    try {
                        $this->client->disconnect([
                            'type' => $connection->provider,
                            'teamId' => $workspace->external_team_id,
                        ]);
                        $disconnected++;
                    } catch (Throwable $exception) {
                        $errors[] = $connection->provider.': '.$exception->getMessage();
                    }
                }
            }

            $deleted = SocialWorkspace::query()
                ->where('location_id', $location->id)
                ->delete();

            $this->auditLogger->record(
                $location->tenant,
                'social.reset.location.completed',
                auth()->user(),
                $location,
                [
                    'location_id' => $location->id,
                    'deleted_workspaces' => $deleted,
                    'disconnected' => $disconnected,
                ],
            );

            return [
                'location_id' => $location->id,
                'disconnected' => $disconnected,
                'deleted_workspaces' => $deleted,
                'errors' => $errors,
            ];
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function resetTenant(Tenant $tenant): array
    {
        return $tenant->locations()
            ->orderBy('id')
            ->get()
            ->map(fn (Location $location): array => $this->resetLocation($location))
            ->all();
    }
}
