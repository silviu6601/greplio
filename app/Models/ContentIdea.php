<?php

namespace App\Models;

use App\Services\Greplio\ContentIdeas\ContentIdeaVisualGuidanceService;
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

    /** Greplio suggested this idea. */
    public const ORIGIN_GREPLIO = 'greplio';

    /** The customer typed this idea: their text is authoritative. */
    public const ORIGIN_CUSTOMER = 'customer';

    public const ACTIVE_STATUSES = [self::STATUS_POST_NEXT, self::STATUS_GOOD_IDEA];

    /** At most one "Post next" plus two "Good ideas" per location. */
    public const MAX_GOOD_IDEAS = 2;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'idea_key',
        'origin',
        'customer_notes',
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

    public function isCustomerIdea(): bool
    {
        return $this->origin === self::ORIGIN_CUSTOMER;
    }

    /**
     * Customer-facing origin label. Greplio's own ideas need no label.
     */
    public function originLabel(): ?string
    {
        return $this->isCustomerIdea() ? __('Your idea') : null;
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

    /**
     * The approved creative brief handed to a platform writer.
     *
     * Content strategy is decided here; how a Facebook or Google post says it
     * stays a separate, platform-specific step. A writer receiving this brief
     * must not have to rediscover the topic, angle, evidence or visual.
     *
     * @return array<string, mixed>
     */
    public function strategyBrief(): array
    {
        $evidenceLabels = [];

        foreach ((array) ($this->evidence_basis ?? []) as $entry) {
            $label = is_array($entry)
                ? trim((string) ($entry['label'] ?? ''))
                : trim((string) $entry);

            if ($label !== '') {
                $evidenceLabels[] = $label;
            }
        }

        return [
            'content_idea_id' => (int) $this->getKey(),
            'topic' => (string) $this->title,
            'why_this_idea' => (string) ($this->why_now ?? ''),
            'content_angle' => (string) ($this->content_angle ?? ''),
            'key_points' => array_values(array_filter((array) ($this->key_points ?? []), 'is_string')),
            'evidence_labels' => array_values(array_unique($evidenceLabels)),
            'suggested_visual' => (string) ($this->suggested_visual ?? ''),
            /*
             * Step 29E — customer text stays customer-provided context and is
             * never silently promoted to a verified business fact.
             */
            'origin' => (string) ($this->origin ?? self::ORIGIN_GREPLIO),
            'source' => $this->isCustomerIdea() ? 'CUSTOMER_PROVIDED' : 'GREPLIO_SUGGESTED',
            'customer_notes' => (string) ($this->customer_notes ?? ''),
            /*
             * Step 29B.1 — the visual contract carries the subject plus the
             * honest asset state, so a downstream generator may only offer an
             * existing image when the tenant really controls one.
             */
            'visual' => app(ContentIdeaVisualGuidanceService::class)->resolve($this)->toArray(),
            'freshness' => (string) $this->freshness,
            'location_id' => (int) $this->location_id,
            'business' => [
                'location' => (string) ($this->location?->name ?? ''),
                'city' => (string) ($this->location?->city ?? ''),
            ],
        ];
    }
}
