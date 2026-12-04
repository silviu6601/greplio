<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FreeAuditConnection extends Model
{
    protected $fillable = [
        'uuid',
        'team_id',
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

    public function isUsable(): bool
    {
        return $this->expires_at !== null
            && $this->expires_at->isFuture();
    }
}
