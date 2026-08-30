<?php

namespace App\Models;

use Database\Factories\LocationVisibilityTermFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A grounded tracked local search term (Step 4A).
 *
 * Every tracked term must answer WHY it is tracked: source_type +
 * source_id + metadata provenance (GBP category, verified service,
 * customer-provided fact, or explicit operator term). Terms are
 * tenant/location scoped and never LLM-invented.
 */
class LocationVisibilityTerm extends Model
{
    /** @use HasFactory<LocationVisibilityTermFactory> */
    use HasFactory;

    public const SOURCE_GREPLIO_PRIMARY_CATEGORY = 'gbp_primary_category';

    public const SOURCE_GREPLIO_ADDITIONAL_CATEGORY = 'gbp_additional_category';

    public const SOURCE_LOCATION_NAME = 'location_name';

    public const SOURCE_VERIFIED_SERVICE = 'verified_service';

    public const SOURCE_CUSTOMER_FACT = 'customer_fact';

    public const SOURCE_EXPLICIT = 'explicit';

    protected $fillable = [
        'tenant_id',
        'location_id',
        'term',
        'source_type',
        'source_id',
        'is_active',
        'metadata',
    ];

    protected $attributes = [
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (LocationVisibilityTerm $term): void {
            if ($term->location_id !== null) {
                $term->tenant_id = Location::query()
                    ->whereKey($term->location_id)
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

    public function snapshots(): HasMany
    {
        return $this->hasMany(LocationVisibilitySnapshot::class, 'tracked_term_id');
    }
}
