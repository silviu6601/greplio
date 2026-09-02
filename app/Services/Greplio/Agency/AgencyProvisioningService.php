<?php

namespace App\Services\Greplio\Agency;

use App\Constants\AgencyAuditEventType;
use App\Constants\AgencyRole;
use App\Models\AgencyAccount;
use App\Models\AgencyUserAssignment;
use App\Models\User;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Step 18A — self-service agency provisioning for an existing Greplio user.
 *
 * Reuses the same user identity (no second login), creates the agency
 * account, assigns the owner role, and records the lifecycle audit event.
 * Capacity/white-label defaults come from configuration; no paid status is
 * invented. Agency consolidated billing is deferred in V1.
 */
class AgencyProvisioningService
{
    public function __construct(
        private AgencyAccessService $access,
        private AgencyRelationshipService $relationships,
    ) {}

    public function createForUser(User $user, string $name, ?string $contactEmail = null): AgencyAccount
    {
        $name = trim($name);
        if ($name === '') {
            throw new InvalidArgumentException(__('Agency name is required.'));
        }

        if ($this->access->agencyForUser($user) !== null) {
            throw new InvalidArgumentException(__('You already belong to an agency account.'));
        }

        $agency = AgencyAccount::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'slug' => $this->uniqueSlug($name),
            'owner_user_id' => $user->id,
            'status' => 'active',
            'contact_email' => $contactEmail,
        ]);

        AgencyUserAssignment::query()->create([
            'agency_id' => $agency->id,
            'user_id' => $user->id,
            'role' => AgencyRole::AGENCY_OWNER,
            'all_clients' => true,
        ]);

        $this->relationships->recordAudit($agency, $user, AgencyAuditEventType::AGENCY_CREATED, 'agency', (int) $agency->id, [
            'agency_id' => $agency->id,
            'agency_name' => $agency->name,
            'owner_user_id' => $user->id,
        ]);

        return $agency;
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'agency';
        $slug = $base;
        $suffix = 2;
        while (AgencyAccount::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}
