<?php

namespace App\Models;

use App\Constants\ReviewSyncStatus;
use Database\Factories\ReviewSyncRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReviewSyncRun extends Model
{
    /** @use HasFactory<ReviewSyncRunFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'external_location_identity_id',
        'provider_slug',
        'status',
        'started_at',
        'finished_at',
        'requested_depth',
        'reviews_found',
        'new_reviews_count',
        'updated_reviews_count',
        'error_message',
        'raw_task_id',
        'cursor',
        'metadata',
    ];

    protected $attributes = [
        'status' => ReviewSyncStatus::PENDING,
        'requested_depth' => 0,
        'reviews_found' => 0,
        'new_reviews_count' => 0,
        'updated_reviews_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ReviewSyncRun $reviewSyncRun) {
            if ($reviewSyncRun->location_id !== null) {
                $reviewSyncRun->tenant_id = Location::query()
                    ->whereKey($reviewSyncRun->location_id)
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
}
