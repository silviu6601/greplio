<?php

namespace App\Models;

use Database\Factories\LocationVisibilityResultFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Normalized local search result evidence inside a visibility snapshot
 * (Step 4A).
 *
 * A result is first a LOCAL_SEARCH_RESULT; it becomes a competitor candidate
 * only when repeated/direct local search co-occurrence supports it. Own
 * business metrics keep coming from BusinessProfileSnapshot (official GBP
 * owner/profile data); competitor rating/review counts are provider-reported
 * and explicitly source-labeled.
 */
class LocationVisibilityResult extends Model
{
    /** @use HasFactory<LocationVisibilityResultFactory> */
    use HasFactory;

    public const RESULT_TYPE_LOCAL_SEARCH = 'local_search_result';

    protected $fillable = [
        'snapshot_id',
        'position',
        'business_name',
        'place_id',
        'feature_id',
        'address',
        'latitude',
        'longitude',
        'rating_value',
        'rating_max',
        'votes_count',
        'is_target',
        'result_type',
        'metadata',
    ];

    protected $attributes = [
        'is_target' => false,
        'result_type' => self::RESULT_TYPE_LOCAL_SEARCH,
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'rating_value' => 'float',
            'rating_max' => 'integer',
            'votes_count' => 'integer',
            'is_target' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function snapshot(): BelongsTo
    {
        return $this->belongsTo(LocationVisibilitySnapshot::class, 'snapshot_id');
    }
}
