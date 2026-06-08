<?php

namespace App\Models;

use Database\Factories\LocationSeoSuggestionEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LocationSeoSuggestionEvent extends Model
{
    /** @use HasFactory<LocationSeoSuggestionEventFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'location_seo_suggestion_id',
        'user_id',
        'event_type',
        'from_status',
        'to_status',
        'message',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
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

    public function suggestion(): BelongsTo
    {
        return $this->belongsTo(LocationSeoSuggestion::class, 'location_seo_suggestion_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
