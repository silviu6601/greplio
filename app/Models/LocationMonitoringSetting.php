<?php

namespace App\Models;

use App\Constants\ProfileSyncFrequency;
use App\Constants\ReviewReplyAutomationMode;
use App\Constants\ReviewSyncFrequency;
use Database\Factories\LocationMonitoringSettingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LocationMonitoringSetting extends Model
{
    /** @use HasFactory<LocationMonitoringSettingFactory> */
    use HasFactory;

    public const REVIEW_DEPTH_OPTIONS = [10, 20, 50];

    public const AUTO_PUBLISH_DEFAULT_STARS = [1, 2, 3, 4, 5];

    public const APPROVAL_REQUEST_DEFAULT_STARS = [1, 2, 3, 4, 5];

    public const MAGIC_LINK_DEFAULT_STARS = [1, 2, 3, 4, 5];

    protected $fillable = [
        'tenant_id',
        'location_id',
        'reviews_monitoring_enabled',
        'business_profile_monitoring_enabled',
        'review_sync_frequency',
        'profile_sync_frequency',
        'review_depth',
        'new_review_alerts_enabled',
        'alert_on_new_risky_reviews_enabled',
        'alert_on_unanswered_reviews_after_hours',
        'review_reply_mode',
        'auto_safe_only_ratings',
        'approval_required_ratings',
        'magic_link_ratings',
    ];

    protected $attributes = [
        'reviews_monitoring_enabled' => true,
        'business_profile_monitoring_enabled' => true,
        'review_sync_frequency' => ReviewSyncFrequency::DAILY,
        'profile_sync_frequency' => ProfileSyncFrequency::DAILY,
        'review_depth' => 10,
        'new_review_alerts_enabled' => true,
        'alert_on_new_risky_reviews_enabled' => true,
        'alert_on_unanswered_reviews_after_hours' => 24,
        'review_reply_mode' => ReviewReplyAutomationMode::MANUAL_ONLY,
        'auto_safe_only_ratings' => '[1,2,3,4,5]',
        'approval_required_ratings' => '[1,2,3,4,5]',
        'magic_link_ratings' => '[1,2,3,4,5]',
    ];

    protected function casts(): array
    {
        return [
            'reviews_monitoring_enabled' => 'boolean',
            'business_profile_monitoring_enabled' => 'boolean',
            'review_depth' => 'integer',
            'new_review_alerts_enabled' => 'boolean',
            'alert_on_new_risky_reviews_enabled' => 'boolean',
            'alert_on_unanswered_reviews_after_hours' => 'integer',
            'auto_safe_only_ratings' => 'json',
            'approval_required_ratings' => 'json',
            'magic_link_ratings' => 'json',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (LocationMonitoringSetting $setting) {
            if ($setting->location_id !== null) {
                $setting->tenant_id = Location::query()
                    ->whereKey($setting->location_id)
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
}
