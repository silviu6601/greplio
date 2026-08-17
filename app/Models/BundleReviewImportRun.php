<?php

namespace App\Models;

use Database\Factories\BundleReviewImportRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BundleReviewImportRun extends Model
{
    /** @use HasFactory<BundleReviewImportRunFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'social_workspace_id',
        'social_connection_id',
        'social_destination_id',
        'provider',
        'external_team_id',
        'provider_social_account_id',
        'provider_import_id',
        'external_destination_id',
        'requested_count',
        'reviews_imported',
        'status',
        'error',
        'rate_limit_reset_at',
        'quota_limit',
        'quota_remaining',
        'started_at',
        'completed_at',
        'metadata',
    ];

    protected $attributes = [
        'provider' => 'bundlesocial',
        'requested_count' => 0,
        'reviews_imported' => 0,
        'status' => 'pending',
    ];

    protected function casts(): array
    {
        return [
            'rate_limit_reset_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'metadata' => 'array',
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

    public function mappings(): HasMany
    {
        return $this->hasMany(ReviewProviderMapping::class);
    }
}
