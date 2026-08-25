<?php

namespace App\Models;

use Database\Factories\LocationSeoSuggestionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LocationSeoSuggestion extends Model
{
    /** @use HasFactory<LocationSeoSuggestionFactory> */
    use HasFactory;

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

    public function events(): HasMany
    {
        return $this->hasMany(LocationSeoSuggestionEvent::class);
    }
}
