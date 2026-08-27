<?php

namespace App\Models;

use Database\Factories\LocationSeoSnapshotFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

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

    /**
     * Canonical post-age semantics:
     *
     * days_since_latest_post = elapsed calendar days between the latest post
     * and the observation (snapshot) time. A future provider timestamp
     * (clock/provider anomaly) clamps to 0 days old — never a negative value
     * that could bypass stale detection.
     *
     * Examples: post today = 0; post 8 days ago = 8; post 45 days ago = 45;
     * post 60 days ago = 60; future timestamp = 0.
     */
    public static function daysSinceLatestPost(Carbon|string|null $latestPostAt, Carbon $observedAt): ?int
    {
        if ($latestPostAt === null || $latestPostAt === '') {
            return null;
        }

        $latest = $latestPostAt instanceof Carbon ? $latestPostAt : Carbon::parse($latestPostAt);

        return max(0, (int) round($latest->floatDiffInDays($observedAt)));
    }

    /**
     * Customer-safe post age for runtime consumers. Prefers deriving the age
     * from the stored timestamps (latest_post_at vs synced_at) so historical
     * rows with the old reversed-sign value are corrected automatically.
     * Falls back to a non-negative stored value only when no post timestamp
     * exists. Never returns a negative number.
     */
    public function effectiveDaysSinceLatestPost(): ?int
    {
        if ($this->latest_post_at !== null) {
            return self::daysSinceLatestPost($this->latest_post_at, $this->synced_at ?? now());
        }

        if ($this->days_since_latest_post !== null && (int) $this->days_since_latest_post >= 0) {
            return (int) $this->days_since_latest_post;
        }

        return null;
    }
}
