<?php

namespace App\Services\Greplio\BundleSocial;

use App\Models\Location;
use App\Models\SocialWorkspace;
use Illuminate\Support\Facades\DB;

class BundleSocialWorkspaceResolver
{
    public function __construct(
        private readonly SocialWorkspaceService $workspaceService,
        private readonly BundleSocialClientInterface $client,
        private readonly SocialAuditLogger $auditLogger,
    ) {}

    public function forLocation(Location $location): SocialWorkspace
    {
        return DB::transaction(function () use ($location): SocialWorkspace {
            $workspace = $this->workspaceService->ensurePrimaryWorkspace($location);

            if (! $this->looksLikeFakeTeamId($workspace->external_team_id)) {
                return $workspace;
            }

            return $this->repairFakeWorkspace($workspace);
        });
    }

    private function repairFakeWorkspace(SocialWorkspace $workspace): SocialWorkspace
    {
        $team = $this->client->createTeam([
            'name' => ($workspace->getAttribute('name') ?: 'Greplio '.($workspace->location()->first()?->getAttribute('name') ?? 'Location')),
        ]);

        $workspace->update([
            'external_team_id' => $team['id'],
            'status' => 'active',
            'metadata' => array_merge($workspace->metadata ?? [], [
                'team' => $team,
                'source' => 'bundle_social_workspace_repair',
                'repaired_from_team_id' => 'team_0001',
            ]),
        ]);

        $this->auditLogger->record(
            $workspace->tenant,
            'social.workspace.repaired',
            auth()->user(),
            $workspace,
            [
                'location_id' => $workspace->location_id,
                'previous_team_id' => 'team_0001',
                'new_team_id' => $team['id'],
            ],
        );

        return $workspace->refresh();
    }

    private function looksLikeFakeTeamId(?string $teamId): bool
    {
        return is_string($teamId) && preg_match('/^team_\d+$/', $teamId) === 1;
    }
}
