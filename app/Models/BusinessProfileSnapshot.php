<?php

namespace App\Models;

use Database\Factories\BusinessProfileSnapshotFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BusinessProfileSnapshot extends Model
{
    /** @use HasFactory<BusinessProfileSnapshotFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'external_location_identity_id',
        'provider_slug',
        'business_name',
        'rating',
        'review_count',
        'rating_distribution',
        'primary_category',
        'additional_categories',
        'address',
        'phone',
        'website',
        'domain',
        'work_hours',
        'description',
        'main_image_url',
        'total_photos',
        'is_claimed',
        'latitude',
        'longitude',
        'raw_payload',
        'seo_facts',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'rating' => 'float',
            'review_count' => 'integer',
            'rating_distribution' => 'array',
            'additional_categories' => 'array',
            'work_hours' => 'array',
            'total_photos' => 'integer',
            'is_claimed' => 'boolean',
            'latitude' => 'float',
            'longitude' => 'float',
            'raw_payload' => 'array',
            'seo_facts' => 'array',
            'synced_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (BusinessProfileSnapshot $snapshot) {
            if ($snapshot->location_id !== null) {
                $snapshot->tenant_id = Location::query()
                    ->whereKey($snapshot->location_id)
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

    public function externalLocationIdentity(): BelongsTo
    {
        return $this->belongsTo(ExternalLocationIdentity::class);
    }

    public function locationSeoSnapshots(): HasMany
    {
        return $this->hasMany(LocationSeoSnapshot::class);
    }
}
