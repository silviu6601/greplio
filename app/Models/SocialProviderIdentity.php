<?php

namespace App\Models;

use Database\Factories\SocialProviderIdentityFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SocialProviderIdentity extends Model
{
    /** @use HasFactory<SocialProviderIdentityFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'provider',
        'provider_user_id',
        'external_id',
        'display_name',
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

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function connections(): HasMany
    {
        return $this->hasMany(SocialConnection::class);
    }
}
