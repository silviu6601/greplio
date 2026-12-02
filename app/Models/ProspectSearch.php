<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProspectSearch extends Model
{
    protected $fillable = [
        'uuid',
        'query',
        'city',
        'maps_url',
        'status',
        'candidates',
        'source_metadata',
        'error_code',
        'error_message',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'candidates' => 'array',
            'source_metadata' => 'array',
            'expires_at' => 'datetime',
        ];
    }

    public function reports(): HasMany
    {
        return $this->hasMany(ProspectReport::class);
    }
}
