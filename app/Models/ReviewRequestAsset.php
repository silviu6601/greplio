<?php

namespace App\Models;

use App\Constants\ReviewRequestAssetStatus;
use App\Constants\ReviewRequestAssetType;
use Database\Factories\ReviewRequestAssetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReviewRequestAsset extends Model
{
    /** @use HasFactory<ReviewRequestAssetFactory> */
    use HasFactory;

    public const SAFE_DEFAULT_MESSAGE = 'We’d love your honest feedback.';

    protected $fillable = [
        'tenant_id',
        'location_id',
        'asset_type',
        'status',
        'is_default',
        'review_link',
        'custom_message',
        'qr_format',
        'qr_payload',
        'metadata',
    ];

    protected $attributes = [
        'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
        'status' => ReviewRequestAssetStatus::ACTIVE,
        'is_default' => false,
        'custom_message' => self::SAFE_DEFAULT_MESSAGE,
        'qr_format' => 'svg',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ReviewRequestAsset $reviewRequestAsset) {
            if ($reviewRequestAsset->location_id !== null) {
                $location = Location::query()->find($reviewRequestAsset->location_id);

                if ($location !== null) {
                    $reviewRequestAsset->tenant_id = $location->tenant_id;
                }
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

    public function reviewRequestCampaigns(): HasMany
    {
        return $this->hasMany(ReviewRequestCampaign::class);
    }
}
