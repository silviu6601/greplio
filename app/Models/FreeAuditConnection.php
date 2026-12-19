<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FreeAuditConnection extends Model
{
    protected $fillable = [
        'uuid',
        'team_id',
        'tenant_id',
        'location_id',
        'claimed_business_name',
        'state_hash',
        'status',
        'selected_channel_id',
        'selected_channel_name',
        'selected_channel_address',
        'last_error',
        'connected_at',
        'state_consumed_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'connected_at' => 'datetime',
            'state_consumed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function reports(): HasMany
    {
        return $this->hasMany(ProspectReport::class, 'connection_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function isUsable(): bool
    {
        return $this->expires_at !== null
            && $this->expires_at->isFuture();
    }

    public function isClaimed(): bool
    {
        return $this->location_id !== null;
    }

    public function hasCompletedReport(): bool
    {
        return $this->reports()
            ->whereIn('status', ['completed', 'completed_partial'])
            ->exists();
    }
}
