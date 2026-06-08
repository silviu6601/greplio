<?php

namespace App\Models;

use Database\Factories\LocationSeoSnapshotFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LocationSeoSnapshot extends Model
{
    /** @use HasFactory<LocationSeoSnapshotFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'business_profile_snapshot_id',
        'source',
        'posts_count',
        'latest_post_at',
        'days_since_latest_post',
        'main_image_present',
        'logo_present',
        'total_photos',
        'rating',
        'review_count',
        'categories',
        'profile_completeness_score',
        'missing_profile_fields',
        'synced_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'posts_count' => 'integer',
            'latest_post_at' => 'datetime',
            'days_since_latest_post' => 'integer',
            'main_image_present' => 'boolean',
            'logo_present' => 'boolean',
            'total_photos' => 'integer',
            'rating' => 'float',
            'review_count' => 'integer',
            'categories' => 'array',
            'profile_completeness_score' => 'integer',
            'missing_profile_fields' => 'array',
            'synced_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (LocationSeoSnapshot $snapshot): void {
            if ($snapshot->location_id !== null) {
                $snapshot->tenant_id = Location::query()->whereKey($snapshot->location_id)->value('tenant_id');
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

    public function businessProfileSnapshot(): BelongsTo
    {
        return $this->belongsTo(BusinessProfileSnapshot::class);
    }
}
