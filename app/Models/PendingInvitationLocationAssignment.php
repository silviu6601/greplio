<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PendingInvitationLocationAssignment extends Model
{
    protected $fillable = [
        'tenant_id',
        'invitation_id',
        'location_id',
        'team_id',
        'assignment_role',
        'receives_alerts',
        'receives_tasks',
        'receives_reports',
        'is_primary',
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

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(Invitation::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }
}
