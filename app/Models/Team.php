<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Permission\Traits\HasRoles;

class Team extends Model
{
    use HasFactory, HasRoles;

    protected $fillable = [
        'name',
        'tenant_id',
        'uuid',
    ];

    protected string $guard_name = 'web';

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function tenantUsers(): BelongsToMany
    {
        return $this->belongsToMany(
            TenantUser::class,
            'team_tenant_user',
            'team_id',
            'tenant_user_id'
        )->withPivot('id')
            ->withTimestamps();
    }

    public function locationAssignments(): HasMany
    {
        return $this->hasMany(LocationTeamAssignment::class);
    }

    public function assignedLocations(): BelongsToMany
    {
        return $this->belongsToMany(Location::class, 'location_team_assignments')
            ->withPivot([
                'id',
                'tenant_id',
                'assignment_role',
                'receives_alerts',
                'receives_tasks',
                'receives_reports',
                'is_primary',
                'created_by_user_id',
            ])
            ->withTimestamps();
    }

    public function getRouteKeyName(): string
    {
        // used to find a model by its uuid instead of its id
        return 'uuid';
    }
}
