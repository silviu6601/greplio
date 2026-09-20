<?php

namespace App\Models;

use App\Services\Greplio\LocationSeoSuggestionQueueService;
use Database\Factories\LocationSeoSuggestionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class LocationSeoSuggestion extends Model implements HasMedia
{
    /** @use HasFactory<LocationSeoSuggestionFactory> */
    use HasFactory;

    use InteractsWithMedia;

    public const POST_TYPES = [
        'event_post_draft',
        'google_post',
        'review_driven_content',
        'seasonal_content',
        'local_event_content',
        'offer',
        'event',
        'product_service',
    ];

    /**
     * Customer-facing CONTENT suggestions only: actual publishable topics.
     * Profile-health rows and cadence meta instructions are excluded so the
     * Content Suggestions page never mixes health diagnostics with post ideas.
     */
    public function scopeCustomerContent(Builder $query): Builder
    {
        $patterns = array_map(
            fn (string $pattern): string => '%'.strtolower(trim($pattern, '%')).'%',
            LocationSeoSuggestionQueueService::CADENCE_META_PATTERNS,
        );

        return $query
            ->whereIn('suggestion_type', LocationSeoSuggestionQueueService::CONTENT_TYPES)
            ->where(function (Builder $q) use ($patterns): void {
                $q->where('suggestion_type', '!=', 'google_post')
                    ->orWhere(function (Builder $q) use ($patterns): void {
                        $q->whereRaw('LOWER(COALESCE(title, \'\')) NOT LIKE ?', [$patterns[0]]);

                        foreach (array_slice($patterns, 1) as $pattern) {
                            $q->whereRaw('LOWER(COALESCE(title, \'\')) NOT LIKE ?', [$pattern]);
                        }
                    });
            });
    }

    protected $fillable = [
        'tenant_id',
        'location_id',
        'location_seo_snapshot_id',
        'location_seo_event_opportunity_id',
        'suggestion_type',
        'priority',
        'status',
        'title',
        'summary',
        'suggested_post_title',
        'suggested_post_text',
        'suggested_post_short_text',
        'suggested_article_text',
        'suggested_photo_brief',
        'post_image_url',
        'post_image_path',
        'post_image_alt',
        'post_source',
        'post_source_record_id',
        'post_type',
        'cta_type',
        'cta_url',
        'event_title',
        'event_start_date',
        'event_end_date',
        'offer_coupon_code',
        'offer_redeem_online_url',
        'offer_terms_conditions',
        'language_code',
        'scheduled_for',
        'bundle_upload_id',
        'bundle_media_url',
        'generated_image_path',
        'reconcile_attempts',
        'next_reconcile_at',
        'publish_status',
        'provider_post_id',
        'publish_attempted_at',
        'provider_confirmed_at',
        'published_at',
        'provider_rejected_reason',
        'suggested_alt_text',
        'suggested_article_outline',
        'suggested_keywords',
        'suggested_hashtags',
        'suggested_local_keywords',
        'suggested_cta',
        'suggested_timing',
        'suggested_posting_date',
        'suggested_posting_time',
        'seo_score',
        'seo_notes',
        'compliance_warnings',
        'reason',
        'evidence',
        'source_event_title',
        'source_event_date',
        'source_domain',
        'ai_provider',
        'ai_model',
        'prompt_version',
        'input_hash',
        'generated_at',
        'completed_at',
        'completed_by',
        'metadata',
        'content_quality_flags',
    ];

    protected $attributes = [
        'status' => 'suggested',
    ];

    protected function casts(): array
    {
        return [
            'suggested_article_outline' => 'array',
            'suggested_keywords' => 'array',
            'suggested_hashtags' => 'array',
            'suggested_local_keywords' => 'array',
            'suggested_posting_date' => 'date',
            'seo_score' => 'integer',
            'seo_notes' => 'array',
            'compliance_warnings' => 'array',
            'evidence' => 'array',
            'source_event_date' => 'date',
            'generated_at' => 'datetime',
            'completed_at' => 'datetime',
            'publish_attempted_at' => 'datetime',
            'provider_confirmed_at' => 'datetime',
            'published_at' => 'datetime',
            'event_start_date' => 'date',
            'event_end_date' => 'date',
            'scheduled_for' => 'datetime',
            'next_reconcile_at' => 'datetime',
            'metadata' => 'array',
            'content_quality_flags' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (LocationSeoSuggestion $suggestion): void {
            if ($suggestion->location_id !== null) {
                $suggestion->tenant_id = Location::query()->whereKey($suggestion->location_id)->value('tenant_id');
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

    public function seoSnapshot(): BelongsTo
    {
        return $this->belongsTo(LocationSeoSnapshot::class, 'location_seo_snapshot_id');
    }

    public function eventOpportunity(): BelongsTo
    {
        return $this->belongsTo(LocationSeoEventOpportunity::class, 'location_seo_event_opportunity_id');
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function sourceIdea(): BelongsTo
    {
        return $this->belongsTo(LocationContentIdea::class, 'post_source_record_id');
    }

    /**
     * Source kinds whose `post_source_record_id` points at another
     * LocationSeoSuggestion row. Anything else (Content Idea, customer idea,
     * manual) must never be resolved in this table: the same numeric id belongs
     * to a different record type.
     *
     * @var array<int, string>
     */
    public const SUGGESTION_SOURCE_KINDS = [
        'profile_opportunity',
        'local_event',
        'seasonal',
        'review_driven',
        'local_visibility',
    ];

    /**
     * The legacy suggestion this post was prepared from, or null when the post
     * came from a different source kind (for example a Content Idea).
     */
    public function sourceSuggestion(): ?self
    {
        if (
            ! in_array((string) $this->post_source, self::SUGGESTION_SOURCE_KINDS, true)
            || blank($this->post_source_record_id)
        ) {
            return null;
        }

        return self::query()
            ->where('tenant_id', $this->tenant_id)
            ->whereKey((int) $this->post_source_record_id)
            ->first();
    }

    /**
     * The Content Idea this post was prepared from, if any.
     */
    public function contentIdeaSource(): ?ContentIdea
    {
        if ($this->post_source !== 'content_idea' || blank($this->post_source_record_id)) {
            return null;
        }

        return ContentIdea::query()
            ->where('tenant_id', $this->tenant_id)
            ->whereKey((int) $this->post_source_record_id)
            ->first();
    }

    /**
     * The grounded text behind this post: its own copy plus the source it came
     * from. A Content Idea contributes its approved strategy brief; a legacy
     * suggestion contributes its own text. A source of any other kind
     * contributes nothing, so an unrelated row can never leak into generation.
     */
    public function groundedSourceText(): string
    {
        $parts = [
            (string) $this->title,
            (string) $this->summary,
            (string) $this->suggested_post_text,
        ];

        $candidate = $this->sourceSuggestion();

        if ($candidate !== null) {
            $parts[] = (string) $candidate->title;
            $parts[] = (string) $candidate->summary;
            $parts[] = (string) $candidate->suggested_post_text;
        }

        $contentIdea = $this->contentIdeaSource();

        if ($contentIdea !== null) {
            $brief = $contentIdea->strategyBrief();
            $parts[] = (string) ($brief['topic'] ?? '');
            $parts[] = (string) ($brief['content_angle'] ?? '');
            $parts[] = implode(' ', (array) ($brief['key_points'] ?? []));
            $parts[] = (string) ($brief['visual']['visual_description'] ?? '');
        }

        return implode(' ', array_filter($parts, fn (string $part): bool => trim($part) !== ''));
    }

    public function isGooglePost(): bool
    {
        return in_array($this->suggestion_type, self::POST_TYPES, true);
    }

    public function customerSourceLabel(): string
    {
        return match ($this->post_source) {
            'idea_source' => 'Your idea',
            'content_idea' => 'Your content idea',
            'local_event' => 'Local opportunity',
            'seasonal' => 'Seasonal opportunity',
            'profile_opportunity' => 'Greplio recommendation',
            'review_driven' => 'Review insight',
            'offer' => 'Offer',
            'event' => 'Event',
            'product_service' => 'Product or service',
            'local_visibility' => 'Local visibility opportunity',
            default => $this->suggestion_type === 'event_post_draft' ? 'Local opportunity' : 'Greplio recommendation',
        };
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('post_image')
            ->singleFile()
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->useDisk('public');
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')
            ->width(320)
            ->height(320)
            ->nonQueued();
    }

    public function events(): HasMany
    {
        return $this->hasMany(LocationSeoSuggestionEvent::class);
    }
}
