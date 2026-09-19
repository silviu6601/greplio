<?php

namespace App\Models;

use Database\Factories\ContentIdeaFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Step 29A — one persistent Content Idea (content opportunity).
 *
 * Greplio's Content Strategist decides what this business should post next;
 * this row is the small, human-controlled active set (one "Post next" plus a
 * couple of "Good ideas") with Used and Dismissed history preserved.
 */
class ContentIdea extends Model
{
    /** @use HasFactory<ContentIdeaFactory> */
    use HasFactory;

    public const STATUS_POST_NEXT = 'post_next';

    public const STATUS_GOOD_IDEA = 'good_idea';

    public const STATUS_USED = 'used';

    public const STATUS_DISMISSED = 'dismissed';

    /**
     * A stale opportunity Greplio replaced with a better one. Retired rows are
     * history only: they never appear as an active idea, a Used idea or a
     * Dismissed idea.
     */
    public const STATUS_RETIRED = 'retired';

    public const FRESHNESS_TIME_SENSITIVE = 'time_sensitive';

    public const FRESHNESS_EVERGREEN = 'evergreen';

    public const ACTIVE_STATUSES = [self::STATUS_POST_NEXT, self::STATUS_GOOD_IDEA];

    /** At most one "Post next" plus two "Good ideas" per location. */
    public const MAX_GOOD_IDEAS = 2;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'idea_key',
        'status',
        'freshness',
        'title',
        'why_now',
        'content_angle',
        'key_points',
        'suggested_visual',
        'evidence_basis',
        'prompt_version',
        'context_fingerprint',
        'provider',
        'model',
        'prepared_as_post_id',
        'used_at',
        'retired_at',
        'retired_reason',
        'dismissed_at',
        'dismissed_by',
        'dismissed_reason',
        'first_seen_at',
        'last_refreshed_at',
    ];

    protected function casts(): array
    {
        return [
            'key_points' => 'array',
            'evidence_basis' => 'array',
            'used_at' => 'datetime',
            'retired_at' => 'datetime',
            'dismissed_at' => 'datetime',
            'first_seen_at' => 'datetime',
            'last_refreshed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', self::ACTIVE_STATUSES);
    }

    public function isPostNext(): bool
    {
        return $this->status === self::STATUS_POST_NEXT;
    }

    public function hasPreparedPost(): bool
    {
        return (int) ($this->prepared_as_post_id ?? 0) > 0;
    }

    public function freshnessLabel(): string
    {
        return $this->freshness === self::FRESHNESS_TIME_SENSITIVE
            ? __('Good now')
            : __('Evergreen');
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_POST_NEXT => __('Post next'),
            self::STATUS_GOOD_IDEA => __('Good idea'),
            self::STATUS_USED => __('Used'),
            self::STATUS_DISMISSED => __('Dismissed'),
            self::STATUS_RETIRED => __('Retired'),
            default => __('Idea'),
        };
    }
}
