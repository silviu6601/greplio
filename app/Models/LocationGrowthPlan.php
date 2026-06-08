<?php

namespace App\Models;

use Database\Factories\LocationGrowthPlanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LocationGrowthPlan extends Model
{
    /** @use HasFactory<LocationGrowthPlanFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'planned_services',
        'planned_products',
        'planned_offers',
        'planned_events',
        'notes',
        'active_from',
        'active_until',
    ];

    protected function casts(): array
    {
        return [
            'planned_services' => 'array',
            'planned_products' => 'array',
            'planned_offers' => 'array',
            'planned_events' => 'array',
            'active_from' => 'date',
            'active_until' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (LocationGrowthPlan $plan): void {
            if ($plan->location_id !== null) {
                $plan->tenant_id = Location::query()->whereKey($plan->location_id)->value('tenant_id');
            }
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
}
