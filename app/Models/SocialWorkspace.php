<?php

namespace App\Models;

use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use Database\Factories\SocialWorkspaceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SocialWorkspace extends Model
{
    /** @use HasFactory<SocialWorkspaceFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'provider_slug',
        'external_team_id',
        'role',
        'status',
        'name',
        'last_reconciled_at',
        'metadata',
    ];

    protected $attributes = [
        'provider_slug' => SocialProvider::BUNDLE_SOCIAL,
        'role' => SocialWorkspaceRole::PRIMARY,
        'status' => SocialWorkspaceStatus::NOT_CONNECTED,
    ];

    protected function casts(): array
    {
        return [
            'last_reconciled_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (SocialWorkspace $workspace): void {
            if ($workspace->tenant_id === null && $workspace->location_id !== null) {
                $workspace->tenant_id = Location::query()->whereKey($workspace->location_id)->value('tenant_id');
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

    public function connections(): HasMany
    {
        return $this->hasMany(SocialConnection::class);
    }

    public function locationDestinations(): HasMany
    {
        return $this->hasMany(LocationSocialDestination::class);
    }
}
