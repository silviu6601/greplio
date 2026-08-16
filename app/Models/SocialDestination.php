<?php

namespace App\Models;

use Database\Factories\SocialDestinationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SocialDestination extends Model
{
    /** @use HasFactory<SocialDestinationFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'social_connection_id',
        'provider',
        'external_channel_id',
        'external_destination_id',
        'name',
        'address',
        'avatar_url',
        'destination_identity_hash',
        'status',
        'last_seen_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (SocialDestination $destination): void {
            if ($destination->tenant_id === null && $destination->social_connection_id !== null) {
                $destination->tenant_id = SocialConnection::query()
                    ->whereKey($destination->social_connection_id)
                    ->value('tenant_id');
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(SocialConnection::class, 'social_connection_id');
    }

    public function locationDestinations(): HasMany
    {
        return $this->hasMany(LocationSocialDestination::class);
    }
}
