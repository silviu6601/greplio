<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProspectEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'prospect_search_id',
        'prospect_report_id',
        'event',
        'metadata',
    ];

    protected function casts(): array
    {
        return ['metadata' => 'array'];
    }
}
