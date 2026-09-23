<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Step 36B — persisted competitor profile evidence for Local SEO Health.
 *
 * Competitors are resolved from Local Visibility measurements (recurrence), and
 * their profiles are enriched through the existing DataForSEO provider. Owner
 * profile metrics never live here.
 */
class LocalSeoCompetitorSnapshot extends Model
{
    protected $fillable = [
        'tenant_id',
        'location_id',
        'competitor_key',
        'name',
        'cid',
        'place_id',
        'recurrence',
        'search_support',
        'best_observed_position',
        'source',
        'identity_trust',
        'provider_slug',
        'provider_status',
        'result_class',
        'failure_reason',
        'provider_cost_usd',
        'facts',
        'primary_category',
        'additional_categories',
        'phone',
        'website',
        'booking_url',
        'description',
        'is_claimed',
        'logo_present',
        'main_image_present',
        'total_photos',
        'rating',
        'review_count',
        'rating_distribution',
        'services',
        'attributes',
        'work_hours',
        'place_topics',
        'observed_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'facts' => 'array',
            'additional_categories' => 'array',
            'rating_distribution' => 'array',
            'services' => 'array',
            'attributes' => 'array',
            'work_hours' => 'array',
            'place_topics' => 'array',
            'is_claimed' => 'boolean',
            'logo_present' => 'boolean',
            'main_image_present' => 'boolean',
            'total_photos' => 'integer',
            'rating' => 'float',
            'review_count' => 'integer',
            'recurrence' => 'integer',
            'search_support' => 'integer',
            'provider_cost_usd' => 'float',
            'observed_at' => 'datetime',
            'expires_at' => 'datetime',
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

    public function scopeUsable(Builder $query): Builder
    {
        return $query
            ->whereNotNull('rating')
            ->whereNotNull('review_count')
            ->where('identity_trust', '!=', 'conflict');
    }
}
