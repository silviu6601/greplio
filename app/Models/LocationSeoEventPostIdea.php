<?php

namespace App\Models;

use Database\Factories\LocationSeoEventPostIdeaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LocationSeoEventPostIdea extends Model
{
    /** @use HasFactory<LocationSeoEventPostIdeaFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'idea_key',
        'theme',
        'title',
        'status',
        'suggested_post_text',
        'suggested_post_short_text',
        'suggested_cta',
        'suggested_photo_brief',
        'why_this_helps',
        'what_to_verify',
        'source_opportunity_ids',
        'source_domains',
        'source_count',
        'needs_source_check',
        'brand_voice_business_type',
        'brand_voice_tone',
        'ai_provider',
        'ai_model',
        'quality_flags',
        'generated_at',
        'dismissed_at',
        'completed_at',
        'metadata',
    ];

    protected $attributes = [
        'status' => 'draft',
        'source_count' => 0,
        'needs_source_check' => false,
    ];

    protected function casts(): array
    {
        return [
            'source_opportunity_ids' => 'array',
            'source_domains' => 'array',
            'quality_flags' => 'array',
            'metadata' => 'array',
            'needs_source_check' => 'boolean',
            'source_count' => 'integer',
            'generated_at' => 'datetime',
            'dismissed_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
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
