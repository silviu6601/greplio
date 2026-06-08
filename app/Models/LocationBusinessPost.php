<?php

namespace App\Models;

use Database\Factories\LocationBusinessPostFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LocationBusinessPost extends Model
{
    /** @use HasFactory<LocationBusinessPostFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'source',
        'provider_post_hash',
        'post_text',
        'post_date',
        'post_url',
        'image_count',
        'post_type',
        'source_synced_at',
        'metadata',
    ];

    protected $attributes = [
        'source' => 'dataforseo',
        'image_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'post_date' => 'datetime',
            'image_count' => 'integer',
            'source_synced_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (LocationBusinessPost $post): void {
            if ($post->location_id !== null) {
                $post->tenant_id = Location::query()->whereKey($post->location_id)->value('tenant_id');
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
}
