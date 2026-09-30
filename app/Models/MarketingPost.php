<?php

namespace App\Models;

use App\Constants\MarketingPostStatus;
use App\Constants\MarketingSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class MarketingPost extends Model
{
    use HasUuids;

    protected $fillable = [
        'uuid',
        'internal_title',
        'topic',
        'content_pillar_id',
        'content_type',
        'status',
        'source',
        'source_blog_post_id',
        'target_platforms',
        'core_copy',
        'cta_text',
        'cta_url',
        'hashtags',
        'scheduled_at',
        'published_at',
        'failed_at',
        'bundle_post_id',
        'bundle_reference_key',
        'bundle_status',
        'generation_provider',
        'generation_model',
        'prompt_snapshot',
        'failure_reason',
        'created_by',
        'approved_by',
        'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'target_platforms' => 'array',
            'hashtags' => 'array',
            'prompt_snapshot' => 'array',
            'scheduled_at' => 'datetime',
            'published_at' => 'datetime',
            'failed_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public static function referenceKeyFor(string $uuid): string
    {
        return 'greplio-marketing:'.$uuid;
    }

    public function referenceKey(): string
    {
        return $this->bundle_reference_key ?: self::referenceKeyFor((string) $this->uuid);
    }

    public function statusEnum(): MarketingPostStatus
    {
        return MarketingPostStatus::tryFrom((string) $this->status) ?? MarketingPostStatus::DRAFT;
    }

    public function sourceEnum(): MarketingSource
    {
        return MarketingSource::tryFrom((string) $this->source) ?? MarketingSource::MANUAL;
    }

    /**
     * @return array<int, string>
     */
    public function targetPlatformValues(): array
    {
        $platforms = $this->target_platforms;

        return is_array($platforms) ? array_values(array_filter($platforms, 'is_string')) : [];
    }

    public function isEditable(): bool
    {
        return in_array($this->statusEnum(), [
            MarketingPostStatus::DRAFT,
            MarketingPostStatus::READY,
            MarketingPostStatus::NEEDS_ATTENTION,
            MarketingPostStatus::FAILED,
        ], true);
    }

    /**
     * @return BelongsTo<MarketingContentPillar, $this>
     */
    public function pillar(): BelongsTo
    {
        return $this->belongsTo(MarketingContentPillar::class, 'content_pillar_id');
    }

    /**
     * @return BelongsTo<BlogPost, $this>
     */
    public function sourceBlogPost(): BelongsTo
    {
        return $this->belongsTo(BlogPost::class, 'source_blog_post_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<MarketingPostVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(MarketingPostVariant::class);
    }

    /**
     * @return HasMany<MarketingMedia, $this>
     */
    public function media(): HasMany
    {
        return $this->hasMany(MarketingMedia::class);
    }

    /**
     * @return HasMany<MarketingGenerationRun, $this>
     */
    public function generationRuns(): HasMany
    {
        return $this->hasMany(MarketingGenerationRun::class);
    }

    /**
     * @return HasMany<MarketingPublishEvent, $this>
     */
    public function publishEvents(): HasMany
    {
        return $this->hasMany(MarketingPublishEvent::class);
    }

    /**
     * @return HasMany<MarketingAnalyticsSnapshot, $this>
     */
    public function analyticsSnapshots(): HasMany
    {
        return $this->hasMany(MarketingAnalyticsSnapshot::class);
    }

    public function primaryImage(): ?MarketingMedia
    {
        $media = $this->media()
            ->where('type', 'image')
            ->orderByDesc('id')
            ->first();

        return $media instanceof MarketingMedia ? $media : null;
    }

    /**
     * @param  Builder<MarketingPost>  $query
     */
    public function scopeDueForPublishing(Builder $query): void
    {
        $query->where('status', MarketingPostStatus::SCHEDULED->value)
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', now());
    }

    public static function booted(): void
    {
        static::creating(function (MarketingPost $post): void {
            if (blank($post->uuid)) {
                $post->uuid = (string) Str::uuid();
            }

            if (blank($post->bundle_reference_key)) {
                $post->bundle_reference_key = self::referenceKeyFor((string) $post->uuid);
            }
        });
    }
}
