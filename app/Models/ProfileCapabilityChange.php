<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProfileCapabilityChange extends Model
{
    protected $fillable = [
        'provider',
        'category_key',
        'region_code',
        'language_code',
        'capability_key',
        'change_type',
        'old_definition',
        'new_definition',
        'source_url',
        'status',
        'reviewed_by',
        'reviewed_at',
        'resolution_notes',
        'change_hash',
    ];

    protected function casts(): array
    {
        return [
            'old_definition' => 'array',
            'new_definition' => 'array',
            'reviewed_at' => 'datetime',
        ];
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
