<?php

namespace App\Models;

use App\Constants\ReviewRequestAssetStatus;
use App\Constants\ReviewRequestAssetType;
use Database\Factories\ReviewRequestAssetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReviewRequestAsset extends Model
{
    /** @use HasFactory<ReviewRequestAssetFactory> */
    use HasFactory;

    public const SAFE_DEFAULT_MESSAGE = 'Share your experience with us.';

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
        'public_key',
        'scan_count',
        'last_scanned_at',
    ];

    protected $attributes = [
        'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
        'status' => ReviewRequestAssetStatus::ACTIVE,
        'is_default' => false,
        'custom_message' => self::SAFE_DEFAULT_MESSAGE,
        'qr_format' => 'svg',
        'scan_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'metadata' => 'array',
            'scan_count' => 'integer',
            'last_scanned_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (ReviewRequestAsset $reviewRequestAsset) {
            if (empty($reviewRequestAsset->public_key)) {
                $reviewRequestAsset->public_key = (string) Str::uuid();
            }
        });

        static::saving(function (ReviewRequestAsset $reviewRequestAsset) {
            if ($reviewRequestAsset->location_id !== null) {
                $location = Location::query()->find($reviewRequestAsset->location_id);

                if ($location !== null) {
                    $reviewRequestAsset->tenant_id = $location->tenant_id;
                }
            }
        });
    }

    public function getScanUrlAttribute(): string
    {
        return url('/r/'.$this->public_key);
    }

    public static function isValidReviewLink(?string $url): bool
    {
        if (! filled($url)) {
            return false;
        }

        $url = trim((string) $url);

        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);

        if (! in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        return true;
    }

    public function recordScan(): void
    {
        DB::transaction(function (): void {
            $scannedAt = now();

            $this->increment('scan_count');
            $this->update(['last_scanned_at' => $scannedAt]);

            $this->scanEvents()->create([
                'tenant_id' => $this->tenant_id,
                'location_id' => $this->location_id,
                'scanned_at' => $scannedAt,
                'source' => ReviewRequestAssetScanEvent::SOURCE_LIVE_SCAN,
            ]);
        });
    }

    public function isScannable(): bool
    {
        return $this->status === ReviewRequestAssetStatus::ACTIVE
            && static::isValidReviewLink($this->review_link);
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

    public function scanEvents(): HasMany
    {
        return $this->hasMany(ReviewRequestAssetScanEvent::class);
    }
}
