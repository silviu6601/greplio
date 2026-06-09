<?php

namespace App\Services\Greplio;

use App\Constants\TenancyPermissionConstants;
use App\Models\Invitation;
use App\Models\Location;
use App\Models\LocationTeamAssignment;
use App\Models\LocationUserAssignment;
use App\Models\PendingInvitationLocationAssignment;
use App\Models\Team;
use App\Models\User;
use App\Services\TeamService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Collection;

class PendingInvitationLocationAssignmentService
{
    public function __construct(
        private TenantPermissionService $tenantPermissionService,
        private TeamService $teamService,
    ) {}

    public function canManage(?User $user, $tenant): bool
    {
        if ($user === null || $tenant === null) {
            return false;
        }

        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
        );
    }

    public function storeForInvitation(Invitation $invitation, array $data, ?User $actor): void
    {
        if (! $this->canManage($actor, $invitation->tenant)) {
            return;
        }

        if ((bool) ($data['greplio_assign_all_locations'] ?? false)) {
            return;
        }

        $locationIds = $this->tenantLocationIds($invitation, $data['greplio_location_ids'] ?? []);
        $teamIds = config('app.teams_enabled', false)
            ? $this->tenantTeamIds($invitation, $data['greplio_team_ids'] ?? [])
            : collect();

        $defaults = [
            'tenant_id' => $invitation->tenant_id,
            'invitation_id' => $invitation->id,
            'assignment_role' => $data['greplio_assignment_role'] ?? null,
            'receives_alerts' => (bool) ($data['greplio_receives_alerts'] ?? true),
            'receives_tasks' => (bool) ($data['greplio_receives_tasks'] ?? true),
            'receives_reports' => (bool) ($data['greplio_receives_reports'] ?? false),
            'is_primary' => (bool) ($data['greplio_is_primary'] ?? false),
        ];

        foreach ($locationIds as $locationId) {
            PendingInvitationLocationAssignment::query()->updateOrCreate([
                'tenant_id' => $invitation->tenant_id,
                'invitation_id' => $invitation->id,
                'location_id' => $locationId,
            ], $defaults + [
                'location_id' => $locationId,
                'team_id' => null,
            ]);
        }

        foreach ($teamIds as $teamId) {
            PendingInvitationLocationAssignment::query()->updateOrCreate([
                'tenant_id' => $invitation->tenant_id,
                'invitation_id' => $invitation->id,
                'team_id' => $teamId,
            ], $defaults + [
                'location_id' => null,
                'team_id' => $teamId,
            ]);
        }
    }

    public function applyAcceptedInvitation(Invitation $invitation, User $user): void
    {
        $pendingAssignments = $invitation->pendingLocationAssignments()
            ->where('tenant_id', $invitation->tenant_id)
            ->get();

        foreach ($pendingAssignments as $pendingAssignment) {
            if ($pendingAssignment->location_id !== null) {
                $this->applyUserAssignment($invitation, $user, $pendingAssignment);
            }

            if (config('app.teams_enabled', false) && $pendingAssignment->team_id !== null) {
                $this->applyTeamAssignment($invitation, $user, $pendingAssignment);
            }
        }
    }

    private function applyUserAssignment(Invitation $invitation, User $user, PendingInvitationLocationAssignment $pendingAssignment): void
    {
        $locationExists = Location::query()
            ->where('tenant_id', $invitation->tenant_id)
            ->whereKey($pendingAssignment->location_id)
            ->exists();

        if (! $locationExists) {
            return;
        }

        LocationUserAssignment::query()->updateOrCreate([
            'tenant_id' => $invitation->tenant_id,
            'location_id' => $pendingAssignment->location_id,
            'user_id' => $user->id,
        ], [
            'assignment_role' => $pendingAssignment->assignment_role,
            'receives_alerts' => $pendingAssignment->receives_alerts,
            'receives_tasks' => $pendingAssignment->receives_tasks,
            'receives_reports' => $pendingAssignment->receives_reports,
            'is_primary' => $pendingAssignment->is_primary,
            'created_by_user_id' => $invitation->user_id,
        ]);
    }

    private function applyTeamAssignment(Invitation $invitation, User $user, PendingInvitationLocationAssignment $pendingAssignment): void
    {
        $team = Team::query()
            ->where('tenant_id', $invitation->tenant_id)
            ->whereKey($pendingAssignment->team_id)
            ->first();

        if ($team === null) {
            return;
        }

        $this->teamService->addUserToTeam($user, $team, $invitation->tenant);

        $team->locationAssignments()
            ->where('tenant_id', $invitation->tenant_id)
            ->get()
            ->each(function (LocationTeamAssignment $teamAssignment) use ($invitation, $user, $pendingAssignment): void {
                LocationUserAssignment::query()->updateOrCreate([
                    'tenant_id' => $invitation->tenant_id,
                    'location_id' => $teamAssignment->location_id,
                    'user_id' => $user->id,
                ], [
                    'assignment_role' => $pendingAssignment->assignment_role ?? $teamAssignment->assignment_role,
                    'receives_alerts' => $pendingAssignment->receives_alerts,
                    'receives_tasks' => $pendingAssignment->receives_tasks,
                    'receives_reports' => $pendingAssignment->receives_reports,
                    'is_primary' => $pendingAssignment->is_primary,
                    'created_by_user_id' => $invitation->user_id,
                ]);
            });
    }

    private function tenantLocationIds(Invitation $invitation, array $locationIds): Collection
    {
        return Location::query()
            ->where('tenant_id', $invitation->tenant_id)
            ->whereIn('id', $locationIds)
            ->pluck('id')
            ->map(fn (int|string $locationId): int => (int) $locationId)
            ->values();
    }

    private function tenantTeamIds(Invitation $invitation, array $teamIds): Collection
    {
        return Team::query()
            ->where('tenant_id', $invitation->tenant_id)
            ->whereIn('id', $teamIds)
            ->pluck('id')
            ->map(fn (int|string $teamId): int => (int) $teamId)
            ->values();
    }
}
