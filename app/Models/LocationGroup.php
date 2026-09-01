<?php

namespace App\Models;

use App\Constants\LocationGroupType;
use Database\Factories\LocationGroupFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class LocationGroup extends Model
{
    /** @use HasFactory<LocationGroupFactory> */
    use HasFactory;

    protected $fillable = [
        'uuid',
        'tenant_id',
        'name',
        'type',
        'created_by_user_id',
    ];

    protected $attributes = [
        'type' => LocationGroupType::REGION,
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function locations(): BelongsToMany
    {
        return $this->belongsToMany(Location::class, 'location_group_locations', 'group_id', 'location_id')
            ->withPivot(['tenant_id'])
            ->withTimestamps();
    }

    public function assignedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'location_group_user_assignments', 'group_id', 'user_id')
            ->withPivot(['tenant_id', 'assignment_role'])
            ->withTimestamps();
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
