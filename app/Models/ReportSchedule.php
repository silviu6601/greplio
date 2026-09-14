<?php

namespace App\Models;

use App\Constants\ReportScopeType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Step 24H.4.1 — one customer-defined automatic report schedule.
 */
class ReportSchedule extends Model
{
    protected $fillable = [
        'tenant_id',
        'created_by_user_id',
        'cadence',
        'weekdays',
        'day_of_week',
        'day_of_month',
        'send_time',
        'timezone',
        'scope_type',
        'location_group_id',
        'location_id',
        'include_responsible_people',
        'is_enabled',
    ];

    protected $attributes = [
        'cadence' => 'weekly',
        'send_time' => '08:00',
        'scope_type' => ReportScopeType::ALL,
        'include_responsible_people' => true,
        'is_enabled' => true,
    ];

    protected function casts(): array
    {
        return [
            'weekdays' => 'array',
            'day_of_week' => 'integer',
            'day_of_month' => 'integer',
            'include_responsible_people' => 'boolean',
            'is_enabled' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function locationGroup(): BelongsTo
    {
        return $this->belongsTo(LocationGroup::class);
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(ReportScheduleRecipient::class);
    }

    public function occurrences(): HasMany
    {
        return $this->hasMany(ReportScheduleOccurrence::class);
    }
}
