<?php

namespace App\Models;

use Database\Factories\LocationVisibilitySnapshotFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Point-in-time local visibility evidence (Step 4A).
 *
 * Append-only history: a new snapshot never overwrites an old one, so rank
 * movement and competitor review velocity can be measured later. Stores only
 * normalized evidence and safe provider identifiers — never secrets or raw
 * provider responses.
 */
class LocationVisibilitySnapshot extends Model
{
    /** @use HasFactory<LocationVisibilitySnapshotFactory> */
    use HasFactory;

    public const STATUS_SUCCESS = 'success';

    public const STATUS_PROVIDER_ERROR = 'provider_error';

    public const STATUS_TIMEOUT = 'timeout';

    public const STATUS_MALFORMED = 'malformed';

    public const STATUS_EMPTY = 'empty';

    protected $fillable = [
        'tenant_id',
        'location_id',
        'tracked_term_id',
        'searched_at',
        'search_origin_latitude',
        'search_origin_longitude',
        'search_origin_label',
        'provider',
        'target_found',
        'target_position',
        'result_count',
        'provider_task_id',
        'check_url',
        'provider_cost',
        'status',
        'error_class',
        'error_summary',
        'metadata',
    ];

    protected $attributes = [
        'provider' => 'dataforseo',
        'target_found' => false,
        'result_count' => 0,
        'status' => self::STATUS_SUCCESS,
    ];

    protected function casts(): array
    {
        return [
            'searched_at' => 'datetime',
            'search_origin_latitude' => 'float',
            'search_origin_longitude' => 'float',
            'target_found' => 'boolean',
            'target_position' => 'integer',
            'result_count' => 'integer',
            'provider_cost' => 'float',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (LocationVisibilitySnapshot $snapshot): void {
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

    public function trackedTerm(): BelongsTo
    {
        return $this->belongsTo(LocationVisibilityTerm::class, 'tracked_term_id');
    }

    public function results(): HasMany
    {
        return $this->hasMany(LocationVisibilityResult::class, 'snapshot_id')->orderBy('position');
    }
}
