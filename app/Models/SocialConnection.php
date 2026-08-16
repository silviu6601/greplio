<?php

namespace App\Models;

use App\Constants\SocialConnectionStatus;
use Database\Factories\SocialConnectionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SocialConnection extends Model
{
    /** @use HasFactory<SocialConnectionFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'social_workspace_id',
        'provider_identity_id',
        'provider',
        'external_social_account_id',
        'selected_channel_id',
        'status',
        'last_reconciled_at',
        'last_error',
        'metadata',
    ];

    protected $attributes = [
        'status' => SocialConnectionStatus::NOT_CONNECTED,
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
        static::saving(function (SocialConnection $connection): void {
            if ($connection->tenant_id === null && $connection->social_workspace_id !== null) {
                $connection->tenant_id = SocialWorkspace::query()
                    ->whereKey($connection->social_workspace_id)
                    ->value('tenant_id');
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SocialWorkspace::class, 'social_workspace_id');
    }

    public function providerIdentity(): BelongsTo
    {
        return $this->belongsTo(SocialProviderIdentity::class);
    }

    public function destinations(): HasMany
    {
        return $this->hasMany(SocialDestination::class);
    }

    public function locationDestinations(): HasMany
    {
        return $this->hasMany(LocationSocialDestination::class);
    }
}
