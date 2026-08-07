<?php

namespace App\Models;

use App\Services\Greplio\LocationInitialSetupSyncService;
use Database\Factories\ExternalLocationIdentityFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExternalLocationIdentity extends Model
{
    /** @use HasFactory<ExternalLocationIdentityFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'provider_slug',
        'provider_location_id',
        'external_id_type',
        'external_id_value',
        'place_id',
        'cid',
        'feature_id',
        'maps_url',
        'profile_url',
        'metadata',
        'last_verified_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'last_verified_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ExternalLocationIdentity $externalLocationIdentity) {
            static::created(function (ExternalLocationIdentity $identity): void {
                if ($identity->provider_slug !== 'google') {
                    return;
                }
                if (! config('greplio.auto_setup_sync_enabled', true)) {
                    return;
                }
                dispatch(function () use ($identity) {
                    $location = Location::find($identity->location_id);
                    if ($location) {
                        app(LocationInitialSetupSyncService::class)->dispatch($location, 'auto_identity_created');
                    }
                });
            });
            if ($externalLocationIdentity->location_id !== null) {
                $externalLocationIdentity->tenant_id = Location::query()
                    ->whereKey($externalLocationIdentity->location_id)
                    ->value('tenant_id');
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

    public function reviewSyncRuns(): HasMany
    {
        return $this->hasMany(ReviewSyncRun::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }
}
