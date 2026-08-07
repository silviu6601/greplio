<?php

namespace App\Models;

use Database\Factories\LocationSeoEventOpportunityFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class LocationSeoEventOpportunity extends Model
{
    /** @use HasFactory<LocationSeoEventOpportunityFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'event_record_type', 'parent_source_opportunity_id', 'opportunity_kind',
        'actionability',
        'quality_flags',
        'quality_score',
        'actionability_score',
        'verification_required',
        'duplicate_group_key',
        'duplicate_rank',
        'is_duplicate_canonical',
        'duplicate_count',
        'duplicate_hidden_from_default_queue',
        'date_text_raw',
        'date_parse_confidence',
        'parsed_event_start_date',
        'parsed_event_end_date',
        'default_queue_visible',
        'default_queue_hidden_reason',
        'business_fit',
        'business_fit_score',
        'business_fit_reasons',
        'business_fit_warnings',
        'suggested_angle',
        'blocked_reason',
        'owner_action',
        'owner_next_step',
        'owner_action_v2', 'owner_explanation',
        'location_id',
        'source_type',
        'title',
        'summary',
        'event_date',
        'start_date',
        'end_date',
        'city',
        'state',
        'country',
        'category_match',
        'source_url',
        'source_domain',
        'relevance_score',
        'confidence_score',
        'status',
        'discovered_at',
        'metadata',
    ];

    protected $attributes = [
        'status' => 'discovered',
        'relevance_score' => 0,
        'quality_score' => 0,
        'actionability_score' => 0,
        'verification_required' => false,
        'duplicate_rank' => 1,
        'is_duplicate_canonical' => true,
        'duplicate_count' => 1,
        'duplicate_hidden_from_default_queue' => false,
        'date_parse_confidence' => 0,
        'default_queue_visible' => true,
        'business_fit_score' => 0,
        'opportunity_kind' => null,
        'confidence_score' => 0,
    ];

    protected function casts(): array
    {
        return [
            'event_date' => 'date',
            'start_date' => 'date',
            'end_date' => 'date',
            'category_match' => 'array',
            'relevance_score' => 'integer',
            'confidence_score' => 'integer',
            'quality_flags' => 'array',
            'quality_score' => 'integer',
            'actionability_score' => 'integer',
            'verification_required' => 'boolean',
            'is_duplicate_canonical' => 'boolean',
            'duplicate_hidden_from_default_queue' => 'boolean',
            'date_parse_confidence' => 'integer',
            'parsed_event_start_date' => 'date',
            'parsed_event_end_date' => 'date',
            'default_queue_visible' => 'boolean',
            'business_fit_reasons' => 'array',
            'business_fit_warnings' => 'array',
            'discovered_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (LocationSeoEventOpportunity $opportunity): void {
            if ($opportunity->location_id !== null) {
                $opportunity->tenant_id = Location::query()->whereKey($opportunity->location_id)->value('tenant_id');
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

    public function suggestions(): HasMany
    {
        return $this->hasMany(LocationSeoSuggestion::class);
    }

    public function eventPostDraft(): HasOne
    {
        return $this->hasOne(LocationSeoSuggestion::class)
            ->where('suggestion_type', 'event_post_draft');
    }
}
