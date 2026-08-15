<?php

namespace App\Models;

use Database\Factories\ReviewRequestAssetScanEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReviewRequestAssetScanEvent extends Model
{
    public const SOURCE_LIVE_SCAN = 'live_scan';

    public const SOURCE_LEGACY_SINGLE_SCAN = 'legacy_single_scan';

    /** @use HasFactory<ReviewRequestAssetScanEventFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'review_request_asset_id',
        'scanned_at',
        'source',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'scanned_at' => 'datetime',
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

    public function reviewRequestAsset(): BelongsTo
    {
        return $this->belongsTo(ReviewRequestAsset::class);
    }
}
