<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MarketingContentPillar extends Model
{
    protected $fillable = [
        'key',
        'name',
        'description',
        'weight',
        'enabled',
        'sort',
    ];

    protected function casts(): array
    {
        return [
            'weight' => 'integer',
            'enabled' => 'boolean',
            'sort' => 'integer',
        ];
    }

    /**
     * @return HasMany<MarketingPost, $this>
     */
    public function posts(): HasMany
    {
        return $this->hasMany(MarketingPost::class, 'content_pillar_id');
    }

    /**
     * @param  Builder<MarketingContentPillar>  $query
     */
    public function scopeEnabled(Builder $query): void
    {
        $query->where('enabled', true);
    }
}
