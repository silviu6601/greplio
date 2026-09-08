<?php

namespace App\Models;

use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use Database\Factories\ReviewRequestCampaignFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property-read Tenant|null $tenant
 */
class ReviewRequestCampaign extends Model
{
    /** @use HasFactory<ReviewRequestCampaignFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'review_request_template_id',
        'review_request_asset_id',
        'name',
        'channel',
        'status',
        'subject',
        'message_body',
        'review_url',
        'review_url_source',
        'total_recipients',
        'eligible_recipients_count',
        'sent_count',
        'skipped_count',
        'failed_count',
        'last_sent_at',
        'scheduled_at',
        'scheduled_timezone',
        'created_by_user_id',
        'approved_by_user_id',
        'approved_at',
        'audience_frozen_at',
        'campaign_started_at',
        'campaign_completed_at',
        'sent_by_user_id',
        'metadata',
    ];

    protected $attributes = [
        'channel' => ReviewRequestChannel::EMAIL,
        'status' => ReviewRequestCampaignStatus::DRAFT,
        'total_recipients' => 0,
        'eligible_recipients_count' => 0,
        'sent_count' => 0,
        'skipped_count' => 0,
        'failed_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'total_recipients' => 'integer',
            'eligible_recipients_count' => 'integer',
            'sent_count' => 'integer',
            'skipped_count' => 'integer',
            'failed_count' => 'integer',
            'last_sent_at' => 'datetime',
            'scheduled_at' => 'datetime',
            'approved_at' => 'datetime',
            'audience_frozen_at' => 'datetime',
            'campaign_started_at' => 'datetime',
            'campaign_completed_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ReviewRequestCampaign $campaign): void {
            if ($campaign->location_id !== null) {
                $location = Location::query()->find($campaign->location_id);

                if ($location !== null) {
                    $campaign->tenant_id = $location->tenant_id;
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

    public function template(): BelongsTo
    {
        return $this->belongsTo(ReviewRequestTemplate::class, 'review_request_template_id');
    }

    public function reviewRequestAsset(): BelongsTo
    {
        return $this->belongsTo(ReviewRequestAsset::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by_user_id');
    }

    public function campaignRecipients(): HasMany
    {
        return $this->hasMany(ReviewRequestCampaignRecipient::class, 'campaign_id');
    }

    public function isApproved(): bool
    {
        return $this->approved_at !== null;
    }

    public function awaitingApproval(): bool
    {
        return in_array($this->status, [ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaignStatus::READY], true)
            && $this->approved_at === null;
    }

    public function greplioHandling(): bool
    {
        return in_array($this->status, [ReviewRequestCampaignStatus::SCHEDULED, ReviewRequestCampaignStatus::SENDING], true)
            && $this->approved_at !== null;
    }

    public static function normalizeTimezone(?string $timezone): string
    {
        if (is_string($timezone) && in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            return $timezone;
        }

        $fallback = config('app.timezone') ?: 'UTC';

        return in_array($fallback, \DateTimeZone::listIdentifiers(), true) ? $fallback : 'UTC';
    }

    public static function scheduledLocalTimeToUtc(mixed $scheduledAt, string $timezone): Carbon
    {
        $localTime = $scheduledAt instanceof \DateTimeInterface
            ? $scheduledAt->format('Y-m-d H:i:s')
            : (string) $scheduledAt;

        return Carbon::parse($localTime, self::normalizeTimezone($timezone))->utc();
    }

    public function scheduledAtInTimezone(): ?Carbon
    {
        return $this->scheduled_at?->copy()->timezone(self::normalizeTimezone($this->scheduled_timezone));
    }
}
