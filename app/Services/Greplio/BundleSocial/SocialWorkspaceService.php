<?php

namespace App\Services\Greplio\BundleSocial;

use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Models\Location;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

class SocialWorkspaceService
{
    public function __construct(
        private readonly BundleSocialClientInterface $client,
        private readonly SocialAuditLogger $auditLogger,
    ) {}

    public function ensurePrimaryWorkspace(Location $location): SocialWorkspace
    {
        return DB::transaction(function () use ($location): SocialWorkspace {
            $workspace = SocialWorkspace::query()
                ->where('location_id', $location->id)
                ->where('provider_slug', SocialProvider::BUNDLE_SOCIAL)
                ->where('role', SocialWorkspaceRole::PRIMARY)
                ->lockForUpdate()
                ->first();

            if ($workspace !== null) {
                if ($workspace->external_team_id === null) {
                    $team = $this->client->createTeam([
                        'name' => $this->teamName($location),
                    ]);
                    $workspace->update([
                        'external_team_id' => $team['id'],
                        'status' => SocialWorkspaceStatus::ACTIVE,
                        'name' => $team['name'] ?? $workspace->name,
                        'metadata' => array_merge($workspace->metadata ?? [], [
                            'team' => $team,
                        ]),
                    ]);
                }

                return $workspace;
            }

            $team = $this->client->createTeam([
                'name' => $this->teamName($location),
            ]);

            $workspace = SocialWorkspace::query()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'provider_slug' => SocialProvider::BUNDLE_SOCIAL,
                'external_team_id' => $team['id'],
                'role' => SocialWorkspaceRole::PRIMARY,
                'status' => SocialWorkspaceStatus::ACTIVE,
                'name' => $team['name'] ?? $this->teamName($location),
                'metadata' => [
                    'team' => $team,
                    'source' => 'phase_b_ensure_primary',
                ],
            ]);

            $this->auditLogger->record(
                $location->tenant,
                'social.workspace.created',
                auth()->user(),
                $workspace,
                [
                    'provider_team_id' => $team['id'],
                    'location_id' => $location->id,
                ],
            );

            return $workspace;
        });
    }

    /**
     * @return array<int, SocialWorkspace>
     */
    public function ensureForTenant(Tenant $tenant, int $limit = 1000): array
    {
        $locations = $tenant->locations()
            ->where('status', 'active')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $created = [];

        foreach ($locations as $location) {
            $created[] = $this->ensurePrimaryWorkspace($location);
        }

        return $created;
    }

    private function teamName(Location $location): string
    {
        return substr('Greplio - '.$location->name, 0, 80);
    }
}
