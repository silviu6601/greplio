<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GoogleCategoryLabel extends Model
{
    protected $fillable = [
        'canonical_id',
        'region',
        'language',
        'localized_label',
        'original_label',
        'source',
        'payload',
        'observed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'observed_at' => 'datetime',
        ];
    }
}
