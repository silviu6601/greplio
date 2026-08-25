<?php

namespace App\Models;

use Database\Factories\LocationContentIdeaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class LocationContentIdea extends Model implements HasMedia
{
    /** @use HasFactory<LocationContentIdeaFactory> */
    use HasFactory;
    use InteractsWithMedia;

    public const PRIORITY_NORMAL = 'normal';

    public const PRIORITY_USE_SOON = 'use_soon';

    public const STATUS_AVAILABLE = 'available';

    public const STATUS_USED = 'used';

    public const STATUS_ARCHIVED = 'archived';

    public const SOURCE_TYPES = [
        'business_information',
        'service',
        'product',
        'offer',
        'event',
        'update_news',
        'content_idea',
        'other',
    ];

    protected $fillable = [
        'tenant_id',
        'location_id',
        'content',
        'source_type',
        'source_url',
        'priority',
        'status',
        'active_from',
        'active_until',
        'created_by',
    ];

    protected $attributes = [
        'source_type' => 'content_idea',
        'priority' => self::PRIORITY_NORMAL,
        'status' => self::STATUS_AVAILABLE,
    ];

    protected function casts(): array
    {
        return [
            'active_from' => 'date',
            'active_until' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (LocationContentIdea $idea): void {
            if ($idea->location_id !== null) {
                $idea->tenant_id = Location::query()->whereKey($idea->location_id)->value('tenant_id');
            }

            if ($idea->created_by === null && auth()->check()) {
                $idea->created_by = auth()->id();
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

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('idea_photos')
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->useDisk('public');
    }

    public function isExpired(): bool
    {
        return $this->status !== self::STATUS_ARCHIVED
            && $this->active_until !== null
            && $this->active_until->isPast();
    }

    public function displayStatus(): string
    {
        if ($this->isExpired()) {
            return 'expired';
        }

        return (string) $this->status;
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')
            ->width(320)
            ->height(320)
            ->nonQueued();
    }
}
