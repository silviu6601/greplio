<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

class LocationTeamAssignment extends Model
{
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'team_id',
        'assignment_role',
        'receives_alerts',
        'receives_tasks',
        'receives_reports',
        'is_primary',
        'created_by_user_id',
    ];

    protected $attributes = [
        'receives_alerts' => true,
        'receives_tasks' => true,
        'receives_reports' => false,
        'is_primary' => false,
    ];

    protected function casts(): array
    {
        return [
            'receives_alerts' => 'boolean',
            'receives_tasks' => 'boolean',
            'receives_reports' => 'boolean',
            'is_primary' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (LocationTeamAssignment $assignment): void {
            $assignment->validateTenantScope();
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    private function validateTenantScope(): void
    {
        if ($this->assignment_role !== null && ! in_array($this->assignment_role, LocationUserAssignment::ASSIGNMENT_ROLES, true)) {
            throw new InvalidArgumentException(__('Invalid location assignment role.'));
        }

        $locationBelongsToTenant = Location::query()
            ->whereKey($this->location_id)
            ->where('tenant_id', $this->tenant_id)
            ->exists();

        if (! $locationBelongsToTenant) {
            throw new InvalidArgumentException(__('The selected location does not belong to this tenant.'));
        }

        $teamBelongsToTenant = Team::query()
            ->whereKey($this->team_id)
            ->where('tenant_id', $this->tenant_id)
            ->exists();

        if (! $teamBelongsToTenant) {
            throw new InvalidArgumentException(__('The selected team does not belong to this tenant.'));
        }
    }
}
