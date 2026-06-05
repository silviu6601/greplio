<?php

namespace App\Models;

use Database\Factories\ReviewAnalysisSourceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ReviewAnalysisSource extends Model
{
    /** @use HasFactory<ReviewAnalysisSourceFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'review_id',
        'source_provider_slug',
        'source_payload_hash',
        'input_json',
        'input_schema_version',
        'generated_at',
        'expires_at',
    ];

    protected $attributes = [
        'source_provider_slug' => 'dataforseo',
        'input_schema_version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'input_json' => 'array',
            'input_schema_version' => 'integer',
            'generated_at' => 'datetime',
            'expires_at' => 'datetime',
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

    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class);
    }

    public function analysisResults(): HasMany
    {
        return $this->hasMany(ReviewAnalysisResult::class);
    }

    public function latestAnalysisResult(): HasOne
    {
        return $this->hasOne(ReviewAnalysisResult::class)->latestOfMany('analyzed_at');
    }
}
