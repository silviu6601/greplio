<?php

namespace App\Models;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\SocialWorkspaceRole;
use Database\Factories\LocationSocialDestinationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LocationSocialDestination extends Model
{
    /** @use HasFactory<LocationSocialDestinationFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'social_workspace_id',
        'social_connection_id',
        'social_destination_id',
        'provider',
        'provider_channel_id',
        'role',
        'status',
        'verified_at',
        'last_reconciled_at',
        'metadata',
    ];

    protected $attributes = [
        'role' => SocialWorkspaceRole::PRIMARY,
        'status' => LocationSocialDestinationStatus::CANDIDATE,
    ];

    protected function casts(): array
    {
        return [
            'verified_at' => 'datetime',
            'last_reconciled_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (LocationSocialDestination $destination): void {
            if ($destination->tenant_id === null && $destination->location_id !== null) {
                $destination->tenant_id = Location::query()->whereKey($destination->location_id)->value('tenant_id');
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

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SocialWorkspace::class, 'social_workspace_id');
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(SocialConnection::class, 'social_connection_id');
    }

    public function destination(): BelongsTo
    {
        return $this->belongsTo(SocialDestination::class, 'social_destination_id');
    }
}
