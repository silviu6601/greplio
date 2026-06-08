<?php

namespace App\Models;

use Database\Factories\LocationSeoEventOpportunityFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LocationSeoEventOpportunity extends Model
{
    /** @use HasFactory<LocationSeoEventOpportunityFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'source_type',
        'title',
        'summary',
        'event_date',
        'start_date',
        'end_date',
        'city',
        'state',
        'country',
        'category_match',
        'source_url',
        'source_domain',
        'relevance_score',
        'confidence_score',
        'status',
        'discovered_at',
        'metadata',
    ];

    protected $attributes = [
        'status' => 'discovered',
        'relevance_score' => 0,
        'confidence_score' => 0,
    ];

    protected function casts(): array
    {
        return [
            'event_date' => 'date',
            'start_date' => 'date',
            'end_date' => 'date',
            'category_match' => 'array',
            'relevance_score' => 'integer',
            'confidence_score' => 'integer',
            'discovered_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (LocationSeoEventOpportunity $opportunity): void {
            if ($opportunity->location_id !== null) {
                $opportunity->tenant_id = Location::query()->whereKey($opportunity->location_id)->value('tenant_id');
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

    public function suggestions(): HasMany
    {
        return $this->hasMany(LocationSeoSuggestion::class);
    }
}
